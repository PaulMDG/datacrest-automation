<?php

namespace Datacrest\Automation\Modules\AutoSeo\Catalogue;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Throwable;

/**
 * Finds duplicate published courses (milestone S7), read-only towards the site, in resumable steps like the crawl:
 *   slugs   courses that share one web address (only the oldest is reachable at /course/{slug});
 *   areas   per training area, pairs whose title vectors (Phase One embeddings, no new AI calls) are ≥ the threshold;
 *   groups  pairs joined into groups (connected courses), stored with facts and a suggested course to keep.
 * Groups not found again become "gone"; a decided group whose members changed becomes "changed" (needs review).
 *
 * Speed: an exact upper bound skips most pairs early. Vectors are unit length, so for a split into head (first 64
 * values) and tail, dot(a, b) ≤ dot(a_head, b_head) + |a_tail|·|b_tail| (Cauchy–Schwarz); only pairs whose bound
 * reaches the threshold get the full dot product. The result is identical to comparing every pair in full.
 */
final class DuplicateFinder
{
    public const HEAD     = 64;
    public const MAX_SIZE = 50; // larger connected groups are cut to their 50 closest members

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly SettingsRepository $settings,
        private readonly string $model = 'text-embedding-3-small',
    ) {
    }

    public function running(): ?array
    {
        return $this->db->table('seo_crawl_runs')->where(['brand_code' => $this->brandCode, 'kind' => 'duplicates', 'status' => 'running'])
            ->orderBy('id', 'DESC')->get()->getRowArray() ?: null;
    }

    public function start(string $trigger): int
    {
        if ($r = $this->running()) {
            if (strtotime($r['started_at'] . ' UTC') > $this->clock->now()->getTimestamp() - 6 * 3600) {
                return (int) $r['id'];
            }
            $this->db->table('seo_crawl_runs')->where('id', $r['id'])->update(['status' => 'failed', 'error' => 'abandoned after 6 hours', 'finished_at' => $this->clock->sql()]);
        }
        $this->db->table('seo_crawl_runs')->insert(['brand_code' => $this->brandCode, 'kind' => 'duplicates', 'status' => 'running',
            'trigger_by' => mb_substr($trigger, 0, 32), 'started_at' => $this->clock->sql(), 'state' => Util::json(['phase' => 'slugs'])]);

        return (int) $this->db->insertID();
    }

    /** Works for about $seconds (at least one unit: the slug phase, one area, or the grouping). True when finished. */
    public function step(int $runId, int $seconds = 40): bool
    {
        $run = $this->db->table('seo_crawl_runs')->where(['id' => $runId, 'brand_code' => $this->brandCode])->get()->getRowArray();
        if (! $run || $run['status'] !== 'running') {
            return true;
        }
        $state    = json_decode((string) $run['state'], true) ?: ['phase' => 'slugs'];
        $deadline = microtime(true) + $seconds;
        try {
            do {
                match ($state['phase']) {
                    'slugs'  => $this->phaseSlugs($state, $runId),
                    'areas'  => $this->phaseArea($state, $runId),
                    'groups' => $this->phaseGroups($state, $runId),
                };
                if ($state['phase'] !== 'done') {
                    $this->db->table('seo_crawl_runs')->where('id', $runId)->update(['state' => Util::json($state)]);
                }
            } while (microtime(true) < $deadline && $state['phase'] !== 'done');
        } catch (Throwable $e) {
            $this->db->table('seo_crawl_runs')->where('id', $runId)->update(['status' => 'failed', 'state' => Util::json($state),
                'error' => mb_substr(Util::safeError($e, 900), 0, 1000), 'finished_at' => $this->clock->sql()]);

            throw $e;
        }

        return $state['phase'] === 'done';
    }

    private function phaseSlugs(array &$state, int $runId): void
    {
        $rows = $this->db->query("SELECT slug, GROUP_CONCAT(courseID ORDER BY courseID) AS ids FROM courses
            WHERE status = 1 AND slug <> '' GROUP BY slug HAVING COUNT(*) > 1")->getResultArray();
        foreach ($rows as $r) {
            $ids = array_map('intval', explode(',', $r['ids']));
            $this->upsert('slug', $r['slug'], $ids, null, $runId);
        }
        $state['slug_groups'] = count($rows);
        $this->db->table('seo_dup_pairs')->where('brand_code', $this->brandCode)->delete(); // working table of earlier runs
        $state['areas'] = array_map('intval', array_column($this->db->query("SELECT DISTINCT e.area_id FROM course_title_embeddings e
            JOIN courses c ON c.courseID = e.ref_id AND c.status = 1
            WHERE e.brand_code = ? AND e.source = 'course' AND e.model = ? ORDER BY e.area_id", [$this->brandCode, $this->model])->getResultArray(), 'area_id'));
        $state += ['pairs' => 0, 'compared' => 0, 'full' => 0, 'courses' => 0];
        $state['phase'] = 'areas';
    }

    private function phaseArea(array &$state, int $runId): void
    {
        $area = array_shift($state['areas']);
        if ($area === null) {
            $state['phase'] = 'groups';

            return;
        }
        $min  = (float) $this->settings->get('auto_seo_geo.duplicates.min_similarity', 0.95);
        $rows = $this->db->query("SELECT e.ref_id, e.vec FROM course_title_embeddings e JOIN courses c ON c.courseID = e.ref_id AND c.status = 1
            WHERE e.brand_code = ? AND e.source = 'course' AND e.model = ? AND e.area_id = ?", [$this->brandCode, $this->model, $area])->getResultArray();
        $ids = $head = $tail = $vec = [];
        foreach ($rows as $r) {
            $v = array_values(unpack('g*', $r['vec']));
            $h = array_slice($v, 0, self::HEAD);
            $hn = 0.0;
            foreach ($h as $x) {
                $hn += $x * $x;
            }
            $ids[]  = (int) $r['ref_id'];
            $vec[]  = $v;
            $head[] = $h;
            $tail[] = sqrt(max(0.0, 1.0 - $hn));
        }
        $n     = count($ids);
        $d     = $n ? count($vec[0]) : 0;
        $hd    = min(self::HEAD, $d);
        $found = [];
        for ($i = 0; $i < $n; $i++) {
            $hi = $head[$i];
            $ti = $tail[$i];
            $vi = $vec[$i];
            for ($j = $i + 1; $j < $n; $j++) {
                $hj = $head[$j];
                $s  = 0.0;
                for ($k = 0; $k < $hd; $k++) {
                    $s += $hi[$k] * $hj[$k];
                }
                if ($s + $ti * $tail[$j] < $min) {
                    continue;
                }
                $state['full']++;
                $vj = $vec[$j];
                for ($k = $hd; $k < $d; $k++) {
                    $s += $vi[$k] * $vj[$k];
                }
                if ($s >= $min) {
                    [$a, $b] = $ids[$i] < $ids[$j] ? [$ids[$i], $ids[$j]] : [$ids[$j], $ids[$i]];
                    $found[] = [$this->brandCode, $runId, $a, $b, $area, round(min(1.0, $s), 4)];
                }
            }
        }
        $state['compared'] += intdiv($n * ($n - 1), 2);
        $state['courses']  += $n;
        foreach (array_chunk($found, 500) as $chunk) {
            $this->db->query('INSERT IGNORE INTO seo_dup_pairs (brand_code, run_id, a, b, area_id, similarity) VALUES '
                . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?)')), array_merge(...$chunk));
        }
        $state['pairs'] += count($found);
    }

    private function phaseGroups(array &$state, int $runId): void
    {
        $pairs = $this->db->table('seo_dup_pairs')->where(['brand_code' => $this->brandCode, 'run_id' => $runId])->get()->getResultArray();
        // union-find
        $parent = [];
        $find   = function (int $x) use (&$parent, &$find): int {
            $parent[$x] ??= $x;

            return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $area = $best = [];
        foreach ($pairs as $p) {
            [$a, $b] = [(int) $p['a'], (int) $p['b']];
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                $parent[max($ra, $rb)] = min($ra, $rb);
            }
            $area[$a] = $area[$b] = (int) $p['area_id'];
            $best[$a] = max($best[$a] ?? 0, (float) $p['similarity']);
            $best[$b] = max($best[$b] ?? 0, (float) $p['similarity']);
        }
        $groups = [];
        foreach (array_keys($area) as $id) {
            $groups[$find($id)][] = $id;
        }
        foreach ($groups as $members) {
            if (count($members) > self::MAX_SIZE) {
                usort($members, static fn ($x, $y) => $best[$y] <=> $best[$x]);
                $members = array_slice($members, 0, self::MAX_SIZE);
            }
            sort($members);
            $max = max(array_map(static fn ($m) => $best[$m], $members));
            $this->upsert('meaning', 'm:' . $members[0], $members, $area[$members[0]], $runId, $max);
        }

        // Not found again: gone (open) — decided groups keep their decision but are marked gone too.
        $this->db->query("UPDATE seo_dup_groups SET status = 'gone' WHERE brand_code = ? AND last_run_id <> ? AND status NOT IN ('gone', 'applied')", [$this->brandCode, $runId]);
        $gone = $this->db->affectedRows();
        $this->db->table('seo_dup_pairs')->where(['brand_code' => $this->brandCode, 'run_id <' => $runId])->delete();

        $stats = ['slug_groups' => $state['slug_groups'], 'meaning_groups' => count($groups), 'pairs' => $state['pairs'], 'courses' => $state['courses'],
            'compared' => $state['compared'], 'full_comparisons' => $state['full'], 'gone' => $gone,
            'threshold' => (float) $this->settings->get('auto_seo_geo.duplicates.min_similarity', 0.95)];
        $this->db->table('seo_crawl_runs')->where('id', $runId)->update(['status' => 'ok', 'stats' => Util::json($stats), 'state' => null,
            'finished_at' => $this->clock->sql()]);
        $state['phase'] = 'done';
    }

    /** Inserts or refreshes one group with current facts; a decided group whose members changed becomes "changed". */
    private function upsert(string $kind, string $key, array $ids, ?int $areaId, int $runId, ?float $sim = null): void
    {
        $facts = $this->facts($ids);
        [$keep, $why] = self::suggest($kind, $facts);
        $hash  = sha1(implode(',', $ids));
        $now   = $this->clock->sql();
        $area  = $areaId ?? (int) ($facts[0]['area_id'] ?? 0);
        $row   = $this->db->table('seo_dup_groups')->select('id, status, decision_hash, approved_at')->where(['brand_code' => $this->brandCode, 'kind' => $kind, 'group_key' => $key])->get()->getRowArray();
        $data  = ['area_id' => $area ?: null, 'size' => count($ids), 'max_similarity' => $sim, 'members_hash' => $hash, 'facts' => Util::json($facts),
            'suggested_keep' => $keep, 'suggestion' => mb_substr($why, 0, 500), 'last_seen_at' => $now, 'last_run_id' => $runId];
        if (! $row) {
            $this->db->table('seo_dup_groups')->insert($data + ['brand_code' => $this->brandCode, 'kind' => $kind, 'group_key' => mb_substr($key, 0, 300),
                'status' => 'open', 'first_seen_at' => $now]);

            return;
        }
        $status = $row['status'];
        if ($row['decision_hash'] === null) {
            $status = 'open';
        } elseif ($row['decision_hash'] !== $hash) {
            $status = 'changed'; // members changed since the decision: review it
        } elseif ($status === 'gone' || $status === 'changed') {
            $status = $row['approved_at'] ? 'approved' : 'decided';
        }
        $this->db->table('seo_dup_groups')->where('id', $row['id'])->update($data + ['status' => $status]);
    }

    /** Facts staff need to decide (read-only queries on the site's own tables). */
    public function facts(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $in    = implode(',', array_map('intval', $ids));
        $today = $this->clock->now()->format('Y-m-d');
        $rows  = $this->db->query("SELECT c.courseID AS id, c.courseName AS title, c.slug, c.facultyID AS area_id, c.dateCreated AS created, c.dateModified AS modified,
                (SELECT COUNT(*) FROM courseschedules s WHERE s.courseID = c.courseID AND s.startDate >= ?) AS dates,
                (SELECT COUNT(*) FROM courseapplications a WHERE a.courseID = c.courseID) AS applications,
                (SELECT MIN(c2.courseID) FROM courses c2 WHERE c2.slug = c.slug AND c2.status = 1) AS slug_owner
            FROM courses c WHERE c.courseID IN ({$in}) ORDER BY c.courseID", [$today])->getResultArray();
        foreach ($rows as &$r) {
            $r = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'slug' => (string) $r['slug'], 'area_id' => (int) $r['area_id'],
                'created' => substr((string) $r['created'], 0, 10), 'modified' => $r['modified'] ? substr((string) $r['modified'], 0, 10) : null,
                'dates' => (int) $r['dates'], 'applications' => (int) $r['applications'], 'reachable' => (int) $r['slug_owner'] === (int) $r['id']];
        }

        return $rows;
    }

    /**
     * Suggested course to keep, with the reason. Slug groups: the reachable (oldest) course, unless another one has applications.
     * Meaning groups: most applications, then most upcoming dates, then the oldest.
     *
     * @return array{0: ?int, 1: string}
     */
    public static function suggest(string $kind, array $facts): array
    {
        if (! $facts) {
            return [null, ''];
        }
        $byApps = $facts;
        usort($byApps, static fn ($a, $b) => [$b['applications'], $b['dates'], -$a['id']] <=> [$a['applications'], $a['dates'], -$b['id']]);
        if ($kind === 'slug') {
            $reach = array_values(array_filter($facts, static fn ($f) => $f['reachable']))[0] ?? $facts[0];
            $other = array_values(array_filter($facts, static fn ($f) => ! $f['reachable'] && $f['applications'] > 0));
            if ($other) {
                return [$reach['id'], 'Keep #' . $reach['id'] . ' (the one reachable at the address). Check first: #'
                    . implode(', #', array_column($other, 'id')) . ' cannot be opened but has applications.'];
            }

            return [$reach['id'], 'Keep #' . $reach['id'] . ': the only one reachable at /course/' . $reach['slug'] . '; the others can never be opened.'];
        }
        $k = $byApps[0];

        return [$k['id'], 'Keep #' . $k['id'] . ' (' . ($k['applications'] ? $k['applications'] . ' applications' : ($k['dates'] ? $k['dates'] . ' upcoming dates' : 'oldest'))
            . '). Merge the others into it, or make each clearly different (level, audience, sector). Search Console data will help once connected.'];
    }

    public function runs(int $limit = 5): array
    {
        $rows = $this->db->table('seo_crawl_runs')->select('id, status, trigger_by, stats, error, started_at, finished_at')
            ->where(['brand_code' => $this->brandCode, 'kind' => 'duplicates'])->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray();
        foreach ($rows as &$r) {
            $r['stats'] = json_decode((string) $r['stats'], true) ?: [];
        }

        return $rows;
    }
}
