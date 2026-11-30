<?php

namespace Datacrest\Automation\Tests\AutoSeo;

use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Datacrest\Automation\Modules\AutoSeo\Changes\SiteRules;
use Datacrest\Automation\Modules\AutoSeo\Crawl\PageClient;
use Datacrest\Automation\Modules\AutoSeo\Crawl\PageResponse;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use InvalidArgumentException;
use RuntimeException;

/** Phase Two milestone S4: applying approved duplicate decisions to the site, with versions, checks and undo. */
final class ChangesTest extends AutomationTestCase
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
        // 1+2 share a slug; 3, 4, 5 mean the same (one group); 6 is different.
        $c = [[1, 'IFRS Training Course', 'ifrs', 20], [2, 'IFRS Training Course', 'ifrs', 20], [3, 'M&E Training', 'm-e', 10],
            [4, 'Monitoring and Evaluation Training', 'm-and-e', 10], [5, 'M and E Masterclass', 'm-and-e-master', 10], [6, 'Aviation Safety', 'aviation', 10]];
        foreach ($c as [$id, $t, $s, $a]) {
            $this->db->query("INSERT INTO courses VALUES (?, ?, ?, ?, 1, '2026-11-01 10:00:00', NULL, 'Intro')", [$id, $t, $s, $a]);
        }
        $this->db->query("INSERT INTO courseschedules (courseID, startDate) VALUES (4, '2027-01-10')");
        $this->db->query('INSERT INTO courseapplications (courseID) VALUES (2), (5), (5), (3)');
        $base = $this->unit(array_map(static fn ($i) => sin($i + 1), range(0, 127)));
        $vec  = [3 => $base, 4 => $this->nudge($base, 0.10), 5 => $this->nudge($base, 0.20), 6 => $this->unit(array_map(static fn ($i) => cos($i * 7 + 3), range(0, 127)))];
        foreach ($vec as $id => $v) {
            $this->db->query("INSERT INTO course_title_embeddings (brand_code, source, ref_id, area_id, model, dims, text_hash, vec, created_at, updated_at)
                VALUES ('SFA', 'course', ?, 10, 'text-embedding-3-small', 128, ?, ?, NOW(), NOW())", [$id, sha1((string) $id), pack('g*', ...$v)]);
        }
        $this->c->brands()->syncFromConfig('sheet123');
        $this->c->registry()->register('AUTO_SEO_GEO');
        $this->c->entitlements()->setEnabled('AUTO_SEO_GEO', true, Actor::cli());
        $this->c->settings()->set('auto_seo_geo.enabled', true, Actor::cli());
        $this->c->settings()->set('auto_seo_geo.changes.enabled', true, Actor::cli());
        AutoSeoServices::for($this->c)->afterChange = function (): void {
            $this->cleared++;
        };
    }

    protected function tearDown(): void
    {
        // The S4 migration refuses to drop its tables while changes are applied (the test framework re-installs between tests).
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

    private function unit(array $v): array
    {
        $n = sqrt(array_sum(array_map(static fn ($x) => $x * $x, $v)));

        return array_map(static fn ($x) => $x / $n, $v);
    }

    private function nudge(array $v, float $eps): array
    {
        return $this->unit(array_map(static fn ($x, $i) => $x + $eps * ($i % 2 ? 0.09 : -0.09), $v, array_keys($v)));
    }

    private function search(): void
    {
        $f   = AutoSeoServices::for($this->c)->duplicates();
        $run = $f->start('cli');
        $n   = 0;
        while (! $f->step($run, 30)) {
            $this->assertLessThan(100, ++$n);
        }
    }

    private function groupId(string $kind): int
    {
        return (int) $this->db->table('seo_dup_groups')->select('id')->where('kind', $kind)->get()->getRow('id');
    }

    /** Decides and approves a group (two different people). */
    private function approved(string $kind, string $decision, int $keep): int
    {
        $id = $this->groupId($kind);
        $d  = AutoSeoServices::for($this->c)->decisions();
        $d->decide($id, $decision, $keep, '', Actor::user(4));
        $d->approve($id, Actor::user(7));

        return $id;
    }

    private function courseStatus(int $course): int
    {
        return (int) $this->db->query('SELECT status FROM courses WHERE courseID = ?', [$course])->getRow('status');
    }

    private function activeRules(): array
    {
        return $this->db->query('SELECT from_slug, code, to_slug FROM seo_redirects WHERE active = 1 ORDER BY from_slug')->getResultArray();
    }

    public function testMergeIsAppliedVersionedAndUndone(): void
    {
        $this->search();
        $gid = $this->approved('meaning', 'merge', 5);
        $ch  = AutoSeoServices::for($this->c)->changes();

        $plan = $ch->plan(AutoSeoServices::for($this->c)->decisions()->get($gid));
        $this->assertTrue($plan['ok'], implode(' ', $plan['problems']));
        $this->assertSame(['keep', 'unpublish', 'unpublish'], array_column($plan['items'], 'action'));
        $this->assertSame([['from' => 'm-e', 'code' => 301, 'to' => 'm-and-e-master'], ['from' => 'm-and-e', 'code' => 301, 'to' => 'm-and-e-master']], $plan['rules']);
        $this->assertCount(2, $plan['warnings'], 'only the courses being unpublished: #3 has an application, #4 an upcoming date');

        $r = $ch->applyGroup($gid, Actor::user(7));
        $this->assertSame('applied', $r['status']);
        $this->assertSame([0, 0, 1, 1], [$this->courseStatus(3), $this->courseStatus(4), $this->courseStatus(5), $this->courseStatus(6)]);
        $this->assertSame([['from_slug' => 'm-and-e', 'code' => '301', 'to_slug' => 'm-and-e-master'], ['from_slug' => 'm-e', 'code' => '301', 'to_slug' => 'm-and-e-master']],
            $this->activeRules());
        $this->assertSame(['unpublish', 'unpublish', 'redirect', 'redirect'], array_column($r['versions'], 'action'));
        $this->assertEquals(['status' => 1, 'title' => 'M&E Training'], json_decode($r['versions'][0]['before_json'], true));
        $this->assertSame('applied', AutoSeoServices::for($this->c)->decisions()->get($gid)['status']);
        $this->assertSame(7, (int) $r['approved_by']);
        $this->assertSame(1, $this->cleared, 'site cache cleared once');
        $this->assertSame('Intro', $this->db->query('SELECT introText FROM courses WHERE courseID = 3')->getRow('introText'), 'only the status changes');
        $this->assertSame(1, $this->db->table('automation_audit_logs')->where('action', 'seo.change_applied')->countAllResults());

        // The site sees the rules.
        $cfg = config(\Datacrest\Automation\Config\Automation::class);
        $was = $cfg->brandCode;
        $cfg->brandCode = 'SFA';
        try {
            cache()->delete(SiteRules::cacheKey('SFA'));
            $this->assertSame(['code' => 301, 'to' => 'm-and-e-master'], SiteRules::forSlug('m-e'));
            $this->assertNull(SiteRules::forSlug('m-and-e-master'));
        } finally {
            $cfg->brandCode = $was;
            cache()->delete(SiteRules::cacheKey('SFA'));
        }

        // Applying twice is refused, so is a new decision while applied.
        $this->expectExceptionOnce(fn () => $ch->applyGroup($gid, Actor::user(7)), 'already been applied');
        $this->expectExceptionOnce(fn () => AutoSeoServices::for($this->c)->decisions()->decide($gid, 'keep_all', null, '', Actor::user(4)), 'Undo the change first');

        // Undo restores everything.
        $u = $ch->undo((int) $r['id'], 'test', Actor::user(7));
        $this->assertSame('reverted', $u['status']);
        $this->assertSame([1, 1, 1], [$this->courseStatus(3), $this->courseStatus(4), $this->courseStatus(5)]);
        $this->assertSame([], $this->activeRules());
        $this->assertSame(['reverted'], array_values(array_unique(array_column($u['versions'], 'status'))));
        $this->assertSame('approved', AutoSeoServices::for($this->c)->decisions()->get($gid)['status']);
        $this->assertSame(2, $this->cleared);
        $this->expectExceptionOnce(fn () => $ch->undo((int) $r['id'], '', Actor::user(7)), 'Only an applied change');

        // It can be applied again after the undo (reverted versions do not count for the cool-down), with fresh rule rows.
        $again = $ch->applyGroup($gid, Actor::user(7));
        $this->assertSame('applied', $again['status']);
        $this->assertCount(2, $this->activeRules());
        $this->assertSame(4, (int) $this->db->table('seo_redirects')->countAllResults(), 'old rule rows are kept (inactive) for the history');
    }

    public function testSameAddressGroupKeepingTheNewerCourseNeedsNoRule(): void
    {
        $this->search();
        $gid = $this->approved('slug', 'unpublish_others', 2);
        $r   = AutoSeoServices::for($this->c)->changes()->applyGroup($gid, Actor::user(7));
        $this->assertSame([0, 1], [$this->courseStatus(1), $this->courseStatus(2)]);
        $this->assertSame([], $this->activeRules(), '/course/ifrs now opens #2, the only published course with that address');
        $this->assertCount(1, $r['versions']);
    }

    public function testApplyIsRefusedWhenItIsNotSafe(): void
    {
        $this->search();
        $ch  = AutoSeoServices::for($this->c)->changes();
        $gid = $this->groupId('meaning');
        $d   = AutoSeoServices::for($this->c)->decisions();

        $d->decide($gid, 'merge', 5, '', Actor::user(4));
        $this->expectExceptionOnce(fn () => $ch->applyGroup($gid, Actor::user(7)), 'Only an approved decision');
        $d->approve($gid, Actor::user(7));

        $this->c->settings()->set('auto_seo_geo.changes.enabled', false, Actor::cli());
        $this->expectExceptionOnce(fn () => $ch->applyGroup($gid, Actor::user(7)), 'switched off');
        $this->c->settings()->set('auto_seo_geo.changes.enabled', true, Actor::cli());

        // Someone edited a course since the search.
        $this->db->query("UPDATE courses SET slug = 'm-e-2026' WHERE courseID = 3");
        $this->expectExceptionOnce(fn () => $ch->applyGroup($gid, Actor::user(7)), 'changed its address');
        $this->db->query("UPDATE courses SET slug = 'm-e' WHERE courseID = 3");

        // Daily limit.
        $this->c->settings()->set('auto_seo_geo.changes.daily_cap', 1, Actor::cli());
        $this->expectExceptionOnce(fn () => $ch->applyGroup($gid, Actor::user(7)), 'Daily limit');
        $this->c->settings()->set('auto_seo_geo.changes.daily_cap', 100, Actor::cli());

        // No redirect chains: an address that already receives redirects is not redirected again.
        $this->db->table('seo_redirects')->insert(['brand_code' => 'SFA', 'from_slug' => 'older-m-e', 'code' => 301, 'to_slug' => 'm-e', 'request_id' => 999,
            'active' => 1, 'created_at' => '2026-11-01 00:00:00']);
        $this->expectExceptionOnce(fn () => $ch->applyGroup($gid, Actor::user(7)), 'receives redirects');
        $this->db->table('seo_redirects')->where('from_slug', 'older-m-e')->delete();

        // Not applicable decisions.
        $sid = $this->approved('slug', 'retitle', 1);
        $this->assertFalse($ch->plan($d->get($sid))['ok']);

        // Nothing was changed by any refusal.
        $this->assertSame([1, 1, 1, 1, 1, 1], array_map(fn ($i) => $this->courseStatus($i), range(1, 6)));
        $this->assertSame(0, (int) $this->db->table('seo_change_requests')->countAllResults());
        $this->assertSame(0, $this->cleared);
    }

    public function testUndoIsRefusedWhenSomeoneChangedTheCourseSince(): void
    {
        $this->search();
        $gid = $this->approved('meaning', 'unpublish_others', 5);
        $ch  = AutoSeoServices::for($this->c)->changes();
        $r   = $ch->applyGroup($gid, Actor::user(7));
        $this->assertSame([['from_slug' => 'm-and-e', 'code' => '410', 'to_slug' => null], ['from_slug' => 'm-e', 'code' => '410', 'to_slug' => null]], $this->activeRules());

        $this->db->query('UPDATE courses SET status = 1 WHERE courseID = 3'); // republished by hand
        $this->expectExceptionOnce(fn () => $ch->undo((int) $r['id'], '', Actor::user(7)), 'no longer unpublished');
        $this->assertSame(0, $this->courseStatus(4), 'all or nothing: #4 stays unpublished');
        $this->assertCount(2, $this->activeRules());
        $this->assertSame('applied', $ch->get((int) $r['id'])['status']);

        // The module cannot be uninstalled while changes are applied.
        $u = new \Datacrest\Automation\Foundation\Support\Uninstaller($this->db);
        $this->expectExceptionOnce(fn () => $u->rollback(1), 'undo them first');
        $this->assertTrue($this->db->tableExists('seo_redirects', false));
    }

    public function testSearchKeepsAppliedGroupsAndCheckReadsTheAddresses(): void
    {
        $this->search();
        $gid = $this->approved('meaning', 'merge', 5);
        $ch  = AutoSeoServices::for($this->c)->changes();
        $r   = $ch->applyGroup($gid, Actor::user(7));

        $this->search(); // #3 and #4 are unpublished now: the group is no longer found, but stays "applied"
        $this->assertSame('applied', AutoSeoServices::for($this->c)->decisions()->get($gid)['status']);

        $site = new class () implements PageClient {
            public array $answers = [];

            public function get(string $url): PageResponse
            {
                return $this->answers[parse_url($url, PHP_URL_PATH)] ?? new PageResponse(404);
            }
        };
        $site->answers = ['/course/m-e' => new PageResponse(301, '', ['location' => 'https://example.test/course/m-and-e-master']),
            '/course/m-and-e' => new PageResponse(200), '/course/m-and-e-master' => new PageResponse(200)];
        $out = $ch->check((int) $r['id'], $site, 'https://example.test/');
        $this->assertSame([true, false, true], array_column($out, 'ok'));
        $this->assertSame('/course/m-and-e', $out[1]['path']);
        $this->assertCount(3, $ch->get((int) $r['id'])['checks']);

        $ch->undo((int) $r['id'], '', Actor::user(7));
        $this->search();
        $this->assertSame('approved', AutoSeoServices::for($this->c)->decisions()->get($gid)['status'], 'found again with the same courses: still approved');
    }

    private function expectExceptionOnce(callable $fn, string $contains): void
    {
        try {
            $fn();
            $this->fail("Expected an exception containing “{$contains}”.");
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
        }
    }
}
