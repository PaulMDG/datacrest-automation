<?php

namespace Datacrest\Automation\Modules\AutoCourse\Publish;

use Closure;
use CodeIgniter\Database\BaseConnection;
use DateTimeZone;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Google\DriveGateway;
use Datacrest\Automation\Foundation\Google\GoogleException;
use Datacrest\Automation\Foundation\Google\SheetGateway;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Foundation\Jobs\PermanentJobException;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Notify\Notifier;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle;
use Datacrest\Automation\Modules\AutoCourse\Content\CourseContent;
use Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;
use Datacrest\Automation\Modules\AutoCourse\Recommend\TransitionException;
use Throwable;
use Datacrest\Automation\Foundation\Support\Tx;

/**
 * Milestone 4: approved course → .docx → Drive folder the existing importer scans → importer posts it (autoPost) →
 * the import sheet row says "Added" → publication + schedule checks → Published.
 *
 * The existing importer stays the ONLY thing that writes courses, dates, meta text and FAQ jobs. AUTO_COURSE
 * uploads one file per course, reads the sheet (never writes it), checks the result, and alerts on problems.
 * Destinations (upload mode, folder, sheet) come only from trusted configuration (.env / Config\CourseImport).
 */
class PublishService
{
    public const MODULE     = 'AUTO_COURSE';
    public const JOB_UPLOAD = 'auto_course.upload';
    public const DOCX_MIME  = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    public const TAG        = 'datacrest_upload';

    /** Checks that must pass for "Published"; the others are shown as warnings. */
    public const CRITICAL = ['course', 'title', 'area', 'duration', 'content', 'schedule'];

