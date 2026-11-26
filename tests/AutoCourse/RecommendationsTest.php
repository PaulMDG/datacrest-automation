<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use Datacrest\Automation\Foundation\Ai\AiException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Recommend\TransitionException;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use Datacrest\Automation\Tests\Support\CatalogueFixture;
use InvalidArgumentException;

final class RecommendationsTest extends AutomationTestCase
{
    private AutoCourseServices $s;

    protected function setUp(): void
    {
        parent::setUp();
        CatalogueFixture::create($this->db);
        $this->enableAll(5.0, 50.0);
        $this->c->permissions()->grant(1, 'auto_course.*', Actor::cli());
        $this->s = AutoCourseServices::for($this->c);
        $this->s->index()->refresh(true);
    }

    protected function tearDown(): void
    {
        CatalogueFixture::drop($this->db);
        parent::tearDown();
    }

    private static function item(string $title, array $over = []): array
    {
        $r = ['score' => 70, 'reason' => 'Relevant to the priority sectors.'];

        return $over + [
            'title' => $title, 'duration' => 5, 'level' => 'intermediate', 'target_audience' => 'M&E officers and programme managers',
            'industry' => 'Public health', 'concept' => 'Using routine health data dashboards to track programme results.',
            'outcomes' => ['Design indicators', 'Build dashboards', 'Report results'], 'reason' => 'The area has no course on dashboards for health programmes.',
            'gap' => 'No dashboard-focused M&E course.', 'ratings' => ['industry_relevance' => $r, 'professional_relevance' => $r, 'feasibility' => ['score' => 90, 'reason' => 'Classroom delivery.']],
        ];
    }

    private function runQueued(): array
    {
        $sum = $this->c->worker()->run(5, 20);

        return $sum;
    }

    public function testIndexAndAnalysis(): void
    {
        $this->assertSame(11, $this->s->index()->stats()['own']);
        $p = $this->s->analysis()->areaProfile(10);
        $this->assertSame('Monitoring and Evaluation Courses', $p['area']);
        $this->assertSame(7, $p['courses']);
        $this->assertContains('Monitoring and Evaluation using Power BI 2015 Training Course', $p['possibly_outdated']);
        $this->assertSame(1, $p['levels']['beginner']);
        $this->assertSame([30, 20, 10], $this->s->analysis()->pickGapAreas(3), 'least covered first');
        $this->assertSame([10, 30], $this->s->analysis()->pickGapAreas(2, [10]), 'priority area first');
    }

    public function testIncrementalIndexPicksUpNewAndChangedCourses(): void
    {
        $this->db->query("INSERT INTO courses (facultyID, courseName, slug, duration, status, dateModified) VALUES (30, 'Airport Operations Training Course', 'airport-operations-training-course', 5, 1, '2026-11-02 10:00:00')");
        $this->db->query("UPDATE courses SET courseName = 'Public Finance Management and Reform Training Course', dateModified = '2026-11-03 10:00:00' WHERE courseID = 8");
        $this->s->index()->refresh();
        $this->assertSame(12, $this->s->index()->stats()['own']);
        $this->seeInDatabase('course_catalogue_index', ['course_id' => 8, 'title' => 'Public Finance Management and Reform Training Course']);
        $this->seeInDatabase('courses', ['courseID' => 8], 'courses untouched except by the test itself');
    }

    public function testDuplicateLayers(): void
    {
        $d = $this->s->duplicates();
        $this->assertSame('duplicate', $d->check('Monitoring & Evaluation Workshop', 10)['verdict'], 'importer-normalised exact title');
        $this->assertSame('duplicate', $d->check('Evaluation and Monitoring', 10)['verdict'], 'same words, other order');
        $this->assertSame('exact_title', $d->check('Monitoring & Evaluation Workshop', 10)['matches'][0]['layer']);
        $near = $d->check('Data Analysis in Monitoring and Evaluation Systems', 10);
        $this->assertContains($near['verdict'], ['possible_duplicate', 'duplicate']);
        $this->assertSame('none', $d->check('Drone Operations Licensing Preparation', 30)['verdict']);
        $this->assertNotSame('duplicate', $d->check('Climate Finance Tagging for Budgets', 20)['verdict']);
    }

