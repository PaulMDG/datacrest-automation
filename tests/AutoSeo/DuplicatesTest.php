<?php

namespace Datacrest\Automation\Tests\AutoSeo;

use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Datacrest\Automation\Modules\AutoSeo\Catalogue\DuplicateFinder;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use InvalidArgumentException;

/** Phase Two milestone S7: duplicate-course search (same address, same meaning) and the decision workflow. */
final class DuplicatesTest extends AutomationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->dropSite();
        $this->db->query('CREATE TABLE courses (courseID INT PRIMARY KEY, courseName VARCHAR(255), slug VARCHAR(250), facultyID INT, status INT,
            dateCreated DATETIME NULL, dateModified DATETIME NULL)');
        $this->db->query('CREATE TABLE courseschedules (scheduleID INT AUTO_INCREMENT PRIMARY KEY, courseID INT, startDate DATE)');
        $this->db->query('CREATE TABLE courseapplications (id INT AUTO_INCREMENT PRIMARY KEY, courseID INT)');
        $this->db->query('CREATE TABLE faculties (facultyID INT PRIMARY KEY, facultyName VARCHAR(255))');
        $this->db->query("INSERT INTO faculties VALUES (10, 'M&E'), (20, 'Finance')");
        // 1+2 share a slug; 3,4,5 mean the same (4~3, 5~4 → one group); 6 is different; 7 is in another area; 8 unpublished
        $c = [[1, 'IFRS Training Course', 'ifrs', 20], [2, 'IFRS Training Course', 'ifrs', 20], [3, 'M&E Training', 'm-e', 10],
            [4, 'Monitoring and Evaluation Training', 'm-and-e', 10], [5, 'M and E Masterclass', 'm-and-e-master', 10],
            [6, 'Aviation Safety', 'aviation', 10], [7, 'M&E for Banks', 'm-e-banks', 20], [8, 'Old M&E', 'old', 10]];
        foreach ($c as [$id, $t, $s, $a]) {
            $this->db->query("INSERT INTO courses VALUES (?, ?, ?, ?, ?, '2026-11-01 10:00:00', NULL)", [$id, $t, $s, $a, $id === 8 ? 0 : 1]);
        }
        $this->db->query("INSERT INTO courseschedules (courseID, startDate) VALUES (4, '2026-12-10'), (4, '2027-01-10'), (3, '2026-01-01')");
        $this->db->query('INSERT INTO courseapplications (courseID) VALUES (2), (5), (5)');
        // Unit vectors (dims 128): 3, 4, 5 close; 6 orthogonal; 7 identical to 3 but another area; 8 identical but unpublished.
        $base = $this->unit(array_map(static fn ($i) => sin($i + 1), range(0, 127)));
        $vec  = [3 => $base, 4 => $this->nudge($base, 0.10), 5 => $this->nudge($base, 0.20), 6 => $this->unit(array_map(static fn ($i) => cos($i * 7 + 3), range(0, 127))),
            7 => $base, 8 => $base];
        $area = [3 => 10, 4 => 10, 5 => 10, 6 => 10, 7 => 20, 8 => 10];
        foreach ($vec as $id => $v) {
            $this->db->query("INSERT INTO course_title_embeddings (brand_code, source, ref_id, area_id, model, dims, text_hash, vec, created_at, updated_at)
                VALUES ('SFA', 'course', ?, ?, 'text-embedding-3-small', 128, ?, ?, NOW(), NOW())", [$id, $area[$id], sha1((string) $id), pack('g*', ...$v)]);
        }
        $this->c->brands()->syncFromConfig('sheet123');
        $this->c->registry()->register('AUTO_SEO_GEO');
        $this->c->entitlements()->setEnabled('AUTO_SEO_GEO', true, Actor::cli());
        $this->c->settings()->set('auto_seo_geo.enabled', true, Actor::cli());
    }

    protected function tearDown(): void
    {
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

    /** A vector whose cosine with $v is about 1 - eps²/2. */
    private function nudge(array $v, float $eps): array
    {
        return $this->unit(array_map(static fn ($x, $i) => $x + $eps * ($i % 2 ? 0.09 : -0.09), $v, array_keys($v)));
    }

    private function search(float $min = 0.95, int $seconds = 30): array
    {
        $this->c->settings()->set('auto_seo_geo.duplicates.min_similarity', $min, Actor::cli());
        $f   = AutoSeoServices::for($this->c)->duplicates();
        $run = $f->start('cli');
        $n   = 0;
        while (! $f->step($run, $seconds)) {
            $this->assertLessThan(100, ++$n);
        }

        return $f->runs(1)[0]['stats'];
    }

    private function group(string $kind): array
    {
        $g = $this->db->table('seo_dup_groups')->where('kind', $kind)->where('status <>', 'gone')->get()->getResultArray();
        foreach ($g as &$r) {
            $r['facts'] = json_decode($r['facts'], true);
        }

        return $g;
    }

    public function testFindsSameAddressAndSameMeaningGroups(): void
    {
        $s = $this->search();
        $this->assertSame(1, $s['slug_groups']);
        $this->assertSame(1, $s['meaning_groups'], '3, 4 and 5 joined into one group; 7 is in another area, 8 unpublished, 6 different');

        [$slug] = $this->group('slug');
        $this->assertSame(['ifrs', '2', 1], [$slug['group_key'], $slug['size'], (int) $slug['suggested_keep']]);
        $this->assertSame([true, false], array_column($slug['facts'], 'reachable'));
        $this->assertStringContainsString('#2 cannot be opened but has applications', $slug['suggestion']);

        [$m] = $this->group('meaning');
        $this->assertSame([3, 4, 5], array_column($m['facts'], 'id'));
        $this->assertSame('m:3', $m['group_key']);
        $this->assertSame([0, 2, 0], array_column($m['facts'], 'dates'), 'upcoming dates only');
        $this->assertSame(5, (int) $m['suggested_keep'], 'most applications');
        $this->assertGreaterThan(0.95, (float) $m['max_similarity']);
    }

    public function testPruningGivesTheSameResultAsComparingEverything(): void
    {
        $s = $this->search(0.95, 0);
        $this->assertSame(1, $s['meaning_groups']);
        $this->assertLessThanOrEqual($s['compared'], $s['full_comparisons']);
        // exact check against a brute-force comparison of every pair in area 10
        $rows = $this->db->query("SELECT ref_id, vec FROM course_title_embeddings e JOIN courses c ON c.courseID = e.ref_id AND c.status = 1 WHERE area_id = 10")->getResultArray();
        $brute = [];
        foreach ($rows as $i => $a) {
            foreach (array_slice($rows, $i + 1) as $b) {
                $va = array_values(unpack('g*', $a['vec']));
                $vb = array_values(unpack('g*', $b['vec']));
                if (array_sum(array_map(static fn ($x, $y) => $x * $y, $va, $vb)) >= 0.95) {
                    $brute[] = min($a['ref_id'], $b['ref_id']) . '-' . max($a['ref_id'], $b['ref_id']);
                }
            }
        }
        sort($brute);
        $found = array_map(static fn ($p) => $p['a'] . '-' . $p['b'], $this->db->table('seo_dup_pairs')->where('area_id', 10)->orderBy('a')->orderBy('b')->get()->getResultArray());
        $this->assertSame($brute, $found);
    }

    public function testDecisionWorkflowAndToDoList(): void
    {
        $this->search();
        [$m] = $this->group('meaning');
        $d   = AutoSeoServices::for($this->c)->decisions();
        $u1  = Actor::user(1);
        try {
            $d->decide((int) $m['id'], 'merge', 99, '', $u1);
            $this->fail('keep must be in the group');
        } catch (InvalidArgumentException) {
        }
        try {
            $d->approve((int) $m['id'], $u1);
            $this->fail('nothing to approve yet');
        } catch (InvalidArgumentException) {
        }
        $g = $d->decide((int) $m['id'], 'merge', 5, 'Keep the masterclass <b>page</b>', $u1);
        $this->assertSame(['decided', 'merge', '5', 'Keep the masterclass page'], [$g['status'], $g['decision'], (string) $g['decision_keep'], $g['decision_note']]);
        $g = $d->approve((int) $m['id'], Actor::user(2));
        $this->assertSame(['approved', '2'], [$g['status'], (string) $g['approved_by']]);

        $todo = $d->approvedActions('https://skillsforafrica.org/');
        $this->assertSame(['unpublish and 301-redirect to /course/m-and-e-master', 'unpublish and 301-redirect to /course/m-and-e-master', 'keep'], array_column($todo, 'action'));
        $this->assertSame('https://skillsforafrica.org/course/m-e', $todo[0]['url']);
        $this->assertSame(['seo.duplicate_approved', 'seo.duplicate_decided'], array_column($this->c->audit()->recent(2, 'seo_dup_group', (string) $m['id']), 'action'));

        // Nothing on the site changed
        $this->assertSame(7, $this->db->table('courses')->where('status', 1)->countAllResults());

        // A non-keep decision clears "keep"; reject reopens
        $g = $d->decide((int) $m['id'], 'keep_all', 4, '', $u1);
        $this->assertNull($g['decision_keep']);
        $this->assertNull($g['approved_at'], 'a new decision needs approval again');
        $g = $d->reject((int) $m['id'], 'please check search data', Actor::user(2));
        $this->assertSame(['open', null], [$g['status'], $g['decision']]);
    }

    public function testMembershipChangesAndGoneGroups(): void
    {
        $this->search();
        $d = AutoSeoServices::for($this->c)->decisions();
        [$m] = $this->group('meaning');
        $d->decide((int) $m['id'], 'retitle', null, '', Actor::user(1));
        [$slug] = $this->group('slug');

        // Course 5 unpublished → meaning group changes (3, 4); course 2 renamed → slug group gone.
        $this->db->query("UPDATE courses SET status = 0 WHERE courseID = 5");
        $this->db->query("UPDATE courses SET slug = 'ifrs-2' WHERE courseID = 2");
        $this->clock->advance(7 * 86400);
        $s = $this->search();
        $this->assertSame(1, $s['gone']);
        $m2 = $this->db->table('seo_dup_groups')->where('id', $m['id'])->get()->getRowArray();
        $this->assertSame(['changed', '2'], [$m2['status'], $m2['size']], 'decided group whose members changed needs review');
        $this->assertSame('gone', $this->db->table('seo_dup_groups')->where('id', $slug['id'])->get()->getRow('status'));
        try {
            $d->approve((int) $m['id'], Actor::user(2));
            $this->fail('changed groups cannot be approved');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('changed', $e->getMessage());
        }

        // Course 5 back → same members as decided → decided again
        $this->db->query("UPDATE courses SET status = 1 WHERE courseID = 5");
        $this->search();
        $this->assertSame('decided', $this->db->table('seo_dup_groups')->where('id', $m['id'])->get()->getRow('status'));
    }

    public function testSuggestionRules(): void
    {
        $f = [['id' => 10, 'slug' => 's', 'applications' => 0, 'dates' => 0, 'reachable' => true], ['id' => 11, 'slug' => 's', 'applications' => 0, 'dates' => 3, 'reachable' => false]];
        $this->assertSame(10, DuplicateFinder::suggest('slug', $f)[0]);
        $this->assertSame(11, DuplicateFinder::suggest('meaning', $f)[0], 'more upcoming dates');
        $this->assertSame([null, ''], DuplicateFinder::suggest('meaning', []));
    }

    public function testDuplicatesJobChains(): void
    {
        $this->c->queue()->enqueue('AUTO_SEO_GEO', 'auto_seo_geo.duplicates', ['trigger' => 'user:1']);
        $this->c->worker()->run(30, 20);
        $this->assertSame('ok', $this->db->table('seo_crawl_runs')->where('kind', 'duplicates')->get()->getRow('status'));
        $this->assertSame(2, $this->db->table('seo_dup_groups')->countAllResults());
    }
}
