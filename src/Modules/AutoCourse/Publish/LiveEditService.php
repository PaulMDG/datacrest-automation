<?php

namespace Datacrest\Automation\Modules\AutoCourse\Publish;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Foundation\Jobs\PermanentJobException;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle;
use Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;
use Datacrest\Automation\Modules\AutoCourse\Recommend\TransitionException;
use InvalidArgumentException;
use Throwable;

/**
 * AI edits of courses already on the website ("Edit with AI").
 *
 * Staff give an instruction (or pick a ready one, e.g. "bring it to the house style"); a background job has the AI revise the
 * version on the website, saves it as a new version and checks it with the same rules as a new course. Then:
 *  - safety checks pass (and, with "publish as generated", even if only house-style lengths are missed), not a specialist topic,
 *    "publish as generated" on → the course text on the website is replaced at once;
 *  - otherwise it waits as "ready" for a person to apply, or "held" when a safety check fails (it cannot be applied).
 * Only the course text (courses.introText, built by the site's own importer parser from the Word file) changes: never the title,
 * address, area, duration, fee, dates or meta text. The old text is kept, so every applied edit can be undone.
 */
final class LiveEditService
{
    public const JOB = 'auto_course.live_edit';
    public const LIVE_STATUSES = ['published', 'publish_problem'];

    public const PRESETS = [
        'house_style' => 'Bring the whole course to the house style: introduction length and paragraphs, number of audience items, objectives, modules and topics. Keep the subject and the good content.',
        'intro'       => 'Rewrite only the introduction to the house-style length and number of paragraphs. Keep the rest of the course as it is.',
        'seo'         => 'Make the introduction and module titles more search-friendly: use the course title words and closely related terms naturally, without stuffing. Keep the structure.',
        'practical'   => 'Make the module topics more practical: more hands-on exercises, tools and case studies. Keep the number of modules and topics.',
    ];

