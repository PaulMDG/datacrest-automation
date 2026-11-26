<?php

namespace Datacrest\Automation\Foundation\Ai;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use Datacrest\Automation\Foundation\Notify\Notifier;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;

/**
 * Enforces the daily and monthly AI budgets BEFORE each call.
 *
 * Each call first reserves its worst-case cost (estimated input + full max output) as an ai_usage_logs row with
 * status "reserved", under a MySQL named lock, so parallel workers cannot all pass the check together.
 * After the call the row is settled to the real cost. Unsettled reservations keep counting (conservative).
 * Days and months follow the brand's time zone (Africa/Nairobi by default); stored times are UTC.
 */
class BudgetGuard
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly SettingsRepository $settings,
        private readonly PriceTable $prices,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly string $timezone,
        private readonly ?Notifier $notifier = null,
    ) {
    }

    /** @return int usage-log id of the reservation */
    public function reserve(AiRequest $req, string $model): int
    {
        if ($this->settings->bool('automation.paused')) {
            throw new AiException('paused', 'Automation is paused (emergency stop).', true);
        }
        [$daily, $monthly] = $this->caps();
        $estimate          = $this->prices->cost($model, $req->estimatedInputTokens(), $req->maxOutputTokens);

        $lock = 'dc_ai_budget_' . $this->brandCode;
        if ((int) ($this->db->query('SELECT GET_LOCK(?, 10) AS l', [$lock])->getRow()->l ?? 0) !== 1) {
            throw new AiException('budget_lock', 'Could not check the AI budget (busy). Will retry.', true);
        }

        try {
            [$dayStart, $monthStart, $nextDay, $nextMonth] = $this->periods();
            $today = $this->spentSince($dayStart);
            $month = $this->spentSince($monthStart);
            if ($today + $estimate > $daily) {
                throw new BudgetExceededException(sprintf('Daily AI budget reached (%.4f of %.2f USD used; this call may cost up to %.4f).', $today, $daily, $estimate), $this->secondsUntil($nextDay));
            }
            if ($month + $estimate > $monthly) {
                throw new BudgetExceededException(sprintf('Monthly AI budget reached (%.4f of %.2f USD used; this call may cost up to %.4f).', $month, $monthly, $estimate), $this->secondsUntil($nextMonth));
            }

            $now = $this->clock->sql();
            $this->db->table('ai_usage_logs')->insert([
                'brand_code'     => $this->brandCode,
                'module_code'    => $req->module,
                'task'           => $req->task,
                'model'          => $model,
                'prompt_version' => $req->promptVersion,
                'job_id'         => $req->jobId,
                'correlation_id' => $req->correlationId,
                'status'         => 'reserved',
                'reserved_usd'   => $estimate,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            return (int) $this->db->insertID();
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public function settle(int $usageId, bool $ok, int $tokensIn, int $tokensOut, float $costUsd, int $durationMs, ?string $errorCode = null): void
    {
        $this->db->table('ai_usage_logs')->where('id', $usageId)->update([
            'status'      => $ok ? 'ok' : 'error',
            'tokens_in'   => $tokensIn,
            'tokens_out'  => $tokensOut,
            'cost_usd'    => $costUsd,
            'duration_ms' => $durationMs,
            'error_code'  => $errorCode,
            'updated_at'  => $this->clock->sql(),
        ]);
        $this->checkAlerts();
    }

    /** @return array{daily_cap: float, monthly_cap: float, today: float, month: float} */
    public function status(): array
    {
        [$dayStart, $monthStart] = $this->periods();
        $d                       = $this->settings->get('ai.budget.daily_usd');
        $m                       = $this->settings->get('ai.budget.monthly_usd');

        return [
            'daily_cap'   => is_numeric($d) ? (float) $d : 0.0,
            'monthly_cap' => is_numeric($m) ? (float) $m : 0.0,
            'today'       => $this->spentSince($dayStart),
            'month'       => $this->spentSince($monthStart),
        ];
    }

    /** @return array{0: float, 1: float} */
    private function caps(): array
    {
        $d = $this->settings->get('ai.budget.daily_usd');
        $m = $this->settings->get('ai.budget.monthly_usd');
        if (! is_numeric($d) || ! is_numeric($m) || $d <= 0 || $m <= 0) {
            throw new AiConfigException('AI budget not set (settings ai.budget.daily_usd and ai.budget.monthly_usd).');
        }

        return [(float) $d, (float) $m];
    }

    private function spentSince(string $utcStart): float
    {
        $row = $this->db->query(
            "SELECT COALESCE(SUM(CASE WHEN status = 'reserved' THEN reserved_usd ELSE cost_usd END), 0) AS s
               FROM ai_usage_logs WHERE brand_code = ? AND created_at >= ?",
            [$this->brandCode, $utcStart]
        )->getRow();

        return round((float) $row->s, 6);
    }

    /** @return array{0: string, 1: string, 2: DateTimeImmutable, 3: DateTimeImmutable} UTC day start, month start, next day, next month */
    private function periods(): array
    {
        $tz    = new DateTimeZone($this->timezone);
        $local = $this->clock->now()->setTimezone($tz);
        $day   = $local->setTime(0, 0);
        $month = $local->modify('first day of this month')->setTime(0, 0);
        $utc   = new DateTimeZone('UTC');

        return [
            $day->setTimezone($utc)->format('Y-m-d H:i:s'),
            $month->setTimezone($utc)->format('Y-m-d H:i:s'),
            $day->modify('+1 day'),
            $month->modify('first day of next month'),
        ];
    }

    private function secondsUntil(DateTimeImmutable $t): int
    {
        return max(60, $t->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    /** Sends one alert per threshold per period (50/80/95/100 % by default). */
    private function checkAlerts(): void
    {
        if ($this->notifier === null) {
            return;
        }
        $s    = $this->status();
        $pcts = array_map('intval', (array) $this->settings->get('ai.budget.alert_pcts', [50, 80, 95, 100]));
        sort($pcts);
        $local = $this->clock->now()->setTimezone(new DateTimeZone($this->timezone));
        foreach (['daily' => [$s['today'], $s['daily_cap'], $local->format('Y-m-d')], 'monthly' => [$s['month'], $s['monthly_cap'], $local->format('Y-m')]] as $period => [$spent, $cap, $key]) {
            if ($cap <= 0) {
                continue;
            }
            $pct     = $spent / $cap * 100;
            $reached = array_values(array_filter($pcts, static fn ($p) => $pct >= $p));
            if ($reached === []) {
                continue;
            }
            $top  = max($reached);
            $mark = 'budget_alert.' . $period;
            $last = (array) $this->settings->getSystem($mark, []);
            if (($last['period'] ?? '') === $key && (int) ($last['pct'] ?? 0) >= $top) {
                continue;
            }
            $this->settings->setSystem($mark, ['period' => $key, 'pct' => $top]);
            $this->notifier->notify(
                "budget_{$period}_{$top}",
                ucfirst($period) . " AI budget at {$top}%",
                sprintf("%s AI spending is %.4f of %.2f USD (%.0f%%) for %s.%s", ucfirst($period), $spent, $cap, $pct, $key,
                    $top >= 100 ? "\nNew AI work is paused until the next period or until the budget is raised." : '')
            );
        }
    }
}
