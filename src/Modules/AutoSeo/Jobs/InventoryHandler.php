<?php

namespace Datacrest\Automation\Modules\AutoSeo\Jobs;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Foundation\Jobs\RetryLaterException;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Datacrest\Automation\Modules\AutoSeo\Inventory\UrlInventory;
use RuntimeException;

/**
 * Job auto_seo_geo.inventory: refreshes the URL list (queued by the "Refresh now" button).
 * Idempotent: running it twice just refreshes twice. The worker has already checked the module is on and not paused.
 */
final class InventoryHandler implements JobHandler
{
    public function __construct(private readonly UrlInventory $inventory)
    {
    }

    public static function fromContainer(Container $c): self
    {
        return new self(AutoSeoServices::for($c)->inventory());
    }

    public function handle(Job $job): ?array
    {
        try {
            $r = $this->inventory->run('job');
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'already running')) {
                throw new RetryLaterException($e->getMessage(), 600);
            }

            throw $e;
        }

        return ['run_id' => $r['run_id'], 'total' => $r['stats']['total'] ?? null];
    }
}
