<?php

namespace Datacrest\Automation\Modules\AutoCourse\Generate;

use CodeIgniter\Database\BaseConnection;
use DateTimeZone;
use Datacrest\Automation\Foundation\Ai\AiClient;
use Datacrest\Automation\Foundation\Ai\AiException;
use Datacrest\Automation\Foundation\Ai\BudgetExceededException;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Events\Outbox;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Foundation\Jobs\PermanentJobException;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueAnalysis;
use Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle;
use Datacrest\Automation\Modules\AutoCourse\Content\CourseContent;
use Datacrest\Automation\Modules\AutoCourse\Prompts\GeneratePrompt;
use Datacrest\Automation\Modules\AutoCourse\Prompts\ReviewPrompt;
use Datacrest\Automation\Modules\AutoCourse\Recommend\DuplicateDetector;
use Datacrest\Automation\Modules\AutoCourse\Recommend\ItemPolicy;
use Datacrest\Automation\Modules\AutoCourse\Recommend\StatusMachine;
use Datacrest\Automation\Modules\AutoCourse\Recommend\TransitionException;
use Datacrest\Automation\Modules\AutoCourse\Text\TitleText;
use InvalidArgumentException;
use Throwable;
use Datacrest\Automation\Foundation\Support\Tx;

/**
 * Full course generation (modes A from an approved recommendation, B a title typed by an admin, C bulk — all through
 * the same job, validation and approval path), AI revisions with a hard limit, content approval, edits and retries.
 *
 * Generation statuses:
 *   queued → generating → needs_review | manual_review | content_approved (controlled_auto only)
 *   needs_review/manual_review → content_approved | rejected | queued (revision requested)
 *   queued/generating → failed → queued (retry)
 * Milestone 4 (PublishService) continues from content_approved:
 *   content_approved → uploading → awaiting_import → published | publish_problem
 *   uploading → upload_failed → uploading (retry);  awaiting_import ⇄ import_problem
 *   awaiting_import/import_problem/upload_failed → content_approved (withdrawn before import)
 */
class GenerationService
{
    public const MODULE   = 'AUTO_COURSE';

    /**
     * House-style checks: lengths and counts, and how closely the introduction echoes the title. With "publish as generated"
     * (auto_course.publishing.as_is) a course that misses only these is still approved and sent. Every other blocking check
     * (claims, HTML, brand name, importer read-back, originality, words never used, days in the introduction…) always holds it.
     */
    public const STYLE_CHECKS = ['intro_length', 'structure', 'title_relevance'];
    public const JOB_TYPE = 'auto_course.generate';

    public const LABELS = [
        'queued'           => 'Queued',
        'generating'       => 'Generating',
        'needs_review'     => 'Awaiting content approval',
        'manual_review'    => 'Needs manual review',
        'content_approved' => 'Content approved',
        'rejected'         => 'Rejected',
        'failed'           => 'Failed',
        'cancelled'        => 'Cancelled',
        'uploading'        => 'Sending to the website',
        'upload_failed'    => 'Upload failed',
        'awaiting_import'  => 'Waiting for the importer',
        'import_problem'   => 'Import problem',
        'publish_problem'  => 'Published – needs attention',
        'published'        => 'Published',
    ];

    /** Publishing actions (used by PublishService through move()). action => allowed from-statuses. */
    public const PUBLISH_ACTIONS = [
        'send'            => ['content_approved'],
        'retry_upload'    => ['upload_failed'],
        'uploaded'        => ['uploading'],
        'upload_fail'     => ['uploading'],
        'import_problem'  => ['awaiting_import'],
        'import_resumed'  => ['import_problem'],
        'published'       => ['awaiting_import', 'import_problem', 'publish_problem'],
        'publish_problem' => ['awaiting_import', 'import_problem', 'published'],
        'withdraw'        => ['awaiting_import', 'import_problem', 'upload_failed'],
    ];

    private const PUBLISH_TO = [
        'send' => 'uploading', 'retry_upload' => 'uploading', 'uploaded' => 'awaiting_import', 'upload_fail' => 'upload_failed',
        'import_problem' => 'import_problem', 'import_resumed' => 'awaiting_import', 'published' => 'published',
        'publish_problem' => 'publish_problem', 'withdraw' => 'content_approved',
    ];

    /** @var (callable(int, bool): void)|null called after content approval (manual or automatic), outside the transaction */
    private $afterApproval = null;