    /**
     * @param Closure(string): array{status: int, body: string} $httpGet page fetch for the live-page check
     * @param Closure(int, string, int): int                   $scheduler creates dates for (courseId, slug, days) with the site's own rules
     */
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly string $timezone,
        private readonly string $baseURL,
        private readonly string $uploadMode,
        private readonly string $folderId,
        private readonly SettingsRepository $settings,
        private readonly ModuleGate $gate,
        private readonly JobQueue $queue,
        private readonly GenerationService $gens,
        private readonly ImporterBridge $importer,
        private readonly ParserRoundTrip $roundTrip,
        private readonly ?DriveGateway $drive,
        private readonly ?SheetGateway $sheets,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly Closure $httpGet,
        private readonly Closure $scheduler,
    ) {
    }

    // ------------------------------------------------------------------ readiness

    /** @return list<string> reasons uploads cannot happen right now (empty = ready) */
    public function readiness(): array
    {
        $p = [];
        if (! (bool) $this->settings->get('auto_course.publishing.enabled', false)) {
            $p[] = 'Publishing is switched off (setting auto_course.publishing.enabled).';
        }
        if (! in_array($this->uploadMode, ['service_account', 'oauth_owner'], true)) {
            $p[] = 'No upload method is configured (automation.googleUploadMode = service_account or oauth_owner).';
        }
        if ($this->folderId === '') {
            $p[] = 'No "AI generated courses" folder is configured (automation.generatedFolderId).';
        }
        if (! $this->importer->available()) {
            $p[] = 'The site importer (App\Libraries\CourseImporter) is not installed here.';
        } elseif ($this->folderId !== '' && ! $this->importer->scans($this->folderId)) {
            $p[] = 'The importer does not scan the configured folder yet (add it to Config\CourseImport::$extraFolderIds).';
        }
        if ($this->importer->spreadsheetId === '') {
            $p[] = 'The import sheet is not configured (Config\CourseImport::$spreadsheetId).';
        }
        if ($this->drive === null) {
            $p[] = 'Google Drive access is not available (key file / owner sign-in missing).';
        }
        if (! $this->roundTrip->available()) {
            $p[] = 'The site Word parser (App\Libraries\CourseDocParser) is not available.';
        }

        return $p;
    }

    /**
     * Content and importer checks for one course (run before queueing and again just before uploading).
     *
     * @return array{problems: list<string>, docx: string, area: string, html: string, content: ?CourseContent, version: int, hash: string}
     */
    public function preflight(array $gen): array
    {
        $out = ['problems' => [], 'docx' => '', 'area' => '', 'html' => '', 'content' => null, 'version' => (int) $gen['current_version'], 'hash' => ''];
        $val = $this->gens->latestValidation((int) $gen['id']);
        $styleOnly = $val && $this->gens->asIs()
            && GenerationService::onlyStyleFails(json_decode((string) $val['mandatory'], true) ?: []); // "publish as generated"
        if (! $val || (int) $val['version_no'] !== (int) $gen['current_version'] || ! (int) $val['mandatory_ok'] && ! $styleOnly) {
            $out['problems'][] = 'The approved version has not passed every blocking check.';
        }
        $content = $this->gens->content((int) $gen['id']);
        if ($content === null) {
            $out['problems'][] = 'No content saved.';

            return $out;
        }
        $out['content'] = $content;
        $out['hash']    = $content->hash();
        if (! $this->importer->available()) {
            $out['problems'][] = 'The site importer is not available.';

            return $out;
        }
        foreach ($this->importer->titleProblems($gen['title'], (int) $gen['duration']) as $t) {
            $out['problems'][] = 'Importer rule: ' . $t . '.';
        }
        if ($id = $this->importer->existingCourse($gen['title'])) {
            $out['problems'][] = "Course ID {$id} already has this title on the website.";
        }
        $areas = $this->importer->areas();
        $area  = $areas[(int) $gen['area_id']] ?? null;
        if ($area === null) {
            $out['problems'][] = 'The training area no longer exists.';

            return $out;
        }
        $out['area'] = $area;
        $style       = ContentStyle::fromSettings($this->settings);
        $docx        = ParserRoundTrip::uploadDocx($content, $style, $area);
        $rt          = $this->roundTrip->inspect($docx, $content, $style, trim((string) preg_replace('/\s+/u', ' ', $area)));
        foreach ($rt['problems'] as $p) {
            $out['problems'][] = 'Word file check: ' . $p . '.';
        }
        if ($rt['ok'] && $this->importer->matchArea($rt['area']) !== $area) {
            $out['problems'][] = 'The importer would not file this course under "' . $area . '".';
        }
        $out['docx'] = $docx;
        $out['html'] = $rt['html'];

        return $out;
    }

    public function fileName(array $gen): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($gen['title'])), '-');

        // The whole title (Drive allows long names; the file is tracked by its ID, not its name). Only an extreme title
        // is shortened, and then at a word boundary, never mid-word ("…-training-cours" before 1 Dec 2026).
        if (strlen($slug) > 180) {
            $cut  = substr($slug, 0, 181);
            $slug = rtrim(substr($cut, 0, (int) strrpos($cut, '-') ?: 180), '-');
        }

        return 'AC-' . $this->brandCode . '-' . $gen['id'] . '-' . $slug . '.docx';
    }

    // ------------------------------------------------------------------ sending

    /** Staff "Send to website" (also used for a retry after a failed upload). */
    public function send(int $genId, Actor $actor): array
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.publish');

        return $this->queueUpload($genId, $actor, false);
    }

    /**
     * Called right after content approval. Sends automatically only when publishing is on and the mode asks for it:
     * controlled_auto always, review only with auto_course.publishing.auto_send. Failures are recorded, never thrown.
     */
    public function afterApproval(int $genId, bool $automatic): void
    {
        $gen = $this->gens->find($genId);
        if (! $gen || $gen['status'] !== 'content_approved' || ! (bool) $this->settings->get('auto_course.publishing.enabled', false)) {
            return;
        }
        $mode = (string) ($gen['publishing_mode'] ?: $this->settings->get('auto_course.publishing_mode', 'review'));
        $auto = $mode === 'controlled_auto' || (bool) $this->settings->get('auto_course.publishing.as_is', false)
            || ($mode === 'review' && (bool) $this->settings->get('auto_course.publishing.auto_send', false));
        if (! $auto) {
            return;
        }
        try {
            $this->queueUpload($genId, Actor::system(), true);
        } catch (Throwable $e) {
            $msg = Util::safeError($e, 400);
            $this->db->table('course_generations')->where('id', $genId)->update(['last_error' => 'Not sent automatically: ' . $msg]);
            $this->notify('publish_blocked', "Course #{$genId} was approved but not sent", "\"{$gen['title']}\" was approved but could not be sent to the website automatically:\n{$msg}");
        }
    }

    private function queueUpload(int $genId, Actor $actor, bool $automatic): array
    {
        $this->gate->assert(self::MODULE);
        if ($problems = $this->readiness()) {
            throw new TransitionException(implode(' ', $problems));
        }
        $gen = $this->gens->find($genId) ?? throw new TransitionException("Course #{$genId} not found.");
        if (! in_array($gen['status'], ['content_approved', 'upload_failed'], true)) {
            throw new TransitionException(sprintf('Course #%d is "%s"; it cannot be sent now.', $genId, GenerationService::LABELS[$gen['status']] ?? $gen['status']));
        }
        if (($gen['publishing_mode'] ?? '') === 'manual' && $automatic) {
            throw new TransitionException('Manual publishing mode: download the Word file instead.');
        }
        $pre = $this->preflight($gen);
        if ($pre['problems']) {
            throw new TransitionException('Not sent: ' . implode(' ', $pre['problems']));
        }
        $action = $gen['status'] === 'upload_failed' ? 'retry_upload' : 'send';

        return $this->gens->move($genId, $action, $actor, $automatic ? 'Sent automatically after approval' : null, ['last_error' => null],
            function (array $row) use ($pre, $actor): void {
                $attempt = 1 + (int) ($this->db->query('SELECT MAX(attempt_no) AS n FROM course_publications WHERE generation_id = ?', [$row['id']])->getRow()->n ?? 0);
                $now     = $this->clock->sql();
                $this->db->table('course_publications')->insert(['generation_id' => $row['id'], 'brand_code' => $this->brandCode, 'attempt_no' => $attempt,
                    'state' => 'uploading', 'upload_mode' => $this->uploadMode, 'folder_id' => $this->folderId, 'version_no' => $pre['version'],
                    'content_hash' => $pre['hash'], 'sent_by' => $actor->userId, 'created_at' => $now, 'updated_at' => $now]);
                $pubId = (int) $this->db->insertID();
                $this->queue->enqueue(self::MODULE, self::JOB_UPLOAD, ['publication_id' => $pubId, 'generation_id' => (int) $row['id']],
                    ['idempotency_key' => 'upload:' . $row['gen_uid'] . ':' . $attempt, 'created_by' => $actor->userId, 'correlation_id' => $row['gen_uid']]);
            });
    }

    /** The auto_course.upload job. Idempotent: a retry finds the file it already uploaded by its tag. */
    public function runUpload(Job $job): array
    {
        $pub = $this->publication((int) ($job->payload['publication_id'] ?? 0)) ?? throw new PermanentJobException('Publication not found.');
        $gen = $this->gens->find((int) $pub['generation_id']) ?? throw new PermanentJobException('Course not found.');
        if ($gen['status'] !== 'uploading' || $pub['state'] !== 'uploading') {
            return ['publication_id' => (int) $pub['id'], 'note' => 'already ' . $gen['status']];
        }
        $this->gate->assert(self::MODULE);

        try {
            if ($problems = $this->readiness()) {
                throw new PermanentJobException(implode(' ', $problems));
            }
            $pre = $this->preflight($gen);
            if ($pre['hash'] !== $pub['content_hash'] || $pre['version'] !== (int) $pub['version_no']) {
                throw new PermanentJobException('The content changed after it was sent; send it again.');
            }
            // A retry first looks for the file an earlier try already uploaded (the importer may even have posted it
            // since, which would make the duplicate check below fail for our own course).
            $tag  = $gen['gen_uid'] . '.' . $pub['attempt_no'];
            $file = $this->drive->findTagged($pub['folder_id'], self::TAG, $tag);
            if ($file === null && $pre['problems']) {
                throw new PermanentJobException(implode(' ', $pre['problems']));
            }
            if ($file === null) {
                $file = $this->drive->upload($pub['folder_id'], $this->fileName($gen), self::DOCX_MIME, $pre['docx'],
                    [self::TAG => $tag, 'datacrest_brand' => $this->brandCode, 'datacrest_generation' => (string) $gen['id']]);
            }
            if ($file['md5Checksum'] !== null && $file['md5Checksum'] !== md5($pre['docx'])) {
                // a stale copy (e.g. different bytes from an earlier try): replace it
                $this->drive->trash($file['id']);

                throw new GoogleException('The uploaded file did not match; it was removed and will be uploaded again.', 0, true);
            }
            $now = $this->clock->sql();
            $this->gens->move((int) $gen['id'], 'uploaded', Actor::system(), 'Uploaded as ' . $file['name'], ['drive_file_id' => $file['id']],
                function () use ($pub, $file, $pre, $now): void {
                    $this->db->table('course_publications')->where('id', $pub['id'])->update(['state' => 'awaiting_import', 'file_id' => $file['id'],
                        'file_name' => $file['name'], 'file_md5' => md5($pre['docx']), 'file_bytes' => strlen($pre['docx']), 'uploaded_at' => $now,
                        'last_error' => null, 'updated_at' => $now]);
                });
        } catch (Throwable $e) {
            $permanent = $e instanceof PermanentJobException || ($e instanceof GoogleException && ! $e->retryable) || $e instanceof TransitionException;
            if ($permanent || $job->attempt >= $job->maxAttempts) {
                $this->failUpload($pub, $gen, Util::safeError($e, 500));
                if (! $e instanceof PermanentJobException) {
                    throw new PermanentJobException(Util::safeError($e, 500), 0, $e);
                }
            }

            throw $e;
        }

        $this->audit->log(Actor::system(), 'publication.uploaded', 'generation', (int) $gen['id'], null, ['file_id' => $file['id'], 'mode' => $this->drive->mode()]);

        return ['publication_id' => (int) $pub['id'], 'file_id' => $file['id'], 'file' => $file['name']];
    }

    private function failUpload(array $pub, array $gen, string $msg): void
    {
        $now = $this->clock->sql();
        try {
            $this->gens->move((int) $gen['id'], 'upload_fail', Actor::system(), $msg, ['last_error' => $msg], function () use ($pub, $msg, $now): void {
                $this->db->table('course_publications')->where('id', $pub['id'])->update(['state' => 'upload_failed', 'last_error' => $msg, 'updated_at' => $now]);
            });
        } catch (TransitionException) {
            return;
        }
        $this->notify('upload_failed', "Course #{$gen['id']} could not be uploaded", "\"{$gen['title']}\" could not be sent to the website. Nothing was posted.\n{$msg}");
    }

    // ------------------------------------------------------------------ withdraw

    /** Takes an uploaded course back before the importer has posted it (moves our own file to the bin). */
    public function withdraw(int $genId, Actor $actor, ?string $note = null): array
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.publish');
        $gen = $this->gens->find($genId) ?? throw new TransitionException("Course #{$genId} not found.");
        $pub = $this->currentPublication($genId);
        if (! in_array($gen['status'], GenerationService::PUBLISH_ACTIONS['withdraw'], true) || $pub === null) {
            throw new TransitionException('Only a course that has not been posted yet can be withdrawn.');
        }
        if ($pub['file_id']) {
            $row = $this->sheetRows()['byFile'][$pub['file_id']] ?? null;
            if ($row !== null && $this->importer->interpret($row)['state'] === 'added') {
                throw new TransitionException('The importer has already posted this course (Course ID ' . (int) $row['courseId'] . '); it can no longer be withdrawn here.');
            }
            if ($this->drive === null) {
                throw new TransitionException('Google Drive access is not available, so the file cannot be removed.');
            }
            $file = $this->drive->file($pub['file_id']);
            if ($file !== null && ! $file['trashed']) {
                if (($file['appProperties'][self::TAG] ?? '') !== $gen['gen_uid'] . '.' . $pub['attempt_no']) {
                    throw new TransitionException('The Drive file is not the one this system uploaded; it was left alone.');
                }
                $this->drive->trash($pub['file_id']);
            }
        }
        $now = $this->clock->sql();

        return $this->gens->move($genId, 'withdraw', $actor, $note ?: 'Withdrawn before import', ['drive_file_id' => null],
            function () use ($pub, $actor, $now): void {
                $this->db->table('course_publications')->where('id', $pub['id'])->update(['state' => 'withdrawn', 'withdrawn_at' => $now,
                    'withdrawn_by' => $actor->userId, 'updated_at' => $now]);
            });
    }

    // ------------------------------------------------------------------ monitoring

    /**
     * Reads the import sheet once and moves every course waiting for the importer forward. Also re-checks courses
     * published with problems (e.g. dates the nightly schedule job has since created). Safe to run often.
     *
     * @return array{checked: int, published: int, problems: int, waiting: int, notes: list<string>}
     */
    public function monitor(): array
    {
        $sum = ['checked' => 0, 'published' => 0, 'problems' => 0, 'waiting' => 0, 'notes' => []];
        $lock = 'dc_pubmon_' . $this->brandCode;
        if ((int) ($this->db->query('SELECT GET_LOCK(?, 0) AS l', [$lock])->getRow()->l ?? 0) !== 1) {
            $sum['notes'][] = 'Another monitor run is in progress.';

            return $sum;
        }
        try {
            $pending = $this->db->table('course_publications')->where('brand_code', $this->brandCode)
                ->whereIn('state', ['awaiting_import', 'import_problem', 'publish_problem'])->orderBy('id')->get()->getResultArray();
            $recentWithdrawn = $this->db->table('course_publications')->where(['brand_code' => $this->brandCode, 'state' => 'withdrawn',
                'withdrawn_at >=' => $this->clock->now()->modify('-3 hours')->format('Y-m-d H:i:s')])->where('problem_notified IS NULL')->get()->getResultArray();
            if (! $pending && ! $recentWithdrawn) {
                return $sum;
            }
            $sheet = $this->sheetRows();
            if ($sheet['error'] !== null) {
                $sum['notes'][] = $sheet['error'];
            }
            foreach ($pending as $pub) {
                $sum['checked']++;
                $r = $this->checkOne($pub, $sheet);
                $sum[$r]++;
            }
            foreach ($recentWithdrawn as $pub) {
                $row = $sheet['byFile'][$pub['file_id']] ?? null;
                if ($row !== null && $this->importer->interpret($row)['state'] === 'added') {
                    $this->db->table('course_publications')->where('id', $pub['id'])->update(['problem_notified' => 'posted_after_withdraw']);
                    $this->notify('withdraw_late', "Withdrawn course #{$pub['generation_id']} was posted anyway",
                        'The importer posted it as Course ID ' . (int) $row['courseId'] . ' before the withdrawal reached Drive. Review that course on the website.');
                }
            }
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }

        return $sum;
    }

    /** @return 'published'|'problems'|'waiting' */
    private function checkOne(array $pub, array $sheet): string
    {
        $gen = $this->gens->find((int) $pub['generation_id']);
        $now = $this->clock->sql();
        if (! $gen) {
            return 'problems';
        }
        if ($pub['state'] === 'publish_problem') {
            return $this->verify($pub, $gen, (int) $pub['course_id']) ? 'published' : 'problems';
        }
        $row = $sheet['byFile'][$pub['file_id']] ?? null;
        if ($row === null && $sheet['error'] !== null) {
            // Sheet unreadable: fall back to the website itself (exact title posted after our upload).
            $hit = $this->db->table('courses')->select('courseID')->where('courseName', $gen['title'])->get()->getRow();
            if ($hit && ! $this->courseLinkedElsewhere((int) $hit->courseID, (int) $gen['id'])) {
                return $this->verify($pub, $gen, (int) $hit->courseID) ? 'published' : 'problems';
            }
        }
        if ($row === null) {
            $this->db->table('course_publications')->where('id', $pub['id'])->update(['last_checked_at' => $now, 'updated_at' => $now]);
            $stall = max(15, (int) $this->settings->get('auto_course.publishing.stall_minutes', 90));
            if ($sheet['error'] === null && $pub['uploaded_at'] && ! $pub['stall_notified_at']
                && strtotime($pub['uploaded_at'] . ' UTC') < $this->clock->now()->getTimestamp() - $stall * 60) {
                $this->db->table('course_publications')->where('id', $pub['id'])->update(['stall_notified_at' => $now]);
                $this->notify('import_stalled', "Course #{$gen['id']} not picked up by the importer",
                    "\"{$gen['title']}\" was uploaded {$stall}+ minutes ago but is not in the import sheet yet. Check that courseimport:run is running and that it scans the AI folder.");
            }

            return 'waiting';
        }

        $what = $this->importer->interpret($row);
        $this->db->table('course_publications')->where('id', $pub['id'])->update(['sheet_status' => mb_substr($row['status'], 0, 64),
            'sheet_notes' => $row['notes'] !== '' ? $row['notes'] : null, 'sheet_seen_at' => $pub['sheet_seen_at'] ?? $now, 'last_checked_at' => $now, 'updated_at' => $now]);

        if ($what['state'] === 'added') {
            if ($this->courseLinkedElsewhere((int) $row['courseId'], (int) $gen['id'])) {
                return $this->importProblem($pub, $gen, 'The sheet links this file to Course ID ' . (int) $row['courseId'] . ', which belongs to another generated course.');
            }

            return $this->verify($pub, $gen, (int) $row['courseId']) ? 'published' : 'problems';
        }
        if ($what['state'] === 'problem') {
            return $this->importProblem($pub, $gen, 'Import sheet: ' . $what['label']);
        }
        if ($gen['status'] === 'import_problem') {
            $this->gens->move((int) $gen['id'], 'import_resumed', Actor::system(), 'Import sheet: ' . $what['label']);
            $this->db->table('course_publications')->where('id', $pub['id'])->update(['state' => 'awaiting_import', 'problem_notified' => null]);
        }
        if ($what['state'] === 'needs_tick' && $pub['problem_notified'] !== 'needs_tick') {
            $this->db->table('course_publications')->where('id', $pub['id'])->update(['problem_notified' => 'needs_tick']);
            $this->notify('import_needs_tick', "Course #{$gen['id']} is waiting in the import sheet", "\"{$gen['title']}\": the import sheet is in approval mode. Tick Approve on its row to post it.");
        }

        return 'waiting';
    }

    private function importProblem(array $pub, array $gen, string $msg): string
    {
        $key = substr(sha1($msg), 0, 40);
        if ($gen['status'] === 'awaiting_import') {
            $this->gens->move((int) $gen['id'], 'import_problem', Actor::system(), $msg, ['last_error' => $msg]);
        }
        $this->db->table('course_publications')->where('id', $pub['id'])->update(['state' => 'import_problem', 'last_error' => $msg, 'problem_notified' => $key]);
        if ($pub['problem_notified'] !== $key) {
            $this->notify('import_problem', "Course #{$gen['id']}: import problem", "\"{$gen['title']}\"\n{$msg}");
        }

        return 'problems';
    }

    private function courseLinkedElsewhere(int $courseId, int $genId): bool
    {
        return $this->db->table('course_generations')->where(['brand_code' => $this->brandCode, 'course_id' => $courseId, 'id !=' => $genId])->countAllResults() > 0;
    }

    /**
     * Reads the import sheet (read-only) after checking its layout is still the importer's.
     *
     * @return array{error: ?string, byFile: array<string, array<string, string>>}
     */
    public function sheetRows(): array
    {
        if ($this->sheets === null || $this->importer->spreadsheetId === '' || ! $this->importer->available()) {
            return ['error' => 'The import sheet cannot be read here (no robot key or sheet configured).', 'byFile' => []];
        }
        try {
            $parsed = $this->importer->parseSheet($this->sheets->values($this->importer->spreadsheetId, $this->importer->sheetRange()));
        } catch (Throwable $e) {
            return ['error' => 'The import sheet could not be read: ' . Util::safeError($e, 200), 'byFile' => []];
        }
        if (! $parsed['ok']) {
            return ['error' => $parsed['error'], 'byFile' => []];
        }
        $by = [];
        foreach ($parsed['rows'] as $r) {
            $fileId = (string) strstr($r['key'], '#', true);
            if ($fileId !== '' && (! isset($by[$fileId]) || $r['status'] !== '')) {
                $by[$fileId] = $r;
            }
        }

        return ['error' => null, 'byFile' => $by];
    }

    // ------------------------------------------------------------------ verification

    /**
     * Publication + schedule checks for the course the importer created. Read-only on the site's tables.
     * Returns true when every critical check passes (status Published), false otherwise (Published – needs attention).
     */
    public function verify(array $pub, array $gen, int $courseId, bool $fetchPage = true): bool
    {
        $checks = $this->runChecks($pub, $gen, $courseId, $fetchPage);
        $ok     = ! array_filter($checks, static fn ($c) => ! $c['ok'] && in_array($c['key'], self::CRITICAL, true));
        $course = $this->db->table('courses')->select('slug')->where('courseID', $courseId)->get()->getRowArray();
        $slug   = (string) ($course['slug'] ?? '');
        $url    = $slug !== '' ? $this->courseUrl($slug) : null;
        $now    = $this->clock->sql();
        $dates  = (int) (array_values(array_filter($checks, static fn ($c) => $c['key'] === 'schedule'))[0]['value'] ?? 0);
        $fields = ['course_id' => $courseId, 'published_url' => $url];
        $alreadyLinked = (int) ($gen['course_id'] ?? 0) === $courseId;
        $state  = $ok ? 'published' : 'publish_problem';

        $upd = function () use ($pub, $courseId, $slug, $url, $checks, $ok, $dates, $now, $state): void {
            $this->db->table('course_publications')->where('id', $pub['id'])->update(['state' => $state, 'course_id' => $courseId, 'course_slug' => $slug ?: null,
                'published_url' => $url, 'checks' => json_encode($checks, JSON_UNESCAPED_UNICODE), 'checks_ok' => $ok ? 1 : 0, 'schedule_dates' => $dates,
                'verified_at' => $now, 'published_at' => $pub['published_at'] ?? $now, 'last_checked_at' => $now, 'updated_at' => $now]
                + ($ok ? ['last_error' => null] : []));
        };
        $failed = implode('; ', array_map(static fn ($c) => $c['label'] . ': ' . $c['detail'], array_filter($checks, static fn ($c) => ! $c['ok'] && in_array($c['key'], self::CRITICAL, true))));
        $target = $ok ? 'published' : 'publish_problem';
        if ($gen['status'] === $target) {
            Tx::begin($this->db);
            try {
                $upd();
                if (! $alreadyLinked) {
                    $this->db->table('course_generations')->where('id', $gen['id'])->update($fields);
                }
                Tx::commit($this->db);
            } catch (Throwable $e) {
                Tx::rollback($this->db);

                throw $e;
            }
        } else {
            $this->gens->move((int) $gen['id'], $ok ? 'published' : 'publish_problem', Actor::system(),
                $ok ? 'Live as Course ID ' . $courseId : 'Posted as Course ID ' . $courseId . ', but: ' . $failed, $fields + ['last_error' => $ok ? null : $failed], $upd);
        }
        if ($ok) {
            $this->gens->markRecommendationPublished($gen['recommendation_id'] ? (int) $gen['recommendation_id'] : null);
        } elseif ($pub['problem_notified'] !== 'verify:' . substr(sha1($failed), 0, 30)) {
            $this->db->table('course_publications')->where('id', $pub['id'])->update(['problem_notified' => 'verify:' . substr(sha1($failed), 0, 30)]);
            $this->notify('publish_problem', "Course #{$gen['id']} posted with problems", "\"{$gen['title']}\" is Course ID {$courseId} on the website, but:\n{$failed}");
        }

        return $ok;
    }

    /** @return list<array{key: string, label: string, ok: bool, detail: string, value?: mixed}> */
    public function runChecks(array $pub, array $gen, int $courseId, bool $fetchPage = true): array
    {
        $c   = $this->db->table('courses')->where('courseID', $courseId)->get()->getRowArray();
        $out = [];
        $add = static function (string $key, string $label, bool $ok, string $detail, mixed $value = null) use (&$out): void {
            $out[] = ['key' => $key, 'label' => $label, 'ok' => $ok, 'detail' => $detail] + ($value !== null ? ['value' => $value] : []);
        };
        if (! $c) {
            $add('course', 'Course exists', false, "Course ID {$courseId} is not in the courses table.");

            return $out;
        }
        $add('course', 'Course exists', true, "Course ID {$courseId}");
        $add('title', 'Title', html_entity_decode((string) $c['courseName'], ENT_QUOTES | ENT_HTML5, 'UTF-8') === $gen['title'],
            'Website: "' . mb_substr((string) $c['courseName'], 0, 120) . '"');
        $areas = $this->importer->areas();
        $add('area', 'Training area', (int) $c['facultyID'] === (int) $gen['area_id'], 'Website: ' . ($areas[(int) $c['facultyID']] ?? '#' . $c['facultyID']));
        $add('duration', 'Duration', (int) $c['duration'] === (int) $gen['duration'], 'Website: ' . (int) $c['duration'] . ' days');

        $content = $this->gens->content((int) $gen['id'], (int) $pub['version_no']);
        $areaName = $areas[(int) $gen['area_id']] ?? '';
        if ($content !== null && $areaName !== '') {
            $style = ContentStyle::fromSettings($this->settings);
            $rt    = $this->roundTrip->inspect(ParserRoundTrip::uploadDocx($content, $style, $areaName), $content, $style, null);
            $norm  = static fn (string $h): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $same  = $rt['html'] !== '' && $norm((string) $c['introText']) === $norm($rt['html']);
            $add('content', 'Course text', $same, $same ? 'Matches the approved version ' . $pub['version_no'] : 'The text on the website differs from the approved version.');
        } else {
            $add('content', 'Course text', false, 'The approved version could not be loaded.');
        }

        $today = $this->clock->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d');
        $dates = $this->db->table('courseschedules')->where(['courseID' => $courseId, 'startDate >=' => $today])->countAllResults();
        $min   = max(1, (int) $this->settings->get('auto_course.publishing.min_dates', 1));
        $add('schedule', 'Upcoming dates', $dates >= $min, $dates . ' upcoming date(s)', $dates);

        $fee = $this->importer->courseFee((int) $gen['duration']);
        $add('fee', 'Standard fee', $fee === null || (int) $c['feeUsd'] === $fee, 'Website: ' . (int) $c['feeUsd'] . ($fee !== null ? " (standard {$fee})" : '') . ' — fees are never changed by this system');
        $add('meta', 'Meta description', trim((string) ($c['meta_desc'] ?? '')) !== '', trim((string) ($c['meta_desc'] ?? '')) !== '' ? 'Written by the importer' : 'Empty');
        if ($this->db->tableExists('ai_faq_queue')) {
            $faq = $this->db->table('ai_faq_queue')->where('courseID', $courseId)->countAllResults();
            $add('faq', 'FAQ job', $faq > 0, $faq > 0 ? 'Queued by the importer' : 'No FAQ job found');
        }
        if (! $fetchPage) {
            // Staff buttons do not wait for the page load; the monitor (cron) refreshes it.
            foreach (json_decode((string) ($pub['checks'] ?? ''), true) ?: [] as $old) {
                if ($old['key'] === 'page') {
                    $out[] = ['detail' => $old['detail'] . ' (last background check)'] + $old;
                }
            }
        } elseif ((bool) $this->settings->get('auto_course.publishing.verify_page', true) && ($c['slug'] ?? '') !== '') {
            $url = $this->courseUrl((string) $c['slug']);
            try {
                $r  = ($this->httpGet)($url);
                $ok = $r['status'] === 200 && (str_contains($r['body'], htmlspecialchars($gen['title'], ENT_QUOTES)) || str_contains($r['body'], $gen['title']));
                $add('page', 'Course page', $ok, $ok ? 'Loads and shows the title' : 'HTTP ' . $r['status'] . ($r['status'] === 200 ? ' but the title was not found' : ''));
            } catch (Throwable $e) {
                $add('page', 'Course page', false, 'Could not load: ' . Util::safeError($e, 120));
            }
        }

        return $out;
    }

    /** Schedule recovery: create dates with the site's own scheduler, only when the course has none upcoming. */
    public function createDates(int $genId, Actor $actor): int
    {
        $this->gate->assert(self::MODULE, $actor->userId, 'auto_course.publish');
        $gen = $this->gens->find($genId) ?? throw new TransitionException("Course #{$genId} not found.");
        $pub = $this->currentPublication($genId);
        if (! $pub || ! $pub['course_id'] || ! in_array($gen['status'], ['published', 'publish_problem'], true)) {
            throw new TransitionException('Dates can only be created for a course the importer has posted.');
        }
        $courseId = (int) $pub['course_id'];
        $today    = $this->clock->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d');
        if ($this->db->table('courseschedules')->where(['courseID' => $courseId, 'startDate >=' => $today])->countAllResults() > 0) {
            throw new TransitionException('This course already has upcoming dates; nothing was changed.');
        }
        $c     = $this->db->table('courses')->select('slug, duration')->where('courseID', $courseId)->get()->getRowArray() ?? throw new TransitionException('Course not found.');
        $added = (int) ($this->scheduler)($courseId, (string) $c['slug'], (int) $c['duration']);
        $this->audit->log($actor, 'publication.dates_created', 'generation', $genId, null, ['course_id' => $courseId, 'dates' => $added]);
        $this->verify($this->currentPublication($genId), $this->gens->find($genId), $courseId, false);

        return $added;
    }

    /** Re-runs the checks now (button: $fetchPage false; CLI: true). */
    public function recheck(int $genId, bool $fetchPage = true): bool
    {
        $pub = $this->currentPublication($genId);
        $gen = $this->gens->find($genId);
        if (! $pub || ! $gen) {
            return false;
        }
        if ($pub['course_id']) {
            return $this->verify($pub, $gen, (int) $pub['course_id'], $fetchPage);
        }
        $this->checkOne($pub, $this->sheetRows());

        return $this->gens->find($genId)['status'] === 'published';
    }

    // ------------------------------------------------------------------ reads

    public function publication(int $id): ?array
    {
        return $this->db->table('course_publications')->where(['id' => $id, 'brand_code' => $this->brandCode])->get()->getRowArray() ?: null;
    }

    public function currentPublication(int $genId): ?array
    {
        return $this->db->table('course_publications')->where('generation_id', $genId)->orderBy('attempt_no', 'DESC')->limit(1)->get()->getRowArray() ?: null;
    }

    /** @return list<array> */
    public function publications(int $genId): array
    {
        return $this->db->table('course_publications')->where('generation_id', $genId)->orderBy('attempt_no', 'DESC')->get()->getResultArray();
    }

    /** The exact Word file that would be (or was) uploaded, for staff to download. */
    public function docx(int $genId): ?array
    {
        $gen = $this->gens->find($genId);
        if (! $gen || (int) $gen['current_version'] === 0) {
            return null;
        }
        $content = $this->gens->content($genId);
        $area    = $this->importer->areas()[(int) $gen['area_id']] ?? '';
        if ($content === null || $area === '') {
            return null;
        }

        return ['name' => $this->fileName($gen), 'bytes' => ParserRoundTrip::uploadDocx($content, ContentStyle::fromSettings($this->settings), $area)];
    }

    public function courseUrl(string $slug): string
    {
        return rtrim($this->baseURL, '/') . '/ke/course/' . rawurlencode($slug);
    }

    public function folderId(): string
    {
        return $this->folderId;
    }

    public function uploadMode(): string
    {
        return $this->uploadMode;
    }

    public function drive(): ?DriveGateway
    {
        return $this->drive;
    }

    public function importer(): ImporterBridge
    {
        return $this->importer;
    }

    private function notify(string $type, string $subject, string $text): void
    {
        try {
            $this->notifier->notify('auto_course.' . $type, $subject, $text);
        } catch (Throwable) {
            // notifications never break publishing
        }
    }
}
