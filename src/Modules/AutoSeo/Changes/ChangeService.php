<?php

namespace Datacrest\Automation\Modules\AutoSeo\Changes;

use CodeIgniter\Database\BaseConnection;
use Closure;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Tx;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoSeo\Crawl\PageClient;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Versioned change management (milestone S4, L3 in the automation policy).
 *
 * Applies an approved duplicate-group decision to the website and can undo it:
 *  - merge            → the other courses are unpublished (courses.status 1 → 0) and their addresses 301-redirect to the kept course;
 *  - unpublish_others → the other courses are unpublished and their addresses answer 410 Gone.
 * An address that still belongs to another published course gets no rule (it keeps working). Courses are never deleted
 * and nothing else in a course row is touched; applications and dates stay attached to the course.
 *
 * Every atomic change is a row in seo_change_versions with before and after values. Undo checks that nothing changed
 * since (the course is still unpublished, the rule still active) and restores the before values.
 */
final class ChangeService
{
    public const APPLICABLE = ['merge', 'unpublish_others'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly SettingsRepository $settings,
        private readonly AuditLogger $audit,
        private readonly Closure $afterChange, // clears the site cache and the rule map
    ) {
    }

    /**
     * What applying the group's decision would do, checked against the live tables (read-only).
     *
     * @return array{ok: bool, problems: list<string>, warnings: list<string>, items: list<array>, rules: list<array>}
     */
    public function plan(array $g): array
    {
        $problems = $warnings = $items = $rules = [];
        if (! in_array($g['decision'] ?? '', self::APPLICABLE, true)) {
            return ['ok' => false, 'problems' => ['Only “merge” and “keep one, unpublish the others” can be applied here. Retitling is done in the course editor.'],
                'warnings' => [], 'items' => [], 'rules' => []];
        }
        if (($g['status'] ?? '') !== 'approved') {
            $problems[] = $g['status'] === 'applied' ? 'This decision has already been applied.' : 'Only an approved decision can be applied.';
        }
        $keep  = (int) $g['decision_keep'];
        $facts = [];
        foreach ($g['facts'] as $f) {
            $facts[(int) $f['id']] = $f;
        }
        if (! isset($facts[$keep])) {
            $problems[] = 'The course to keep is not in this group.';
        }
        $ids  = array_keys($facts);
        $live = [];
        if ($ids) {
            foreach ($this->db->query('SELECT courseID, courseName, slug, status FROM courses WHERE courseID IN (' . implode(',', $ids) . ')')->getResultArray() as $r) {
                $live[(int) $r['courseID']] = $r;
            }
        }
        foreach ($facts as $id => $f) {
            $r = $live[$id] ?? null;
            if (! $r) {
                $problems[] = "Course #{$id} no longer exists. Run the duplicate search again.";
            } elseif ((int) $r['status'] !== 1) {
                $problems[] = "Course #{$id} is no longer published. Run the duplicate search again.";
            } elseif ($r['slug'] !== $f['slug']) {
                $problems[] = "Course #{$id} changed its address since the search (now /course/{$r['slug']}). Run the duplicate search again.";
            }
        }
        if ($problems) {
            return ['ok' => false, 'problems' => $problems, 'warnings' => [], 'items' => [], 'rules' => []];
        }

        $retire  = array_values(array_diff($ids, [$keep]));
        $keepRow = $live[$keep];
        // After the change, /course/{keep slug} must open the kept course: no older published course outside this group shares its slug.
        $owner = (int) $this->db->query('SELECT MIN(courseID) m FROM courses WHERE slug = ? AND status = 1 AND courseID NOT IN (' . implode(',', $retire ?: [0]) . ')',
            [$keepRow['slug']])->getRow('m');
        if ($owner !== $keep) {
            $problems[] = "The course to keep (#{$keep}) would not open at /course/{$keepRow['slug']}: older course #{$owner} has the same address. Sort out that same-address group first.";
        }
        if ($this->activeRule($keepRow['slug'])) {
            $problems[] = "/course/{$keepRow['slug']} already has a redirect rule.";
        }

        $items[] = ['course' => $keep, 'title' => $keepRow['courseName'], 'slug' => $keepRow['slug'], 'action' => 'keep'];
        $seen = [];
        foreach ($retire as $id) {
            $r = $live[$id];
            $items[] = ['course' => $id, 'title' => $r['courseName'], 'slug' => $r['slug'], 'action' => 'unpublish'];
            $f = $facts[$id];
            if (($f['dates'] ?? 0) > 0) {
                $warnings[] = "#{$id} has {$f['dates']} upcoming date(s); they stay in the database but will no longer be listed on the site.";
            }
            if (($f['applications'] ?? 0) > 0) {
                $warnings[] = "#{$id} has {$f['applications']} application(s); they stay attached to the course (nothing is deleted).";
            }
            if (isset($seen[$r['slug']])) {
                continue;
            }
            $seen[$r['slug']] = true;
            // Does another published course (not being unpublished) still own this address? Then it keeps working: no rule.
            $still = (int) $this->db->query('SELECT COUNT(*) n FROM courses WHERE slug = ? AND status = 1 AND courseID NOT IN (' . implode(',', $retire) . ')', [$r['slug']])->getRow('n');
            if ($still > 0) {
                continue;
            }
            if ($this->activeRule($r['slug'])) {
                $problems[] = "/course/{$r['slug']} already has a redirect rule.";
                continue;
            }
            $into = $this->db->table('seo_redirects')->select('from_slug')->where(['brand_code' => $this->brandCode, 'to_slug' => $r['slug'], 'active' => 1])->get()->getResultArray();
            if ($into) {
                $problems[] = "/course/{$r['slug']} receives redirects from an earlier change (" . implode(', ', array_map(static fn ($x) => '/course/' . $x['from_slug'], array_slice($into, 0, 3)))
                    . '). Undo that change first, or keep this course, so no redirect chain is created.';
                continue;
            }
            $rules[] = $g['decision'] === 'merge' ? ['from' => $r['slug'], 'code' => 301, 'to' => $keepRow['slug']] : ['from' => $r['slug'], 'code' => 410, 'to' => null];
        }

        $days = (int) $this->settings->get('auto_seo_geo.changes.cooldown_days', 28);
        if ($days > 0) {
            $recent = $this->db->query("SELECT DISTINCT target_id FROM seo_change_versions WHERE brand_code = ? AND target = 'course' AND status = 'applied'
                AND created_at >= ? AND target_id IN (" . implode(',', $ids) . ')', [$this->brandCode, $this->clock->sql(-86400 * $days)])->getResultArray();
            foreach ($recent as $x) {
                $problems[] = "Course #{$x['target_id']} was changed by another change set in the last {$days} days.";
            }
        }
        $cap  = (int) $this->settings->get('auto_seo_geo.changes.daily_cap', 100);
        $done = $this->unpublishedToday();
        if ($done + count($retire) > $cap) {
            $problems[] = "Daily limit: {$done} course(s) unpublished today, this would make " . ($done + count($retire)) . " (limit {$cap}, Settings → SEO).";
        }

        return ['ok' => $problems === [], 'problems' => $problems, 'warnings' => $warnings, 'items' => $items, 'rules' => $rules];
    }

    /**
     * Applies an approved duplicate-group decision in one transaction. Returns the change request.
     * $refresh = false leaves clearing the site cache to the caller (bulk apply clears it once at the end: refreshSite()).
     */
    public function applyGroup(int $groupId, Actor $actor, bool $refresh = true): array
    {
        if (! $this->settings->bool('auto_seo_geo.changes.enabled')) {
            throw new InvalidArgumentException('Applying changes is switched off (Settings → SEO).');
        }
        $g = $this->group($groupId) ?? throw new InvalidArgumentException('Group not found.');
        $p = $this->plan($g);
        if (! $p['ok']) {
            throw new InvalidArgumentException(implode(' ', $p['problems']));
        }
        $now    = $this->clock->sql();
        $retire = array_values(array_filter($p['items'], static fn ($i) => $i['action'] === 'unpublish'));
        $keep   = $p['items'][0];
        $verb   = $g['decision'] === 'merge' ? 'Merged' : 'Unpublished';
        $summary = mb_substr("{$verb} " . count($retire) . ' duplicate(s) of #' . $keep['course'] . ' “' . $keep['title'] . '”', 0, 500);

        Tx::begin($this->db);
        try {
            // Lock the group row so two approvers cannot apply it at the same time.
            $locked = $this->db->query('SELECT status FROM seo_dup_groups WHERE id = ? FOR UPDATE', [$groupId])->getRow('status');
            if ($locked !== 'approved') {
                throw new InvalidArgumentException('This group changed meanwhile (status ' . $locked . '). Reload the page.');
            }
            $this->db->table('seo_change_requests')->insert(['brand_code' => $this->brandCode, 'source' => 'dup_group', 'source_id' => $groupId, 'level' => 'L3',
                'summary' => $summary, 'status' => 'applied', 'approved_by' => $g['approved_by'], 'approved_at' => $g['approved_at'],
                'applied_by' => (int) $actor->userId, 'applied_at' => $now]);
            $rid = (int) $this->db->insertID();
            $seq = 0;
            foreach ($retire as $i) {
                $this->db->query('UPDATE courses SET status = 0 WHERE courseID = ? AND status = 1', [$i['course']]);
                if ($this->db->affectedRows() !== 1) {
                    throw new RuntimeException("Course #{$i['course']} changed meanwhile; nothing was applied.");
                }
                $this->version($rid, ++$seq, 'course', $i['course'], '/course/' . $i['slug'], 'unpublish', ['status' => 1, 'title' => $i['title']], ['status' => 0], $now);
            }
            foreach ($p['rules'] as $r) {
                $this->db->table('seo_redirects')->insert(['brand_code' => $this->brandCode, 'from_slug' => $r['from'], 'code' => $r['code'], 'to_slug' => $r['to'],
                    'request_id' => $rid, 'active' => 1, 'created_at' => $now]);
                $this->version($rid, ++$seq, 'redirect', (int) $this->db->insertID(), '/course/' . $r['from'], $r['code'] === 301 ? 'redirect' : 'gone',
                    null, ['code' => $r['code'], 'to' => $r['to'] === null ? null : '/course/' . $r['to']], $now);
            }
            $this->db->table('seo_dup_groups')->where('id', $groupId)->update(['status' => 'applied']);
            Tx::commit($this->db);
        } catch (Throwable $e) {
            if ($this->db->transDepth > 0) {
                Tx::rollback($this->db);
            }
            throw $e;
        }
        $this->audit->log($actor, 'seo.change_applied', 'seo_change_request', $rid, null,
            ['group' => $groupId, 'decision' => $g['decision'], 'keep' => $keep['course'], 'unpublished' => array_column($retire, 'course'), 'rules' => $p['rules']]);
        $this->audit->log($actor, 'seo.duplicate_applied', 'seo_dup_group', $groupId, null, ['change' => $rid]);
        if ($refresh) {
            ($this->afterChange)();
        }

        return $this->get($rid);
    }

    /** Undoes a change request: republishes the courses and removes its rules, if nothing changed since. */
    public function undo(int $requestId, string $note, Actor $actor): array
    {
        $req = $this->get($requestId) ?? throw new InvalidArgumentException('Change not found.');
        if ($req['status'] !== 'applied') {
            throw new InvalidArgumentException('Only an applied change can be undone.');
        }
        $now = $this->clock->sql();
        Tx::begin($this->db);
        try {
            foreach (array_reverse($req['versions']) as $v) {
                if ($v['status'] !== 'applied') {
                    continue;
                }
                if ($v['target'] === 'course') {
                    $this->db->query('UPDATE courses SET status = 1 WHERE courseID = ? AND status = 0', [$v['target_id']]);
                    if ($this->db->affectedRows() !== 1) {
                        throw new RuntimeException("Course #{$v['target_id']} is no longer unpublished or no longer exists (someone changed it); nothing was undone.");
                    }
                } else {
                    $this->db->query('UPDATE seo_redirects SET active = NULL, removed_at = ? WHERE id = ? AND active = 1', [$now, $v['target_id']]);
                    if ($this->db->affectedRows() !== 1) {
                        throw new RuntimeException("The rule for {$v['path']} is no longer active; nothing was undone.");
                    }
                }
                $this->db->table('seo_change_versions')->where('id', $v['id'])->update(['status' => 'reverted', 'reverted_at' => $now]);
            }
            $note = mb_substr(trim(strip_tags($note)), 0, 500);
            $this->db->table('seo_change_requests')->where('id', $requestId)->update(['status' => 'reverted', 'reverted_by' => (int) $actor->userId,
                'reverted_at' => $now, 'revert_note' => $note ?: null]);
            if ($req['source'] === 'dup_group' && $req['source_id']) {
                $this->db->table('seo_dup_groups')->where(['id' => $req['source_id'], 'status' => 'applied'])->update(['status' => 'approved']);
            }
            Tx::commit($this->db);
        } catch (Throwable $e) {
            if ($this->db->transDepth > 0) {
                Tx::rollback($this->db);
            }
            throw $e;
        }
        $this->audit->log($actor, 'seo.change_reverted', 'seo_change_request', $requestId, null, ['note' => $note]);
        if ($req['source'] === 'dup_group' && $req['source_id']) {
            $this->audit->log($actor, 'seo.duplicate_reverted', 'seo_dup_group', (int) $req['source_id'], null, ['change' => $requestId]);
        }
        ($this->afterChange)();

        return $this->get($requestId);
    }

    /**
     * Requests each address the change touched and compares the answer with what it should be. Stored on the request.
     *
     * @return list<array{path: string, expect: string, got: string, ok: bool}>
     */
    public function check(int $requestId, PageClient $client, string $origin): array
    {
        $req = $this->get($requestId) ?? throw new InvalidArgumentException('Change not found.');
        $origin = rtrim($origin, '/');
        $out = [];
        $applied = $req['status'] === 'applied';
        foreach ($req['versions'] as $v) {
            if ($v['target'] !== 'redirect') {
                continue;
            }
            $after = json_decode((string) $v['after_json'], true) ?: [];
            $r = $client->get($origin . $v['path']);
            if (! $applied) {
                $out[] = ['path' => $v['path'], 'expect' => 'no rule (200 or redirect by the site)', 'got' => (string) $r->status, 'ok' => $r->status !== 410 && ! ($r->status === 301 && $this->locPath($r) === ($after['to'] ?? null))];
            } elseif ((int) $after['code'] === 301) {
                $loc = $this->locPath($r);
                $out[] = ['path' => $v['path'], 'expect' => '301 → ' . $after['to'], 'got' => $r->status . ($loc ? ' → ' . $loc : ''), 'ok' => $r->status === 301 && $loc === $after['to']];
            } else {
                $out[] = ['path' => $v['path'], 'expect' => '410', 'got' => (string) $r->status, 'ok' => $r->status === 410];
            }
        }
        // The kept course must still open.
        $keep = $this->db->query("SELECT c.slug FROM seo_dup_groups g JOIN courses c ON c.courseID = g.decision_keep WHERE g.id = ?", [(int) $req['source_id']])->getRow('slug');
        if ($keep !== null) {
            $r = $client->get($origin . '/course/' . $keep);
            $out[] = ['path' => '/course/' . $keep, 'expect' => '200 (kept course)', 'got' => (string) $r->status, 'ok' => $r->status === 200];
        }
        $this->db->table('seo_change_requests')->where('id', $requestId)->update(['checks' => Util::json($out), 'checked_at' => $this->clock->sql()]);

        return $out;
    }

    public function get(int $id): ?array
    {
        $r = $this->db->table('seo_change_requests')->where(['brand_code' => $this->brandCode, 'id' => $id])->get()->getRowArray();
        if (! $r) {
            return null;
        }
        $r['versions'] = $this->db->table('seo_change_versions')->where('request_id', $id)->orderBy('seq')->get()->getResultArray();
        $r['checks']   = json_decode((string) $r['checks'], true) ?: [];

        return $r;
    }

    /** @return array{rows: list<array>, total: int} */
    public function list(string $status = '', int $page = 1, int $per = 50): array
    {
        $q = $this->db->table('seo_change_requests')->where('brand_code', $this->brandCode);
        if (in_array($status, ['applied', 'reverted'], true)) {
            $q->where('status', $status);
        }
        $total = (clone $q)->countAllResults();

        return ['rows' => $q->orderBy('id', 'DESC')->limit($per, ($page - 1) * $per)->get()->getResultArray(), 'total' => $total];
    }

    /** The newest change request for a duplicate group, if any. */
    public function forGroup(int $groupId): ?array
    {
        $id = $this->db->table('seo_change_requests')->select('id')->where(['brand_code' => $this->brandCode, 'source' => 'dup_group', 'source_id' => $groupId])
            ->orderBy('id', 'DESC')->limit(1)->get()->getRow('id');

        return $id ? $this->get((int) $id) : null;
    }

    /** @return array{applied: int, reverted: int, rules: int, unpublished_today: int} */
    public function counts(): array
    {
        $c = ['applied' => 0, 'reverted' => 0];
        foreach ($this->db->query('SELECT status, COUNT(*) n FROM seo_change_requests WHERE brand_code = ? GROUP BY status', [$this->brandCode])->getResultArray() as $r) {
            $c[$r['status']] = (int) $r['n'];
        }
        $c['rules'] = $this->db->table('seo_redirects')->where(['brand_code' => $this->brandCode, 'active' => 1])->countAllResults();
        $c['unpublished_today'] = $this->unpublishedToday();

        return $c;
    }

    /** Clears the site cache and the rule map (after a bulk apply). */
    public function refreshSite(): void
    {
        ($this->afterChange)();
    }

    /** How many more courses may be unpublished today (daily limit, Settings → SEO). */
    public function roomToday(): int
    {
        return max(0, (int) $this->settings->get('auto_seo_geo.changes.daily_cap', 100) - $this->unpublishedToday());
    }

    private function unpublishedToday(): int
    {
        return $this->db->table('seo_change_versions')->where(['brand_code' => $this->brandCode, 'target' => 'course', 'action' => 'unpublish'])
            ->where('created_at >=', $this->clock->now()->format('Y-m-d 00:00:00'))->countAllResults();
    }

    private function activeRule(string $slug): bool
    {
        return $this->db->table('seo_redirects')->where(['brand_code' => $this->brandCode, 'from_slug' => $slug, 'active' => 1])->countAllResults() > 0;
    }

    private function group(int $id): ?array
    {
        $g = $this->db->table('seo_dup_groups')->where(['brand_code' => $this->brandCode, 'id' => $id])->get()->getRowArray();
        if ($g) {
            $g['facts'] = json_decode((string) $g['facts'], true) ?: [];
        }

        return $g ?: null;
    }

    private function version(int $rid, int $seq, string $target, int $targetId, string $path, string $action, ?array $before, array $after, string $now): void
    {
        $this->db->table('seo_change_versions')->insert(['request_id' => $rid, 'brand_code' => $this->brandCode, 'seq' => $seq, 'target' => $target,
            'target_id' => $targetId, 'path' => mb_substr($path, 0, 300), 'action' => $action, 'before_json' => $before === null ? null : Util::json($before),
            'after_json' => Util::json($after), 'status' => 'applied', 'created_at' => $now]);
    }

    private function locPath(\Datacrest\Automation\Modules\AutoSeo\Crawl\PageResponse $r): ?string
    {
        $loc = $r->headers['location'] ?? null;

        return $loc === null ? null : (parse_url($loc, PHP_URL_PATH) ?: null);
    }
}