    private const ACTIONS = [
        'start'          => ['queued', 'generating'],
        'to_review'      => ['generating'],
        'to_manual'      => ['generating'],
        'auto_approve'   => ['generating'],
        'approve'        => ['needs_review', 'manual_review'],
        'reject'         => ['needs_review', 'manual_review', 'failed'],
        'revise'         => ['needs_review', 'manual_review'],
        'edit'           => ['needs_review', 'manual_review'],
        'fail'           => ['queued', 'generating'],
        'retry'          => ['failed'],
        'reopen'         => ['content_approved'],
    ] + self::PUBLISH_ACTIONS;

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
        private readonly CatalogueAnalysis $analysis,
        private readonly DuplicateDetector $duplicates,
        private readonly ContentValidator $validator,
        private readonly StatusMachine $recMachine,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
        private readonly ?float $estimateUsd,
    ) {
    }

    // ------------------------------------------------------------------ creating

    /**
     * Mode A / C. Called INSIDE the recommendation's status transaction, so the recommendation becomes
     * "queued for generation" if and only if exactly one generation + job exist for it.
     */
    public function createFromRecommendation(array $rec, Actor $actor): int
    {
        $this->assertDailyRoom(1);

        return $this->insertAndQueue([
            'recommendation_id' => (int) $rec['id'], 'source' => 'recommendation', 'title' => $rec['title'], 'area_id' => (int) $rec['area_id'],
            'duration' => (int) $rec['duration'], 'audience_hint' => $rec['target_audience'], 'instructions' => $rec['generation_instructions'],
            'idempotency_key' => 'rec:' . $rec['rec_uid'] . ':' . $rec['version'],
        ], $actor);
    }

    /**
     * Mode B pre-check (shown to the admin before confirming): content rules, area, duplicates, limits, cost.
     *
     * @return array{ok: bool, problems: list<string>, warnings: list<string>, duplicate: array, estimate_usd: ?float, input: array}
     */
    public function checkDirect(array $in, bool $checkRoom = true): array
    {
        $input = [
            'title'        => trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['title'] ?? '')))),
            'area_id'      => (int) ($in['area_id'] ?? 0),
            'duration'     => (int) ($in['duration'] ?? 0),
            'audience'     => mb_substr(trim(strip_tags((string) ($in['audience'] ?? ''))), 0, 500),
            'instructions' => mb_substr(trim(strip_tags((string) ($in['instructions'] ?? ''))), 0, 2000),
        ];
        $problems = ItemPolicy::problems(['title' => $input['title'], 'duration' => $input['duration'], 'concept' => '', 'reason' => '', 'gap' => '',
            'target_audience' => $input['audience'], 'outcomes' => [$input['instructions']]], array_map('intval', (array) $this->settings->get('auto_course.durations', [5, 10])));
        // A person may name the subject with claim-like words ("Transit Guarantee Systems"): accepted in the title only; held later.
        $topicWords = array_diff(array_intersect(ItemPolicy::hits($input['title']), ItemPolicy::TOPIC_WORDS),
            ItemPolicy::hits($input['audience'] . "\n" . $input['instructions']));
        $problems = array_values(array_diff($problems, array_map(static fn ($w) => "contains {$w}", $topicWords)));
        if (! isset($this->areaNames()[$input['area_id']])) {
            $problems[] = 'choose an existing training area';
        } elseif (in_array($input['area_id'], array_map('intval', (array) $this->settings->get('auto_course.avoid_areas', [])), true)) {
            $problems[] = 'this area is on the brand\'s "avoid" list';
        }
        $dup = $input['title'] !== '' ? $this->duplicates->check($input['title'], $input['area_id']) : ['verdict' => 'none', 'max' => 0, 'matches' => []];
        if (in_array($dup['verdict'], ['duplicate', 'previously_rejected'], true)) {
            $problems[] = 'this title matches an existing course or rejected recommendation';
        }
        if ($this->activeGenerationFor($input['title'])) {
            $problems[] = 'a course with this title is already being generated';
        }
        if ($checkRoom) {
            try {
                $this->assertDailyRoom(1);
            } catch (InvalidArgumentException $e) {
                $problems[] = $e->getMessage();
            }
        }
        $warnings = $dup['verdict'] === 'possible_duplicate' ? ['Close to existing courses — check the list below.'] : [];
        $wording  = $this->validator->titleWording($input['title']);
        $spec     = array_diff($this->validator->specialistHits(CourseContent::fromArray($input['title'], $input['duration'], [])), $wording);
        if ($spec) {
            $warnings[] = 'Specialist topic (' . implode(', ', $spec) . '): the result will need review by a subject expert.';
        }
        if ($wording) {
            $warnings[] = 'The title uses wording normally kept out of courses (' . implode(', ', array_map(static fn ($w) => substr($w, 15), $wording))
                . '): the course will be held for a person to check before it is published.';
        }

        return ['ok' => $problems === [], 'problems' => $problems, 'warnings' => $warnings, 'duplicate' => $dup, 'estimate_usd' => $this->estimateUsd, 'input' => $input];
    }

    /** Mode B. Re-runs the checks, then queues. */
    public function createDirect(array $in, Actor $actor, string $source = 'direct'): int
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.generate');
        $chk = $this->checkDirect($in);
        if (! $chk['ok']) {
            throw new InvalidArgumentException('Not queued: ' . implode('; ', $chk['problems']) . '.');
        }
        $i = $chk['input'];
        Tx::begin($this->db);
        try {
            $id = $this->insertAndQueue(['recommendation_id' => null, 'source' => $source === 'list' ? 'list' : 'direct', 'title' => $i['title'], 'area_id' => $i['area_id'],
                'duration' => $i['duration'], 'audience_hint' => $i['audience'], 'instructions' => $i['instructions'],
                'idempotency_key' => 'direct:' . sha1(TitleText::normalise($i['title']) . '|' . substr($this->clock->sql(), 0, 16))], $actor);
            Tx::commit($this->db);
        } catch (Throwable $e) {
            Tx::rollback($this->db);

            throw $e;
        }

        return $id;
    }

    // ------------------------------------------------------------------ the job

    /** auto_course.generate job: payload {generation_id, mode: generate|revise, instructions?}. Safe to re-run. */
    public function runJob(Job $job): array
    {
        $id  = (int) ($job->payload['generation_id'] ?? 0);
        $gen = $this->find($id) ?? throw new PermanentJobException("Generation #{$id} not found.");
        if (! in_array($gen['status'], self::ACTIONS['start'], true)) {
            return ['generation_id' => $id, 'note' => 'already ' . $gen['status']];
        }
        $this->gate->assert(self::MODULE);
        $gen = $this->transition($id, 'start', Actor::system());
        if ($gen['recommendation_id']) {
            $this->recTransition((int) $gen['recommendation_id'], 'start_generation');
        }

        try {
            return $this->pipeline($gen, $job);
        } catch (BudgetExceededException $e) {
            throw $e; // job waits for budget; status stays "generating" and resumes from the last saved version
        } catch (Throwable $e) {
            $retryable = ! ($e instanceof PermanentJobException) && (! ($e instanceof AiException) || $e->retryable);
            if (! $retryable || $job->attempt >= $job->maxAttempts) {
                $this->markFailed($id, Util::safeError($e, 500));
            }

            throw $e;
        }
    }

    private function pipeline(array $gen, Job $job): array
    {
        $id    = (int) $gen['id'];
        $style = ContentStyle::fromSettings($this->settings);
        $brief = $this->brief($gen);
        $brand = $this->brandContext($gen);
        $mode  = (string) ($job->payload['mode'] ?? 'generate');

        // 1. first draft, or an admin-requested revision (skipped if a retry finds the version already saved)
        if ((int) $gen['current_version'] === 0) {
            $r = $this->ai->run(GeneratePrompt::generate($brief, $brand, $style, $job->id, $gen['gen_uid']));
            $this->saveVersion($gen, CourseContent::fromArray($gen['title'], (int) $gen['duration'], $r->data)->forStyle($style), 'ai_initial', $r->usageLogId, GeneratePrompt::VERSION, $r->model, null, $r->costUsd);
        } elseif ($mode === 'revise' && ! $this->revisionDone($gen, (string) ($job->payload['request_key'] ?? ''))) {
            $problems = array_merge(['Staff request: ' . mb_substr((string) ($job->payload['instructions'] ?? ''), 0, 1500)], $this->lastProblems($id));
            $r = $this->ai->run(GeneratePrompt::revise($brief, $brand, $style, $this->currentContent($gen)->toArray(), $problems, $job->id, $gen['gen_uid']));
            $this->saveVersion($gen, CourseContent::fromArray($gen['title'], (int) $gen['duration'], $r->data)->forStyle($style), 'ai_revision', $r->usageLogId, GeneratePrompt::REVISE_VERSION, $r->model,
                'Requested by staff [' . (string) ($job->payload['request_key'] ?? '') . ']', $r->costUsd);
        }

        // 2. validate; automatic revisions while it fails, up to the limit
        $asIs = $this->asIs();
        $max  = $asIs ? 0 : max(0, min(5, (int) $this->settings->get('auto_course.generation.max_revisions', 2)));
        while (true) {
            $gen = $this->find($id);
            $val = $this->validateCurrent($gen, $style, $brief, $job, true);
            // Over-long items also get an automatic revision (to shorten them), but on their own never send a course to manual review.
            $ok  = $val['mandatory_ok'] && $val['quality_score'] >= $val['threshold'] && empty($val['long']);
            if ($ok || (int) $gen['ai_revisions'] >= $max) {
                break;
            }
            $r = $this->ai->run(GeneratePrompt::revise($brief, $brand, $style, $this->currentContent($gen)->toArray(), $val['problems'], $job->id, $gen['gen_uid']));
            $this->db->query('UPDATE course_generations SET ai_revisions = ai_revisions + 1 WHERE id = ?', [$id]);
            $this->saveVersion($gen, CourseContent::fromArray($gen['title'], (int) $gen['duration'], $r->data)->forStyle($style), 'ai_revision', $r->usageLogId, GeneratePrompt::REVISE_VERSION, $r->model,
                'Automatic revision ' . ((int) $gen['ai_revisions'] + 1), $r->costUsd);
        }

        // 3. route the result
        $gen    = $this->find($id);
        $mode   = (string) $this->settings->get('auto_course.publishing_mode', 'review');
        $spec   = (int) $gen['specialist_flag'] === 1;
        $styleOnly = ! $val['mandatory_ok'] && self::onlyStyleFails($val['mandatory']);
        $action = match (true) {
            $asIs && ($val['mandatory_ok'] || $styleOnly) && ! $spec => 'auto_approve',
            ! $val['mandatory_ok'] => 'to_manual',
            $val['quality_score'] < $val['threshold'] => 'to_manual',
            $mode === 'controlled_auto' && ! $spec => 'auto_approve',
            default => 'to_review',
        };
        $reason = match ($action) {
            'to_manual' => ! $val['mandatory_ok']
                ? 'Blocking checks still fail after ' . $gen['ai_revisions'] . ' automatic revision(s): ' . implode(' ', array_slice(array_filter(array_column($val['mandatory'], 'message')), 0, 3))
                : sprintf('Quality %.0f is below the %.0f threshold after %d automatic revision(s).', $val['quality_score'], $val['threshold'], $gen['ai_revisions']),
            'auto_approve' => $asIs ? 'Published as generated (no review)' . ($styleOnly || $val['quality_score'] < $val['threshold']
                ? sprintf(' — house style not fully met: %s; quality %.0f.', implode(' ', array_slice(array_filter(array_column($val['mandatory'], 'message')), 0, 3)) ?: 'ok', $val['quality_score'])
                : '.') : null,
            default => $spec ? 'Specialist topic: needs review by a subject expert before approval.' : null,
        };
        $this->transition($id, $action, Actor::system(), $reason, ['review_reason' => $reason, 'publishing_mode' => $mode]
            + ($action === 'auto_approve' ? ['content_approved_at' => $this->clock->sql()] : []));
        if ($gen['recommendation_id']) {
            $this->recTransition((int) $gen['recommendation_id'], 'generated');
        }
        if ($action === 'auto_approve') {
            $this->approved($id, true);
        }

        return ['generation_id' => $id, 'status' => self::ACTIONS_TO[$action], 'quality' => $val['quality_score'], 'mandatory_ok' => $val['mandatory_ok'],
            'versions' => (int) $gen['current_version'], 'cost_usd' => (float) $gen['cost_usd']];
    }

    private const ACTIONS_TO = ['to_review' => 'needs_review', 'to_manual' => 'manual_review', 'auto_approve' => 'content_approved'];

    // ------------------------------------------------------------------ publishing hooks (Milestone 4)

    /** PublishService registers itself here so approval can hand the course straight on (when configured). */
    public function onApproved(callable $fn): void
    {
        $this->afterApproval = $fn;
    }

    /**
     * Publishing status change (locked, with history/audit/events). Only the publishing actions are accepted here.
     *
     * @param (callable(array): void)|null $inTx extra work inside the same transaction
     */
    public function move(int $id, string $action, Actor $actor, ?string $note = null, array $fields = [], ?callable $inTx = null): array
    {
        if (! isset(self::PUBLISH_ACTIONS[$action])) {
            throw new TransitionException("Unknown publishing action {$action}.");
        }

        return $this->transition($id, $action, $actor, $note, $fields, $inTx);
    }

    /** Recommendation follow-up when the course goes live (no-op if it is in another state). */
    public function markRecommendationPublished(?int $recId): void
    {
        if ($recId) {
            $this->recTransition($recId, 'published');
        }
    }

    /** "Publish as generated": no AI revisions, no review; only safety checks and specialist topics hold a course. */
    public function asIs(): bool
    {
        return (bool) $this->settings->get('auto_course.publishing.as_is', false);
    }

    /** @param list<array{check: string, ok: bool}> $mandatory true when at least one check fails and every failing one is a house-style check */
    public static function onlyStyleFails(array $mandatory): bool
    {
        $failed = array_column(array_filter($mandatory, static fn ($m) => ! $m['ok']), 'check');

        return $failed !== [] && array_diff($failed, self::STYLE_CHECKS) === [];
    }

    private function approved(int $id, bool $automatic): void
    {
        if ($this->afterApproval !== null) {
            try {
                ($this->afterApproval)($id, $automatic);
            } catch (Throwable) {
                // never undo an approval because the hand-over failed; PublishService records its own problem
            }
        }
    }

    // ------------------------------------------------------------------ admin actions

    public function approve(int $id, Actor $actor, ?string $note, ?string $expert = null): array
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.approve_content');
        $gen = $this->find($id) ?? throw new TransitionException("Course #{$id} not found.");
        $val = $this->latestValidation($id);
        $mandatory = $val ? (is_array($val['mandatory']) ? $val['mandatory'] : (json_decode((string) $val['mandatory'], true) ?: [])) : [];
        if (! $val || ! (int) $val['mandatory_ok'] && ! ($this->asIs() && self::onlyStyleFails($mandatory))) {
            throw new TransitionException('Blocking checks fail for the current version — edit the content or request a revision first.');
        }
        $expert = trim((string) $expert);
        if ((int) $gen['specialist_flag'] === 1 && $expert === '') {
            throw new TransitionException('This is a specialist topic: enter the name of the subject expert who reviewed it.');
        }
        $row = $this->transition($id, 'approve', $actor, $note, ['content_approved_by' => $actor->userId, 'content_approved_at' => $this->clock->sql(),
            'expert_reviewed_by' => $expert !== '' ? mb_substr($expert, 0, 190) : null]);
        $this->approved($id, false);

        return $row;
    }

    public function reject(int $id, Actor $actor, ?string $note): array
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.approve_content');
        $row = $this->transition($id, 'reject', $actor, $note);
        if ($row['recommendation_id']) {
            // The recommendation goes back to "approved" so it can be generated again or rejected.
            $this->recTransition((int) $row['recommendation_id'], 'content_rejected', $actor, 'Generated content rejected' . ($note ? ': ' . $note : ''));
        }

        return $row;
    }

    /** Ask the AI to revise with staff instructions (limited by auto_course.generation.max_manual_revisions). */
    public function requestRevision(int $id, string $instructions, Actor $actor): int
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.generate');
        $instructions = trim(strip_tags($instructions));
        if (mb_strlen($instructions) < 5 || preg_match('#(https?://|www\.)#i', $instructions)) {
            throw new InvalidArgumentException('Describe what should change (no links).');
        }
        $gen = $this->find($id) ?? throw new TransitionException("Course #{$id} not found.");
        $max = (int) $this->settings->get('auto_course.generation.max_manual_revisions', 3);
        if ((int) $gen['manual_revisions'] >= $max) {
            throw new TransitionException("The limit of {$max} requested revisions is reached. Edit the content directly or reject it.");
        }
        $jobId = 0;
        $key   = 'rev:' . $gen['gen_uid'] . ':' . $gen['version'];
        $this->transition($id, 'revise', $actor, 'Revision requested: ' . mb_substr($instructions, 0, 500), ['manual_revisions' => (int) $gen['manual_revisions'] + 1],
            function (array $row) use ($instructions, $actor, $key, &$jobId): void {
                $jobId = $this->queue->enqueue(self::MODULE, self::JOB_TYPE, ['generation_id' => (int) $row['id'], 'mode' => 'revise',
                    'instructions' => mb_substr($instructions, 0, 1500), 'request_key' => $key], ['idempotency_key' => $key, 'created_by' => $actor->userId,
                    'correlation_id' => $row['gen_uid'], 'max_attempts' => 2])['id'];
            });

        return $jobId;
    }

    /**
     * Staff edit of the content (title, area and duration stay as approved). Saved as a new version and re-checked with
     * the rules; the AI review of the previous version is reused (no AI cost).
     */
    public function edit(int $id, array $fields, int $expectedVersion, Actor $actor): array
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.approve_content');
        $gen = $this->find($id) ?? throw new TransitionException("Course #{$id} not found.");
        if ((int) $gen['version'] !== $expectedVersion) {
            throw new TransitionException('Someone else changed this course while you were editing. Reload the page and try again.');
        }
        if (! in_array($gen['status'], self::ACTIONS['edit'], true)) {
            throw new TransitionException('Only courses awaiting approval or manual review can be edited.');
        }
        $style   = ContentStyle::fromSettings($this->settings);
        $content = CourseContent::fromArray($gen['title'], (int) $gen['duration'], $fields)->forStyle($style);
        $this->saveVersion($gen, $content, 'admin_edit', null, null, null, 'Edited by staff', 0.0, $actor->userId);
        $gen   = $this->find($id);
        $val   = $this->validateCurrent($gen, $style, $this->brief($gen), null, false);
        $to    = $val['mandatory_ok'] && $val['quality_score'] >= $val['threshold'] ? 'needs_review' : 'manual_review';
        $reason = $to === 'manual_review' ? 'After staff edit: ' . ($val['mandatory_ok'] ? sprintf('quality %.0f below %.0f', $val['quality_score'], $val['threshold'])
            : implode(' ', array_slice(array_filter(array_column($val['mandatory'], 'message')), 0, 3))) : null;
        $this->transition($id, 'edit', $actor, 'Content edited (version ' . $gen['current_version'] . ')', ['review_reason' => $reason], null, $to);
        $this->audit->log($actor, 'generation.edited', 'generation', $id, null, ['version' => (int) $gen['current_version']]);

        return ['row' => $this->find($id), 'validation' => $val];
    }

    /**
     * AI edit of a course already on the website (LiveEditService): the AI revises the version on the website following the
     * staff instruction (and fixes what the checks found); the result is saved as a new version and checked with the rules.
     * The generation's status does not change. Returns the new version and its checks.
     *
     * @return array{version: int, validation: array, style_only: bool, specialist: bool}
     */
    public function aiEdit(int $id, int $baseVersion, string $instruction, ?Job $job): array
    {
        $gen     = $this->find($id) ?? throw new PermanentJobException("Course #{$id} not found.");
        $base    = $this->content($id, $baseVersion) ?? throw new PermanentJobException("Version {$baseVersion} of course #{$id} not found.");
        $style   = ContentStyle::fromSettings($this->settings);
        $brief   = $this->brief($gen);
        $check   = $this->validator->validate($base, $style, ['area_id' => (int) $gen['area_id'], 'valid_area_ids' => array_keys($this->areaNames()),
            'generation_id' => null, 'recommendation_id' => null, 'own_course_id' => $gen['course_id'] ? (int) $gen['course_id'] : null], null);
        $problems = array_merge(['Staff request: ' . mb_substr($instruction, 0, 1500)],
            array_values(array_filter(array_column(array_filter($check['mandatory'], static fn ($m) => ! $m['ok']), 'message'))));
        $r = $this->ai->run(GeneratePrompt::revise($brief, $this->brandContext($gen), $style, $base->toArray(), $problems, $job?->id, $gen['gen_uid']));
        $this->saveVersion($gen, CourseContent::fromArray($gen['title'], (int) $gen['duration'], $r->data)->forStyle($style), 'ai_edit', $r->usageLogId,
            GeneratePrompt::REVISE_VERSION, $r->model, 'AI edit of the website version ' . $baseVersion . ': ' . mb_substr($instruction, 0, 300), $r->costUsd);
        $gen = $this->find($id);
        $val = $this->validateCurrent($gen, $style, $brief, $job, false);

        return ['version' => (int) $gen['current_version'], 'validation' => $val,
            'style_only' => ! $val['mandatory_ok'] && self::onlyStyleFails($val['mandatory']), 'specialist' => (bool) $val['specialist']];
    }

    /** A line in the course's history without a status change (AI edits of the website version). */
    public function note(int $id, string $action, Actor $actor, string $note): void
    {
        $gen = $this->find($id) ?? throw new TransitionException("Course #{$id} not found.");
        $this->addHistory($id, $gen['status'], $gen['status'], $action, $actor, $note);
    }

    public function retry(int $id, Actor $actor): void
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.generate');
        $gen = $this->find($id) ?? throw new TransitionException("Course #{$id} not found.");
        $key = 'retry:' . $gen['gen_uid'] . ':' . $gen['version'];
        $this->transition($id, 'retry', $actor, 'Retry', ['last_error' => null], function (array $row) use ($actor, $key): void {
            $this->queue->enqueue(self::MODULE, self::JOB_TYPE, ['generation_id' => (int) $row['id'], 'mode' => 'generate'],
                ['idempotency_key' => $key, 'created_by' => $actor->userId, 'correlation_id' => $row['gen_uid']]);
        });
        if ($gen['recommendation_id']) {
            $this->recTransition((int) $gen['recommendation_id'], 'retry_system');
        }
    }

    // ------------------------------------------------------------------ reading

    public function find(int $id): ?array
    {
        return $this->db->table('course_generations')->where(['id' => $id, 'brand_code' => $this->brandCode])->get()->getRowArray() ?: null;
    }

    /** @return array{rows: list<array>, total: int} */
    public function search(array $f, int $page = 1, int $perPage = 50): array
    {
        $b = $this->db->table('course_generations')->where('brand_code', $this->brandCode);
        if (! empty($f['status']) && isset(self::LABELS[$f['status']])) {
            $b->where('status', $f['status']);
        }
        if (! empty($f['area_id'])) {
            $b->where('area_id', (int) $f['area_id']);
        }
        if (! empty($f['specialist'])) {
            $b->where('specialist_flag', 1);
        }
        if (isset($f['min_score']) && is_numeric($f['min_score'])) {
            $b->where('quality_score >=', (float) $f['min_score']);
        }
        if (! empty($f['q'])) {
            $b->like('title', mb_substr((string) $f['q'], 0, 100));
        }
        if (($f['style'] ?? '') === 'missed') {
            // Published (or approved) although the house style was not fully met, or still failing a check.
            $b->groupStart()->like('review_reason', 'house style not fully met')->orWhere('mandatory_ok', 0)->groupEnd();
        }
        $total = (int) $b->countAllResults(false);
        [$col, $dir] = match ($f['sort'] ?? '') {
            'title' => ['title', 'ASC'], 'quality' => ['quality_score', 'ASC'], 'oldest' => ['id', 'ASC'], 'status' => ['status', 'ASC'],
            default => ['id', 'DESC'],
        };

        return ['rows' => $b->orderBy($col, $dir)->orderBy('id', 'DESC')->limit($perPage, max(0, ($page - 1) * $perPage))->get()->getResultArray(), 'total' => $total];
    }

    /** @return array<string, int> */
    public function statusCounts(): array
    {
        $out = array_fill_keys(array_keys(self::LABELS), 0);
        foreach ($this->db->query('SELECT status, COUNT(*) n FROM course_generations WHERE brand_code = ? GROUP BY status', [$this->brandCode])->getResultArray() as $r) {
            $out[$r['status']] = (int) $r['n'];
        }

        return $out;
    }

    /** @return list<array> */
    public function versions(int $id): array
    {
        return $this->db->table('course_generation_versions')->select('id, version_no, origin, content_hash, prompt_version, model, edited_by, note, created_at')
            ->where('generation_id', $id)->orderBy('version_no', 'DESC')->get()->getResultArray();
    }

    public function content(int $id, ?int $versionNo = null): ?CourseContent
    {
        $gen = $this->find($id);
        if (! $gen || (int) $gen['current_version'] === 0) {
            return null;
        }
        $row = $this->db->table('course_generation_versions')->where(['generation_id' => $id, 'version_no' => $versionNo ?? (int) $gen['current_version']])->get()->getRowArray();

        return $row ? CourseContent::fromArray($gen['title'], (int) $gen['duration'], json_decode($row['content'], true) ?: []) : null;
    }

    public function latestValidation(int $id): ?array
    {
        return $this->db->table('course_validation_results')->where('generation_id', $id)->orderBy('id', 'DESC')->limit(1)->get()->getRowArray() ?: null;
    }

    /** @return list<array> */
    public function history(int $id): array
    {
        return $this->db->table('course_generation_history')->where('generation_id', $id)->orderBy('id')->get()->getResultArray();
    }

    public function createdToday(): int
    {
        $start = $this->clock->now()->setTimezone(new DateTimeZone($this->timezone))->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return (int) $this->db->table('course_generations')->where(['brand_code' => $this->brandCode, 'created_at >=' => $start])->countAllResults();
    }

    public function estimateUsd(): ?float
    {
        return $this->estimateUsd;
    }

    // ------------------------------------------------------------------ internals

    private function insertAndQueue(array $f, Actor $actor): int
    {
        $tokens = TitleText::tokens($f['title']);
        $now    = $this->clock->sql();
        $uid    = Util::uuid();
        try {
            $this->db->table('course_generations')->insert([
                'gen_uid' => $uid, 'brand_code' => $this->brandCode, 'recommendation_id' => $f['recommendation_id'], 'source' => $f['source'],
                'status' => 'queued', 'title' => $f['title'], 'norm_title' => mb_substr(TitleText::normalise($f['title']), 0, 255),
                'fingerprint' => sha1(implode(' ', $tokens)), 'area_id' => $f['area_id'], 'duration' => $f['duration'],
                'audience_hint' => $f['audience_hint'] ?: null, 'instructions' => $f['instructions'] ?: null,
                'publishing_mode' => (string) $this->settings->get('auto_course.publishing_mode', 'review'),
                'est_cost_usd' => $this->estimateUsd, 'idempotency_key' => $f['idempotency_key'], 'created_by' => $actor->userId,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                $other = $this->activeGenerationFor($f['title']);
                throw new TransitionException('A course with this title is already being generated' . ($other ? " (#{$other})" : '') . '.');
            }

            throw $e;
        }
        $id  = (int) $this->db->insertID();
        $job = $this->queue->enqueue(self::MODULE, self::JOB_TYPE, ['generation_id' => $id, 'mode' => 'generate'],
            ['idempotency_key' => 'gen:' . $uid, 'created_by' => $actor->userId, 'correlation_id' => $uid]);
        $this->db->table('course_generations')->where('id', $id)->update(['job_id' => $job['id']]);
        $this->addHistory($id, null, 'queued', 'created', $actor, match ($f['source']) { 'direct' => 'Direct request', 'list' => 'From the title list', default => 'From recommendation #' . $f['recommendation_id'] });
        $this->audit->log($actor, 'generation.queued', 'generation', $id, null, ['title' => $f['title'], 'source' => $f['source']]);
        $this->outbox->record('CourseGenerationRequested', ['generation_id' => $id, 'source' => $f['source'], 'recommendation_id' => $f['recommendation_id']], $uid);

        return $id;
    }

    /**
     * Locked status change with history + audit (+ optional extra fields and work in the same transaction).
     * $to overrides the target status (used by "edit", which can land in either review state).
     */
    private function transition(int $id, string $action, Actor $actor, ?string $note = null, array $fields = [], ?callable $inTx = null, ?string $to = null): array
    {
        $to ??= match ($action) {
            'start' => 'generating', 'to_review' => 'needs_review', 'to_manual' => 'manual_review', 'auto_approve', 'approve' => 'content_approved',
            'reject' => 'rejected', 'revise', 'retry' => 'queued', 'fail' => 'failed', 'reopen' => 'needs_review',
            default => self::PUBLISH_TO[$action] ?? throw new TransitionException("Unknown action {$action}."),
        };
        Tx::begin($this->db);
        try {
            $row = $this->db->query('SELECT * FROM course_generations WHERE id = ? AND brand_code = ? FOR UPDATE', [$id, $this->brandCode])->getRowArray();
            if (! $row) {
                throw new TransitionException("Course #{$id} not found.");
            }
            if (! in_array($row['status'], self::ACTIONS[$action], true)) {
                throw new TransitionException(sprintf('Course #%d is "%s"; that action is not possible now.', $id, self::LABELS[$row['status']] ?? $row['status']));
            }
            $set = $fields + ['status' => $to, 'version' => (int) $row['version'] + 1, 'updated_at' => $this->clock->sql()];
            if ($note !== null && in_array($action, ['approve', 'reject', 'revise'], true) && trim($note) !== '') {
                $set['admin_notes'] = trim(($row['admin_notes'] ? $row['admin_notes'] . "\n" : '') . '[' . substr($this->clock->sql(), 0, 16) . ' UTC] ' . mb_substr(trim($note), 0, 1000));
            }
            try {
                $this->db->table('course_generations')->where('id', $id)->update($set);
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'Duplicate entry')) {
                    throw new TransitionException('Another active course already has this title.');
                }

                throw $e;
            }
            if ($row['status'] !== $to || $action === 'edit') {
                $this->addHistory($id, $row['status'], $to, $action, $actor, $note);
            }
            if (in_array($action, ['approve', 'reject', 'auto_approve', 'fail', 'retry', 'revise', 'send', 'retry_upload', 'withdraw', 'published'], true)) {
                $this->audit->log($actor, 'generation.' . $action, 'generation', $id, ['status' => $row['status']], ['status' => $to, 'note' => $note]);
            }
            if (in_array($action, ['approve', 'auto_approve'], true)) {
                $this->outbox->record('CourseApproved', ['generation_id' => $id, 'approved_by' => $actor->userId, 'automatic' => $action === 'auto_approve'], $row['gen_uid']);
            }
            if ($action === 'fail') {
                $this->outbox->record('CoursePublishingFailed', ['generation_id' => $id, 'stage' => 'generation', 'error_code' => 'generation_failed'], $row['gen_uid']);
            }
            $stage = ['upload_fail' => 'upload', 'import_problem' => 'import', 'publish_problem' => 'verification'][$action] ?? null;
            if ($stage !== null && $row['status'] !== $to) {
                $this->outbox->record('CoursePublishingFailed', ['generation_id' => $id, 'stage' => $stage, 'error_code' => $stage . '_problem'], $row['gen_uid']);
            }
            if ($action === 'uploaded') {
                $this->outbox->record('CourseUploaded', ['generation_id' => $id, 'drive_file_id' => $fields['drive_file_id'] ?? null], $row['gen_uid']);
            }
            if ($action === 'published' && $row['status'] !== 'published') {
                $this->outbox->record('CoursePublished', ['generation_id' => $id, 'course_id' => $fields['course_id'] ?? $row['course_id'],
                    'url' => $fields['published_url'] ?? $row['published_url'], 'recommendation_id' => $row['recommendation_id']], $row['gen_uid']);
            }
            $updated = array_merge($row, $set);
            if ($inTx) {
                $inTx($updated);
            }
            Tx::commit($this->db);

            return $updated;
        } catch (Throwable $e) {
            Tx::rollback($this->db);

            throw $e;
        }
    }

    private function addHistory(int $id, ?string $from, string $to, string $action, Actor $actor, ?string $note): void
    {
        $this->db->table('course_generation_history')->insert(['generation_id' => $id, 'from_status' => $from, 'to_status' => $to, 'action' => $action,
            'actor_type' => $actor->type, 'user_id' => $actor->userId, 'note' => $note === null ? null : mb_substr($note, 0, 2000), 'created_at' => $this->clock->sql()]);
    }

    private function saveVersion(array $gen, CourseContent $c, string $origin, ?int $usageId, ?string $prompt, ?string $model, ?string $note, float $cost, ?int $editedBy = null): void
    {
        Tx::begin($this->db);
        try {
            $row = $this->db->query('SELECT current_version FROM course_generations WHERE id = ? FOR UPDATE', [$gen['id']])->getRow();
            $no  = (int) $row->current_version + 1;
            $this->db->table('course_generation_versions')->insert(['generation_id' => $gen['id'], 'version_no' => $no, 'origin' => $origin,
                'content' => Util::json($c->toArray()), 'content_hash' => $c->hash(), 'ai_usage_id' => $usageId, 'prompt_version' => $prompt,
                'model' => $model, 'edited_by' => $editedBy, 'note' => $note, 'created_at' => $this->clock->sql()]);
            $this->db->query('UPDATE course_generations SET current_version = ?, cost_usd = cost_usd + ?, updated_at = ? WHERE id = ?',
                [$no, $cost, $this->clock->sql(), $gen['id']]);
            if ($origin !== 'admin_edit') {
                $this->outbox->record('CourseGenerated', ['generation_id' => (int) $gen['id'], 'version' => $no, 'origin' => $origin], $gen['gen_uid']);
            }
            Tx::commit($this->db);
        } catch (Throwable $e) {
            Tx::rollback($this->db);

            throw $e;
        }
    }

    /** Runs the rules (+ AI review when $withAi) on the current version and stores the result. */
    private function validateCurrent(array $gen, ContentStyle $style, array $brief, ?Job $job, bool $withAi): array
    {
        $content = $this->currentContent($gen);
        $review  = null;
        $prev    = $this->latestValidation((int) $gen['id']);
        if ($withAi) {
            try {
                $r      = $this->ai->run(ReviewPrompt::build($brief, $content->toArray(), $job?->id, $gen['gen_uid']));
                $review = $r->data + ['_version' => (int) $gen['current_version'], '_model' => $r->model];
                $this->db->query('UPDATE course_generations SET cost_usd = cost_usd + ? WHERE id = ?', [$r->costUsd, $gen['id']]);
            } catch (BudgetExceededException $e) {
                throw $e;
            } catch (AiException) {
                $review = null; // rules-only score; noted on the page
            }
        } elseif ($prev && $prev['ai_review']) {
            $review = json_decode($prev['ai_review'], true);
        }

        $val = $this->validator->validate($content, $style, ['area_id' => (int) $gen['area_id'],
            'valid_area_ids' => array_keys($this->areaNames()), 'generation_id' => (int) $gen['id'],
            'recommendation_id' => $gen['recommendation_id'] ? (int) $gen['recommendation_id'] : null,
            'own_course_id' => $gen['course_id'] ? (int) $gen['course_id'] : null], $review);
        $this->db->table('course_validation_results')->insert([
            'generation_id' => $gen['id'], 'version_no' => $gen['current_version'], 'mandatory' => Util::json($val['mandatory']),
            'mandatory_ok' => $val['mandatory_ok'] ? 1 : 0, 'quality' => Util::json($val['quality']), 'quality_score' => $val['quality_score'],
            'threshold' => $val['threshold'], 'ai_review' => $review === null ? null : Util::json($review), 'similar' => Util::json($val['similar']),
            'specialist' => Util::json($val['specialist']), 'created_at' => $this->clock->sql(),
        ]);
        $this->db->table('course_generations')->where('id', $gen['id'])->update([
            'quality_score' => $val['quality_score'], 'mandatory_ok' => $val['mandatory_ok'] ? 1 : 0,
            'specialist_flag' => $val['specialist'] ? 1 : 0, 'specialist_reasons' => $val['specialist'] ? Util::json($val['specialist']) : null,
        ]);
        $this->outbox->record('CourseValidated', ['generation_id' => (int) $gen['id'], 'version' => (int) $gen['current_version'],
            'quality_score' => $val['quality_score'], 'passed' => $val['mandatory_ok'] && $val['quality_score'] >= $val['threshold']], $gen['gen_uid']);

        return $val;
    }

    private function currentContent(array $gen): CourseContent
    {
        return $this->content((int) $gen['id']) ?? throw new PermanentJobException('No content version saved yet.');
    }

    /** @return list<string> */
    private function lastProblems(int $id): array
    {
        $v = $this->latestValidation($id);
        if (! $v) {
            return [];
        }
        $out = array_values(array_filter(array_column(json_decode($v['mandatory'], true) ?: [], 'message')));
        foreach ((array) (json_decode((string) $v['ai_review'], true)['issues'] ?? []) as $i) {
            $out[] = 'Reviewer: ' . $i;
        }

        return $out;
    }

    private function revisionDone(array $gen, string $key): bool
    {
        return $key !== '' && (int) $this->db->table('course_generation_versions')
            ->where('generation_id', $gen['id'])->like('note', '[' . $key . ']')->countAllResults() > 0;
    }

    private function brief(array $gen): array
    {
        $rec = $gen['recommendation_id']
            ? $this->db->table('course_recommendations')->where('id', $gen['recommendation_id'])->get()->getRowArray()
            : null;

        return [
            'title'        => $gen['title'],
            'area'         => $this->areaNames()[(int) $gen['area_id']] ?? '',
            'duration'     => (int) $gen['duration'],
            'audience'     => (string) ($gen['audience_hint'] ?? $rec['target_audience'] ?? ''),
            'industry'     => (string) ($rec['industry'] ?? ''),
            'concept'      => (string) ($rec['concept'] ?? ''),
            'outcomes'     => $rec ? (json_decode($rec['outcomes'], true) ?: []) : [],
            'instructions' => mb_substr((string) ($gen['instructions'] ?? ''), 0, 2000),
        ];
    }

    private function brandContext(array $gen): array
    {
        $other = $this->duplicates->check($gen['title'], (int) $gen['area_id']);

        return [
            'name'               => $this->brandName,
            'guidelines'         => (string) $this->settings->get('auto_course.brand.writing_guidelines', ''),
            'avoid_words'        => array_values((array) $this->settings->get('auto_course.content.avoid_words', [])),
            'other_brand_titles' => array_values(array_map(static fn ($m) => $m['title'], array_slice(array_filter($other['matches'], static fn ($m) => $m['other_brand']), 0, 5))),
        ];
    }

    private function markFailed(int $id, string $error): void
    {
        try {
            $row = $this->transition($id, 'fail', Actor::system(), $error, ['last_error' => $error]);
            if ($row['recommendation_id']) {
                $this->recTransition((int) $row['recommendation_id'], 'fail');
            }
        } catch (TransitionException) {
        }
    }

    private function recTransition(int $recId, string $action, ?Actor $actor = null, ?string $note = null): void
    {
        try {
            $this->recMachine->apply($recId, $action, $actor ?? Actor::system(), $note);
        } catch (TransitionException) {
            // recommendation already in a later/other state (e.g. a revision run) — nothing to do
        }
    }

    private function activeGenerationFor(string $title): ?int
    {
        $id = $this->db->query("SELECT id FROM course_generations WHERE brand_code = ? AND fingerprint = ? AND fp_lock = 1 LIMIT 1",
            [$this->brandCode, sha1(implode(' ', TitleText::tokens($title)))])->getRow()->id ?? null;

        return $id ? (int) $id : null;
    }

    private ?array $areaNamesMemo = null;
    private float $areaNamesAt   = 0.0;

    /** The site's training areas, read at most every 30 s (a long Title list checks hundreds of titles in one request). */
    private function areaNames(): array
    {
        if ($this->areaNamesMemo === null || microtime(true) - $this->areaNamesAt > 30) {
            $this->areaNamesMemo = $this->analysis->areaNames();
            $this->areaNamesAt   = microtime(true);
        }

        return $this->areaNamesMemo;
    }

    /** Courses that can still be started today under auto_course.limits.generations_per_day. */
    public function roomToday(): int
    {
        return max(0, (int) $this->settings->get('auto_course.limits.generations_per_day', 10) - $this->createdToday());
    }

    private function assertDailyRoom(int $n): void
    {
        $limit = (int) $this->settings->get('auto_course.limits.generations_per_day', 10);
        $used  = $this->createdToday();
        if ($used + $n > $limit) {
            throw new InvalidArgumentException("Daily generation limit reached ({$used} of {$limit} today).");
        }
    }
}
