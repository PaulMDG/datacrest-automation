<?php

namespace Datacrest\Automation\Modules\AutoSeo\Catalogue;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoSeo\Changes\ChangeService;
use InvalidArgumentException;
use Throwable;

/**
 * Bulk handling of the "safe" same-address duplicate groups (S7 + S4), in three separate steps that each need their own
 * permission and their own button press: decide (auto_seo_geo.decide), approve and apply (auto_seo_geo.approve).
 *
 * A same-address group is safe when, checked against the live tables at that moment:
 *  - every course in it is still published under the group's address and no other published course shares it;
 *  - the course kept is the one that opens at the address (the oldest) and is the suggested one;
 *  - the hidden copies have no applications;
 *  - all titles are the same (ignoring case and spaces);
 *  - nobody loses the only upcoming dates: if a hidden copy has dates, the kept course has dates too;
 *  - the address has no redirect rule.
 * Anything else is listed with the reason and left for a person to decide one by one.
 *
 * Every step works on the list shown in the preview only: the form carries a fingerprint of the group ids and the
 * step refuses when the list changed in between. Decisions are "merge" (for a shared address no redirect is needed:
 * the address keeps opening the kept course), marked with NOTE so the later steps only pick up bulk decisions.
 */
final class BulkDecisions
{
    public const NOTE = 'Bulk decision (same address): keep the course that opens at the address; the hidden copies have no applications.';
    public const DECISION = 'merge';
    public const STEPS = ['decide' => 'open', 'approve' => 'decided', 'apply' => 'approved'];

    /** Seconds one button press may work (web requests are cut at about 100 s by the proxy); the rest stays for the next press. */
    public float $budget = 45.0;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly string $brandCode,
        private readonly DuplicateDecisions $decisions,
        private readonly ChangeService $changes,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * The groups a step would handle, re-checked against the live tables (read-only).
     *
     * @return array{step: string, safe: list<array>, skipped: list<array{id: int, slug: string, reason: string}>, hash: string, courses: int}
     */
    public function review(string $step): array
    {
        $status = self::STEPS[$step] ?? throw new InvalidArgumentException('Unknown step.');
        $q = $this->db->table('seo_dup_groups')->where(['brand_code' => $this->brandCode, 'kind' => 'slug', 'status' => $status]);
        if ($step !== 'decide') {
            $q->where(['decision' => self::DECISION, 'decision_note' => self::NOTE]);
        }
        $groups = $q->orderBy('id')->get()->getResultArray();

        $ids = $slugs = [];
        foreach ($groups as &$g) {
            $g['facts'] = json_decode((string) $g['facts'], true) ?: [];
            foreach ($g['facts'] as $f) {
                $ids[(int) $f['id']] = true;
            }
            $slugs[(string) $g['group_key']] = true;
        }
        unset($g);
        $live = $this->liveCourses(array_keys($ids));
        $owners = $this->slugOwners(array_keys($slugs));
        $rules = $this->ruled(array_keys($slugs));

        $safe = $skipped = [];
        $courses = 0;
        foreach ($groups as $g) {
            $keep = $step === 'decide' ? (int) $g['suggested_keep'] : (int) $g['decision_keep'];
            $why  = $this->problem($g, $keep, $live, $owners, $rules);
            if ($why !== null) {
                $skipped[] = ['id' => (int) $g['id'], 'slug' => (string) $g['group_key'], 'reason' => $why];
                continue;
            }
            $members = array_map(static fn ($f) => $live[(int) $f['id']], $g['facts']);
            $hidden  = array_values(array_filter($members, static fn ($m) => $m['id'] !== $keep));
            $areas   = array_unique(array_column($members, 'area_id'));
            $safe[]  = ['id' => (int) $g['id'], 'slug' => (string) $g['group_key'], 'keep' => $keep, 'title' => $live[$keep]['title'],
                'retire' => array_column($hidden, 'id'), 'keep_dates' => $live[$keep]['dates'], 'hidden_dates' => array_sum(array_column($hidden, 'dates')),
                'areas' => count($areas)];
            $courses += count($hidden);
        }

        return ['step' => $step, 'safe' => $safe, 'skipped' => $skipped, 'courses' => $courses,
            'hash' => sha1($step . ':' . implode(',', array_column($safe, 'id')))];
    }

