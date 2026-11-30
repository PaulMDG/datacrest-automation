<?php

namespace Datacrest\Automation\Modules\AutoSeo\Catalogue;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use InvalidArgumentException;

/**
 * Staff decisions on duplicate groups (L3 in the automation policy): a person with auto_seo_geo.decide records a decision,
 * a person with auto_seo_geo.approve approves or rejects it. Every step is in the audit log.
 *
 * Nothing here changes a course, a redirect or the sitemap: approved decisions are a to-do list (CSV) for the staff who
 * edit courses. Merges and unpublish decisions can be applied (and undone) by the change management of milestone S4
 * (ChangeService); the group is then "applied".
 */
final class DuplicateDecisions
{
    public const DECISIONS = [
        'keep_all'         => 'Keep all (they are different enough)',
        'not_duplicate'    => 'Not a duplicate',
        'merge'            => 'Merge: keep one, redirect the others to it',
        'unpublish_others' => 'Keep one, unpublish the others',
        'retitle'          => 'Keep all, but retitle / re-slug to make each distinct',
    ];
    /** Decisions that name the course to keep. */
    public const NEEDS_KEEP = ['merge', 'unpublish_others'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly AuditLogger $audit,
    ) {
    }

    public function get(int $id): ?array
    {
        $g = $this->db->table('seo_dup_groups')->where(['brand_code' => $this->brandCode, 'id' => $id])->get()->getRowArray();
        if ($g) {
            $g['facts'] = json_decode((string) $g['facts'], true) ?: [];
        }

        return $g ?: null;
    }

    public function decide(int $id, string $decision, ?int $keep, string $note, Actor $actor): array
    {
        $g = $this->get($id) ?? throw new InvalidArgumentException('Group not found.');
        if ($g['status'] === 'gone') {
            throw new InvalidArgumentException('This group no longer exists on the site (it was resolved or changed). Nothing to decide.');
        }
        if ($g['status'] === 'applied') {
            throw new InvalidArgumentException('This decision has been applied to the website. Undo the change first (SEO → Changes) to decide again.');
        }
        if (! isset(self::DECISIONS[$decision])) {
            throw new InvalidArgumentException('Choose a decision.');
        }
        $ids = array_column($g['facts'], 'id');
        if (in_array($decision, self::NEEDS_KEEP, true)) {
            if (! $keep || ! in_array($keep, $ids, true)) {
                throw new InvalidArgumentException('Choose which course to keep (one of the courses in this group).');
            }
        } else {
            $keep = null;
        }
        $note = trim(strip_tags($note));
        if (mb_strlen($note) > 1000) {
            throw new InvalidArgumentException('The note can have at most 1,000 characters.');
        }
        $after = ['status' => 'decided', 'decision' => $decision, 'decision_keep' => $keep, 'decision_note' => $note ?: null,
            'decision_hash' => $g['members_hash'], 'decided_by' => $actor->userId, 'decided_at' => $this->clock->sql(), 'approved_by' => null, 'approved_at' => null];
        $this->db->table('seo_dup_groups')->where('id', $id)->update($after);
        $this->audit->log($actor, 'seo.duplicate_decided', 'seo_dup_group', $id,
            ['status' => $g['status'], 'decision' => $g['decision'], 'keep' => $g['decision_keep']], ['decision' => $decision, 'keep' => $keep, 'note' => $note]);

        return $this->get($id);
    }

