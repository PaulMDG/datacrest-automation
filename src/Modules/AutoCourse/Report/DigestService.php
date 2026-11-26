<?php

namespace Datacrest\Automation\Modules\AutoCourse\Report;

use DateTimeZone;
use Datacrest\Automation\Foundation\Notify\Notifier;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;

/**
 * Daily or weekly summary e-mail (setting notify.digest). Run automation:digest once a day from cron; it decides
 * whether one is due (weekly = Mondays, local time) and never sends the same period twice.
 */
class DigestService
{
    public function __construct(
        private readonly InsightsService $insights,
        private readonly SettingsRepository $settings,
        private readonly Notifier $notifier,
        private readonly Clock $clock,
        private readonly string $timezone,
        private readonly string $brandName,
        private readonly string $baseURL,
    ) {
    }

    /** @return array{status: string, period?: string} sent | not_due | off | already_sent | no_recipients | failed */
    public function runIfDue(bool $force = false): array
    {
        $mode = (string) $this->settings->get('notify.digest', 'off');
        if ($mode === 'off' && ! $force) {
            return ['status' => 'off'];
        }
        $local = $this->clock->now()->setTimezone(new DateTimeZone($this->timezone));
        if ($mode === 'weekly' && $local->format('N') !== '1' && ! $force) {
            return ['status' => 'not_due'];
        }
        $period = $mode === 'weekly' ? $local->format('o-\WW') : $local->format('Y-m-d');
        if (! $force && $this->settings->getSystem('digest_last') === $period) {
            return ['status' => 'already_sent', 'period' => $period];
        }
        [$subject, $text] = $this->compose($mode === 'weekly' ? 7 : 1);
        $r = $this->notifier->notify('digest.' . $period, $subject, $text);
        if ($r === 'sent') {
            $this->settings->setSystem('digest_last', $period);
        }

        return ['status' => $r, 'period' => $period];
    }

    /** @return array{0: string, 1: string} subject, plain text (the notifier escapes it) */
    public function compose(int $days): array
    {
        $o     = $this->insights->overview();
        $since = $this->insights->daysAgo($days);
        $pub   = $this->insights->published(['from' => $since, 'to' => $this->insights->today()], 1, 20);
        $cost  = $this->insights->costs($since, $this->insights->today());
        $b     = $o['budget'];
        $url   = rtrim($this->baseURL, '/') . '/admin/automation';
        $lines = [];
        $lines[] = ($days === 1 ? 'Daily' : 'Weekly') . " AI course summary for {$this->brandName} (since {$since}, up to now).";
        $lines[] = '';
        if ($o['module']['paused']) {
            $lines[] = 'NOTE: AUTO_COURSE is not running: ' . $o['module']['paused'] . '.';
            $lines[] = '';
        }
        $lines[] = 'Waiting for you:';
        if ($o['actions'] === []) {
            $lines[] = '  nothing';
        }
        foreach ($o['actions'] as $a) {
            $lines[] = "  {$a['count']} × {$a['label']}";
        }
        $lines[] = '';
        $lines[] = "Published in this period: {$pub['total']}";
        foreach ($pub['rows'] as $r) {
            $lines[] = '  - ' . $r['title'] . ' (Course ID ' . (int) $r['course_id'] . ((int) $r['checks_ok'] ? '' : ', needs attention') . ')';
        }
        $lines[] = '';
        $lines[] = sprintf('AI cost in this period: $%.2f (%d calls, %d errors)%s.', $cost['totals']['usd'], $cost['totals']['calls'], $cost['totals']['errors'],
            $cost['per_course'] !== null ? sprintf('; $%.2f per published course', $cost['per_course']) : '');
        $lines[] = sprintf('Budget: today $%.2f of $%.2f, this month $%.2f of $%.2f.', $b['today'], $b['daily_cap'], $b['month'], $b['monthly_cap']);
        $dead = (int) ($o['queue']['counts']['dead'] ?? 0);
        if ($dead > 0) {
            $lines[] = "Jobs that gave up after retries: {$dead}.";
        }
        $lines[] = '';
        $lines[] = 'Open the overview: ' . $url;
        $n       = array_sum(array_column($o['actions'], 'count'));

        return [($days === 1 ? 'Daily' : 'Weekly') . " summary: {$pub['total']} published, {$n} waiting", implode("\n", $lines)];
    }
}
