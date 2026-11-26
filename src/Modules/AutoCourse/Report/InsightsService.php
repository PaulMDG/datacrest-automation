<?php

namespace Datacrest\Automation\Modules\AutoCourse\Report;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use Datacrest\Automation\Foundation\Ai\BudgetGuard;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;
use Datacrest\Automation\Modules\AutoCourse\Recommend\StatusMachine;
use InvalidArgumentException;

/**
 * Read-only reporting for the AUTO_COURSE admin pages and digests: overview, pipeline, published history, AI costs, audit.
 * Only the automation tables are queried (always per brand and, for history/costs, within a bounded date range);
 * the site's own tables are touched only to name areas.
 */
class InsightsService
{
    public const MAX_RANGE_DAYS = 366;

    /** Pipeline stages: key => [label, source table, statuses, "stuck after" days]. */
    public const STAGES = [
        'decide'    => ['Recommended — awaiting a decision', 'rec', ['pending_review', 'deferred'], 7],
        'approved'  => ['Approved — not written yet', 'rec_approved', ['approved'], 7],
        'writing'   => ['Being written', 'gen', ['queued', 'generating'], 1],
        'review'    => ['Content review', 'gen', ['needs_review', 'manual_review'], 3],
        'ready'     => ['Approved — ready to send', 'gen', ['content_approved'], 3],
        'sending'   => ['Sending / waiting for the importer', 'gen', ['uploading', 'awaiting_import'], 1],
        'attention' => ['Needs attention', 'gen', ['failed', 'upload_failed', 'import_problem', 'publish_problem'], 0],
    ];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly string $timezone,
        private readonly SettingsRepository $settings,
        private readonly ModuleGate $gate,
        private readonly JobQueue $queue,
        private readonly BudgetGuard $budget,
    ) {
    }

    // ------------------------------------------------------------------ overview

    public function overview(): array
    {
        $recs = $this->counts('course_recommendations');
        $gens = $this->counts('course_generations');
        $act  = [];
        foreach ([
            ['Recommendations to decide', $recs['pending_review'] ?? 0, 'admin/automation/recommendations?status=pending_review'],
            ['Courses awaiting content approval', $gens['needs_review'] ?? 0, 'admin/automation/courses?status=needs_review'],
            ['Courses needing manual review', $gens['manual_review'] ?? 0, 'admin/automation/courses?status=manual_review'],
            ['Approved courses not sent yet', $gens['content_approved'] ?? 0, 'admin/automation/courses?status=content_approved'],
            ['Failed while writing', $gens['failed'] ?? 0, 'admin/automation/courses?status=failed'],
            ['Upload failed', $gens['upload_failed'] ?? 0, 'admin/automation/courses?status=upload_failed'],
            ['Import problem', $gens['import_problem'] ?? 0, 'admin/automation/courses?status=import_problem'],
            ['Published — needs attention', $gens['publish_problem'] ?? 0, 'admin/automation/courses?status=publish_problem'],
        ] as [$label, $n, $link]) {
            if ($n > 0) {
                $act[] = ['label' => $label, 'count' => (int) $n, 'link' => $link];
            }
        }
        $budget = $this->budget->status();
        $hb     = $this->settings->getSystem('worker_heartbeat');

        return [
            'module'         => ['available' => $this->gate->unavailableReason('AUTO_COURSE'), 'paused' => $this->gate->pausedReason('AUTO_COURSE'),
                'emergency_stop' => $this->settings->bool('automation.paused'), 'module_paused' => $this->settings->bool('auto_course.paused'),
                'publishing' => $this->settings->bool('auto_course.publishing.enabled'), 'mode' => (string) $this->settings->get('auto_course.publishing_mode', 'review')],
            'recommendations' => $recs,
            'generations'    => $gens,
            'actions'        => $act,
            'published_7'    => $this->publishedSince($this->daysAgo(7)),
            'published_30'   => $this->publishedSince($this->daysAgo(30)),
            'budget'         => $budget,
            'queue'          => $this->queue->stats(),
            'worker'         => is_array($hb) ? $hb : null,
        ];
    }

    // ------------------------------------------------------------------ pipeline

    /** @return array<string, array{label: string, count: int, stuck_days: int, items: list<array>}> */
    public function pipeline(int $perStage = 25): array
    {
        $now = $this->clock->now()->getTimestamp();
        $out = [];
        foreach (self::STAGES as $key => [$label, $src, $statuses, $stuck]) {
            if ($src === 'gen') {
                $b = $this->db->table('course_generations')->select('id, title, status, area_id, updated_at, quality_score')
                    ->where('brand_code', $this->brandCode)->whereIn('status', $statuses);
                $link = 'admin/automation/courses/';
            } else {
                $b = $this->db->table('course_recommendations')->select('id, title, status, area_id, updated_at, score_total AS quality_score')
                    ->where('brand_code', $this->brandCode)->whereIn('status', $statuses);
                $link = 'admin/automation/recommendations/';
            }
            $count = (int) $b->countAllResults(false);
            $items = [];
            foreach ($b->orderBy('updated_at')->limit($perStage)->get()->getResultArray() as $r) {
                $age = max(0, intdiv($now - strtotime($r['updated_at'] . ' UTC'), 86400));
                $items[] = $r + ['link' => $link . $r['id'], 'age_days' => $age, 'stuck' => $age > $stuck || $key === 'attention',
                    'status_label' => GenerationService::LABELS[$r['status']] ?? StatusMachine::LABELS[$r['status']] ?? $r['status']];
            }
            $out[$key] = ['label' => $label, 'count' => $count, 'stuck_days' => $stuck, 'items' => $items];
        }
        $out['published'] = ['label' => 'Published (last 30 days)', 'count' => $this->publishedSince($this->daysAgo(30)), 'stuck_days' => 0, 'items' => []];

        return $out;
    }

    // ------------------------------------------------------------------ published history

    /**
     * @param array{from?: string, to?: string, area_id?: int, q?: string} $f
     *
     * @return array{rows: list<array>, total: int, from: string, to: string, cost: float}
     */
    public function published(array $f, int $page = 1, int $perPage = 50): array
    {
        [$from, $to] = $this->range($f['from'] ?? '', $f['to'] ?? '', 90);
        $base = function () use ($f, $from, $to) {
            $b = $this->db->table('course_publications p')->join('course_generations g', 'g.id = p.generation_id')
                ->where('p.brand_code', $this->brandCode)->whereIn('p.state', ['published', 'publish_problem'])
                ->where('p.published_at >=', $this->localStartUtc($from))->where('p.published_at <', $this->localStartUtc($to, 1));
            if (! empty($f['area_id'])) {
                $b->where('g.area_id', (int) $f['area_id']);
            }
            if (! empty($f['q'])) {
                $b->like('g.title', mb_substr((string) $f['q'], 0, 100));
            }

            return $b;
        };
        $agg   = $base()->select('COUNT(*) AS n, COALESCE(SUM(g.cost_usd), 0) AS c', false)->get()->getRow();
        $total = (int) $agg->n;
        $cost  = (float) $agg->c;
        $rows  = $base()->select('g.id, g.title, g.area_id, g.duration, g.source, g.status, g.quality_score, g.cost_usd, g.current_version, g.content_approved_by,
                g.expert_reviewed_by, g.recommendation_id, p.course_id, p.published_url, p.published_at, p.schedule_dates, p.checks_ok, p.attempt_no')
            ->orderBy('p.published_at', 'DESC')->limit($perPage, max(0, ($page - 1) * $perPage))->get()->getResultArray();

        return ['rows' => $rows, 'total' => $total, 'from' => $from, 'to' => $to, 'cost' => round($cost, 4)];
    }

    // ------------------------------------------------------------------ AI costs

    /** @return array{from: string, to: string, by_day: list<array>, by_task: list<array>, totals: array, per_course: ?float, published: int} */
    public function costs(string $from = '', string $to = ''): array
    {
        [$from, $to] = $this->range($from, $to, 30);
        $start  = $this->localStartUtc($from);
        $end    = $this->localStartUtc($to, 1);
        $offset = (new DateTimeZone($this->timezone))->getOffset($this->clock->now());
        $amount = "CASE WHEN status = 'reserved' THEN reserved_usd ELSE cost_usd END";
        $where  = 'brand_code = ? AND created_at >= ? AND created_at < ?';
        $args   = [$this->brandCode, $start, $end];

        $byDay = $this->db->query("SELECT DATE(DATE_ADD(created_at, INTERVAL {$offset} SECOND)) AS day, COUNT(*) AS calls,
                SUM({$amount}) AS usd, SUM(tokens_in) AS tin, SUM(tokens_out) AS tout, SUM(status NOT IN ('ok', 'reserved')) AS errors
            FROM ai_usage_logs WHERE {$where} GROUP BY day ORDER BY day", $args)->getResultArray();
        $byTask = $this->db->query("SELECT task, model, COUNT(*) AS calls, SUM({$amount}) AS usd, SUM(tokens_in) AS tin, SUM(tokens_out) AS tout,
                SUM(status NOT IN ('ok', 'reserved')) AS errors
            FROM ai_usage_logs WHERE {$where} GROUP BY task, model ORDER BY usd DESC", $args)->getResultArray();
        $tot = ['calls' => 0, 'usd' => 0.0, 'tin' => 0, 'tout' => 0, 'errors' => 0];
        foreach ($byTask as &$r) {
            foreach (['calls', 'tin', 'tout', 'errors'] as $k) {
                $r[$k] = (int) $r[$k];
                $tot[$k] += $r[$k];
            }
            $r['usd'] = round((float) $r['usd'], 6);
            $tot['usd'] += $r['usd'];
        }
        unset($r);
        $pub = $this->db->query("SELECT COUNT(*) AS n, COALESCE(SUM(g.cost_usd), 0) AS c FROM course_publications p JOIN course_generations g ON g.id = p.generation_id
            WHERE p.brand_code = ? AND p.state IN ('published', 'publish_problem') AND p.published_at >= ? AND p.published_at < ?", $args)->getRow();

        return ['from' => $from, 'to' => $to, 'by_day' => $byDay, 'by_task' => $byTask, 'totals' => ['usd' => round($tot['usd'], 6)] + $tot,
            'published' => (int) $pub->n, 'per_course' => (int) $pub->n > 0 ? round((float) $pub->c / (int) $pub->n, 4) : null,
            'budget' => $this->budget->status()];
    }

    // ------------------------------------------------------------------ audit

    /**
     * @param array{action?: string, entity_type?: string, entity_id?: string, user_id?: int, from?: string, to?: string} $f
     *
     * @return array{rows: list<array>, total: int, from: string, to: string}
     */
    public function audit(array $f, int $page = 1, int $perPage = 50): array
    {
        [$from, $to] = $this->range($f['from'] ?? '', $f['to'] ?? '', 30);
        $b = $this->db->table('automation_audit_logs')->where('brand_code', $this->brandCode)
            ->where('created_at >=', $this->localStartUtc($from))->where('created_at <', $this->localStartUtc($to, 1));
        if (($a = trim((string) ($f['action'] ?? ''))) !== '' && preg_match('/^[a-z_.]{1,64}$/', $a)) {
            $b->like('action', $a, 'after');
        }
        if (($t = trim((string) ($f['entity_type'] ?? ''))) !== '' && preg_match('/^[a-z_]{1,64}$/', $t)) {
            $b->where('entity_type', $t);
        }
        if (($id = trim((string) ($f['entity_id'] ?? ''))) !== '') {
            $b->where('entity_id', mb_substr($id, 0, 64));
        }
        if (! empty($f['user_id'])) {
            $b->where('user_id', (int) $f['user_id']);
        }
        $total = (int) $b->countAllResults(false);

        return ['rows' => $b->orderBy('id', 'DESC')->limit($perPage, max(0, ($page - 1) * $perPage))->get()->getResultArray(),
            'total' => $total, 'from' => $from, 'to' => $to];
    }

    /** @return list<string> distinct action names seen in the last 90 days (for the filter list) */
    public function auditActions(): array
    {
        return array_column($this->db->query('SELECT DISTINCT action FROM automation_audit_logs WHERE brand_code = ? AND created_at >= ? ORDER BY action',
            [$this->brandCode, $this->localStartUtc($this->daysAgo(90))])->getResultArray(), 'action');
    }

    // ------------------------------------------------------------------ helpers

    public function today(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d');
    }

    public function daysAgo(int $n): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone($this->timezone))->modify("-{$n} days")->format('Y-m-d');
    }

    /** Local dates (Y-m-d) → validated range, at most MAX_RANGE_DAYS long. @return array{0: string, 1: string} */
    public function range(string $from, string $to, int $defaultDays): array
    {
        $ok = static fn (string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && DateTimeImmutable::createFromFormat('!Y-m-d', $d) !== false;
        $to   = $ok($to) ? $to : $this->today();
        $from = $ok($from) ? $from : (new DateTimeImmutable($to))->modify('-' . ($defaultDays - 1) . ' days')->format('Y-m-d');
        if ($from > $to) {
            throw new InvalidArgumentException('The start date is after the end date.');
        }
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('Choose a range of at most ' . self::MAX_RANGE_DAYS . ' days.');
        }

        return [$from, $to];
    }

    /** UTC start of a local day (+ $plusDays). */
    public function localStartUtc(string $localDate, int $plusDays = 0): string
    {
        return (new DateTimeImmutable($localDate . ' 00:00:00', new DateTimeZone($this->timezone)))->modify("+{$plusDays} days")
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function counts(string $table): array
    {
        $out = [];
        foreach ($this->db->query("SELECT status, COUNT(*) AS n FROM {$table} WHERE brand_code = ? GROUP BY status", [$this->brandCode])->getResultArray() as $r) {
            $out[$r['status']] = (int) $r['n'];
        }

        return $out;
    }

    private function publishedSince(string $localDate): int
    {
        return (int) $this->db->table('course_publications')->where('brand_code', $this->brandCode)->whereIn('state', ['published', 'publish_problem'])
            ->where('published_at >=', $this->localStartUtc($localDate))->countAllResults();
    }
}
