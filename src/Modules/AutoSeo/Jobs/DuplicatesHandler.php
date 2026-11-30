<?php

namespace Datacrest\Automation\Modules\AutoSeo\Jobs;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Datacrest\Automation\Modules\AutoSeo\Catalogue\DuplicateFinder;

/** Job auto_seo_geo.duplicates: one step (~40 s) of a duplicate search; queues the next step until finished (as CrawlHandler). */
final class DuplicatesHandler implements JobHandler
{
    public const STEP_SECONDS = 40;

    public function __construct(private readonly DuplicateFinder $finder, private readonly JobQueue $queue)
    {
    }

    public static function fromContainer(Container $c): self
    {
        return new self(AutoSeoServices::for($c)->duplicates(), $c->queue());
    }

    public function handle(Job $job): ?array
    {
        $runId = (int) ($job->payload['run_id'] ?? 0) ?: $this->finder->start((string) ($job->payload['trigger'] ?? 'job'));
        $step  = (int) ($job->payload['step'] ?? 1);
        $done  = $this->finder->step($runId, self::STEP_SECONDS);
        if (! $done) {
            $this->queue->enqueue(AutoSeoServices::MODULE, 'auto_seo_geo.duplicates', ['run_id' => $runId, 'step' => $step + 1],
                ['idempotency_key' => "seo-dups-{$runId}-" . ($step + 1), 'max_attempts' => 2]);
        }

        return ['run_id' => $runId, 'step' => $step, 'finished' => $done];
    }
}
