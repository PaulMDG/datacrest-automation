<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use Datacrest\Automation\Foundation\Google\GoogleException;
use Datacrest\Automation\Foundation\Modules\PermissionDeniedException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Publish\ImporterBridge;
use Datacrest\Automation\Modules\AutoCourse\Recommend\TransitionException;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use Datacrest\Automation\Tests\Support\CatalogueFixture;
use Datacrest\Automation\Tests\Support\ContentFactory;
use Datacrest\Automation\Tests\Support\FakeDrive;
use Datacrest\Automation\Tests\Support\FakeGoogleApi;
use Datacrest\Automation\Tests\Support\FakeSheet;

/**
 * Milestone 4 end to end, with Google mocked: upload → the REAL importer scan (site CourseImporter against a fake
 * Drive/Sheet) → simulated posting → sheet monitor → publication + schedule checks.
 */
final class PublishTest extends AutomationTestCase
{
    private const STG   = '/var/www/auto-stg/sfa/core/app/Libraries/';
    private const TITLE = 'Outcome Harvesting Training Course';
    private const MAIN  = 'MAINFOLDER';
    private const AI    = 'AIFOLDER';

    private AutoCourseServices $s;
    private FakeDrive $drive;
    private FakeSheet $sheet;
    private FakeGoogleApi $gapi;

    /** @var list<array{0: int, 1: string, 2: int}> */
    private array $scheduled = [];