    public const LABELS = [
        'queued' => 'Queued', 'editing' => 'Being edited', 'ready' => 'Ready to apply', 'held' => 'Held (checks fail)',
        'applied' => 'On the website', 'undone' => 'Undone', 'discarded' => 'Discarded', 'failed' => 'Failed',
    ];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly SettingsRepository $settings,
        private readonly ModuleGate $gate,
        private readonly JobQueue $queue,
        private readonly GenerationService $gens,
        private readonly ParserRoundTrip $roundTrip,
        private readonly AuditLogger $audit,
    ) {
    }

    /** Queues one AI edit. @return int edit id */
    public function request(int $genId, string $instruction, Actor $actor, ?string $batch = null): int
    {
        $this->gate->assert(GenerationService::MODULE, $actor->userId, 'auto_course.generate');
        $instruction = self::cleanInstruction($instruction);
        $gen = $this->gens->find($genId) ?? throw new TransitionException("Course #{$genId} not found.");
        if (! in_array($gen['status'], self::LIVE_STATUSES, true) || ! $gen['course_id']) {
            throw new TransitionException('Only a course that is on the website can be edited with AI here (before that, use "Ask the AI to revise").');
        }
        if ($this->open($genId)) {
            throw new TransitionException('An AI edit of this course is already in progress.');
        }
        $pub  = $this->currentPub($genId) ?? throw new TransitionException('The publication record of this course was not found.');
        $now  = $this->clock->sql();
        $this->db->table('course_live_edits')->insert(['brand_code' => $this->brandCode, 'generation_id' => $genId, 'course_id' => (int) $gen['course_id'],
            'instruction' => $instruction, 'status' => 'queued', 'base_version' => (int) $pub['version_no'], 'batch_uid' => $batch,
            'requested_by' => $actor->userId, 'created_at' => $now, 'updated_at' => $now]);
        $id  = (int) $this->db->insertID();
        $job = $this->queue->enqueue(GenerationService::MODULE, self::JOB, ['edit_id' => $id, 'generation_id' => $genId],
            ['idempotency_key' => 'live_edit:' . $id, 'created_by' => $actor->userId, 'correlation_id' => $gen['gen_uid'], 'max_attempts' => 2]);
        $this->db->table('course_live_edits')->where('id', $id)->update(['job_id' => $job['id']]);
        $this->gens->note($genId, 'ai_edit_requested', $actor, 'AI edit #' . $id . ' requested: ' . mb_substr($instruction, 0, 300));
        $this->audit->log($actor, 'generation.ai_edit_requested', 'generation', $genId, null, ['edit_id' => $id, 'course_id' => (int) $gen['course_id']]);

        return $id;
    }

    /**
     * The same instruction for several courses (bulk). Courses not on the website, or with an edit in progress, are skipped.
     *
     * @param list<int> $genIds
     * @return array{queued: int, skipped: list<array{id: int, reason: string}>}
     */
    public function requestMany(array $genIds, string $instruction, Actor $actor): array
    {
        $instruction = self::cleanInstruction($instruction);
        $batch = Util::uuid();
        $out   = ['queued' => 0, 'skipped' => []];
        foreach (array_slice(array_values(array_unique(array_map('intval', $genIds))), 0, 200) as $id) {
            try {
                $this->request($id, $instruction, $actor, $batch);
                $out['queued']++;
            } catch (TransitionException $e) {
                $out['skipped'][] = ['id' => $id, 'reason' => $e->getMessage()];
            }
        }

        return $out;
    }

    /** auto_course.live_edit job. Safe to re-run: a version already written is not written again. */
    public function runJob(Job $job): array
    {
        $id = (int) ($job->payload['edit_id'] ?? 0);
        $e  = $this->find($id) ?? throw new PermanentJobException("AI edit #{$id} not found.");
        if (! in_array($e['status'], ['queued', 'editing'], true)) {
            return ['edit_id' => $id, 'note' => 'already ' . $e['status']];
        }
        $this->gate->assert(GenerationService::MODULE);
        $this->update($id, ['status' => 'editing']);
        try {
            if (! $e['new_version']) {
                $r = $this->gens->aiEdit((int) $e['generation_id'], (int) $e['base_version'], (string) $e['instruction'], $job);
                $this->update($id, ['new_version' => $r['version']]);
            } else {
                $r = ['version' => (int) $e['new_version'], 'validation' => $this->validationOf((int) $e['generation_id']), 'specialist' => false, 'style_only' => false];
                $r['style_only'] = ! $r['validation']['mandatory_ok'] && GenerationService::onlyStyleFails($r['validation']['mandatory']);
                $r['specialist'] = (bool) $r['validation']['specialist'];
            }
        } catch (\Datacrest\Automation\Foundation\Ai\BudgetExceededException $ex) {
            $this->update($id, ['status' => 'queued']);

            throw $ex;
        } catch (Throwable $ex) {
            if ($ex instanceof PermanentJobException || $job->attempt >= $job->maxAttempts) {
                $this->update($id, ['status' => 'failed', 'reason' => Util::safeError($ex, 500)]);
            }

            throw $ex;
        }

        $val     = $r['validation'];
        $asIs    = $this->gens->asIs();
        $passes  = $val['mandatory_ok'] || ($asIs && $r['style_only']);
        $missing = implode(' ', array_slice(array_filter(array_column($val['mandatory'], 'message')), 0, 3));
        if (! $passes) {
            $this->update($id, ['status' => 'held', 'reason' => 'Not applied: ' . $missing]);
            $this->gens->note((int) $e['generation_id'], 'ai_edit_held', Actor::system(), "AI edit #{$id} (version {$r['version']}) not applied: " . $missing);

            return ['edit_id' => $id, 'status' => 'held'];
        }
        $note = $r['style_only'] ? 'House style not fully met: ' . $missing : null;
        if ($r['specialist'] || ! $asIs) {
            $this->update($id, ['status' => 'ready', 'reason' => $r['specialist'] ? 'Specialist topic: a person applies it.' . ($note ? ' ' . $note : '') : $note]);

            return ['edit_id' => $id, 'status' => 'ready'];
        }
        $this->update($id, ['status' => 'ready', 'reason' => $note]);
        try {
            $this->apply($id, Actor::system(), true);
        } catch (Throwable $ex) {
            $this->update($id, ['status' => 'ready', 'reason' => 'Not applied automatically: ' . Util::safeError($ex, 400)]);
        }

        return ['edit_id' => $id, 'status' => $this->find($id)['status']];
    }

    /** Replaces the course text on the website with the edited version. */
    public function apply(int $editId, Actor $actor, bool $automatic = false): array
    {
        if (! $automatic) {
            $this->gate->assert(GenerationService::MODULE, $actor->userId, 'auto_course.publish');
        }
        $e = $this->find($editId) ?? throw new TransitionException("AI edit #{$editId} not found.");
        if ($e['status'] !== 'ready') {
            throw new TransitionException('Only an edit that is ready can be applied (this one is ' . mb_strtolower(self::LABELS[$e['status']] ?? $e['status']) . ').');
        }
        $gen = $this->gens->find((int) $e['generation_id']) ?? throw new TransitionException('Course not found.');
        $pub = $this->currentPub((int) $gen['id']) ?? throw new TransitionException('The publication record of this course was not found.');
        if ((int) $pub['version_no'] !== (int) $e['base_version']) {
            throw new TransitionException('The course on the website changed since this edit was asked for (another edit was applied). Ask for a new edit.');
        }
        $course = $this->db->table('courses')->select('courseID, introText')->where('courseID', (int) $e['course_id'])->get()->getRowArray()
            ?? throw new TransitionException('Course ID ' . $e['course_id'] . ' is no longer on the website.');
        $html = $this->render((int) $gen['id'], (int) $e['new_version']);

        $this->db->transBegin();
        try {
            $this->setText((int) $course['courseID'], $html, (string) $course['introText'], $actor);
            if ($this->db->affectedRows() !== 1 && (string) $course['introText'] !== $html) {
                throw new TransitionException('The course text was changed on the website at the same moment. Try again.');
            }
            $this->db->table('course_publications')->where('id', (int) $pub['id'])->update(['version_no' => (int) $e['new_version'], 'updated_at' => $this->clock->sql()]);
            $this->db->table('course_live_edits')->where(['id' => $editId, 'status' => 'ready'])->update(['status' => 'applied', 'old_html' => (string) $course['introText'],
                'new_html' => $html, 'applied_by' => $actor->userId, 'applied_at' => $this->clock->sql(), 'updated_at' => $this->clock->sql()]);
            $this->db->transCommit();
        } catch (Throwable $ex) {
            $this->db->transRollback();

            throw $ex;
        }
        $this->gens->note((int) $gen['id'], 'ai_edit_applied', $actor, "AI edit #{$editId}: version {$e['new_version']} is now on the website"
            . ($automatic ? ' (applied automatically, "publish as generated")' : '') . '.');
        $this->audit->log($actor, 'generation.ai_edit_applied', 'generation', (int) $gen['id'], ['version' => (int) $e['base_version']],
            ['version' => (int) $e['new_version'], 'edit_id' => $editId, 'course_id' => (int) $e['course_id']]);

        return $this->find($editId);
    }

    /** Puts the previous course text back (only if nobody changed the text since). */
    public function undo(int $editId, Actor $actor): void
    {
        $this->gate->assert(GenerationService::MODULE, $actor->userId, 'auto_course.publish');
        $e = $this->find($editId) ?? throw new TransitionException("AI edit #{$editId} not found.");
        if ($e['status'] !== 'applied') {
            throw new TransitionException('Only an applied edit can be undone.');
        }
        $pub = $this->currentPub((int) $e['generation_id']);
        $this->db->transBegin();
        try {
            $this->setText((int) $e['course_id'], (string) $e['old_html'], (string) $e['new_html'], $actor);
            if ($this->db->affectedRows() !== 1) {
                throw new TransitionException('The course text changed on the website after this edit (by hand or by a later edit), so it cannot be undone safely.');
            }
            if ($pub && (int) $pub['version_no'] === (int) $e['new_version']) {
                $this->db->table('course_publications')->where('id', (int) $pub['id'])->update(['version_no' => (int) $e['base_version'], 'updated_at' => $this->clock->sql()]);
            }
            $this->update($editId, ['status' => 'undone']);
            $this->db->transCommit();
        } catch (Throwable $ex) {
            $this->db->transRollback();

            throw $ex;
        }
        $this->gens->note((int) $e['generation_id'], 'ai_edit_undone', $actor, "AI edit #{$editId} undone: version {$e['base_version']} is back on the website.");
        $this->audit->log($actor, 'generation.ai_edit_undone', 'generation', (int) $e['generation_id'], null, ['edit_id' => $editId]);
    }

    public function discard(int $editId, Actor $actor): void
    {
        $this->gate->assert(GenerationService::MODULE, $actor->userId, 'auto_course.generate');
        $this->db->table('course_live_edits')->where(['id' => $editId, 'brand_code' => $this->brandCode])->whereIn('status', ['ready', 'held', 'failed'])
            ->update(['status' => 'discarded', 'updated_at' => $this->clock->sql()]);
        if ($this->db->affectedRows() !== 1) {
            throw new TransitionException('Only an edit that is ready, held or failed can be discarded.');
        }
        $this->audit->log($actor, 'generation.ai_edit_discarded', 'live_edit', $editId, null, null);
    }

    public function find(int $id): ?array
    {
        return $this->db->table('course_live_edits')->where(['id' => $id, 'brand_code' => $this->brandCode])->get()->getRowArray();
    }

    /** @return list<array> newest first */
    public function forGeneration(int $genId): array
    {
        return $this->db->table('course_live_edits')->where(['generation_id' => $genId, 'brand_code' => $this->brandCode])->orderBy('id', 'DESC')->get()->getResultArray();
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $out = [];
        foreach ($this->db->table('course_live_edits')->select('status, COUNT(*) n')->where('brand_code', $this->brandCode)->groupBy('status')->get()->getResultArray() as $r) {
            $out[$r['status']] = (int) $r['n'];
        }

        return $out;
    }

    /** The course text the site's importer would build from this version (same parser, same Word file). */
    public function render(int $genId, int $version): string
    {
        $gen     = $this->gens->find($genId) ?? throw new TransitionException('Course not found.');
        $content = $this->gens->content($genId, $version) ?? throw new TransitionException("Version {$version} not found.");
        $style   = ContentStyle::fromSettings($this->settings);
        $r       = $this->roundTrip->inspect(ParserRoundTrip::uploadDocx($content, $style, 'Edited'), $content, $style, null);
        // The area heading is not part of the course text; only the importer's reading of the course matters here.
        $problems = array_values(array_filter($r['problems'], static fn ($p) => ! str_contains($p, 'area heading')));
        if ($r['html'] === '' || $problems !== []) {
            throw new TransitionException('The site importer would not read this version correctly: ' . implode('; ', array_slice($problems ?: ['no text'], 0, 3)) . '.');
        }

        return $r['html'];
    }

    public static function cleanInstruction(string $instruction): string
    {
        $instruction = trim(strip_tags($instruction));
        if (isset(self::PRESETS[$instruction])) {
            $instruction = self::PRESETS[$instruction];
        }
        if (mb_strlen($instruction) < 5 || preg_match('#(https?://|www\.)#i', $instruction)) {
            throw new InvalidArgumentException('Describe what should change (no links).');
        }

        return mb_substr($instruction, 0, 1500);
    }

    /** @var list<string>|null */
    private ?array $courseCols = null;

    /** Course text only, and only if it is still what we expect ($expected), so a hand edit is never overwritten. */
    private function setText(int $courseId, string $html, string $expected, Actor $actor): void
    {
        $this->courseCols ??= array_column($this->db->query('SHOW COLUMNS FROM courses')->getResultArray(), 'Field');
        $set  = 'introText = ?';
        $args = [$html];
        if (in_array('dateModified', $this->courseCols, true)) {
            $set .= ', dateModified = NOW()';
        }
        if (in_array('modifiedBy', $this->courseCols, true)) {
            $set   .= ', modifiedBy = ?';
            $args[] = (int) ($actor->userId ?? 0);
        }
        if ($this->db->query("UPDATE courses SET {$set} WHERE courseID = ? AND introText = ?", [...$args, $courseId, $expected]) === false) {
            throw new \RuntimeException('The course text could not be saved.');
        }
    }

    private function open(int $genId): bool
    {
        return $this->db->table('course_live_edits')->where('generation_id', $genId)->whereIn('status', ['queued', 'editing'])->countAllResults() > 0;
    }

    private function currentPub(int $genId): ?array
    {
        return $this->db->table('course_publications')->where('generation_id', $genId)->orderBy('attempt_no', 'DESC')->limit(1)->get()->getRowArray() ?: null;
    }

    private function validationOf(int $genId): array
    {
        $v = $this->gens->latestValidation($genId) ?? throw new PermanentJobException('No checks stored for this version.');

        return ['mandatory' => json_decode((string) $v['mandatory'], true) ?: [], 'mandatory_ok' => (bool) $v['mandatory_ok'],
            'specialist' => json_decode((string) $v['specialist'], true) ?: []];
    }

    private function update(int $id, array $f): void
    {
        $this->db->table('course_live_edits')->where('id', $id)->update($f + ['updated_at' => $this->clock->sql()]);
    }
}