    public function testFullFlowCreatesScoredRecommendationsAndFlagsDuplicates(): void
    {
        $this->c->settings()->set('auto_course.brand.priority_industries', ['Public health'], Actor::cli());
        $this->ai->willReturn(['recommendations' => [
            self::item('Health Programme Dashboards for Monitoring and Evaluation Training Course'),
            self::item('Monitoring and Evaluation Training Course'),          // existing course
            self::item('Here is a course on Ethics: great.'),                 // not a title
            self::item('Outcome Harvesting Training Course', ['concept' => 'Accredited by the Ministry.']),
        ]]);
        $jobs = $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 4, 'duration' => 5, 'audience' => '', 'industry' => '', 'instructions' => 'Focus on health'], Actor::user(1));
        $this->assertCount(1, $jobs);
        $this->runQueued();

        $job = $this->c->queue()->get($jobs[0]);
        $this->assertSame('done', $job['status'], (string) $job['last_error']);
        $res = json_decode($job['result'], true);
        $this->assertSame(1, $res['created']);
        $this->assertSame(1, $res['duplicates']);
        $this->assertCount(2, $res['dropped']);

        $rows = $this->db->table('course_recommendations')->orderBy('id')->get()->getResultArray();
        $this->assertSame('pending_review', $rows[0]['status']);
        $this->assertNotNull($rows[0]['score_total']);
        $this->assertSame('100.00', $rows[0]['confidence'], 'all criteria rated');
        $this->assertSame('catalogue+business priorities', $rows[0]['evidence_type']);
        $this->assertSame('duplicate', $rows[1]['status']);
        $this->assertSame('duplicate', $rows[1]['similarity_verdict']);
        $this->seeNumRecords(2, 'automation_event_outbox', ['event_type' => 'CourseRecommendationCreated']);

        // The AI saw the area profile, the admin note as data, and no catalogue beyond the sample.
        $sent = $this->ai->calls[0]['request'];
        $this->assertStringContainsString('Focus on health', $sent->user);
        $this->assertStringContainsString('Monitoring and Evaluation Courses', $sent->user);
        $this->assertStringNotContainsString('Public Debt Management', $sent->user, 'other areas are not sent');
    }

    public function testUnknownIndustryRatingLowersConfidenceNotScore(): void
    {
        $this->ai->willReturn(['recommendations' => [self::item('Health Programme Dashboards for Monitoring and Evaluation Training Course')]]);
        $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1, 'duration' => 0, 'audience' => '', 'industry' => '', 'instructions' => ''], Actor::user(1));
        $this->runQueued();
        $r = $this->db->table('course_recommendations')->get()->getRowArray();
        $b = json_decode($r['score_breakdown'], true);
        $this->assertNull($b['industry_relevance']['score'], 'no priority industries configured → unknown');
        $this->assertSame('75.00', $r['confidence']);
    }

    public function testRetriedJobDoesNotCallAiTwice(): void
    {
        $this->ai->willReturn(['recommendations' => [self::item('Outcome Harvesting Training Course')]]);
        $id = $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1, 'duration' => 0, 'audience' => '', 'industry' => '', 'instructions' => ''], Actor::user(1))[0];
        $this->runQueued();
        $this->db->table('automation_jobs')->where('id', $id)->update(['status' => 'queued']); // simulate a re-run
        $this->runQueued();
        $this->assertCount(1, $this->ai->calls);
        $this->seeNumRecords(1, 'course_recommendations', []);
    }

    public function testDoubleSubmitQueuesOnce(): void
    {
        $p = ['mode' => 'manual', 'area_id' => 10, 'count' => 2, 'duration' => 0, 'audience' => '', 'industry' => '', 'instructions' => ''];
        $a = $this->s->recommendations()->request($p, Actor::user(1));
        $b = $this->s->recommendations()->request($p, Actor::user(1));
        $this->assertSame($a, $b);
    }

    public function testRequestValidationAndPermissions(): void
    {
        $svc = $this->s->recommendations();
        foreach ([['area_id' => 999], ['count' => 0], ['count' => 11], ['duration' => 7], ['instructions' => 'see https://x.y']] as $bad) {
            try {
                $svc->request($bad + ['mode' => 'manual', 'area_id' => 10, 'count' => 1, 'duration' => 0, 'audience' => '', 'industry' => '', 'instructions' => ''], Actor::user(1));
                $this->fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException) {
            }
        }
        $this->expectException(\Datacrest\Automation\Foundation\Modules\PermissionDeniedException::class);
        $svc->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1], Actor::user(2));
    }

    public function testDailyLimit(): void
    {
        $this->c->settings()->set('auto_course.limits.recommendations_per_day', 2, Actor::cli());
        $this->expectExceptionMessage('Daily recommendation limit');
        $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 3], Actor::user(1));
    }

    public function testGapDiscoveryAcrossCatalogueSplitsByArea(): void
    {
        $jobs = $this->s->recommendations()->request(['mode' => 'gap', 'area_id' => 0, 'count' => 3], Actor::user(1), 'gap');
        $this->assertCount(3, $jobs);
        $areas = array_map(fn ($id) => json_decode($this->c->queue()->get($id)['payload'], true)['area_id'], $jobs);
        $this->assertSame([30, 20, 10], $areas);
    }

    private function createOne(string $title = 'Outcome Harvesting Training Course'): int
    {
        $this->ai->willReturn(['recommendations' => [self::item($title)]]);
        $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1], Actor::user(1));
        $this->runQueued();

        return (int) $this->db->table('course_recommendations')->where('title', $title)->get()->getRow()->id;
    }

    public function testDecisionsHistoryAndConcurrency(): void
    {
        $id  = $this->createOne();
        $svc = $this->s->recommendations();
        $r   = $svc->decide([$id], 'approve', Actor::user(1), 'Good fit');
        $this->assertSame([$id], $r['done']);
        $again = $svc->decide([$id], 'approve', Actor::user(1));
        $this->assertArrayHasKey($id, $again['failed'], 'second approval is refused, not repeated');
        $this->seeInDatabase('course_recommendations', ['id' => $id, 'status' => 'approved', 'decided_by' => 1, 'decision' => 'approved']);
        $this->seeInDatabase('automation_event_outbox', ['event_type' => 'CourseRecommendationApproved']);
        $this->assertSame(['created', 'approve'], array_column($svc->history($id), 'action'));

        $q = $svc->queueGeneration([$id], Actor::user(1)); // Milestone 3: generation available
        $this->assertSame([$id], $q['queued']);
        $this->seeInDatabase('course_recommendations', ['id' => $id, 'status' => 'queued_for_generation']);
        $this->assertArrayHasKey($id, $svc->queueGeneration([$id], Actor::user(1))['failed'], 'never queued twice');
    }

    public function testRejectedTitleIsNotSuggestedAgainUntilReconsidered(): void
    {
        $id = $this->createOne();
        $this->s->recommendations()->decide([$id], 'reject', Actor::user(1), 'Not our market');
        $this->ai->willReturn(['recommendations' => [self::item('Outcome Harvesting Training Course')]]);
        $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1, 'instructions' => 'again'], Actor::user(1));
        $this->runQueued();
        $second = $this->db->table('course_recommendations')->orderBy('id', 'DESC')->get()->getRowArray();
        $this->assertSame('duplicate', $second['status']);
        $this->assertSame('previously_rejected', $second['similarity_verdict']);

        $this->s->recommendations()->decide([$id], 'reconsider', Actor::user(1));
        $this->seeInDatabase('course_recommendations', ['id' => $id, 'status' => 'pending_review']);
    }

    public function testEditRevalidatesAndUsesOptimisticLock(): void
    {
        $id  = $this->createOne();
        $svc = $this->s->recommendations();
        $row = $svc->find($id);
        $res = $svc->edit($id, ['title' => 'Outcome Harvesting for NGO Programmes Training Course', 'duration' => 10], (int) $row['version'], Actor::user(1));
        $this->assertSame('Outcome Harvesting for NGO Programmes Training Course', $res['row']['title']);
        $this->assertSame('10', (string) $res['row']['duration']);
        $this->seeInDatabase('course_recommendation_history', ['recommendation_id' => $id, 'action' => 'edit']);

        try {
            $svc->edit($id, ['title' => 'Something Else'], (int) $row['version'], Actor::user(1));
            $this->fail('stale version accepted');
        } catch (TransitionException $e) {
            $this->assertStringContainsString('Someone else changed', $e->getMessage());
        }
        try {
            $svc->edit($id, ['title' => 'Monitoring & Evaluation'], (int) $res['row']['version'], Actor::user(1));
            $this->fail('duplicate title accepted');
        } catch (TransitionException $e) {
            $this->assertStringContainsString('matches course', $e->getMessage());
        }
    }

    public function testRegenerateReplacesOriginal(): void
    {
        $id = $this->createOne();
        $this->ai->willReturn(['recommendations' => [self::item('Most Significant Change Technique Training Course')]]);
        $this->s->recommendations()->regenerate([$id], Actor::user(1));
        $this->runQueued();
        $this->seeInDatabase('course_recommendations', ['id' => $id, 'status' => 'rejected']);
        $new = $this->db->table('course_recommendations')->where('replaces_id', $id)->get()->getRowArray();
        $this->assertSame('pending_review', $new['status']);
        $this->assertSame('regenerate', $new['source']);
        $this->assertStringContainsString('alternative to', $this->ai->calls[1]['request']->user);
    }

    public function testScheduleIsOffUntilEnabledThenRunsOncePerInterval(): void
    {
        $svc = $this->s->recommendations();
        $this->assertSame('off', $svc->runSchedule()['status']);
        $this->c->settings()->set('auto_course.scheduled_recommendations', true, Actor::cli());
        $this->c->settings()->set('auto_course.schedule.per_run', 2, Actor::cli());
        $this->assertSame('queued', $svc->runSchedule()['status']);
        $this->assertSame('not_due', $svc->runSchedule()['status']);
        $payload = json_decode($this->db->table('automation_jobs')->get()->getRow()->payload, true);
        $this->assertSame('scheduled', $payload['source']);
        $this->clock->advance(7 * 86400);
        $this->assertSame('queued', $svc->runSchedule()['status']);
    }

    public function testAiFailureLeavesNoPartialRows(): void
    {
        $this->ai->willThrow(new AiException('schema_mismatch', 'bad', true))->willThrow(new AiException('schema_mismatch', 'bad', true));
        $id = $this->s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1], Actor::user(1))[0];
        $this->runQueued();
        $this->clock->advance(3600);
        $this->runQueued();
        $this->assertSame('dead', $this->c->queue()->get($id)['status']);
        $this->seeNumRecords(0, 'course_recommendations', []);
    }
}