    /** Records "merge, keep the course that opens at the address" for every safe open group in the preview. */
    public function decideAll(string $hash, Actor $actor): array
    {
        $r = $this->confirmed('decide', $hash);
        $done = $failed = [];
        $more = 0;
        $end  = microtime(true) + $this->budget;
        foreach ($r['safe'] as $g) {
            if (($done || $failed) && microtime(true) > $end) { // at least one per press, so every press makes progress
                $more++;
                continue;
            }
            try {
                $this->decisions->decide($g['id'], self::DECISION, $g['keep'], self::NOTE, $actor);
                $done[] = $g['id'];
            } catch (Throwable $e) {
                $failed[] = ['id' => $g['id'], 'reason' => $e->getMessage()];
            }
        }
        $this->audit->log($actor, 'seo.duplicates_bulk_decided', 'seo_dup_group', null, null,
            ['groups' => count($done), 'courses' => $r['courses'], 'failed' => count($failed), 'more' => $more, 'fingerprint' => $hash]);

        return ['done' => count($done), 'failed' => $failed, 'more' => $more, 'skipped' => count($r['skipped'])];
    }

    /** Approves every bulk decision in the preview that is still safe. */
    public function approveAll(string $hash, Actor $actor): array
    {
        $r = $this->confirmed('approve', $hash);
        $done = $failed = [];
        $more = 0;
        $end  = microtime(true) + $this->budget;
        foreach ($r['safe'] as $g) {
            if (($done || $failed) && microtime(true) > $end) { // at least one per press, so every press makes progress
                $more++;
                continue;
            }
            try {
                $this->decisions->approve($g['id'], $actor);
                $done[] = $g['id'];
            } catch (Throwable $e) {
                $failed[] = ['id' => $g['id'], 'reason' => $e->getMessage()];
            }
        }
        $this->audit->log($actor, 'seo.duplicates_bulk_approved', 'seo_dup_group', null, null,
            ['groups' => count($done), 'courses' => $r['courses'], 'failed' => count($failed), 'more' => $more, 'fingerprint' => $hash]);

        return ['done' => count($done), 'failed' => $failed, 'more' => $more, 'skipped' => count($r['skipped'])];
    }

    /**
     * Applies approved bulk decisions, one change set (own transaction, own undo) per group, until today's limit is
     * reached (the rest wait for another day) or the time budget is used (press again). The site cache is cleared once at the end.
     *
     * @return array{done: int, changes: list<int>, failed: list<array>, waiting: int, more: int, skipped: int}
     */
    public function applyAll(string $hash, Actor $actor): array
    {
        $r = $this->confirmed('apply', $hash);
        $room = $this->changes->roomToday();
        $changes = $failed = [];
        $waiting = $more = 0;
        $end = microtime(true) + $this->budget;
        try {
            foreach ($r['safe'] as $g) {
                if (($changes || $failed) && microtime(true) > $end) { // at least one per press
                    $more++;
                    continue;
                }
                if (count($g['retire']) > $room) {
                    $waiting++;
                    continue;
                }
                try {
                    $changes[] = (int) $this->changes->applyGroup($g['id'], $actor, false)['id'];
                    $room -= count($g['retire']);
                } catch (Throwable $e) {
                    $failed[] = ['id' => $g['id'], 'reason' => $e->getMessage()];
                }
            }
        } finally {
            if ($changes) {
                $this->changes->refreshSite();
            }
        }
        $this->audit->log($actor, 'seo.duplicates_bulk_applied', 'seo_dup_group', null, null,
            ['groups' => count($changes), 'changes' => $changes, 'failed' => count($failed), 'waiting' => $waiting, 'more' => $more, 'fingerprint' => $hash]);

        return ['done' => count($changes), 'changes' => $changes, 'failed' => $failed, 'waiting' => $waiting, 'more' => $more, 'skipped' => count($r['skipped'])];
    }

    private function confirmed(string $step, string $hash): array
    {
        $r = $this->review($step);
        if (! $r['safe']) {
            throw new InvalidArgumentException('There is nothing to do in this step.');
        }
        if (! hash_equals($r['hash'], $hash)) {
            throw new InvalidArgumentException('The list changed since you opened the page (courses or decisions changed). Nothing was done: review the new list.');
        }

        return $r;
    }