    private int $pageStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GoogleApi', 'CourseDocParser', 'CourseImporter'] as $c) {
            if (! is_file(self::STG . $c . '.php')) {
                $this->markTestSkipped('staging importer not available');
            }
            require_once self::STG . $c . '.php'; // the sites' own importer code (read-only)
        }
        CatalogueFixture::create($this->db);
        $this->db->query('ALTER TABLE courses ADD feeUsd INT NOT NULL DEFAULT 0, ADD meta_desc TEXT NULL');
        $this->db->query('DROP TABLE IF EXISTS courseschedules');
        $this->db->query('CREATE TABLE courseschedules (scheduleID INT AUTO_INCREMENT PRIMARY KEY, courseID INT, startDate DATE)');
        $this->db->query('DROP TABLE IF EXISTS ai_faq_queue');
        $this->db->query('CREATE TABLE ai_faq_queue (courseID INT PRIMARY KEY)');

        $this->enableAll(5.0, 50.0);
        $this->c->permissions()->grant(1, 'auto_course.*', Actor::cli());
        $this->c->permissions()->grant(2, 'auto_course.view', Actor::cli());
        $this->c->settings()->set('auto_course.publishing.enabled', true, Actor::cli());
        $this->c->settings()->set('notify.recipients', ['ops@example.com'], Actor::cli());
        $this->c->config->googleUploadMode  = 'service_account';
        $this->c->config->generatedFolderId = self::AI;

        $this->drive = (new FakeDrive())->addFolder(self::MAIN, 'Course documents')->addFolder(self::AI, 'AI generated courses');
        $this->sheet = new FakeSheet();
        $this->sheet->grid[0] = array_merge(['Hold'], array_slice(array_values(\App\Libraries\CourseImporter::COLUMNS), 1));
        $this->gapi = new FakeGoogleApi($this->drive, $this->sheet);
        $this->s    = AutoCourseServices::for($this->c);
        $this->useFakes([self::MAIN, self::AI]);
        $this->s->index()->refresh(true);
    }

    protected function tearDown(): void
    {
        CatalogueFixture::drop($this->db);
        $this->db->query('DROP TABLE IF EXISTS courseschedules');
        $this->db->query('DROP TABLE IF EXISTS ai_faq_queue');
        parent::tearDown();
    }

    public function testFileNameKeepsTheWholeTitle(): void
    {
        $p     = $this->s->publisher();
        $title = 'International Trade Policy and Structural Economic Transformation Training Course';
        $this->assertSame('AC-SFA-3-international-trade-policy-and-structural-economic-transformation-training-course.docx',
            $p->fileName(['id' => 3, 'title' => $title]), 'not cut at 80 characters any more');
        $long = $p->fileName(['id' => 4, 'title' => str_repeat('Monitoring Evaluation Learning ', 12) . 'Training Course']);
        $this->assertLessThanOrEqual(strlen('AC-SFA-4-.docx') + 180, strlen($long));
        $this->assertMatchesRegularExpression('/-(monitoring|evaluation|learning)\.docx$/', $long, 'an extreme title is cut at a word boundary');
    }

    private function useFakes(array $scanned, bool $autoPost = true): void
    {
        $this->s->useFakes($this->drive, $this->sheet, new ImporterBridge($this->db, 'SHEET1', $scanned, $autoPost),
            function (string $url): array {
                $slug = rawurldecode(substr($url, strrpos($url, '/') + 1));
                $c    = $this->db->table('courses')->where('slug', $slug)->get()->getRowArray();

                return ['status' => $c ? $this->pageStatus : 404, 'body' => $c ? '<h1>' . htmlspecialchars($c['courseName']) . '</h1>' : ''];
            },
            function (int $courseId, string $slug, int $days): int {
                $this->scheduled[] = [$courseId, $slug, $days];
                $this->db->table('courseschedules')->insert(['courseID' => $courseId, 'startDate' => '2027-02-01']);

                return 1;
            });
    }

    /** Recommendation → generation → content approved (M2/M3 are tested elsewhere). */
    private function approvedCourse(string $title = self::TITLE, ?array $content = null): int
    {
        $this->clock->advance(61);
        $this->ai->willReturn(['recommendations' => [[
            'title' => $title, 'duration' => 5, 'level' => 'intermediate', 'target_audience' => 'M&E officers', 'industry' => 'NGOs',
            'concept' => 'Learn outcome harvesting.', 'outcomes' => ['a', 'b', 'c'], 'reason' => 'Gap.', 'gap' => 'None exists.',
            'ratings' => ['industry_relevance' => ['score' => 80, 'reason' => 'x'], 'professional_relevance' => ['score' => 80, 'reason' => 'x'], 'feasibility' => ['score' => 80, 'reason' => 'x']],
        ]]]);
        $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1], Actor::user(1));
        $this->c->worker()->run(5, 5);
        $rec = (int) $this->db->table('course_recommendations')->where('title', $title)->get()->getRow()->id;
        $this->s->recommendations()->decide([$rec], 'approve', Actor::user(1));
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->ai->willReturn($content ?? ContentFactory::valid($title), 3000, 5000)->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $id = (int) $this->db->table('course_generations')->where('recommendation_id', $rec)->get()->getRow()->id;
        if ($this->gen($id)['status'] === 'needs_review') {
            $this->s->generations()->approve($id, Actor::user(1), 'ok');
        }

        return $id;
    }

    private function gen(int $id): array
    {
        return $this->db->table('course_generations')->where('id', $id)->get()->getRowArray();
    }

    private function pub(int $id): array
    {
        return $this->s->publisher()->currentPublication($id);
    }

    /** The REAL site importer's scan step (lists our folders, parses the .docx, writes sheet rows). */
    private function importerScan(array $extra = [self::AI]): array
    {
        return (new \App\Libraries\CourseImporter($this->gapi, 'SHEET1', self::MAIN, true, $extra))->scan(CatalogueFixture::AREAS);
    }

    /** Simulates the importer's posting step for rows that post automatically (course + dates + FAQ job). */
    private function importerPost(bool $withDates = true): array
    {
        $C   = \App\Libraries\CourseImporter::class;
        $ids = [];
        foreach ($this->sheet->grid as $r => $row) {
            if ($r === 0 || ($row[1] ?? '') !== $C::ST_NEW_AUTO || ($row[0] ?? false) === true) {
                continue;
            }
            $fileId = strstr((string) $row[13], '#', true);
            $c      = (new \App\Libraries\CourseDocParser())->parse($this->drive->files[$fileId]['bytes'])['courses'][0];
            $this->db->table('courses')->insert(['facultyID' => array_search($row[4], CatalogueFixture::AREAS, true), 'courseName' => $c['title'],
                'slug' => $C::slug($c['title']), 'duration' => $c['days'], 'introText' => $c['html'], 'feeUsd' => 1500, 'meta_desc' => 'Meta.']);
            $id = (int) $this->db->insertID();
            if ($withDates) {
                $this->db->table('courseschedules')->insertBatch([['courseID' => $id, 'startDate' => '2027-01-11'], ['courseID' => $id, 'startDate' => '2027-03-08']]);
            }
            $this->db->table('ai_faq_queue')->insert(['courseID' => $id]);
            $this->sheet->grid[$r][1] = $C::ST_ADDED;
            $this->sheet->grid[$r][9] = (string) $id;
            $ids[]                    = $id;
        }

        return $ids;
    }

    // ---------------------------------------------------------------- the whole path

    public function testApprovedCourseIsUploadedImportedVerifiedAndPublished(): void
    {
        $id = $this->approvedCourse();
        $this->assertSame('content_approved', $this->gen($id)['status'], 'review mode without auto_send waits for "Send to website"');
        $this->assertSame([], $this->s->publisher()->readiness());

        $this->s->publisher()->send($id, Actor::user(1));
        $this->assertSame('uploading', $this->gen($id)['status']);
        $this->c->worker()->run(5, 5);

        $g = $this->gen($id);
        $this->assertSame('awaiting_import', $g['status'], (string) $g['last_error']);
        $file = $this->drive->files[$g['drive_file_id']];
        $this->assertSame(self::AI, $file['folder']);
        $this->assertSame("AC-SFA-{$id}-outcome-harvesting-training-course.docx", $file['name']);
        $parsed = (new \App\Libraries\CourseDocParser())->parse($file['bytes']);
        $this->assertSame('Monitoring and Evaluation Courses', $parsed['area'], 'area heading line for the importer');
        $this->assertSame(self::TITLE, $parsed['courses'][0]['title']);

        $m = $this->s->publisher()->monitor();
        $this->assertSame(['checked' => 1, 'published' => 0, 'problems' => 0, 'waiting' => 1], array_slice($m, 0, 4));

        $scan = $this->importerScan();
        $this->assertSame(1, $scan['new'], 'the real importer lists our file from the extra folder');
        $this->s->publisher()->monitor();
        $this->assertSame(\App\Libraries\CourseImporter::ST_NEW_AUTO, $this->pub($id)['sheet_status']);
        $this->assertSame('awaiting_import', $this->gen($id)['status']);

        [$courseId] = $this->importerPost();
        $m = $this->s->publisher()->monitor();
        $this->assertSame(1, $m['published']);
        $g   = $this->gen($id);
        $pub = $this->pub($id);
        $this->assertSame('published', $g['status'], (string) $g['last_error']);
        $this->assertSame($courseId, (int) $g['course_id']);
        $this->assertSame('https://skillsforafrica.org/ke/course/outcome-harvesting-training-course', $g['published_url']);
        $this->assertSame('1', (string) $pub['checks_ok']);
        $this->assertSame(2, (int) $pub['schedule_dates']);
        foreach (json_decode($pub['checks'], true) as $c) {
            $this->assertTrue($c['ok'], $c['label'] . ': ' . $c['detail']);
        }
        $this->seeInDatabase('course_recommendations', ['id' => $g['recommendation_id'], 'status' => 'published']);
        foreach (['CourseApproved', 'CourseUploaded', 'CoursePublished'] as $e) {
            $this->seeInDatabase('automation_event_outbox', ['event_type' => $e]);
        }
        $this->assertSame(0, $this->s->publisher()->monitor()['checked'], 'nothing left to watch');
    }

    /** The whole journey once, then the same course seen through the reports, audit log and event outbox. */
    public function testEndToEndFromRequestToPublishedShowsInReports(): void
    {
        $id = $this->approvedCourse();           // request → AI ideas → approve → write → review → approve content
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);           // upload
        $this->importerScan();                   // the real importer lists it
        [$courseId] = $this->importerPost();     // and posts it
        $this->assertSame(1, $this->s->publisher()->monitor()['published']);

        $in = $this->s->insights();
        $p  = $in->published(['from' => '2026-11-26', 'to' => '2026-11-26']);
        $this->assertSame(1, $p['total']);
        $this->assertSame($courseId, (int) $p['rows'][0]['course_id']);
        $c = $in->costs('2026-11-26', '2026-11-26');
        $this->assertSame(3, $c['totals']['calls'], 'recommend + generate + review');
        $this->assertSame(1, $c['published']);
        $this->assertGreaterThan(0, $c['per_course']);
        foreach (['decide', 'approved', 'writing', 'review', 'ready', 'sending', 'attention'] as $stage) {
            $this->assertSame(0, $in->pipeline()[$stage]['count'], $stage);
        }
        $this->assertSame(1, $in->pipeline()['published']['count']);
        $this->assertSame([], $in->overview()['actions']);

        $actions = array_column($in->audit([], 1, 200)['rows'], 'action');
        foreach (['recommendation.approve', 'generation.queued', 'generation.approve', 'generation.send', 'publication.uploaded', 'generation.published', 'recommendation.published'] as $a) {
            $this->assertContains($a, $actions);
        }
        $events = array_column($this->db->table('automation_event_outbox')->orderBy('id')->get()->getResultArray(), 'event_type');
        $order  = array_values(array_intersect($events, ['CourseRecommendationCreated', 'CourseGenerationRequested', 'CourseApproved', 'CourseUploaded', 'CoursePublished']));
        $this->assertSame(['CourseRecommendationCreated', 'CourseGenerationRequested', 'CourseApproved', 'CourseUploaded', 'CoursePublished'], array_values(array_unique($order)));
        $this->assertSame(0, $this->db->table('automation_jobs')->whereIn('status', ['queued', 'running', 'dead'])->countAllResults(), 'no job left behind');
    }

    public function testReadinessPermissionAndManualModeGuards(): void
    {
        $id = $this->approvedCourse();
        try {
            $this->s->publisher()->send($id, Actor::user(2));
            $this->fail('view-only user sent a course');
        } catch (PermissionDeniedException) {
        }

        $this->useFakes([self::MAIN]); // importer not scanning the AI folder
        $this->assertStringContainsString('does not scan', implode(' ', $this->s->publisher()->readiness()));
        $this->expectExceptionMessage('does not scan');
        $this->s->publisher()->send($id, Actor::user(1));
    }

    public function testPublishingSwitchedOffBlocksSending(): void
    {
        $id = $this->approvedCourse();
        $this->c->settings()->set('auto_course.publishing.enabled', false, Actor::cli());
        $this->expectException(TransitionException::class);
        $this->expectExceptionMessage('switched off');
        $this->s->publisher()->send($id, Actor::user(1));
    }

    public function testAutoSendAfterApprovalWhenConfigured(): void
    {
        $this->c->settings()->set('auto_course.publishing.auto_send', true, Actor::cli());
        $id = $this->approvedCourse();
        $this->assertSame('uploading', $this->gen($id)['status'], 'review mode + auto_send hands over on approval');
        $this->c->worker()->run(5, 5);
        $this->assertSame('awaiting_import', $this->gen($id)['status']);
    }

    public function testDuplicateOnTheSiteBlocksSendingAndApprovalStays(): void
    {
        $this->c->settings()->set('auto_course.publishing.auto_send', true, Actor::cli());
        $this->db->table('courses')->insert(['facultyID' => 20, 'courseName' => 'Different', 'slug' => 'different']); // unrelated
        $id = $this->approvedCourse();
        $this->assertSame('uploading', $this->gen($id)['status']);
        // someone adds the same title by hand before the upload job runs
        $this->db->table('courses')->insert(['facultyID' => 10, 'courseName' => self::TITLE, 'slug' => 'outcome-harvesting-training-course']);
        $this->c->worker()->run(5, 5);
        $g = $this->gen($id);
        $this->assertSame('upload_failed', $g['status']);
        $this->assertStringContainsString('already has this title', (string) $g['last_error']);
        $this->assertSame(0, $this->drive->uploads, 'nothing uploaded');
        $this->assertNotEmpty(array_filter($this->mails, static fn ($m) => str_contains($m['subject'], 'could not be uploaded')));
    }

    public function testUploadRetryNeverCreatesASecondFile(): void
    {
        $id = $this->approvedCourse();
        $this->drive->loseNextUploadResponse = true; // stored, but the reply was lost
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->assertSame('uploading', $this->gen($id)['status'], 'retryable: waits for the next try');
        $this->clock->advance(600);
        $this->c->worker()->run(5, 5);
        $this->assertSame('awaiting_import', $this->gen($id)['status']);
        $this->assertSame(1, $this->drive->uploads);
        $this->assertCount(1, array_filter($this->drive->files, static fn ($f) => ! $f['trashed']));
    }

    public function testPermanentUploadErrorThenRetryWithANewAttempt(): void
    {
        $id = $this->approvedCourse();
        $this->drive->folders[self::AI]['canAddChildren'] = false;
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $g = $this->gen($id);
        $this->assertSame('upload_failed', $g['status']);
        $this->assertStringContainsString('403', (string) $g['last_error']);

        $this->drive->folders[self::AI]['canAddChildren'] = true;
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->assertSame('awaiting_import', $this->gen($id)['status']);
        $this->assertSame(2, (int) $this->pub($id)['attempt_no']);
        $this->seeInDatabase('course_publications', ['generation_id' => $id, 'attempt_no' => 1, 'state' => 'upload_failed']);
    }

    public function testImportProblemIsReportedOnceAndClearsWhenFixed(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->importerScan();
        $fileId = $this->gen($id)['drive_file_id'];
        $C      = \App\Libraries\CourseImporter::class;
        $this->sheet->setByFile($fileId, 1, $C::ST_PROBLEM);
        $this->sheet->setByFile($fileId, 12, 'Choose a training area.');

        $this->s->publisher()->monitor();
        $g = $this->gen($id);
        $this->assertSame('import_problem', $g['status']);
        $this->assertStringContainsString('Choose a training area', (string) $g['last_error']);
        $mails = count($this->mails);
        $this->clock->advance(3700);
        $this->s->publisher()->monitor();
        $this->assertCount($mails, $this->mails, 'same problem is not mailed again');

        $this->sheet->setByFile($fileId, 1, $C::ST_NEW_AUTO);
        $this->s->publisher()->monitor();
        $this->assertSame('awaiting_import', $this->gen($id)['status']);
        $this->importerPost();
        $this->s->publisher()->monitor();
        $this->assertSame('published', $this->gen($id)['status']);
    }

    public function testHeldRowAndApprovalModeAreWaitingNotProblems(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->importerScan();
        $fileId = $this->gen($id)['drive_file_id'];
        $this->sheet->setByFile($fileId, 0, true); // Hold ticked
        $this->s->publisher()->monitor();
        $this->assertSame('awaiting_import', $this->gen($id)['status']);
        $this->assertSame([], $this->importerPost(), 'held rows are not posted');
    }

    public function testChangedSheetLayoutIsNotTrusted(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->importerScan();
        $this->importerPost();
        $this->sheet->grid[0][9] = 'Course number'; // someone renamed a column
        $m = $this->s->publisher()->monitor();
        $this->assertStringContainsString('expected "Course ID"', implode(' ', $m['notes']));
        $this->assertSame('published', $this->gen($id)['status'], 'falls back to the website itself (exact title posted)');
    }

    public function testStalledUploadIsReportedOnce(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->clock->advance(91 * 60);
        $this->s->publisher()->monitor();
        $this->s->publisher()->monitor();
        $this->assertCount(1, array_filter($this->mails, static fn ($m) => str_contains($m['subject'], 'not picked up')));
        $this->assertNotNull($this->pub($id)['stall_notified_at']);
    }

    public function testMissingDatesGiveAProblemAndCreateDatesRecovers(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->importerScan();
        [$courseId] = $this->importerPost(false);
        $this->s->publisher()->monitor();
        $g = $this->gen($id);
        $this->assertSame('publish_problem', $g['status']);
        $this->assertStringContainsString('Upcoming dates', (string) $g['last_error']);
        $this->seeInDatabase('course_recommendations', ['id' => $g['recommendation_id'], 'status' => 'generated']);

        try {
            $this->s->publisher()->createDates($id, Actor::user(2));
            $this->fail('view-only user created dates');
        } catch (PermissionDeniedException) {
        }
        $this->assertSame(1, $this->s->publisher()->createDates($id, Actor::user(1)));
        $this->assertSame([[$courseId, 'outcome-harvesting-training-course', 5]], $this->scheduled);
        $this->assertSame('published', $this->gen($id)['status']);
        $this->expectExceptionMessage('already has upcoming dates');
        $this->s->publisher()->createDates($id, Actor::user(1));
    }

    public function testTextChangedOnTheSiteIsFlagged(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->importerScan();
        [$courseId] = $this->importerPost();
        $this->db->table('courses')->where('courseID', $courseId)->update(['introText' => '<p>Something else</p>']);
        $this->s->publisher()->monitor();
        $this->assertSame('publish_problem', $this->gen($id)['status']);
        $this->assertStringContainsString('differs', (string) $this->gen($id)['last_error']);
    }

    public function testWithdrawBeforeImportTrashesOnlyOurFile(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $fileId = $this->gen($id)['drive_file_id'];
        $this->s->publisher()->withdraw($id, Actor::user(1), 'not yet');
        $this->assertTrue($this->drive->files[$fileId]['trashed']);
        $g = $this->gen($id);
        $this->assertSame('content_approved', $g['status']);
        $this->assertNull($g['drive_file_id']);
        $this->seeInDatabase('course_publications', ['generation_id' => $id, 'state' => 'withdrawn']);

        // sent again later: a new attempt and a new file
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->assertNotSame($fileId, $this->gen($id)['drive_file_id']);
    }

    public function testWithdrawRefusedOnceTheImporterPostedIt(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->importerScan();
        $this->importerPost();
        $this->expectExceptionMessage('already posted');
        $this->s->publisher()->withdraw($id, Actor::user(1));
    }

    public function testWithdrawNeverTouchesAFileWeDidNotUpload(): void
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $fileId = $this->gen($id)['drive_file_id'];
        $this->drive->files[$fileId]['appProperties'] = []; // e.g. replaced by hand
        try {
            $this->s->publisher()->withdraw($id, Actor::user(1));
            $this->fail('withdrew a file it did not upload');
        } catch (TransitionException $e) {
            $this->assertStringContainsString('not the one this system uploaded', $e->getMessage());
        }
        $this->assertFalse($this->drive->files[$fileId]['trashed']);
    }

    public function testControlledAutoApprovesAndSendsByItself(): void
    {
        $this->c->settings()->set('auto_course.publishing_mode', 'controlled_auto', Actor::cli());
        $id = $this->approvedCourse();
        $this->assertSame('awaiting_import', $this->gen($id)['status'], 'approved, sent and uploaded by the same worker run');
        $this->seeInDatabase('course_generation_history', ['generation_id' => $id, 'action' => 'auto_approve']);
        $this->seeInDatabase('course_generation_history', ['generation_id' => $id, 'action' => 'send', 'note' => 'Sent automatically after approval']);
    }

    public function testPublishAsGeneratedSendsACourseThatMissesOnlyTheHouseStyle(): void
    {
        $this->c->settings()->set('auto_course.publishing.as_is', true, Actor::cli());
        $short = ContentFactory::valid(self::TITLE);
        $short['intro'] = ['The ' . self::TITLE . ' builds practical skills.', 'Participants practise with exercises.'];
        $id = $this->approvedCourse(self::TITLE, $short);
        $g  = $this->gen($id);
        $this->assertSame('awaiting_import', $g['status'], (string) $g['last_error']);
        $this->assertSame('0', (string) $g['ai_revisions']);
        $this->seeInDatabase('course_generation_history', ['generation_id' => $id, 'action' => 'send', 'note' => 'Sent automatically after approval']);
    }

    public function testManualModeNeverUploads(): void
    {
        $this->c->settings()->set('auto_course.publishing_mode', 'manual', Actor::cli());
        $id = $this->approvedCourse();
        $this->assertSame('content_approved', $this->gen($id)['status']);
        $this->assertNotNull($this->s->publisher()->docx($id), 'manual mode: the Word file can be downloaded');
        $this->assertSame(0, $this->drive->uploads);
    }

    // ---------------------------------------------------------------- the shared importer change

    public function testImporterReadsExtraFoldersAndIsUnchangedWithoutThem(): void
    {
        $style = \Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle::fromArray([]);
        $c1    = \Datacrest\Automation\Modules\AutoCourse\Content\CourseContent::fromArray('Staff Course On Theory Of Change', 5, ContentFactory::valid('Staff Course On Theory Of Change'));
        $c2    = \Datacrest\Automation\Modules\AutoCourse\Content\CourseContent::fromArray('Generated Course On Outcome Mapping', 5, ContentFactory::valid('Generated Course On Outcome Mapping'));
        $this->drive->put(self::MAIN, 'Monitoring and Evaluation Courses.docx', \Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip::uploadDocx($c1, $style, 'Monitoring and Evaluation Courses'));
        $this->drive->put(self::AI, 'AC-SFA-9-generated.docx', \Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip::uploadDocx($c2, $style, 'Monitoring and Evaluation Courses'));

        $this->assertSame(1, $this->importerScan([])['courses'], 'no extra folders: exactly as before');
        $this->assertSame(2, $this->importerScan([self::AI])['courses']);

        $C = \App\Libraries\CourseImporter::class;
        $this->gapi->brokenFolders[self::AI] = true;
        $s = $this->importerScan([self::AI]);
        $this->assertStringContainsString('could not be listed', implode(' ', $s['fileErrors']));
        $statuses = array_map(static fn ($r) => $r[1] ?? '', array_slice($this->sheet->grid, 1));
        $this->assertNotContains($C::ST_REMOVED, $statuses, 'an unreadable extra folder never marks its courses as gone');
        $this->assertSame(1, $this->importerScan([])['courses']);
        $statuses = array_map(static fn ($r) => $r[1] ?? '', array_slice($this->sheet->grid, 1));
        $this->assertContains($C::ST_REMOVED, $statuses, 'removing the folder from the list behaves like removing the file (as before)');
    }

    // ---------------------------------------------------------------- AI edits of a course on the website (3 Dec 2026)

    private function publishedCourse(): array
    {
        $id = $this->approvedCourse();
        $this->s->publisher()->send($id, Actor::user(1));
        $this->c->worker()->run(5, 5);
        $this->importerScan();
        [$courseId] = $this->importerPost();
        $this->s->publisher()->monitor();
        $this->assertSame('published', $this->gen($id)['status']);

        return [$id, $courseId];
    }

    private function edited(string $marker, array $over = []): array
    {
        $c = ContentFactory::valid(self::TITLE);
        $c['intro'][1] .= ' ' . $marker;

        return array_replace($c, $over);
    }

    public function testAiEditReplacesTheCourseTextOnTheWebsiteAndCanBeUndone(): void
    {
        [$id, $courseId] = $this->publishedCourse();
        $this->c->settings()->set('auto_course.publishing.as_is', true, Actor::cli());
        $before = $this->db->table('courses')->where('courseID', $courseId)->get()->getRowArray();
        $base   = (int) $this->pub($id)['version_no'];

        $edits = $this->s->liveEdits();
        $eid   = $edits->request($id, 'intro', Actor::user(1));
        $this->assertStringStartsWith('Rewrite only the introduction', $edits->find($eid)['instruction'], 'a ready-made instruction');
        try {
            $edits->request($id, 'Shorten it', Actor::user(1));
            $this->fail('a second edit while one is in progress');
        } catch (TransitionException) {
        }
        $this->ai->willReturn($this->edited('Participants also compare harvesting with contribution analysis.'));
        $this->c->worker()->run(5, 5);

        $e = $edits->find($eid);
        $this->assertSame('applied', $e['status'], (string) $e['reason']);
        $after = $this->db->table('courses')->where('courseID', $courseId)->get()->getRowArray();
        $this->assertStringContainsString('contribution analysis', $after['introText']);
        foreach (['courseName', 'slug', 'feeUsd', 'meta_desc', 'duration', 'facultyID'] as $k) {
            $this->assertSame($before[$k], $after[$k], "{$k} is never changed by an AI edit");
        }
        $this->assertSame((int) $e['new_version'], (int) $this->pub($id)['version_no']);
        $this->assertTrue($this->s->publisher()->recheck($id, false), 'the website matches the new version');
        $this->assertSame('published', $this->gen($id)['status']);
        $this->seeInDatabase('course_generation_history', ['generation_id' => $id, 'action' => 'ai_edit_applied']);

        // Undo puts the old text back, and the old version is the website version again.
        $edits->undo($eid, Actor::user(1));
        $this->assertSame($before['introText'], $this->db->table('courses')->where('courseID', $courseId)->get()->getRow('introText'));
        $this->assertSame($base, (int) $this->pub($id)['version_no']);
        $this->assertSame('undone', $edits->find($eid)['status']);
        $this->assertTrue($this->s->publisher()->recheck($id, false));
    }

    public function testAiEditIsHeldWhenASafetyCheckFailsAndWaitsForAPersonWithoutPublishAsGenerated(): void
    {
        [$id, $courseId] = $this->publishedCourse();
        $edits = $this->s->liveEdits();
        $text  = $this->db->table('courses')->where('courseID', $courseId)->get()->getRow('introText');

        // A fee in the text: held, nothing changes on the website, it cannot be applied.
        $held = $edits->request($id, 'Mention the price', Actor::user(1));
        $this->ai->willReturn($this->edited('Course fees: KES 120,000 per participant.'));
        $this->c->worker()->run(5, 5);
        $this->assertSame('held', $edits->find($held)['status']);
        $this->assertStringContainsString('Not allowed', (string) $edits->find($held)['reason']);
        $this->assertSame($text, $this->db->table('courses')->where('courseID', $courseId)->get()->getRow('introText'));
        try {
            $edits->apply($held, Actor::user(1));
            $this->fail('a held edit was applied');
        } catch (TransitionException) {
        }
        $edits->discard($held, Actor::user(1));

        // "Publish as generated" off: a passing edit waits; only someone who may publish applies it.
        $ok = $edits->request($id, 'house_style', Actor::user(1));
        $this->ai->willReturn($this->edited('Participants also practise sense-making workshops.'));
        $this->c->worker()->run(5, 5);
        $this->assertSame('ready', $edits->find($ok)['status']);
        $this->assertSame($text, $this->db->table('courses')->where('courseID', $courseId)->get()->getRow('introText'), 'not applied by itself');
        try {
            $edits->apply($ok, Actor::user(2));
            $this->fail('a viewer applied an edit');
        } catch (PermissionDeniedException) {
        }
        $edits->apply($ok, Actor::user(1));
        $this->assertStringContainsString('sense-making', $this->db->table('courses')->where('courseID', $courseId)->get()->getRow('introText'));

        // Changed by hand afterwards: undo is refused instead of overwriting the hand edit.
        $this->db->table('courses')->where('courseID', $courseId)->update(['introText' => '<p>Edited by hand</p>']);
        $this->expectException(TransitionException::class);
        $edits->undo($ok, Actor::user(1));
    }

    public function testOnlyCoursesOnTheWebsiteCanBeEditedThisWay(): void
    {
        $id = $this->approvedCourse();
        $this->expectExceptionMessage('Only a course that is on the website');
        $this->s->liveEdits()->request($id, 'house_style', Actor::user(1));
    }
}
