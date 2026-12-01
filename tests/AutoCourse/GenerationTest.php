<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use Datacrest\Automation\Foundation\Ai\AiException;
use Datacrest\Automation\Foundation\Modules\PermissionDeniedException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle;
use Datacrest\Automation\Modules\AutoCourse\Content\CourseContent;
use Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip;
use Datacrest\Automation\Modules\AutoCourse\Recommend\TransitionException;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use Datacrest\Automation\Tests\Support\CatalogueFixture;
use Datacrest\Automation\Tests\Support\ContentFactory;
use InvalidArgumentException;

final class GenerationTest extends AutomationTestCase
{
    private const PARSER = '/var/www/auto-stg/sfa/core/app/Libraries/CourseDocParser.php';
    private const TITLE  = 'Outcome Harvesting Training Course';

    private AutoCourseServices $s;

    protected function setUp(): void
    {
        parent::setUp();
        if (is_file(self::PARSER)) {
            require_once self::PARSER; // the sites' own importer parser (read-only)
        }
        CatalogueFixture::create($this->db);
        $this->enableAll(5.0, 50.0);
        $this->c->permissions()->grant(1, 'auto_course.*', Actor::cli());
        $this->c->permissions()->grant(2, 'auto_course.view', Actor::cli());
        $this->s = AutoCourseServices::for($this->c);
        $this->s->index()->refresh(true);
    }

    protected function tearDown(): void
    {
        CatalogueFixture::drop($this->db);
        parent::tearDown();
    }

