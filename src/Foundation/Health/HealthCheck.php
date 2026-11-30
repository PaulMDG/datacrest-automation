<?php

namespace Datacrest\Automation\Foundation\Health;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Ai\AiProvider;
use Datacrest\Automation\Foundation\Ai\BudgetGuard;
use Datacrest\Automation\Foundation\Brand\BrandRepository;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Schema;
use Throwable;

/**
 * Read-only status checks for the CLI (automation:health) and the admin status page.
 * Each check returns ok | warn | fail with a plain-language detail. Nothing here changes data.
 * Google Drive checks join in Milestone 4 (until then: bin/drive-check.php).
 */
class HealthCheck
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly BrandRepository $brands,
        private readonly SettingsRepository $settings,
        private readonly ModuleGate $gate,
        private readonly JobQueue $queue,
        private readonly BudgetGuard $budget,
        private readonly AiProvider $ai,
        private readonly bool $aiKeySet,
    ) {
    }

    /** @return list<array{check: string, status: string, detail: string}> */
    public function run(bool $live = false): array
    {
        $out = [];
        $add = static function (string $check, string $status, string $detail) use (&$out): void {
            $out[] = compact('check', 'status', 'detail');
        };

        $missing = array_values(array_filter(Schema::all(), fn ($t) => ! $this->db->tableExists($t, false)));
        if ($missing) {
            $add('tables', 'fail', 'Missing: ' . implode(', ', $missing) . '. Run: php spark automation:install');

            return $out;
        }
        $add('tables', 'ok', count(Schema::all()) . ' automation tables present');

        try {
            $b = $this->brands->current();
            $add('brand', 'ok', "{$b->code} — {$b->name} ({$b->baseUrl}), scheduler {$b->scheduler}, time zone {$b->timezone}");
        } catch (Throwable $e) {
            $add('brand', 'fail', $e->getMessage());
        }

        $r = $this->gate->unavailableReason('AUTO_COURSE');
        $p = $r ? null : $this->gate->pausedReason('AUTO_COURSE');
        $add('module AUTO_COURSE', $r || $p ? 'warn' : 'ok', $r ?? $p ?? 'enabled and running');
        $add('publishing mode', 'ok', (string) $this->settings->get('auto_course.publishing_mode'));
        $r = $this->gate->unavailableReason('AUTO_SEO_GEO');
        $p = $r ? null : $this->gate->pausedReason('AUTO_SEO_GEO');
        $add('module AUTO_SEO_GEO', $p ? 'warn' : 'ok', $r ? 'off (' . $r . ')' : ($p ?? 'enabled and running'));

        // AI configuration
        $problems = [];
        if (! $this->aiKeySet) {
            $problems[] = 'API key not set';
        }
        $models = array_unique(array_values(array_filter((array) $this->settings->get('ai.models', []), 'is_string')));
        $prices = (array) $this->settings->get('ai.prices', []);
        foreach ($models as $m) {
            if (! isset($prices[$m])) {
                $problems[] = "no price for {$m}";
            }
        }
        $s = $this->budget->status();
        if ($s['daily_cap'] <= 0 || $s['monthly_cap'] <= 0) {
            $problems[] = 'budget not set';
        }
        $add('ai config', $problems ? 'warn' : 'ok', $problems ? implode('; ', $problems) . ' — AI calls are refused until fixed' : 'models: ' . implode(', ', $models));
        $add('ai budget', ($s['daily_cap'] > 0 && $s['today'] >= $s['daily_cap']) || ($s['monthly_cap'] > 0 && $s['month'] >= $s['monthly_cap']) ? 'warn' : 'ok',
            sprintf('today %.4f / %.2f USD, this month %.4f / %.2f USD', $s['today'], $s['daily_cap'], $s['month'], $s['monthly_cap']));
        if ($live) {
            $why = $this->aiKeySet ? $this->ai->ping() : 'API key not set';
            $add('ai reachable', $why === null ? 'ok' : 'fail', $why ?? 'OpenAI answered');
        }

        // Worker + queue
        $hb  = (array) $this->settings->getSystem('worker_heartbeat', []);
        $age = isset($hb['at']) ? $this->clock->now()->getTimestamp() - strtotime($hb['at'] . ' UTC') : null;
        $add('worker', $age !== null && $age <= 300 ? 'ok' : 'warn', $age === null
            ? 'has never run (cron line not installed yet?)'
            : "last seen {$age} s ago ({$hb['worker']})" . ($age > 300 ? ' — is the cron line installed?' : ''));

        $q       = $this->queue->stats();
        $backlog = $q['oldest_queued_due'] ? $this->clock->now()->getTimestamp() - strtotime($q['oldest_queued_due'] . ' UTC') : 0;
        $add('queue', $q['counts']['dead'] > 0 || $backlog > 900 ? 'warn' : 'ok', sprintf(
            'queued %d, running %d, done %d, dead %d%s', $q['counts']['queued'], $q['counts']['running'], $q['counts']['done'],
            $q['counts']['dead'], $backlog > 0 ? ", oldest due job waiting {$backlog} s" : ''
        ));
        $add('emergency stop', $this->settings->bool('automation.paused') ? 'warn' : 'ok', $this->settings->bool('automation.paused') ? 'ON — nothing runs' : 'off');

        return $out;
    }

    public static function worst(array $results): string
    {
        $s = array_column($results, 'status');

        return in_array('fail', $s, true) ? 'fail' : (in_array('warn', $s, true) ? 'warn' : 'ok');
    }
}
