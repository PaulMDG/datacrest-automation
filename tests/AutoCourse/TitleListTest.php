<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Generate\TitleList;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use Datacrest\Automation\Tests\Support\CatalogueFixture;
use InvalidArgumentException;

/** Title list: staff paste titles; they are checked, wait, and are started within the daily generation limit. */
final class TitleListTest extends AutomationTestCase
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

    public function testTitlesKeepTheirWordingAndEndWithTrainingCourse(): void
    {
        $this->assertSame('Outcome Harvesting Training Course', TitleList::cleanTitle('1. Outcome Harvesting'));
        $this->assertSame('Data Analysis with Power BI Training Course', TitleList::cleanTitle('- Data Analysis with Power BI Course'));
        $this->assertSame('GIS for Health Training Course', TitleList::cleanTitle('• GIS for Health Training'));
        $this->assertSame('Climate Finance Training Course', TitleList::cleanTitle('Climate Finance Training Course'));
        $this->assertSame('', TitleList::cleanTitle('  2)  '));
        $p = TitleList::parse("Outcome Harvesting\n\nClimate Finance | 10\n", 5);
        $this->assertSame([5, 10], array_column($p, 'duration'));
        $this->assertSame('Climate Finance Training Course', $p[1]['title']);
    }

    public function testAddedTitlesAreCheckedThenStartedWithinTheDailyLimit(): void
    {
        $this->c->settings()->set('auto_course.limits.generations_per_day', 2, Actor::cli());
        $list = $this->s->titleList();
        $r    = $list->add("Most Significant Change Technique\nOutcome Harvesting for NGOs\nMonitoring and Evaluation\nMost significant change technique\nRipple Effects Mapping",
            10, 5, 'client_request', 'Client works with county health teams', Actor::user(1));

        $this->assertSame(3, $r['added']);
        $this->assertSame(2, $r['queued'], 'started at once, up to the daily limit');
        $reasons = array_column($r['skipped'], 'reason', 'title');
        $this->assertStringContainsString('matches an existing course', $reasons['Monitoring and Evaluation Training Course']);
        $this->assertSame('twice in this list', $reasons['Most significant change technique Training Course']);

        $g = $this->db->table('course_generations')->orderBy('id')->get()->getResultArray();
        $this->assertSame(['Most Significant Change Technique Training Course', 'Outcome Harvesting for NGOs Training Course'], array_column($g, 'title'));
        $this->assertSame(['list', 'list'], array_column($g, 'source'));
        $this->assertSame('Client works with county health teams', $g[0]['instructions']);
        $this->assertEquals(['waiting' => 1, 'queued' => 2, 'skipped' => 2, 'removed' => 0], $list->counts());

        // Nothing more today; the next day the last one starts.
        $this->assertSame(0, $list->feed()['queued']);
        $this->clock->advance(86400);
        $this->assertSame(['queued' => 1, 'skipped' => 0, 'waiting' => 0], $list->feed());
        $this->assertSame(3, $this->db->table('course_generations')->where('source', 'list')->countAllResults());
    }

    public function testATitleAlreadyWaitingIsNotAddedTwiceAndCanBeRemoved(): void
    {
        $this->c->settings()->set('auto_course.limits.generations_per_day', 0, Actor::cli());
        $list = $this->s->titleList();
        $this->assertSame(1, $list->add('Ripple Effects Mapping', 10, 10, 'industry', '', Actor::user(1))['added']);
        $again = $list->add('Ripple Effects Mapping Course', 10, 10, 'industry', '', Actor::user(1));
        $this->assertSame('already in the title list', $again['skipped'][0]['reason']);

        $id = (int) $this->db->table('course_title_requests')->where('status', 'waiting')->get()->getRow('id');
        $list->remove($id, Actor::user(1));
        $this->assertFalse($list->hasWaiting());
        $this->expectException(InvalidArgumentException::class);
        $list->remove($id, Actor::user(1));
    }

    public function testNothingStartsWhilePausedOrSwitchedOff(): void
    {
        $list = $this->s->titleList();
        $this->c->settings()->set('auto_course.paused', true, Actor::cli());
        $this->assertSame(1, $list->add('Ripple Effects Mapping', 10, 5, 'other', '', Actor::user(1))['added']);
        $this->assertSame(0, $list->feed()['queued']);
        $this->assertTrue($list->hasWaiting(), 'the title keeps waiting');
        $this->c->settings()->set('auto_course.paused', false, Actor::cli());
        $this->assertSame(1, $list->feed()['queued']);
    }

    public function testANewAreaWithoutCoursesCanBeChosenAndUnnamedAreasAreNot(): void
    {
        // The site's area table as on live: a status column, a new empty area, an inactive one, and courses under a deleted area.
        $this->db->query('ALTER TABLE faculties ADD facultyStatus INT NOT NULL DEFAULT 1');
        $this->db->query("INSERT INTO faculties (facultyID, facultyName, facultyStatus) VALUES (74, 'TRADE AND TRADE POLICY TRAINING COURSES', 1), (75, 'Old Area Courses', 0)");
        $this->db->query("INSERT INTO courses (facultyID, courseName, slug, duration, status) VALUES (38, 'Orphan Algorithms Training Course', 'orphan-algorithms', 5, 1)");
        $this->s->index()->refresh(true);

        $areas = array_column($this->s->analysis()->areas(), null, 'area_id');
        $ids = array_keys($areas);
        sort($ids);
        $this->assertSame([10, 20, 30, 74], $ids);
        $this->assertSame(0, $areas[74]['courses']);
        $this->assertArrayNotHasKey(38, $areas, 'courses under a deleted area do not make a nameless area');
        $this->assertArrayNotHasKey(75, $areas, 'inactive areas are not offered');
        $this->assertSame(7, $areas[10]['courses']);

        $r = $this->s->titleList()->add('Trade Facilitation and Customs Modernisation', 74, 5, 'client_request', '', Actor::user(1));
        $this->assertSame(1, $r['added'], json_encode($r['skipped']));
        $this->assertNotContains(74, $this->s->analysis()->pickGapAreas(10), 'automatic recommendations skip empty areas');
        $this->assertContains(74, $this->s->analysis()->pickGapAreas(10, [74]), 'unless it is a priority area');
    }

    public function testTitlesBeyondTheTimeLimitWaitAndAreCheckedWhenTheyStart(): void
    {
        $this->c->settings()->set('auto_course.limits.generations_per_day', 0, Actor::cli());
        $list = $this->s->titleList();
        $list->checkBudget = 0.0;
        $r = $list->add("Ripple Effects Mapping\nMonitoring and Evaluation\nMost Significant Change Technique\nRipple effects mapping", 10, 5, 'client_request', '', Actor::user(1));
        $this->assertSame(['added' => 3, 'unchecked' => 2], ['added' => $r['added'], 'unchecked' => $r['unchecked']], 'first title fully checked, the rest wait');
        $this->assertSame('twice in this list', $r['skipped'][0]['reason'], 'the quick checks still run on every line');

        $this->c->settings()->set('auto_course.limits.generations_per_day', 10, Actor::cli());
        $f = $list->feed();
        $this->assertSame(['queued' => 2, 'skipped' => 1, 'waiting' => 0], $f);
        $this->assertStringContainsString('existing course', (string) $this->db->table('course_title_requests')
            ->where('title', 'Monitoring and Evaluation Training Course')->get()->getRow('reason'));
    }

    public function testUpToAThousandTitles(): void
    {
        $this->assertSame(1000, TitleList::MAX_LINES);
        $this->expectExceptionMessage('At most 1,000 titles');
        $this->s->titleList()->add(implode("\n", array_map(static fn ($i) => "Topic {$i}", range(1, 1001))), 10, 5, 'other', '', Actor::user(1));
    }

    public function testEmptyOrTooLongListsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->s->titleList()->add("\n \n", 10, 5, 'client_request', '', Actor::user(1));
    }
}
