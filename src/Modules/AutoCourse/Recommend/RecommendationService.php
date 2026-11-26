<?php

namespace Datacrest\Automation\Modules\AutoCourse\Recommend;

use CodeIgniter\Database\BaseConnection;
use DateTimeZone;
use Datacrest\Automation\Foundation\Ai\AiClient;
use Datacrest\Automation\Foundation\Ai\AiConfigException;
use Datacrest\Automation\Foundation\Ai\PriceTable;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Events\Outbox;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Foundation\Jobs\PermanentJobException;
use Datacrest\Automation\Foundation\Jobs\RetryLaterException;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueAnalysis;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueIndex;
use Datacrest\Automation\Modules\AutoCourse\Prompts\RecommendPrompt;
use Datacrest\Automation\Modules\AutoCourse\Text\TitleText;
use InvalidArgumentException;
use Throwable;
use Datacrest\Automation\Foundation\Support\Tx;

/**
 * Recommended Courses: requests (modes A manual, B gap discovery, C scheduled), the background job that asks the
 * AI and stores checked + scored proposals, admin edits with revalidation, decisions and "Generate Approved Courses".
 * Nothing here generates a full course or publishes anything.
 */
class RecommendationService
{
    public const MODULE   = 'AUTO_COURSE';
    public const JOB_TYPE = 'auto_course.recommend';
    public const GENERATE_JOB_TYPE = 'auto_course.generate';
    public const SOURCES  = ['manual', 'gap', 'scheduled', 'regenerate'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly string $brandName,
        private readonly string $timezone,
        private readonly SettingsRepository $settings,
        private readonly ModuleGate $gate,
        private readonly JobQueue $queue,
        private readonly AiClient $ai,
        private readonly PriceTable $prices,
        private readonly CatalogueIndex $index,
        private readonly CatalogueAnalysis $analysis,
        private readonly DuplicateDetector $duplicates,
        private readonly OpportunityScorer $scorer,
        private readonly StatusMachine $machine,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
        private readonly array $jobHandlers,
        /** @var (\Closure(array $row, Actor $actor): int)|null creates the generation + job (Milestone 3) */
        private readonly ?\Closure $createGeneration = null,
    ) {
    }

    // ---------------------------------------------------------------- requests

    /**
     * Mode A (manual) or B (gap). area_id 0 with mode gap = whole catalogue (system picks the least covered /
     * priority areas). Returns the queued job ids.
     *
     * @param array{mode: string, area_id: int, count: int, duration: int, audience: string, industry: string, instructions: string} $p
     *
     * @return list<int>
     */
    public function request(array $p, Actor $actor, string $source = 'manual'): array
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.recommend');
        $p = $this->cleanRequest($p);
        $this->assertDailyRoom($p['count']);

        $areas = $p['area_id'] > 0 ? [$p['area_id']] : $this->analysis->pickGapAreas(
            min($p['count'], 5), (array) $this->settings->get('auto_course.priority_areas', []), (array) $this->settings->get('auto_course.avoid_areas', [])
        );
        $counts = $this->split($p['count'], count($areas));
        $minute = substr($this->clock->sql(), 0, 16);
        $ids    = [];
        foreach ($areas as $i => $areaId) {
            $payload = ['area_id' => $areaId, 'count' => $counts[$i]] + $p + ['source' => $source, 'requested_by' => $actor->userId];
            $key     = 'rec:' . sha1(Util::json([$payload, $actor->userId, $minute]));  // double-click / resubmit protection
            $ids[]   = $this->queue->enqueue(self::MODULE, self::JOB_TYPE, $payload, ['idempotency_key' => $key, 'created_by' => $actor->userId, 'max_attempts' => 2])['id'];
        }
        $this->audit->log($actor, 'recommendation.requested', 'job', implode(',', $ids), null, $p + ['source' => $source]);