    private function problem(array $g, int $keep, array $live, array $owners, array $rules): ?string
    {
        $slug  = (string) $g['group_key'];
        $facts = $g['facts'];
        if (count($facts) < 2 || ! $keep) {
            return 'No course to keep. Run the duplicate search again.';
        }
        $ids = array_map(static fn ($f) => (int) $f['id'], $facts);
        if (! in_array($keep, $ids, true)) {
            return 'The course to keep is not in this group.';
        }
        foreach ($ids as $id) {
            $c = $live[$id] ?? null;
            if (! $c || $c['status'] !== 1 || $c['slug'] !== $slug) {
                return "Course #{$id} changed since the search (removed, unpublished or new address). Run the duplicate search again.";
            }
        }
        $o = $owners[$slug] ?? ['min' => 0, 'n' => 0];
        if ($o['n'] !== count($ids)) {
            return 'The address is now shared by a different set of published courses. Run the duplicate search again.';
        }
        if ($o['min'] !== $keep) {
            return "The course kept (#{$keep}) is not the one that opens at the address (#{$o['min']}). Decide this group by hand.";
        }
        $apps = $hiddenDates = 0;
        $titles = [];
        foreach ($ids as $id) {
            $titles[mb_strtolower(preg_replace('/\s+/u', ' ', trim($live[$id]['title'])))] = true;
            if ($id !== $keep) {
                $apps += $live[$id]['apps'];
                $hiddenDates += $live[$id]['dates'];
            }
        }
        if ($apps > 0) {
            return "The hidden copies have {$apps} application(s). Decide this group by hand.";
        }
        if (count($titles) > 1) {
            return 'The titles differ. Decide this group by hand.';
        }
        if ($hiddenDates > 0 && $live[$keep]['dates'] === 0) {
            return 'Only the hidden copies have upcoming dates. Decide this group by hand.';
        }
        if (isset($rules[$slug])) {
            return 'The address has a redirect rule from an earlier change.';
        }

        return null;
    }

    /** @return array<int, array{id: int, title: string, slug: string, status: int, area_id: int, apps: int, dates: int}> */
    private function liveCourses(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_map('intval', $ids), 1000) as $chunk) {
            $in = implode(',', $chunk);
            $rows = $this->db->query("SELECT c.courseID, c.courseName, c.slug, c.status, c.facultyID,
                    (SELECT COUNT(*) FROM courseapplications a WHERE a.courseID = c.courseID) AS apps,
                    (SELECT COUNT(*) FROM courseschedules s WHERE s.courseID = c.courseID AND s.startDate >= CURDATE()) AS dates
                FROM courses c WHERE c.courseID IN ({$in})")->getResultArray();
            foreach ($rows as $r) {
                $out[(int) $r['courseID']] = ['id' => (int) $r['courseID'], 'title' => (string) $r['courseName'], 'slug' => (string) $r['slug'],
                    'status' => (int) $r['status'], 'area_id' => (int) $r['facultyID'], 'apps' => (int) $r['apps'], 'dates' => (int) $r['dates']];
            }
        }

        return $out;
    }

    /** @return array<string, array{min: int, n: int}> published courses per address */
    private function slugOwners(array $slugs): array
    {
        $out = [];
        foreach (array_chunk($slugs, 500) as $chunk) {
            $rows = $this->db->table('courses')->select('slug, MIN(courseID) AS m, COUNT(*) AS n')->where('status', 1)->whereIn('slug', $chunk)
                ->groupBy('slug')->get()->getResultArray();
            foreach ($rows as $r) {
                $out[(string) $r['slug']] = ['min' => (int) $r['m'], 'n' => (int) $r['n']];
            }
        }

        return $out;
    }

    /** @return array<string, true> addresses with an active rule */
    private function ruled(array $slugs): array
    {
        $out = [];
        foreach (array_chunk($slugs, 500) as $chunk) {
            foreach ($this->db->table('seo_redirects')->select('from_slug')->where(['brand_code' => $this->brandCode, 'active' => 1])->whereIn('from_slug', $chunk)
                ->get()->getResultArray() as $r) {
                $out[(string) $r['from_slug']] = true;
            }
        }

        return $out;
    }
}
