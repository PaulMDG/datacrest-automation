<?php

namespace Datacrest\Automation\Foundation\Jobs;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use InvalidArgumentException;
use Throwable;
use Datacrest\Automation\Foundation\Support\Tx;

/**
 * Database job queue (MySQL 8). Jobs are claimed with SELECT … FOR UPDATE SKIP LOCKED, so several workers never
 * take the same job. A claimed job carries a lease (reserved_until); if a worker dies, recoverStale() returns the
 * job to the queue (or to "dead" when it has no attempts left).
 *
 * Statuses: queued → running → done | dead | cancelled  (failed tries go back to queued with a backoff delay).
 * An idempotency key makes enqueue() return the existing job instead of creating a duplicate.
 */
class JobQueue
{
    public const STATUSES = ['queued', 'running', 'done', 'dead', 'cancelled'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly int $defaultMaxAttempts = 3,
    ) {
    }

    /**
     * @param array{idempotency_key?: string, priority?: int, delay_seconds?: int, max_attempts?: int, correlation_id?: string, created_by?: int} $opts
     *
     * @return array{id: int, created: bool}
     */
    public function enqueue(string $module, string $type, array $payload, array $opts = []): array
    {
        if (! preg_match('/^[a-z0-9_.]{3,64}$/', $type)) {
            throw new InvalidArgumentException("Invalid job type {$type}");
        }
        $key = $opts['idempotency_key'] ?? null;
        if ($key !== null && ($existing = $this->findByKey($key))) {
            return ['id' => (int) $existing['id'], 'created' => false];
        }

        $now  = $this->clock->sql();
        $inTx = $this->db->transDepth > 0;
        try {
            $this->db->table('automation_jobs')->insert([
                'brand_code'      => $this->brandCode,
                'module_code'     => $module,
                'type'            => $type,
                'payload'         => Util::json($payload),
                'priority'        => (int) ($opts['priority'] ?? 0),
                'status'          => 'queued',
                'available_at'    => $this->clock->sql((int) ($opts['delay_seconds'] ?? 0)),
                'max_attempts'    => max(1, (int) ($opts['max_attempts'] ?? $this->defaultMaxAttempts)),
                'idempotency_key' => $key,
                'correlation_id'  => $opts['correlation_id'] ?? Util::uuid(),
                'created_by'      => $opts['created_by'] ?? null,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);

            return ['id' => (int) $this->db->insertID(), 'created' => true];
        } catch (Throwable $e) {
            // Another process inserted the same idempotency key between our check and insert. Inside a caller's
            // transaction that transaction has already been rolled back, so the error must reach the caller.
            if (! $inTx && $key !== null && ($existing = $this->findByKey($key))) {
                return ['id' => (int) $existing['id'], 'created' => false];
            }

            throw $e;
        }
    }

    /** Claims the next due job (highest priority, then oldest). Returns null when nothing is due. */
    public function claim(string $worker, int $leaseSeconds = 300, ?array $types = null): ?Job
    {
        Tx::begin($this->db);
        try {
            $sql    = 'SELECT * FROM automation_jobs WHERE brand_code = ? AND status = \'queued\' AND available_at <= ?';
            $params = [$this->brandCode, $this->clock->sql()];
            if ($types) {
                $sql .= ' AND type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
                array_push($params, ...$types);
            }
            $row = $this->db->query($sql . ' ORDER BY priority DESC, available_at, id LIMIT 1 FOR UPDATE SKIP LOCKED', $params)->getRowArray();
            if (! $row) {
                Tx::commit($this->db);

                return null;
            }

            $now      = $this->clock->sql();
            $attempts = (int) $row['attempts'] + 1;
            $this->db->table('automation_jobs')->where('id', $row['id'])->update([
                'status'         => 'running',
                'reserved_by'    => mb_substr($worker, 0, 64),
                'reserved_until' => $this->clock->sql($leaseSeconds),
                'attempts'       => $attempts,
                'updated_at'     => $now,
            ]);
            $this->db->table('automation_job_attempts')->insert([
                'job_id' => $row['id'], 'attempt_no' => $attempts, 'worker' => mb_substr($worker, 0, 64),
                'status' => 'running', 'started_at' => $now,
            ]);
            $attemptId = (int) $this->db->insertID();
            Tx::commit($this->db);
        } catch (Throwable $e) {
            Tx::rollback($this->db);

            throw $e;
        }

        $row['attempts'] = $attempts;

        return Job::fromRow($row, $attemptId);
    }

    public function complete(Job $job, ?array $result = null): void
    {
        $this->finishAttempt($job, 'ok');
        $this->update($job->id, ['status' => 'done', 'result' => $result === null ? null : Util::json($result),
            'last_error' => null, 'reserved_by' => null, 'reserved_until' => null, 'finished_at' => $this->clock->sql()]);
    }

    /**
     * Records a failed try. Retries later with exponential backoff while attempts remain (and $retryable),
     * otherwise marks the job dead. Returns the new status.
     */
    public function fail(Job $job, string $error, bool $retryable = true): string
    {
        $error = Util::safeError($error, 2000);
        $this->finishAttempt($job, 'error', $error);
        if ($retryable && $job->attempt < $job->maxAttempts) {
            $this->update($job->id, ['status' => 'queued', 'last_error' => $error, 'reserved_by' => null,
                'reserved_until' => null, 'available_at' => $this->clock->sql(self::backoff($job->attempt))]);

            return 'queued';
        }
        $this->update($job->id, ['status' => 'dead', 'last_error' => $error, 'reserved_by' => null,
            'reserved_until' => null, 'finished_at' => $this->clock->sql()]);

        return 'dead';
    }

    /** Puts the job back for later; by default the try does not count against max_attempts. */
    public function release(Job $job, int $delaySeconds, string $reason, bool $countsAsAttempt = false): void
    {
        $this->finishAttempt($job, 'released', Util::safeError($reason, 500));
        $fields = ['status' => 'queued', 'last_error' => Util::safeError($reason, 500), 'reserved_by' => null,
            'reserved_until' => null, 'available_at' => $this->clock->sql(max(0, $delaySeconds))];
        if (! $countsAsAttempt) {
            $fields['attempts'] = max(0, $job->attempt - 1);
        }
        $this->update($job->id, $fields);
    }

    /** Admin cancel of a job that has not started. */
    public function cancel(int $id): bool
    {
        $this->db->table('automation_jobs')->where(['id' => $id, 'brand_code' => $this->brandCode, 'status' => 'queued'])
            ->update(['status' => 'cancelled', 'finished_at' => $this->clock->sql(), 'updated_at' => $this->clock->sql()]);

        return $this->db->affectedRows() > 0;
    }

    /** Admin retry of a dead job (gives it one more attempt). */
    public function retryDead(int $id): bool
    {
        $this->db->query(
            "UPDATE automation_jobs SET status = 'queued', available_at = ?, max_attempts = attempts + 1, finished_at = NULL, updated_at = ?
              WHERE id = ? AND brand_code = ? AND status = 'dead'",
            [$this->clock->sql(), $this->clock->sql(), $id, $this->brandCode]
        );

        return $this->db->affectedRows() > 0;
    }

    /** Returns jobs whose worker vanished (lease expired) to the queue, or to dead when out of attempts. */
    public function recoverStale(): int
    {
        $now  = $this->clock->sql();
        $rows = $this->db->table('automation_jobs')->select('id, attempts, max_attempts')
            ->where(['brand_code' => $this->brandCode, 'status' => 'running', 'reserved_until <' => $now])
            ->limit(200)->get()->getResultArray();
        foreach ($rows as $r) {
            $dead = (int) $r['attempts'] >= (int) $r['max_attempts'];
            $this->db->query(
                "UPDATE automation_jobs SET status = ?, reserved_by = NULL, reserved_until = NULL, last_error = ?, available_at = ?, finished_at = ?, updated_at = ?
                  WHERE id = ? AND status = 'running' AND reserved_until < ?",
                [$dead ? 'dead' : 'queued', 'Worker stopped before finishing (lease expired)', $now, $dead ? $now : null, $now, $r['id'], $now]
            );
            $this->db->query(
                "UPDATE automation_job_attempts SET status = 'lost', finished_at = ? WHERE job_id = ? AND status = 'running'",
                [$now, $r['id']]
            );
        }

        return count($rows);
    }

    public function get(int $id): ?array
    {
        return $this->db->table('automation_jobs')->where(['id' => $id, 'brand_code' => $this->brandCode])->get()->getRowArray() ?: null;
    }

    /** @return array{counts: array<string, int>, oldest_queued_due: ?string} */
    public function stats(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->query('SELECT status, COUNT(*) AS n FROM automation_jobs WHERE brand_code = ? GROUP BY status', [$this->brandCode])->getResultArray() as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        $oldest = $this->db->query("SELECT MIN(available_at) AS t FROM automation_jobs WHERE brand_code = ? AND status = 'queued' AND available_at <= ?",
            [$this->brandCode, $this->clock->sql()])->getRow()->t ?? null;

        return ['counts' => $counts, 'oldest_queued_due' => $oldest];
    }

    /** Backoff after attempt n: 30 s, 60 s, 120 s … capped at 1 h, plus up to 10 % jitter. */
    public static function backoff(int $attempt): int
    {
        $base = min(3600, 30 * 2 ** max(0, $attempt - 1));

        return $base + random_int(0, (int) ($base / 10));
    }

    private function findByKey(string $key): ?array
    {
        return $this->db->table('automation_jobs')->select('id, status')
            ->where(['brand_code' => $this->brandCode, 'idempotency_key' => $key])->get()->getRowArray() ?: null;
    }

    private function update(int $id, array $fields): void
    {
        $this->db->table('automation_jobs')->where('id', $id)->update($fields + ['updated_at' => $this->clock->sql()]);
    }

    private function finishAttempt(Job $job, string $status, ?string $error = null): void
    {
        $row = $this->db->table('automation_job_attempts')->select('started_at')->where('id', $job->attemptRowId)->get()->getRow();
        $ms  = $row ? max(0, ($this->clock->now()->getTimestamp() - strtotime($row->started_at . ' UTC')) * 1000) : null;
        $this->db->table('automation_job_attempts')->where('id', $job->attemptRowId)->update([
            'status' => $status, 'error' => $error, 'finished_at' => $this->clock->sql(), 'duration_ms' => $ms,
        ]);
    }
}