        return $ids;
    }

    /** Regenerate: one fresh alternative per selected recommendation; the original is rejected once the new one exists. */
    public function regenerate(array $ids, Actor $actor): array
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.recommend');
        $out = ['queued' => [], 'skipped' => []];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $r = $this->find($id);
            if (! $r || ! in_array($r['status'], ['pending_review', 'deferred', 'duplicate'], true)) {
                $out['skipped'][$id] = 'only pending, deferred or duplicate recommendations can be regenerated';

                continue;
            }
            $this->assertDailyRoom(1);
            $payload = [
                'mode' => 'manual', 'area_id' => (int) $r['area_id'], 'count' => 1, 'duration' => (int) $r['duration'],
                'audience' => mb_substr($r['target_audience'], 0, 120), 'industry' => $r['industry'],
                'instructions' => mb_substr('Propose a clearly different alternative to: "' . $r['title'] . '". ' . ($r['generation_instructions'] ?? ''), 0, 1000),
                'source' => 'regenerate', 'replaces_ids' => [$id], 'requested_by' => $actor->userId,
            ];
            $out['queued'][$id] = $this->queue->enqueue(self::MODULE, self::JOB_TYPE, $payload,
                ['idempotency_key' => "regen:{$id}:{$r['version']}", 'created_by' => $actor->userId, 'max_attempts' => 2])['id'];
        }
        $this->audit->log($actor, 'recommendation.regenerate', 'recommendation', implode(',', array_keys($out['queued'])));

        return $out;
    }

    /** Mode C. Does nothing unless auto_course.scheduled_recommendations is on and the interval has passed. */
    public function runSchedule(): array
    {
        if (! $this->settings->bool('auto_course.scheduled_recommendations') || ! $this->gate->isOperational(self::MODULE)) {
            return ['status' => 'off'];
        }
        $every = max(1, (int) $this->settings->get('auto_course.schedule.every_days', 7));
        $last  = $this->settings->getSystem('schedule.recommend_last');
        if ($last && strtotime($last . ' UTC') > $this->clock->now()->getTimestamp() - $every * 86400 + 3600) {
            return ['status' => 'not_due', 'last' => $last];
        }
        $count = max(1, min(20, (int) $this->settings->get('auto_course.schedule.per_run', 5)));
        $ids   = $this->request(['mode' => 'gap', 'area_id' => 0, 'count' => $count, 'duration' => 0, 'audience' => '', 'industry' => '', 'instructions' => ''],
            Actor::system(), 'scheduled');
        $this->settings->setSystem('schedule.recommend_last', $this->clock->sql());

        return ['status' => 'queued', 'jobs' => $ids];
    }

    // ---------------------------------------------------------------- background job

    /** Called by the worker for auto_course.recommend jobs. Safe to re-run: a job that already stored results is not sent to the AI again. */
    public function runJob(Job $job): array
    {
        $existing = (int) $this->db->table('course_recommendations')->where(['brand_code' => $this->brandCode, 'job_id' => $job->id])->countAllResults();
        if ($existing > 0) {
            return ['created' => $existing, 'note' => 'already processed'];
        }
        $this->gate->assert(self::MODULE);
        $p = $job->payload;
        try {
            $this->assertDailyRoom((int) $p['count']);
        } catch (InvalidArgumentException $e) {
            throw new RetryLaterException($e->getMessage(), 3600);
        }

        $this->index->refresh(false);
        $areaId  = (int) $p['area_id'];
        $profile = $this->analysis->areaProfile($areaId);
        if ($profile['courses'] === 0 && $profile['area'] === '') {
            throw new PermanentJobException("Area {$areaId} has no courses in the catalogue index.");
        }
        $avoid = array_column($this->db->query(
            "SELECT title FROM course_recommendations WHERE brand_code = ? AND area_id = ? AND status <> 'duplicate' ORDER BY id DESC LIMIT 60",
            [$this->brandCode, $areaId]
        )->getResultArray(), 'title');

        $brand = [
            'name'       => $this->brandName,
            'guidelines' => (string) $this->settings->get('auto_course.brand.writing_guidelines', ''),
            'audiences'  => array_values((array) $this->settings->get('auto_course.brand.audiences', [])),
            'industries' => array_values((array) $this->settings->get('auto_course.brand.priority_industries', [])),
        ];
        $result = $this->ai->run(RecommendPrompt::build($profile, $p, $brand, $avoid, $job->id, $job->correlationId));

        $batchId = $job->correlationId ?? Util::uuid();
        $created = [];
        $dupes   = [];
        $dropped = [];
        $batch   = [];
        $est     = $this->estimateGenerationCost();
        $perItemUsage = count($result->data['recommendations']) ?: 1;

        foreach (array_slice($result->data['recommendations'], 0, max(1, (int) $p['count'])) as $item) {
            $item['title']    = $this->tidyTitle($item['title']);
            $item['duration'] = (int) ($p['duration'] ?: $item['duration']);
            $problems         = ItemPolicy::problems($item, $this->durations());
            if ($problems) {
                $dropped[] = ['title' => mb_substr($item['title'], 0, 150), 'problems' => $problems];

                continue;
            }
            $dup     = $this->duplicates->check($item['title'], $areaId, null, $batch);
            $related = count(array_filter($dup['matches'], static fn ($m) => $m['same_area'] && $m['source'] === 'course'));
            $score   = $this->scorer->score($dup, $related, $item['ratings'], $brand['industries'] !== []);
            $status  = in_array($dup['verdict'], ['duplicate', 'previously_rejected'], true) ? 'duplicate' : 'pending_review';

            $id = $this->insert($item, $areaId, $status, $dup, $score, $p, $job, $batchId, $result->usageLogId, $est);
            $batch[] = ['title' => $item['title'], 'area_id' => $areaId];
            $status === 'duplicate' ? $dupes[] = $id : $created[] = $id;
        }

        foreach ((array) ($p['replaces_ids'] ?? []) as $oldId) {
            if ($created) {
                try {
                    $this->machine->apply((int) $oldId, 'reject', Actor::system(), 'Replaced by regenerated recommendation #' . implode(', #', $created));
                } catch (TransitionException) {
                    // Admin already decided meanwhile — leave it.
                }
            }
        }

        return ['created' => count($created), 'duplicates' => count($dupes), 'dropped' => $dropped, 'cost_usd' => $result->costUsd,
            'area_id' => $areaId, 'ids' => array_merge($created, $dupes), 'per_item_usd' => round($result->costUsd / $perItemUsage, 6)];
    }

    // ---------------------------------------------------------------- admin edits and decisions

    /**
     * Edit then revalidate (duplicate check + policy + local scores). AI ratings are kept; the opportunity score is
     * recomputed. A title that duplicates an existing course/recommendation is refused.
     *
     * @param array{title?: string, area_id?: int, duration?: int, target_audience?: string, industry?: string, generation_instructions?: string} $changes
     *
     * @return array{row: array, warnings: list<string>}
     */
    public function edit(int $id, array $changes, int $expectedVersion, Actor $actor): array
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.approve_recommendation');
        Tx::begin($this->db);
        try {
            $r = $this->db->query('SELECT * FROM course_recommendations WHERE id = ? AND brand_code = ? FOR UPDATE', [$id, $this->brandCode])->getRowArray();
            if (! $r) {
                throw new TransitionException("Recommendation #{$id} not found.");
            }
            if ((int) $r['version'] !== $expectedVersion) {
                throw new TransitionException('Someone else changed this recommendation while you were editing. Reload the page and try again.');
            }
            if (! in_array($r['status'], ['pending_review', 'deferred', 'duplicate'], true)) {
                throw new TransitionException('Only pending, deferred or duplicate recommendations can be edited (reopen an approved one first).');
            }

            $new = [
                'title'                   => $this->tidyTitle((string) ($changes['title'] ?? $r['title'])),
                'area_id'                 => (int) ($changes['area_id'] ?? $r['area_id']),
                'duration'                => (int) ($changes['duration'] ?? $r['duration']),
                'target_audience'         => mb_substr(trim((string) ($changes['target_audience'] ?? $r['target_audience'])), 0, 1000),
                'industry'                => mb_substr(trim((string) ($changes['industry'] ?? $r['industry'])), 0, 190),
                'generation_instructions' => mb_substr(trim((string) ($changes['generation_instructions'] ?? $r['generation_instructions'] ?? '')), 0, 2000),
            ];
            if (! isset($this->analysis->areaNames()[$new['area_id']])) {
                throw new TransitionException('Choose an existing training area.');
            }
            $problems = ItemPolicy::problems(['title' => $new['title'], 'duration' => $new['duration'], 'concept' => $r['concept'], 'reason' => $r['reason'],
                'gap' => $r['gap'], 'target_audience' => $new['target_audience'], 'outcomes' => json_decode($r['outcomes'], true) ?: []], $this->durations());
            if (preg_match('#(https?://|www\.)#i', $new['generation_instructions'])) {
                $problems[] = 'generation instructions must not contain links';
            }
            if ($problems) {
                throw new TransitionException('Not saved: ' . implode('; ', $problems) . '.');
            }

            $dup = $this->duplicates->check($new['title'], $new['area_id'], $id);
            if (in_array($dup['verdict'], ['duplicate', 'previously_rejected'], true)) {
                $m = $dup['matches'][0];
                throw new TransitionException(sprintf('Not saved: "%s" matches %s #%d "%s" (%s).', $new['title'],
                    $m['source'] === 'recommendation' ? 'recommendation' : 'course', $m['id'], $m['title'], $m['reason']));
            }
            $old       = json_decode((string) $r['score_breakdown'], true) ?: [];
            $ratings   = array_map(static fn ($b) => ['score' => isset($b['score']) ? (int) $b['score'] : null, 'reason' => $b['reason'] ?? ''], array_intersect_key($old, array_flip(['industry_relevance', 'professional_relevance', 'feasibility'])));
            $related   = count(array_filter($dup['matches'], static fn ($m) => $m['same_area'] && $m['source'] === 'course'));
            $score     = $this->scorer->score($dup, $related, $ratings, ((array) $this->settings->get('auto_course.brand.priority_industries', [])) !== []);
            $tokens    = TitleText::tokens($new['title']);
            $toStatus  = $r['status'] === 'duplicate' ? 'pending_review' : $r['status'];
            $now       = $this->clock->sql();

            $fields = $new + [
                'norm_title' => mb_substr(TitleText::normalise($new['title']), 0, 255), 'fingerprint' => sha1(implode(' ', $tokens)),
                'tokens' => mb_substr(implode(' ', $tokens), 0, 1000), 'level' => TitleText::level($new['title']),
                'similar' => Util::json($dup['matches']), 'similarity_max' => $dup['max'], 'similarity_verdict' => $dup['verdict'],
                'score_total' => $score['total'], 'confidence' => $score['confidence'], 'score_breakdown' => Util::json($score['breakdown']),
                'status' => $toStatus, 'edited_by' => $actor->userId, 'edited_at' => $now, 'validated_at' => $now,
                'version' => (int) $r['version'] + 1, 'updated_at' => $now,
            ];
            try {
                $this->db->table('course_recommendations')->where('id', $id)->update($fields);
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'Duplicate entry')) {
                    throw new TransitionException('Not saved: another active recommendation has the same title.');
                }

                throw $e;
            }
            $diff = [];
            foreach ($new as $k => $v) {
                if ((string) $v !== (string) ($r[$k] ?? '')) {
                    $diff[$k] = ['from' => $r[$k] ?? null, 'to' => $v];
                }
            }
            $this->machine->history($id, $r['status'], $toStatus, 'edit', $actor, null, $diff);
            $this->audit->log($actor, 'recommendation.edited', 'recommendation', $id, array_map(static fn ($d) => $d['from'], $diff), array_map(static fn ($d) => $d['to'], $diff));
            Tx::commit($this->db);
        } catch (Throwable $e) {
            Tx::rollback($this->db);

            throw $e;
        }

        $warnings = $dup['verdict'] === 'possible_duplicate' ? ['This title is close to existing courses — check the similar list before approving.'] : [];

        return ['row' => $this->find($id), 'warnings' => $warnings];
    }

    /**
     * approve | reject | defer | reconsider | reopen, for one or many ids. Each id is handled in its own transaction.
     *
     * @return array{done: list<int>, failed: array<int, string>, queued_generation: list<int>}
     */
    public function decide(array $ids, string $action, Actor $actor, ?string $note = null): array
    {
        if (! in_array($action, ['approve', 'reject', 'defer', 'reconsider', 'reopen'], true)) {
            throw new InvalidArgumentException('Unknown action.');
        }
        $this->gate->assert(self::MODULE, $actor->userId, StatusMachine::ACTIONS[$action][2]);
        if ($action === 'reject' && count($ids) > 0 && trim((string) $note) === '' && $this->settings->bool('auto_course.require_reject_reason')) {
            throw new InvalidArgumentException('Please give a reason for rejecting.');
        }
        $out = ['done' => [], 'failed' => [], 'queued_generation' => []];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            try {
                if ($action === 'approve') {
                    $this->assertApprovable($id);
                }
                $this->machine->apply($id, $action, $actor, $note);
                $out['done'][] = $id;
            } catch (TransitionException $e) {
                $out['failed'][$id] = $e->getMessage();
            }
        }
        if ($action === 'approve' && $out['done'] && $this->settings->bool('auto_course.auto_queue_on_approval') && $this->generationAvailable()) {
            $out['queued_generation'] = $this->queueGeneration($out['done'], Actor::system())['queued'];
        }

        return $out;
    }

    /** "Generate Approved Courses". Each recommendation is queued at most once (status change + job in one transaction, job keyed by rec_uid). */
    public function queueGeneration(array $ids, Actor $actor): array
    {
        if (! $this->generationAvailable()) {
            throw new InvalidArgumentException('Course generation is added in Milestone 3. Approved recommendations stay approved until then.');
        }
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.generate');
        $out = ['queued' => [], 'failed' => []];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            try {
                $this->machine->apply($id, 'queue_generation', $actor, null, function (array $row) use ($actor): void {
                    try {
                        ($this->createGeneration)($row, $actor);
                    } catch (InvalidArgumentException $e) {
                        throw new TransitionException($e->getMessage());
                    }
                });
                $out['queued'][] = $id;
            } catch (TransitionException $e) {
                $out['failed'][$id] = $e->getMessage();
            }
        }

        return $out;
    }

    /** @return array{items: list<array{id: int, title: string, status: string, ok: bool}>, per_course_usd: ?float, total_usd: ?float} */
    public function generationEstimate(array $ids): array
    {
        $items = [];
        foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 50) as $id) {
            $r = $this->find($id);
            if ($r) {
                $items[] = ['id' => $id, 'title' => $r['title'], 'status' => $r['status'], 'ok' => $r['status'] === 'approved'];
            }
        }
        $each = $this->estimateGenerationCost();
        $n    = count(array_filter($items, static fn ($i) => $i['ok']));

        return ['items' => $items, 'per_course_usd' => $each, 'total_usd' => $each === null ? null : round($each * $n, 4)];
    }

    public function generationAvailable(): bool
    {
        return isset($this->jobHandlers[self::GENERATE_JOB_TYPE]) && $this->createGeneration !== null;
    }

    // ---------------------------------------------------------------- reading

    public function find(int $id): ?array
    {
        return $this->db->table('course_recommendations')->where(['id' => $id, 'brand_code' => $this->brandCode])->get()->getRowArray() ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function history(int $id): array
    {
        return $this->db->table('course_recommendation_history')->where('recommendation_id', $id)->orderBy('id')->get()->getResultArray();
    }

    /**
     * @param array{status?: string, area_id?: int, min_score?: float, source?: string, q?: string} $f
     *
     * @return array{rows: list<array>, total: int}
     */
    public function search(array $f, int $page = 1, int $perPage = 50): array
    {
        $b = $this->db->table('course_recommendations')->where('brand_code', $this->brandCode);
        if (! empty($f['status']) && isset(StatusMachine::LABELS[$f['status']])) {
            $b->where('status', $f['status']);
        }
        if (! empty($f['area_id'])) {
            $b->where('area_id', (int) $f['area_id']);
        }
        if (isset($f['min_score']) && $f['min_score'] !== '' && is_numeric($f['min_score'])) {
            $b->where('score_total >=', (float) $f['min_score']);
        }
        if (! empty($f['source']) && in_array($f['source'], self::SOURCES, true)) {
            $b->where('source', $f['source']);
        }
        if (! empty($f['q'])) {
            $b->like('title', mb_substr((string) $f['q'], 0, 100));
        }
        $total = (int) $b->countAllResults(false);
        $rows  = $b->orderBy('id', 'DESC')->limit($perPage, max(0, ($page - 1) * $perPage))->get()->getResultArray();

        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array<string, int> status → count */
    public function statusCounts(): array
    {
        $out = array_fill_keys(array_keys(StatusMachine::LABELS), 0);
        foreach ($this->db->query('SELECT status, COUNT(*) n FROM course_recommendations WHERE brand_code = ? GROUP BY status', [$this->brandCode])->getResultArray() as $r) {
            $out[$r['status']] = (int) $r['n'];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> recent recommendation requests (jobs) */
    public function recentRequests(int $limit = 10): array
    {
        return $this->db->table('automation_jobs')->select('id, status, payload, result, last_error, attempts, created_at, finished_at')
            ->where(['brand_code' => $this->brandCode, 'type' => self::JOB_TYPE])->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray();
    }

    public function createdToday(): int
    {
        $tz    = new DateTimeZone($this->timezone);
        $start = $this->clock->now()->setTimezone($tz)->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return (int) $this->db->table('course_recommendations')->where(['brand_code' => $this->brandCode, 'created_at >=' => $start])->countAllResults();
    }

    /** Estimated cost (USD) of generating one full course later, from the price table; null when no price is set. */
    public function estimateGenerationCost(): ?float
    {
        try {
            $model = $this->prices->modelFor(self::GENERATE_JOB_TYPE);
            $t     = (array) $this->settings->get('auto_course.generation.est_tokens', ['in' => 4000, 'out' => 6000]);

            return round($this->prices->cost($model, (int) ($t['in'] ?? 4000), (int) ($t['out'] ?? 6000)) * 1.5, 4); // ×1.5 allows one revision
        } catch (AiConfigException) {
            return null;
        }
    }

    /** @return list<int> */
    public function durations(): array
    {
        return array_values(array_intersect([5, 10], array_map('intval', (array) $this->settings->get('auto_course.durations', [5, 10])))) ?: [5, 10];
    }

    // ---------------------------------------------------------------- internals

    private function insert(array $item, int $areaId, string $status, array $dup, array $score, array $p, Job $job, string $batchId, int $usageId, ?float $est): int
    {
        $tokens = TitleText::tokens($item['title']);
        $now    = $this->clock->sql();
        $row    = [
            'rec_uid' => Util::uuid(), 'brand_code' => $this->brandCode, 'source' => in_array($p['source'] ?? '', self::SOURCES, true) ? $p['source'] : 'manual',
            'status' => $status, 'title' => $item['title'], 'norm_title' => mb_substr(TitleText::normalise($item['title']), 0, 255),
            'fingerprint' => sha1(implode(' ', $tokens)), 'tokens' => mb_substr(implode(' ', $tokens), 0, 1000),
            'area_id' => $areaId, 'duration' => (int) $item['duration'],
            'level' => in_array($item['level'], TitleText::LEVELS, true) ? $item['level'] : TitleText::level($item['title']),
            'target_audience' => trim($item['target_audience']), 'industry' => mb_substr(trim($item['industry']), 0, 190),
            'concept' => trim($item['concept']), 'outcomes' => Util::json(array_values(array_map('trim', $item['outcomes']))),
            'reason' => trim($item['reason']), 'gap' => trim($item['gap']),
            'similar' => Util::json($dup['matches']), 'similarity_max' => $dup['max'], 'similarity_verdict' => $dup['verdict'],
            'score_total' => $score['total'], 'confidence' => $score['confidence'], 'score_breakdown' => Util::json($score['breakdown']),
            'evidence_type' => OpportunityScorer::EVIDENCE_TYPE,
            'evidence_refs' => Util::json(['catalogue_area' => $areaId, 'similar_course_ids' => array_values(array_map(static fn ($m) => $m['id'], array_filter($dup['matches'], static fn ($m) => $m['source'] === 'course')))]),
            'est_generation_usd' => $est, 'generation_instructions' => null, 'job_id' => $job->id, 'batch_id' => $batchId,
            'ai_usage_id' => $usageId, 'prompt_version' => RecommendPrompt::VERSION, 'replaces_id' => ($p['replaces_ids'][0] ?? null) ?: null,
            'created_by' => $p['requested_by'] ?? null, 'validated_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ];

        for ($try = 1; ; $try++) {
            Tx::begin($this->db);
            try {
                $this->db->table('course_recommendations')->insert($row);
                $id = (int) $this->db->insertID();
                $this->machine->history($id, null, $row['status'], 'created', Actor::system(), $row['status'] === 'duplicate' ? 'Matches an existing course or recommendation' : null);
                $this->outbox->record('CourseRecommendationCreated', ['recommendation_id' => $id, 'rec_uid' => $row['rec_uid'], 'title' => $row['title'],
                    'area_id' => $areaId, 'status' => $row['status'], 'source' => $row['source']], $row['rec_uid']);
                Tx::commit($this->db);

                break;
            } catch (Throwable $e) {
                Tx::rollback($this->db);
                if ($try > 1 || $row['status'] === 'duplicate' || ! str_contains($e->getMessage(), 'Duplicate entry')) {
                    throw $e;
                }
                // Another worker stored the same title a moment ago → keep this one as a duplicate (whole step again).
                $row['status']             = 'duplicate';
                $row['similarity_verdict'] = 'duplicate';
            }
        }

        return $id;
    }

    private function cleanRequest(array $p): array
    {
        $mode = in_array($p['mode'] ?? '', ['manual', 'gap'], true) ? $p['mode'] : 'manual';
        $area = (int) ($p['area_id'] ?? 0);
        $max  = max(1, (int) $this->settings->get('auto_course.limits.max_per_request', 10));
        $dur  = (int) ($p['duration'] ?? 0);
        if ($mode === 'manual' && $area <= 0) {
            throw new InvalidArgumentException('Choose a training area.');
        }
        if ($area > 0 && ! isset($this->analysis->areaNames()[$area])) {
            throw new InvalidArgumentException('Unknown training area.');
        }
        if ($area > 0 && in_array($area, array_map('intval', (array) $this->settings->get('auto_course.avoid_areas', [])), true)) {
            throw new InvalidArgumentException('This area is on the brand\'s "avoid" list.');
        }
        if ($dur !== 0 && ! in_array($dur, $this->durations(), true)) {
            throw new InvalidArgumentException('Duration must be ' . implode(' or ', $this->durations()) . ' days.');
        }
        $count = (int) ($p['count'] ?? 0);
        if ($count < 1 || $count > $max) {
            throw new InvalidArgumentException("Number of recommendations must be between 1 and {$max}.");
        }
        $text = static fn ($v, int $n): string => mb_substr(trim(strip_tags((string) $v)), 0, $n);

        $out = ['mode' => $mode, 'area_id' => $area, 'count' => $count, 'duration' => $dur,
            'audience' => $text($p['audience'] ?? '', 120), 'industry' => $text($p['industry'] ?? '', 120), 'instructions' => $text($p['instructions'] ?? '', 1000)];
        if (preg_match('#(https?://|www\.)#i', $out['instructions'])) {
            throw new InvalidArgumentException('Instructions must not contain web links.');
        }

        return $out;
    }

    private function assertDailyRoom(int $wanted): void
    {
        $limit = (int) $this->settings->get('auto_course.limits.recommendations_per_day', 50);
        $used  = $this->createdToday();
        if ($used + $wanted > $limit) {
            throw new InvalidArgumentException("Daily recommendation limit reached ({$used} of {$limit} today).");
        }
    }

    private function assertApprovable(int $id): void
    {
        $r = $this->find($id);
        if ($r && in_array($r['similarity_verdict'], ['duplicate', 'previously_rejected'], true)) {
            throw new TransitionException("#{$id} matches an existing course or rejected recommendation — edit it first.");
        }
    }

    /** @return list<int> */
    private function split(int $total, int $parts): array
    {
        $parts = max(1, $parts);
        $base  = intdiv($total, $parts);
        $out   = array_fill(0, $parts, $base);
        for ($i = 0; $i < $total % $parts; $i++) {
            $out[$i]++;
        }

        return array_values(array_filter($out)) ?: [1];
    }

    private function tidyTitle(string $t): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));

        return trim($t, " \t\"'“”‘’.");
    }
}