    /** Creates an approved recommendation directly (M2 is tested elsewhere). */
    private function approvedRec(string $title = self::TITLE): int
    {
        $this->clock->advance(61); // identical requests within one minute are treated as a double submit
        $this->ai->willReturn(['recommendations' => [[
            'title' => $title, 'duration' => 5, 'level' => 'intermediate', 'target_audience' => 'M&E officers', 'industry' => 'NGOs',
            'concept' => 'Learn outcome harvesting.', 'outcomes' => ['a', 'b', 'c'], 'reason' => 'Gap.', 'gap' => 'None exists.',
            'ratings' => ['industry_relevance' => ['score' => 80, 'reason' => 'x'], 'professional_relevance' => ['score' => 80, 'reason' => 'x'], 'feasibility' => ['score' => 80, 'reason' => 'x']],
        ]]]);
        $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1], Actor::user(1));
        $this->c->worker()->run(5, 5);
        $id = (int) $this->db->table('course_recommendations')->where('title', $title)->get()->getRow()->id;
        $this->s->recommendations()->decide([$id], 'approve', Actor::user(1));

        return $id;
    }

    private function genFor(int $recId): array
    {
        return $this->db->table('course_generations')->where('recommendation_id', $recId)->orderBy('id', 'DESC')->get()->getRowArray();
    }

    // ---------------------------------------------------------------- content model and parser

    public function testContentRoundTripsThroughTheSitesOwnParser(): void
    {
        if (! class_exists('App\Libraries\CourseDocParser')) {
            $this->markTestSkipped('site parser not available');
        }
        foreach ([5, 10] as $days) {
            $c  = CourseContent::fromArray(self::TITLE, $days, ContentFactory::valid(self::TITLE, $days));
            foreach ([ContentStyle::fromArray([]), ContentStyle::fromArray(['objectives_label' => 'Course Objectives', 'include_methodology' => true, 'intro_heading' => false])] as $style) {
                $rt = (new ParserRoundTrip())->check($c, $style);
                $this->assertTrue($rt['ok'], implode('; ', $rt['problems']));
                $this->assertStringContainsString('<p><strong>Module 1: Foundations and key concepts', $rt['html']);
            }
        }
    }

    public function testRoundTripCatchesALineTheImporterWouldMisread(): void
    {
        if (! class_exists('App\Libraries\CourseDocParser')) {
            $this->markTestSkipped('site parser not available');
        }
        $a = ContentFactory::valid(self::TITLE);
        $a['intro'][] = 'Objectives';
        $rt = (new ParserRoundTrip())->check(CourseContent::fromArray(self::TITLE, 5, $a), ContentStyle::fromArray([]));
        $this->assertFalse($rt['ok']);
    }

    public function testUnpublishedSectionsAreDropped(): void
    {
        $c = CourseContent::fromArray(self::TITLE, 5, ['methodology' => 'Course fees: KES 1.'] + ContentFactory::valid(self::TITLE))->forStyle(ContentStyle::fromArray([]));
        $this->assertSame('', $c->methodology);
        $this->assertSame('Course fees: KES 1.', CourseContent::fromArray(self::TITLE, 5, ['methodology' => 'Course fees: KES 1.'] + ContentFactory::valid(self::TITLE))
            ->forStyle(ContentStyle::fromArray(['include_methodology' => true]))->methodology);
    }

    public function testModulePrefixesFromTheAiAreStripped(): void
    {
        $a = ContentFactory::valid(self::TITLE);
        $a['modules'][0]['title'] = 'Module 1: Foundations';
        $this->assertSame('Foundations', CourseContent::fromArray(self::TITLE, 5, $a)->modules[0]['title']);
    }

    // ---------------------------------------------------------------- validator

    private function validate(array $content, ?array $review = null, string $title = self::TITLE, int $days = 5): array
    {
        return $this->s->validator()->validate(CourseContent::fromArray($title, $days, $content), ContentStyle::fromArray([]),
            ['area_id' => 10, 'valid_area_ids' => [10, 20, 30], 'generation_id' => null], $review ?? ContentFactory::review());
    }

    private function failed(array $v): array
    {
        return array_column(array_filter($v['mandatory'], static fn ($m) => ! $m['ok']), 'check');
    }

    public function testValidContentPasses(): void
    {
        $v = $this->validate(ContentFactory::valid(self::TITLE));
        $this->assertTrue($v['mandatory_ok'], json_encode(array_filter($v['mandatory'], static fn ($m) => ! $m['ok'])));
        $this->assertGreaterThanOrEqual(85, $v['quality_score'], json_encode($v['quality']));
        $this->assertSame([], $v['specialist']);
    }

    public function testEachBlockingRule(): void
    {
        $base  = ContentFactory::valid(self::TITLE);
        $cases = [
            'claims'         => fn ($a) => ['methodology' => 'Course fees: KES 120,000 per participant.'] + $a,
            'claims '        => fn ($a) => ['methodology' => 'Participants receive a certificate of completion.'] + $a,
            'claims  '       => fn ($a) => ['methodology' => 'This course is fully accredited by the Institute.'] + $a,
            'claims   '      => fn ($a) => ['methodology' => 'Delivered by our experienced trainers.'] + $a,
            'html_safety'    => fn ($a) => ['methodology' => '<script>alert(1)</script>'] + $a,
            'html_safety '   => fn ($a) => ['methodology' => '**Bold** markdown'] + $a,
            'brand_identity' => fn ($a) => ['methodology' => 'Skills for Africa delivers this course in Nairobi.'] + $a,
            'structure'      => fn ($a) => ['modules' => array_slice($a['modules'], 0, 7)] + $a,
            'title_relevance' => fn ($a) => ['intro' => ['A course about something entirely different, covering many unrelated topics for many participants across the region and beyond, with practical sessions and group work and exercises for everyone involved in the work.', 'Second paragraph with more words about general management, leadership, teamwork, communication, planning and delivery in organisations of all sizes and kinds today and tomorrow.']] + $a,
            'parser'         => fn ($a) => ['intro' => [...$a['intro'], 'Course Modules']] + $a,
            'intro_no_duration' => fn ($a) => ['intro' => [$a['intro'][0] . ' Over five days, participants practise each step.', $a['intro'][1]]] + $a,
            'intro_no_duration ' => fn ($a) => ['intro' => [$a['intro'][0], 'This 10-day course ' . $a['intro'][1]]] + $a,
        ];
        foreach ($cases as $rule => $mutate) {
            $v = $this->validate($mutate($base));
            $this->assertFalse($v['mandatory_ok'], "rule {$rule} did not block");
            $this->assertContains(trim($rule), $this->failed($v), "expected {$rule}, got " . implode(',', $this->failed($v)));
        }
    }

    public function testAvoidWordsAreBlockedAnywhere(): void
    {
        $base = ContentFactory::valid(self::TITLE);
        $base['target_audience'][0] = 'Programme officers in Kenya';
        $this->assertTrue($this->validate($base)['mandatory_ok'], 'not set: allowed');
        $this->c->settings()->set('auto_course.content.avoid_words', ['Kenya'], Actor::cli());
        $v = $this->validate($base);
        $this->assertContains('avoid_words', $this->failed($v));
        $this->assertStringContainsString('"Kenya"', implode(' ', $v['problems']));
        $this->assertTrue($this->validate(ContentFactory::valid(self::TITLE))['mandatory_ok']);
    }

    public function testTopicsThatMerelyMentionFeesOrAccreditationAreAllowed(): void
    {
        $a = ContentFactory::valid(self::TITLE);
        $a['modules'][0]['topics'][0] = 'Hospital accreditation standards and user fee policies';
        $a['modules'][1]['topics'][0] = 'Budgets approved by parliament and hotel management cases';
        $this->assertTrue($this->validate($a)['mandatory_ok']);
    }

    public function testExistingCourseTitleIsBlockedAsDuplicate(): void
    {
        $title = 'Monitoring and Evaluation Training Course';
        $v     = $this->validate(ContentFactory::valid($title), null, $title);
        $this->assertContains('originality', $this->failed($v));
    }

    public function testSpecialistTopicIsFlagged(): void
    {
        $title = 'Clinical Data Management Training Course';
        $v     = $this->validate(ContentFactory::valid($title), null, $title);
        $this->assertContains('clinical', $v['specialist']);
    }

    public function testLowAiRatingsLowerQualityButDoNotBlock(): void
    {
        $v = $this->validate(ContentFactory::valid(self::TITLE), ContentFactory::review(40));
        $this->assertTrue($v['mandatory_ok']);
        $this->assertLessThan(85, $v['quality_score']);
    }

    // ---------------------------------------------------------------- pipeline

    public function testModeAHappyPath(): void
    {
        $rec = $this->approvedRec();
        $r   = $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->assertSame([$rec], $r['queued']);
        $this->assertArrayHasKey($rec, $this->s->recommendations()->queueGeneration([$rec], Actor::user(1))['failed'], 'queued only once');

        $this->ai->willReturn(ContentFactory::valid(self::TITLE), 3000, 5000)->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);

        $g = $this->genFor($rec);
        $this->assertSame('needs_review', $g['status'], (string) $g['last_error']);
        $this->assertSame('1', (string) $g['current_version']);
        $this->assertSame('0', (string) $g['ai_revisions']);
        $this->assertGreaterThan(90, (float) $g['quality_score'], 'its own recommendation must not count against originality');
        $this->assertGreaterThan(0, (float) $g['cost_usd']);
        $this->seeInDatabase('course_recommendations', ['id' => $rec, 'status' => 'generated']);
        foreach (['CourseGenerationRequested', 'CourseGenerated', 'CourseValidated'] as $e) {
            $this->seeInDatabase('automation_event_outbox', ['event_type' => $e]);
        }
        // Title, area and duration were fixed by the brief; the AI saw the recommendation concept.
        $this->assertStringContainsString('Learn outcome harvesting', $this->ai->calls[1]['request']->user);
        $this->assertSame('auto_course.generate', $this->ai->calls[1]['request']->task);
        $this->assertSame('auto_course.review', $this->ai->calls[2]['request']->task);
    }

    public function testAutomaticRevisionFixesProblems(): void
    {
        $rec = $this->approvedRec();
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $bad = ContentFactory::valid(self::TITLE);
        $bad['objectives'][0] = 'Understand fees: KES 100,000 per person';
        $this->ai->willReturn($bad)->willReturn(ContentFactory::review())->willReturn(ContentFactory::valid(self::TITLE))->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $g = $this->genFor($rec);
        $this->assertSame('needs_review', $g['status']);
        $this->assertSame('1', (string) $g['ai_revisions']);
        $this->assertSame('2', (string) $g['current_version']);
        $this->assertStringContainsString('fee or price', $this->ai->calls[3]['request']->user, 'the revision prompt lists the problem');
    }

    public function testRevisionLimitRoutesToManualReview(): void
    {
        $rec = $this->approvedRec();
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $bad = ContentFactory::valid(self::TITLE);
        $bad['objectives'][0] = 'Understand fees: KES 100,000 per person';
        for ($i = 0; $i < 3; $i++) {
            $this->ai->willReturn($bad)->willReturn(ContentFactory::review());
        }
        $this->c->worker()->run(10, 5);
        $g = $this->genFor($rec);
        $this->assertSame('manual_review', $g['status']);
        $this->assertSame('2', (string) $g['ai_revisions']);
        $this->assertStringContainsString('Blocking checks still fail', $g['review_reason']);
        $this->assertCount(1 + 6, $this->ai->calls, '1 recommendation + generate/review + 2 × (revise/review), no endless loop');

        try {
            $this->s->generations()->approve((int) $g['id'], Actor::user(1), null);
            $this->fail('approved despite blocking failures');
        } catch (TransitionException $e) {
            $this->assertStringContainsString('Blocking checks fail', $e->getMessage());
        }
    }

    public function testControlledAutoApprovesButNeverSpecialistTopics(): void
    {
        $this->c->settings()->set('auto_course.publishing_mode', 'controlled_auto', Actor::cli());
        $rec = $this->approvedRec();
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->ai->willReturn(ContentFactory::valid(self::TITLE))->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $this->assertSame('content_approved', $this->genFor($rec)['status']);
        $this->seeInDatabase('automation_event_outbox', ['event_type' => 'CourseApproved']);

        $title = 'Clinical Audit Systems Training Course';
        $rec2  = $this->approvedRec($title);
        $this->s->recommendations()->queueGeneration([$rec2], Actor::user(1));
        $this->ai->willReturn(ContentFactory::valid($title))->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $g = $this->genFor($rec2);
        $this->assertSame('needs_review', $g['status']);
        $this->assertSame('1', (string) $g['specialist_flag']);

        try {
            $this->s->generations()->approve((int) $g['id'], Actor::user(1), null);
            $this->fail('specialist approved without expert');
        } catch (TransitionException) {
        }
        $this->s->generations()->approve((int) $g['id'], Actor::user(1), 'checked', 'Dr A. Expert');
        $this->seeInDatabase('course_generations', ['id' => $g['id'], 'status' => 'content_approved', 'expert_reviewed_by' => 'Dr A. Expert', 'content_approved_by' => 1]);
    }

    public function testPublishAsGeneratedSkipsRevisionsAndReviewButNotSafetyChecks(): void
    {
        $short = ContentFactory::valid(self::TITLE);
        $short['intro'] = ['The ' . self::TITLE . ' builds practical skills.', 'Participants practise with exercises.']; // too short: house style only

        // Without the setting (and no revisions): a style-only miss waits for a person, and staff cannot approve it.
        $this->c->settings()->set('auto_course.generation.max_revisions', 0, Actor::cli());
        $rec = $this->approvedRec();
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->ai->willReturn($short)->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $g = $this->genFor($rec);
        $this->assertSame('manual_review', $g['status']);
        try {
            $this->s->generations()->approve((int) $g['id'], Actor::user(1), null);
            $this->fail('approved with a failing check');
        } catch (TransitionException) {
        }

        // With "publish as generated": that course can be approved as it is …
        $this->c->settings()->set('auto_course.generation.max_revisions', 2, Actor::cli());
        $this->c->settings()->set('auto_course.publishing.as_is', true, Actor::cli());
        $this->s->generations()->approve((int) $g['id'], Actor::user(1), 'as generated');
        $this->assertSame('content_approved', $this->genFor($rec)['status']);

        // … a new one approves itself with no revision (only 2 AI calls: write + review) …
        $t2   = 'Ripple Effects Mapping Training Course';
        $rec2 = $this->approvedRec($t2);
        $this->s->recommendations()->queueGeneration([$rec2], Actor::user(1));
        $s2 = ContentFactory::valid($t2);
        $s2['intro'] = ['The ' . $t2 . ' builds practical skills.', 'Participants practise with exercises.'];
        $this->ai->willReturn($s2)->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $g2 = $this->genFor($rec2);
        $this->assertSame(['content_approved', '0'], [$g2['status'], (string) $g2['ai_revisions']]);
        $this->assertStringContainsString('Published as generated', (string) $g2['review_reason']);

        // … but a safety failure (a fee) still waits for a person, without revisions.
        $t3   = 'Outcome Mapping for NGOs Training Course';
        $rec3 = $this->approvedRec($t3);
        $this->s->recommendations()->queueGeneration([$rec3], Actor::user(1));
        $bad = ContentFactory::valid($t3);
        $bad['intro'][1] .= ' Course fees: KES 120,000 per participant.';
        $this->ai->willReturn($bad)->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $g3 = $this->genFor($rec3);
        $this->assertSame(['manual_review', '0'], [$g3['status'], (string) $g3['ai_revisions']]);
        $this->assertTrue(\Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService::onlyStyleFails([['check' => 'intro_length', 'ok' => false], ['check' => 'claims', 'ok' => true]]));
        $this->assertFalse(\Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService::onlyStyleFails([['check' => 'intro_length', 'ok' => false], ['check' => 'claims', 'ok' => false]]));
    }

    private function reviewedGeneration(): array
    {
        $rec = $this->approvedRec();
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->ai->willReturn(ContentFactory::valid(self::TITLE))->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);

        return $this->genFor($rec);
    }

    public function testApprovalNeedsPermission(): void
    {
        $g = $this->reviewedGeneration();
        $this->expectException(PermissionDeniedException::class);
        $this->s->generations()->approve((int) $g['id'], Actor::user(2), null);
    }

    public function testRejectSendsRecommendationBackToApprovedAndAllowsANewRun(): void
    {
        $g   = $this->reviewedGeneration();
        $rec = (int) $g['recommendation_id'];
        $this->s->generations()->reject((int) $g['id'], Actor::user(1), 'Too generic');
        $this->seeInDatabase('course_recommendations', ['id' => $rec, 'status' => 'approved']);
        $r = $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->assertSame([$rec], $r['queued'], json_encode($r));
        $this->seeNumRecords(2, 'course_generations', ['recommendation_id' => $rec]);
    }

    public function testStaffRevisionRequestAndLimit(): void
    {
        $g = $this->reviewedGeneration();
        $this->c->settings()->set('auto_course.generation.max_manual_revisions', 1, Actor::cli());
        $this->s->generations()->requestRevision((int) $g['id'], 'Add more on digital tools', Actor::user(1));
        $this->ai->willReturn(ContentFactory::valid(self::TITLE))->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $after = $this->s->generations()->find((int) $g['id']);
        $this->assertSame('needs_review', $after['status']);
        $this->assertSame('2', (string) $after['current_version']);
        $this->assertStringContainsString('Add more on digital tools', end($this->ai->calls)['request']->user === '' ? '' : $this->ai->calls[count($this->ai->calls) - 2]['request']->user);

        $this->expectException(TransitionException::class);
        $this->s->generations()->requestRevision((int) $g['id'], 'Again please', Actor::user(1));
    }

    public function testStaffEditCreatesVersionAndRevalidatesWithoutAi(): void
    {
        $g     = $this->reviewedGeneration();
        $calls = count($this->ai->calls);
        $a     = ContentFactory::valid(self::TITLE);
        $a['objectives'][0] = 'Course fees: KES 5,000.';
        $res = $this->s->generations()->edit((int) $g['id'], $a, (int) $g['version'], Actor::user(1));
        $this->assertSame('manual_review', $res['row']['status']);
        $this->assertSame('2', (string) $res['row']['current_version']);
        $this->assertCount($calls, $this->ai->calls, 'no AI call for a staff edit');

        $this->expectException(TransitionException::class);
        $this->s->generations()->edit((int) $g['id'], ContentFactory::valid(self::TITLE), (int) $g['version'], Actor::user(1)); // stale form
    }

    /** Live pilot finding: a real model wrote sentence-long topics. They are accepted, scored down and shortened by a revision. */
    public function testOverLongTopicsAreShortenedByARevisionNotRejected(): void
    {
        $rec  = $this->approvedRec();
        $long = ContentFactory::valid(self::TITLE);
        $long['modules'][2]['topics'][1] = 'Participants will examine in considerable depth how outcome statements are drafted, substantiated with evidence from several independent sources and then reviewed';
        $this->assertGreaterThan(160, mb_strlen($long['modules'][2]['topics'][1]));
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->ai->willReturn($long)->willReturn(ContentFactory::review())->willReturn(ContentFactory::valid(self::TITLE))->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);

        $g = $this->genFor($rec);
        $this->assertSame('needs_review', $g['status'], (string) $g['last_error']);
        $this->assertSame('2', (string) $g['current_version'], 'the long version was saved, then revised');
        $this->assertSame('1', (string) $g['ai_revisions']);
        $this->assertStringContainsString('Shorten to the house style', $this->ai->calls[3]['request']->user);
        $this->assertStringContainsString('module 3 topic', $this->ai->calls[3]['request']->user);
    }

    public function testOverLongItemsAloneNeverForceManualReview(): void
    {
        $this->c->settings()->set('auto_course.generation.max_revisions', 0, Actor::cli());
        $rec  = $this->approvedRec();
        $long = ContentFactory::valid(self::TITLE);
        $long['modules'][0]['topics'][0] = str_repeat('Detailed practical review of outcome evidence ', 4);
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->ai->willReturn($long)->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $this->assertSame('needs_review', $this->genFor($rec)['status'], 'staff see it in normal review and can edit the topic');
    }

    public function testDirectModeChecksThenQueues(): void
    {
        $gen = $this->s->generations();
        $chk = $gen->checkDirect(['title' => 'Monitoring and Evaluation Training Course', 'area_id' => 10, 'duration' => 5]);
        $this->assertFalse($chk['ok']);
        $chk = $gen->checkDirect(['title' => 'Most Significant Change Technique Training Course', 'area_id' => 10, 'duration' => 5]);
        $this->assertTrue($chk['ok'], implode('; ', $chk['problems']));

        $id = $gen->createDirect(['title' => 'Most Significant Change Technique Training Course', 'area_id' => 10, 'duration' => 5, 'instructions' => 'Focus on NGOs'], Actor::user(1));
        $this->seeInDatabase('course_generations', ['id' => $id, 'source' => 'direct', 'status' => 'queued', 'recommendation_id' => null]);
        try {
            $gen->createDirect(['title' => 'Most Significant Change Technique', 'area_id' => 10, 'duration' => 5], Actor::user(1));
            $this->fail('same title queued twice');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('already being generated', $e->getMessage());
        }
    }

    public function testFailureMarksBothAndRetryWorks(): void
    {
        $rec = $this->approvedRec();
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->ai->willThrow(new AiException('refused', 'The model refused', false));
        $this->c->worker()->run(10, 5);
        $g = $this->genFor($rec);
        $this->assertSame('failed', $g['status']);
        $this->seeInDatabase('course_recommendations', ['id' => $rec, 'status' => 'failed']);

        $this->s->generations()->retry((int) $g['id'], Actor::user(1));
        $this->seeInDatabase('course_recommendations', ['id' => $rec, 'status' => 'queued_for_generation']);
        $this->ai->willReturn(ContentFactory::valid(self::TITLE))->willReturn(ContentFactory::review());
        $this->c->worker()->run(10, 5);
        $this->assertSame('needs_review', $this->s->generations()->find((int) $g['id'])['status']);
    }

    public function testRerunAfterSavedVersionDoesNotRegenerate(): void
    {
        $rec = $this->approvedRec();
        $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        // first attempt: draft saved, then the review call hits a network error → job retried
        $this->ai->willReturn(ContentFactory::valid(self::TITLE))->willThrow(new AiException('network', 'timeout', true));
        $this->c->worker()->run(10, 5);
        $g = $this->genFor($rec);
        $this->assertSame('needs_review', $g['status'], 'review failure falls back to rules-only scoring');
        $this->assertSame('1', (string) $g['current_version']);
    }

    public function testBulkEstimate(): void
    {
        $rec = $this->approvedRec();
        $e   = $this->s->recommendations()->generationEstimate([$rec, 99999]);
        $this->assertCount(1, $e['items']);
        $this->assertNotNull($e['per_course_usd']);
        $this->assertSame($e['per_course_usd'], $e['total_usd']);
    }

    public function testDailyGenerationLimit(): void
    {
        $this->c->settings()->set('auto_course.limits.generations_per_day', 0, Actor::cli());
        $rec = $this->approvedRec();
        $r   = $this->s->recommendations()->queueGeneration([$rec], Actor::user(1));
        $this->assertStringContainsString('Daily generation limit', $r['failed'][$rec]);
        $this->seeInDatabase('course_recommendations', ['id' => $rec, 'status' => 'approved']);
        $this->seeNumRecords(0, 'course_generations', []);
    }
}
