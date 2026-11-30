<?php

namespace Datacrest\Automation\Modules\AutoSeo\Jobs;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Datacrest\Automation\Modules\AutoSeo\Crawl\CrawlService;

/**
 * Job auto_seo_geo.crawl: one step (about 40 s) of a crawl run; queues the next step until the run is finished,
 * so a long crawl never holds a worker lease for minutes. Payload: {run_id?, step?}. Re-running a step is safe:
 * the run's state is saved after every page.
 */
final class CrawlHandler implements JobHandler
{
    public const STEP_SECONDS = 40;

    public function __construct(private readonly CrawlService $crawler, private readonly JobQueue $queue)
    {
    }

    public static function fromContainer(Container $c): self
    {
        return new self(AutoSeoServices::for($c)->crawler(), $c->queue());
    }

    public function handle(Job $job): ?array
    {
        $runId = (int) ($job->payload['run_id'] ?? 0) ?: $this->crawler->start((string) ($job->payload['trigger'] ?? 'job'));
        $step  = (int) ($job->payload['step'] ?? 1);
        $done  = $this->crawler->step($runId, self::STEP_SECONDS);
        if (! $done) {
            $this->queue->enqueue(AutoSeoServices::MODULE, 'auto_seo_geo.crawl', ['run_id' => $runId, 'step' => $step + 1],
                ['idempotency_key' => "seo-crawl-{$runId}-" . ($step + 1), 'max_attempts' => 2]);
        }

        return ['run_id' => $runId, 'step' => $step, 'finished' => $done];
    }
}
