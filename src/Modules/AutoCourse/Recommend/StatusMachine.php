<?php

namespace Datacrest\Automation\Modules\AutoCourse\Recommend;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Events\Outbox;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Throwable;
use Datacrest\Automation\Foundation\Support\Tx;

/**
 * The only place recommendation statuses change. Each transition runs in one transaction with the row locked
 * (SELECT … FOR UPDATE): the current status is re-checked, then the status, history, audit and outbox rows are
 * written together. Two admins clicking at once → the second gets a clear "already …" message, never a double action.
 */
class StatusMachine
{
    public const LABELS = [
        'pending_review'        => 'Pending review',
        'approved'              => 'Approved',
        'rejected'              => 'Rejected',
        'deferred'              => 'Deferred',
        'queued_for_generation' => 'Queued for generation',
        'generating'            => 'Generating',
        'generated'             => 'Generated',
        'published'             => 'Published',
        'duplicate'             => 'Duplicate',
        'failed'                => 'Failed',
    ];

    /** action => [allowed from-statuses, to-status, permission (null = system only)] */
    public const ACTIONS = [
        'approve'          => [['pending_review', 'deferred'], 'approved', 'auto_course.approve_recommendation'],
        'reject'           => [['pending_review', 'deferred', 'approved', 'duplicate'], 'rejected', 'auto_course.approve_recommendation'],
        'defer'            => [['pending_review', 'approved'], 'deferred', 'auto_course.approve_recommendation'],
        'reconsider'       => [['rejected', 'duplicate'], 'pending_review', 'auto_course.approve_recommendation'],
        'reopen'           => [['approved'], 'pending_review', 'auto_course.approve_recommendation'],
        'queue_generation' => [['approved'], 'queued_for_generation', 'auto_course.generate'],
        // Used by later milestones (system actor only).
        'start_generation' => [['queued_for_generation'], 'generating', null],
        'generated'        => [['generating'], 'generated', null],
        'published'        => [['generated'], 'published', null],
        'fail'             => [['queued_for_generation', 'generating', 'generated'], 'failed', null],
        'retry'            => [['failed'], 'queued_for_generation', 'auto_course.generate'],
        'retry_system'     => [['failed'], 'queued_for_generation', null],
        'content_rejected' => [['generated', 'generating'], 'approved', null],
    ];

    private const DECISIONS = ['approve' => 'approved', 'reject' => 'rejected', 'defer' => 'deferred'];

    private const EVENTS = ['approve' => 'CourseRecommendationApproved', 'reject' => 'CourseRecommendationRejected'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
    ) {
    }

    /**
     * @param callable|null $inTransaction extra work done inside the same transaction (e.g. enqueue a job); receives the updated row
     *
     * @return array the updated row
     *
     * @throws TransitionException
     */
    public function apply(int $id, string $action, Actor $actor, ?string $note = null, ?callable $inTransaction = null): array
    {
        [$from, $to] = self::ACTIONS[$action] ?? throw new TransitionException("Unknown action {$action}.");
        Tx::begin($this->db);
        try {
            $row = $this->db->query('SELECT * FROM course_recommendations WHERE id = ? AND brand_code = ? FOR UPDATE', [$id, $this->brandCode])->getRowArray();
            if (! $row) {
                throw new TransitionException("Recommendation #{$id} not found.");
            }
            if (! in_array($row['status'], $from, true)) {
                throw new TransitionException(sprintf('Recommendation #%d is %s; "%s" is not possible from that status.',
                    $id, strtolower(self::LABELS[$row['status']] ?? $row['status']), str_replace('_', ' ', $action)));
            }

            $now    = $this->clock->sql();
            $fields = ['status' => $to, 'version' => (int) $row['version'] + 1, 'updated_at' => $now];
            if (isset(self::DECISIONS[$action])) {
                $fields += ['decision' => self::DECISIONS[$action], 'decided_by' => $actor->userId, 'decided_at' => $now];
            }
            if ($note !== null && trim($note) !== '') {
                $fields['admin_notes'] = trim(($row['admin_notes'] ? $row['admin_notes'] . "\n" : '') . '[' . substr($now, 0, 16) . ' UTC] ' . mb_substr(trim($note), 0, 1000));
            }
            try {
                $this->db->table('course_recommendations')->where('id', $id)->update($fields);
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'uq_active_fp') || str_contains($e->getMessage(), 'Duplicate entry')) {
                    throw new TransitionException('Another active recommendation already has the same title. Edit the title first.');
                }

                throw $e;
            }
            $this->history($id, $row['status'], $to, $action, $actor, $note);
            $this->audit->log($actor, 'recommendation.' . $action, 'recommendation', $id, ['status' => $row['status']], ['status' => $to, 'note' => $note]);
            if (isset(self::EVENTS[$action])) {
                $this->outbox->record(self::EVENTS[$action], ['recommendation_id' => $id, 'rec_uid' => $row['rec_uid'], 'title' => $row['title'],
                    'area_id' => (int) $row['area_id'], 'decided_by' => $actor->userId], $row['rec_uid']);
            }
            $updated = array_merge($row, $fields);
            if ($inTransaction) {
                $inTransaction($updated);
            }
            Tx::commit($this->db);

            return $updated;
        } catch (Throwable $e) {
            Tx::rollback($this->db);

            throw $e;
        }
    }

    public function history(int $id, ?string $from, string $to, string $action, Actor $actor, ?string $note = null, ?array $changes = null): void
    {
        $this->db->table('course_recommendation_history')->insert([
            'recommendation_id' => $id,
            'from_status'       => $from,
            'to_status'         => $to,
            'action'            => $action,
            'actor_type'        => $actor->type,
            'user_id'           => $actor->userId,
            'note'              => $note === null ? null : mb_substr($note, 0, 2000),
            'changes'           => $changes === null ? null : Util::json($changes),
            'created_at'        => $this->clock->sql(),
        ]);
    }

    /** @return list<string> actions a user may see as buttons for this status */
    public static function actionsFor(string $status): array
    {
        $out = [];
        foreach (self::ACTIONS as $a => [$from, , $perm]) {
            if ($perm !== null && in_array($status, $from, true)) {
                $out[] = $a;
            }
        }

        return $out;
    }
}