    public function approve(int $id, Actor $actor): array
    {
        $g = $this->get($id) ?? throw new InvalidArgumentException('Group not found.');
        if ($g['status'] !== 'decided') {
            throw new InvalidArgumentException($g['status'] === 'changed'
                ? 'The courses in this group changed after the decision; record the decision again first.' : 'Only a recorded decision can be approved.');
        }
        $this->db->table('seo_dup_groups')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $actor->userId, 'approved_at' => $this->clock->sql()]);
        $this->audit->log($actor, 'seo.duplicate_approved', 'seo_dup_group', $id, null, ['decision' => $g['decision'], 'keep' => $g['decision_keep']]);

        return $this->get($id);
    }

    /** Sends a decision back (it stays recorded in the audit log). */
    public function reject(int $id, string $reason, Actor $actor): array
    {
        $g = $this->get($id) ?? throw new InvalidArgumentException('Group not found.');
        if (! in_array($g['status'], ['decided', 'approved', 'changed'], true)) {
            throw new InvalidArgumentException('There is no decision to reject.');
        }
        $this->db->table('seo_dup_groups')->where('id', $id)->update(['status' => 'open', 'decision' => null, 'decision_keep' => null,
            'decision_note' => null, 'decision_hash' => null, 'decided_by' => null, 'decided_at' => null, 'approved_by' => null, 'approved_at' => null]);
        $this->audit->log($actor, 'seo.duplicate_rejected', 'seo_dup_group', $id,
            ['decision' => $g['decision'], 'keep' => $g['decision_keep']], ['reason' => mb_substr(trim(strip_tags($reason)), 0, 500)]);

        return $this->get($id);
    }

    /**
     * Groups for the workbench, largest first.
     *
     * @param array{kind?: string, status?: string, area_id?: int, q?: string} $f
     *
     * @return array{rows: list<array>, total: int}
     */
    public function search(array $f, int $page = 1, int $per = 50): array
    {
        $q = $this->db->table('seo_dup_groups')->where('brand_code', $this->brandCode);
        if (in_array($f['kind'] ?? '', ['slug', 'meaning'], true)) {
            $q->where('kind', $f['kind']);
        }
        $status = $f['status'] ?? 'todo';
        match ($status) {
            'todo'  => $q->whereIn('status', ['open', 'changed']),
            'all'   => $q->where('status <>', 'gone'),
            default => $q->where('status', $status),
        };
        if (! empty($f['area_id'])) {
            $q->where('area_id', (int) $f['area_id']);
        }
        if (($s = trim((string) ($f['q'] ?? ''))) !== '') {
            $q->like('facts', $s);
        }
        $total = (clone $q)->countAllResults();
        $rows  = $q->orderBy('size', 'DESC')->orderBy('id')->limit($per, ($page - 1) * $per)->get()->getResultArray();
        foreach ($rows as &$r) {
            $r['facts'] = json_decode((string) $r['facts'], true) ?: [];
            $r['applications'] = array_sum(array_column($r['facts'], 'applications'));
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /** Counts by kind and status (for the overview). */
    public function counts(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT kind, status, COUNT(*) AS n, SUM(size) AS courses FROM seo_dup_groups WHERE brand_code = ? GROUP BY kind, status',
            [$this->brandCode])->getResultArray() as $r) {
            $out[$r['kind']][$r['status']] = ['groups' => (int) $r['n'], 'courses' => (int) $r['courses']];
        }

        return $out;
    }

    /**
     * The to-do list of approved decisions: one row per course with what to do. Nothing is applied here.
     *
     * @return list<array{group: int, kind: string, decision: string, course_id: int, title: string, url: string, action: string, note: string, approved_at: string}>
     */
    public function approvedActions(string $baseUrl): array
    {
        $out = [];
        foreach ($this->db->table('seo_dup_groups')->where(['brand_code' => $this->brandCode, 'status' => 'approved'])->orderBy('approved_at')->get()->getResultArray() as $g) {
            $facts = json_decode((string) $g['facts'], true) ?: [];
            $keep  = (int) $g['decision_keep'];
            $keepSlug = '';
            foreach ($facts as $f) {
                if ($f['id'] === $keep) {
                    $keepSlug = $f['slug'];
                }
            }
            foreach ($facts as $f) {
                $action = match ($g['decision']) {
                    'merge'            => $f['id'] === $keep ? 'keep' : 'unpublish and 301-redirect to /course/' . $keepSlug,
                    'unpublish_others' => $f['id'] === $keep ? 'keep' : 'unpublish',
                    'retitle'          => 'give a distinct title and slug',
                    default            => 'no change',
                };
                $out[] = ['group' => (int) $g['id'], 'kind' => $g['kind'], 'decision' => $g['decision'], 'course_id' => $f['id'], 'title' => $f['title'],
                    'url' => rtrim($baseUrl, '/') . '/course/' . $f['slug'], 'action' => $action, 'note' => (string) $g['decision_note'], 'approved_at' => (string) $g['approved_at']];
            }
        }

        return $out;
    }
}
