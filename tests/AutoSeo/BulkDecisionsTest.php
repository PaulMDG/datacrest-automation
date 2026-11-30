<?php

namespace Datacrest\Automation\Tests\AutoSeo;

use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Datacrest\Automation\Modules\AutoSeo\Catalogue\BulkDecisions;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use InvalidArgumentException;

/** Bulk decide / approve / apply of safe same-address duplicate groups (S7 + S4). */
final class BulkDecisionsTest extends AutomationTestCase
{
    private int $cleared = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropSite();
        $this->db->query('CREATE TABLE courses (courseID INT PRIMARY KEY, courseName VARCHAR(255), slug VARCHAR(250), facultyID INT, status INT,
            dateCreated DATETIME NULL, dateModified DATETIME NULL, introText TEXT NULL)');
        $this->db->query('CREATE TABLE courseschedules (scheduleID INT AUTO_INCREMENT PRIMARY KEY, courseID INT, startDate DATE)');
        $this->db->query('CREATE TABLE courseapplications (id INT AUTO_INCREMENT PRIMARY KEY, courseID INT)');
        $this->db->query('CREATE TABLE faculties (facultyID INT PRIMARY KEY, facultyName VARCHAR(255))');
        $this->db->query("INSERT INTO faculties VALUES (10, 'M&E'), (20, 'Finance')");
        $c = [
            [1, 'IFRS Training Course', 'ifrs', 20], [2, 'IFRS Training Course', 'ifrs', 10],          // safe (hidden copy in another area)
            [3, 'Excel Training', 'excel', 10], [4, 'EXCEL  training', 'excel', 10], [5, 'Excel Training', 'excel', 10], // safe (titles equal ignoring case/spaces)
            [6, 'GIS Course', 'gis', 10], [7, 'GIS Course', 'gis', 10],                                 // hidden copy has an application
            [8, 'AML Course', 'aml', 20], [9, 'AML and CFT Course', 'aml', 20],                         // titles differ
            [10, 'Tax Course', 'tax', 20], [11, 'Tax Course', 'tax', 20],                               // only the hidden copy has dates
            [12, 'Unique Course', 'unique', 10],
        ];
        foreach ($c as [$id, $t, $s, $a]) {
            $this->db->query("INSERT INTO courses VALUES (?, ?, ?, ?, 1, '2026-11-01 10:00:00', NULL, 'Intro')", [$id, $t, $s, $a]);
        }
        $this->db->query("INSERT INTO courseschedules (courseID, startDate) VALUES (1, '2099-01-10'), (2, '2099-02-10'), (11, '2099-03-10')");
        $this->db->query('INSERT INTO courseapplications (courseID) VALUES (7), (1)');
        $this->c->brands()->syncFromConfig('sheet123');
        $this->c->registry()->register('AUTO_SEO_GEO');
        $this->c->entitlements()->setEnabled('AUTO_SEO_GEO', true, Actor::cli());
        $this->c->settings()->set('auto_seo_geo.enabled', true, Actor::cli());
        $this->c->settings()->set('auto_seo_geo.changes.enabled', true, Actor::cli());
        AutoSeoServices::for($this->c)->afterChange = function (): void {
            $this->cleared++;
        };
        $f   = AutoSeoServices::for($this->c)->duplicates();
        $run = $f->start('cli');
        $n   = 0;
        while (! $f->step($run, 30)) {
            $this->assertLessThan(100, ++$n);
        }
    }

    protected function tearDown(): void
    {
        if ($this->db->tableExists('seo_change_requests', false)) {
            $this->db->query("UPDATE seo_change_requests SET status = 'reverted'");
        }
        $this->dropSite();
        parent::tearDown();
    }

    private function dropSite(): void
    {
        foreach (['courses', 'courseschedules', 'courseapplications', 'faculties'] as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }

    private function bulk(): BulkDecisions
    {
        return AutoSeoServices::for($this->c)->bulk();
    }

    private function gid(string $slug): int
    {
        return (int) $this->db->table('seo_dup_groups')->select('id')->where(['kind' => 'slug', 'group_key' => $slug])->get()->getRow('id');
    }

    private function statuses(): array
    {
        return array_map('intval', array_column($this->db->query('SELECT status FROM courses ORDER BY courseID')->getResultArray(), 'status'));
    }

    public function testSafeGroupsAreDecidedApprovedAndAppliedInThreeSteps(): void
    {
        $r = $this->bulk()->review('decide');
        $this->assertSame([$this->gid('excel'), $this->gid('ifrs')], array_column($r['safe'], 'id'));
        $this->assertSame(3, $r['courses']);
        $this->assertSame(['keep' => 3, 'retire' => [4, 5]], array_intersect_key($r['safe'][0], ['keep' => 1, 'retire' => 1]));
        $this->assertSame(2, $r['safe'][1]['areas']);
        $reasons = array_column($r['skipped'], 'reason', 'slug');
        $this->assertStringContainsString('1 application', $reasons['gis']);
        $this->assertStringContainsString('titles differ', $reasons['aml']);
        $this->assertStringContainsString('Only the hidden copies have upcoming dates', $reasons['tax']);

        $d = $this->bulk()->decideAll($r['hash'], Actor::user(4));
        $this->assertSame(2, $d['done']);
        $g = AutoSeoServices::for($this->c)->decisions()->get($this->gid('ifrs'));
        $this->assertSame(['decided', 'merge', '1', BulkDecisions::NOTE], [$g['status'], $g['decision'], (string) $g['decision_keep'], $g['decision_note']]);
        $this->assertSame([], $this->bulk()->review('decide')['safe'], 'decided groups leave the first step');
        $this->assertSame(1, $this->db->table('automation_audit_logs')->where('action', 'seo.duplicates_bulk_decided')->countAllResults());
        $this->assertSame(array_fill(0, 12, 1), $this->statuses(), 'deciding changes nothing on the site');

        $a = $this->bulk()->review('approve');
        $this->assertCount(2, $a['safe']);
        $this->assertSame(2, $this->bulk()->approveAll($a['hash'], Actor::user(4))['done']);
        $this->assertSame('approved', AutoSeoServices::for($this->c)->decisions()->get($this->gid('excel'))['status']);
        $this->assertSame(array_fill(0, 12, 1), $this->statuses(), 'approving changes nothing on the site');

        $p   = $this->bulk()->review('apply');
        $out = $this->bulk()->applyAll($p['hash'], Actor::user(4));
        $this->assertSame(2, $out['done']);
        $this->assertSame(0, $out['waiting']);
        $this->assertSame([1, 0, 1, 0, 0, 1, 1, 1, 1, 1, 1, 1], $this->statuses());
        $this->assertSame(0, $this->db->table('seo_redirects')->countAllResults(), 'a shared address needs no rule');
        $this->assertSame(1, $this->cleared, 'site cache cleared once for the whole batch');
        $this->assertSame('applied', AutoSeoServices::for($this->c)->decisions()->get($this->gid('ifrs'))['status']);
        $this->assertSame([], $this->bulk()->review('apply')['safe']);

        // Each group is its own change: one can be undone alone.
        $ch = AutoSeoServices::for($this->c)->changes();
        $ch->undo($out['changes'][0], 'test', Actor::user(4));
        $this->assertSame([1, 0, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1], $this->statuses());
    }

    public function testTheListShownIsTheListActedOn(): void
    {
        $r = $this->bulk()->review('decide');
        $this->db->query('INSERT INTO courseapplications (courseID) VALUES (5)'); // a hidden Excel copy gets an application meanwhile
        try {
            $this->bulk()->decideAll($r['hash'], Actor::user(4));
            $this->fail('changed list accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('The list changed', $e->getMessage());
        }
        $this->assertSame(0, $this->db->table('seo_dup_groups')->where('status', 'decided')->countAllResults(), 'nothing decided');

        try {
            $this->bulk()->approveAll($r['hash'], Actor::user(4));
            $this->fail('approve with nothing to approve');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('nothing to do', $e->getMessage());
        }
        $fresh = $this->bulk()->review('decide');
        $this->assertSame([$this->gid('ifrs')], array_column($fresh['safe'], 'id'));
        $this->assertNotSame($r['hash'], $fresh['hash']);
    }

    public function testLaterStepsRecheckAndOnlyTakeBulkDecisions(): void
    {
        $this->bulk()->decideAll($this->bulk()->review('decide')['hash'], Actor::user(4));
        // A hand-made decision is not picked up by the bulk approve step.
        AutoSeoServices::for($this->c)->decisions()->decide($this->gid('tax'), 'merge', 10, 'by hand', Actor::user(4));
        $this->db->query('INSERT INTO courseapplications (courseID) VALUES (4)'); // after the decision, before approval

        $a = $this->bulk()->review('approve');
        $this->assertSame([$this->gid('ifrs')], array_column($a['safe'], 'id'));
        $this->assertSame([$this->gid('excel')], array_column($a['skipped'], 'id'));
        $this->bulk()->approveAll($a['hash'], Actor::user(4));
        $this->assertSame('decided', AutoSeoServices::for($this->c)->decisions()->get($this->gid('excel'))['status']);
        $this->assertSame('decided', AutoSeoServices::for($this->c)->decisions()->get($this->gid('tax'))['status']);
    }

    public function testApplyStopsAtTheDailyLimitAndTheRestWaits(): void
    {
        $this->c->settings()->set('auto_seo_geo.changes.daily_cap', 2, Actor::cli());
        $this->bulk()->decideAll($this->bulk()->review('decide')['hash'], Actor::user(4));
        $this->bulk()->approveAll($this->bulk()->review('approve')['hash'], Actor::user(4));

        $out = $this->bulk()->applyAll($this->bulk()->review('apply')['hash'], Actor::user(4));
        $this->assertSame(['done' => 1, 'waiting' => 1], ['done' => $out['done'], 'waiting' => $out['waiting']]);
        $this->assertSame([1, 1, 1, 0, 0], array_slice($this->statuses(), 0, 5), 'Excel (2 copies) fits, IFRS waits');
        $this->assertSame(0, AutoSeoServices::for($this->c)->changes()->roomToday());
        $this->assertSame([$this->gid('ifrs')], array_column($this->bulk()->review('apply')['safe'], 'id'));
    }

    public function testApplyIsRefusedWhenSwitchedOff(): void
    {
        $this->bulk()->decideAll($this->bulk()->review('decide')['hash'], Actor::user(4));
        $this->bulk()->approveAll($this->bulk()->review('approve')['hash'], Actor::user(4));
        $this->c->settings()->set('auto_seo_geo.changes.enabled', false, Actor::cli());

        $out = $this->bulk()->applyAll($this->bulk()->review('apply')['hash'], Actor::user(4));
        $this->assertSame(0, $out['done']);
        $this->assertCount(2, $out['failed']);
        $this->assertStringContainsString('switched off', $out['failed'][0]['reason']);
        $this->assertSame(array_fill(0, 12, 1), $this->statuses());
        $this->assertSame(0, $this->cleared);
    }

    public function testAStepStopsAtItsTimeBudgetAndTheRestStaysListed(): void
    {
        $b = $this->bulk();
        $b->budget = 0.0;
        $out = $b->decideAll($b->review('decide')['hash'], Actor::user(4));
        $this->assertSame(['done' => 1, 'more' => 1], ['done' => $out['done'], 'more' => $out['more']], 'one per press even without time left');
        $this->assertCount(1, $b->review('decide')['safe'], 'nothing lost: the rest waits for the next press');
        $b->budget = 45.0;
    }
}
