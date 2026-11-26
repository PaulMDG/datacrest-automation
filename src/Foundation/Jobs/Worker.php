<?php

namespace Datacrest\Automation\Foundation\Jobs;

use Closure;
use Datacrest\Automation\Foundation\Ai\AiException;
use Datacrest\Automation\Foundation\Ai\BudgetExceededException;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Throwable;

/**
 * Runs due jobs for a limited time (cron starts it every minute: --max-seconds 55).
 * Before each job: emergency pause and the job's module state are checked; a paused/disabled module's jobs are
 * put back without using an attempt. A heartbeat is saved so the health check can see the worker is alive.
 */
class Worker
{
    /** @var Closure(string): string */
    private Closure $log;

    /**
     * @param Closure(string $type): ?JobHandler $handlerFor
     */
    public function __construct(
        private readonly JobQueue $queue,
        private readonly ModuleGate $gate,
        private readonly SettingsRepository $settings,
        private readonly Clock $clock,
        private readonly Closure $handlerFor,
        ?Closure $log = null,
    ) {
        $this->log = $log ?? static fn (string $m): string => $m;
    }

    /** @return array{processed: int, done: int, retried: int, dead: int, released: int, recovered: int, stopped: string} */
    public function run(int $maxSeconds = 55, int $maxJobs = 50, int $leaseSeconds = 300, ?string $workerId = null): array
    {
        $workerId ??= gethostname() . ':' . getmypid();
        $deadline  = microtime(true) + $maxSeconds;
        $sum       = ['processed' => 0, 'done' => 0, 'retried' => 0, 'dead' => 0, 'released' => 0, 'recovered' => $this->queue->recoverStale(), 'stopped' => 'idle'];

        while (true) {
            $this->heartbeat($workerId, $sum['processed']);
            if ($sum['processed'] >= $maxJobs) {
                $sum['stopped'] = 'max_jobs';
                break;
            }
            if (microtime(true) >= $deadline) {
                $sum['stopped'] = 'time';
                break;
            }
            $this->settings->refresh();
            if ($this->settings->bool('automation.paused')) {
                $sum['stopped'] = 'paused';
                break;
            }

            $job = $this->queue->claim($workerId, $leaseSeconds);
            if ($job === null) {
                break;
            }
            $sum['processed']++;
            $outcome = $this->process($job);
            $sum[$outcome]++;
        }

        $this->heartbeat($workerId, $sum['processed']);

        return $sum;
    }

    /** @return string done | retried | dead | released */
    private function process(Job $job): string
    {
        $tag = "job #{$job->id} {$job->type} (try {$job->attempt}/{$job->maxAttempts})";

        if ($reason = $this->gate->pausedReason($job->moduleCode)) {
            $this->queue->release($job, 600, $reason);
            ($this->log)("{$tag}: put back — {$reason}");

            return 'released';
        }

        $handler = ($this->handlerFor)($job->type);
        if ($handler === null) {
            $this->queue->fail($job, "No handler for job type {$job->type}", false);
            ($this->log)("{$tag}: dead — unknown type");

            return 'dead';
        }

        try {
            $result = $handler->handle($job);
            $this->queue->complete($job, $result);
            ($this->log)("{$tag}: done");

            return 'done';
        } catch (RetryLaterException $e) {
            $this->queue->release($job, $e->delaySeconds, $e->getMessage(), $e->countsAsAttempt);
            ($this->log)("{$tag}: later — " . Util::safeError($e->getMessage(), 200));

            return 'released';
        } catch (BudgetExceededException $e) {
            $this->queue->release($job, min($e->retryAfterSeconds, 3600), $e->getMessage());
            ($this->log)("{$tag}: waiting for budget");

            return 'released';
        } catch (PermanentJobException $e) {
            $this->queue->fail($job, Util::safeError($e), false);
            ($this->log)("{$tag}: dead — " . Util::safeError($e->getMessage(), 200));

            return 'dead';
        } catch (Throwable $e) {
            $retryable = ! ($e instanceof AiException) || $e->retryable;
            $status    = $this->queue->fail($job, Util::safeError($e), $retryable);
            ($this->log)("{$tag}: {$status} — " . Util::safeError($e, 200));

            return $status === 'dead' ? 'dead' : 'retried';
        }
    }

    private function heartbeat(string $workerId, int $processed): void
    {
        $this->settings->setSystem('worker_heartbeat', ['at' => $this->clock->sql(), 'worker' => $workerId, 'processed' => $processed]);
    }
}
