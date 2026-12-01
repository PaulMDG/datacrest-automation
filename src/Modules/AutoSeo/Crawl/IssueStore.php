<?php

namespace Datacrest\Automation\Modules\AutoSeo\Crawl;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;

/**
 * Open / closed / ignored SEO issues, one row per fingerprint (rule + URL, or rule + scope for site-wide and link issues).
 * Seen again → occurrences + 1. Not seen when its URL or scope is checked again → closed. Closed and seen again → reopened.
 * "Ignored" (by a person) stays ignored but keeps its last-seen date.
 */
final class IssueStore
{
    public function __construct(private readonly BaseConnection $db, private readonly Clock $clock, private readonly string $brandCode)
    {
    }

    public static function fingerprint(string $rule, ?int $urlId, string $scope = ''): string
    {
        return sha1($rule . '|' . ($urlId !== null ? 'u' . $urlId : 's:' . $scope));
    }

    /** @return bool true when the issue is new or reopened (worth an alert) */
    public function report(string $rule, ?int $urlId, array $evidence, string $scope = ''): bool
    {
        $fp  = self::fingerprint($rule, $urlId, $scope);
        $now = $this->clock->sql();
        $ev  = Util::json($evidence + ($scope !== '' ? ['scope' => $scope] : []));
        $row = $this->db->table('seo_issues')->select('id, status')->where(['brand_code' => $this->brandCode, 'fingerprint' => $fp])->get()->getRowArray();
        if (! $row) {
            $this->db->table('seo_issues')->insert(['brand_code' => $this->brandCode, 'rule' => $rule, 'severity' => PageRules::severity($rule),
                'url_id' => $urlId, 'fingerprint' => $fp, 'evidence' => $ev, 'status' => 'open', 'occurrences' => 1,
                'first_seen_at' => $now, 'last_seen_at' => $now]);

            return true;
        }
        $reopen = $row['status'] === 'closed';
        $this->db->query('UPDATE seo_issues SET evidence = ?, last_seen_at = ?, severity = ?,
                occurrences = IF(status = \'closed\', 1, occurrences + 1), first_seen_at = IF(status = \'closed\', ?, first_seen_at),
                status = IF(status = \'closed\', \'open\', status), closed_at = NULL WHERE id = ?',
            [$ev, $now, PageRules::severity($rule), $now, $row['id']]);

        return $reopen;
    }

    /** After a page was checked: closes that page's open issues whose rule was not found this time. */
    public function closeForUrl(int $urlId, array $foundRules): int
    {
        $q = $this->db->table('seo_issues')->where(['brand_code' => $this->brandCode, 'url_id' => $urlId, 'status' => 'open']);
        if ($foundRules) {
            $q->whereNotIn('rule', $foundRules);
        }

        return $this->closeWhere($q);
    }

    /** After a site-wide / link check: closes open issues of these rules (no URL) whose fingerprint was not reported. */
    public function closeScope(array $rules, array $foundFingerprints): int
    {
        $q = $this->db->table('seo_issues')->where(['brand_code' => $this->brandCode, 'status' => 'open'])->where('url_id', null)->whereIn('rule', $rules);
        if ($foundFingerprints) {
            $q->whereNotIn('fingerprint', $foundFingerprints);
        }

        return $this->closeWhere($q);
    }

    public function setStatus(int $id, string $status): bool
    {
        if (! in_array($status, ['open', 'ignored'], true)) {
            return false;
        }
        $this->db->table('seo_issues')->where(['brand_code' => $this->brandCode, 'id' => $id])->whereIn('status', ['open', 'ignored'])
            ->update(['status' => $status]);

        return $this->db->affectedRows() > 0;
    }

    /** Open issues grouped by rule: [rule, severity, count, newest] ordered P0 first. */
    public function groups(string $status = 'open'): array
    {
        return $this->db->query("SELECT rule, severity, COUNT(*) AS n, MAX(last_seen_at) AS last_seen, MIN(first_seen_at) AS first_seen
            FROM seo_issues WHERE brand_code = ? AND status = ? GROUP BY rule, severity ORDER BY severity, n DESC", [$this->brandCode, $status])->getResultArray();
    }

    /** Issues of one rule with their URL. */
    public function list(string $rule, string $status = 'open', int $limit = 100, int $offset = 0): array
    {
        $rows = $this->db->query('SELECT i.*, u.path, u.url_type FROM seo_issues i LEFT JOIN seo_urls u ON u.id = i.url_id
            WHERE i.brand_code = ? AND i.rule = ? AND i.status = ? ORDER BY i.last_seen_at DESC, i.id DESC LIMIT ' . max(1, min(1000, $limit)) . ' OFFSET ' . max(0, $offset),
            [$this->brandCode, $rule, $status])->getResultArray();
        foreach ($rows as &$r) {
            $r['evidence'] = json_decode((string) $r['evidence'], true) ?: [];
        }

        return $rows;
    }

    public function countFor(string $rule, string $status = 'open'): int
    {
        return $this->db->table('seo_issues')->where(['brand_code' => $this->brandCode, 'rule' => $rule, 'status' => $status])->countAllResults();
    }

    public function counts(): array
    {
        $out = ['P0' => 0, 'P1' => 0, 'P2' => 0, 'P3' => 0];
        foreach ($this->db->query("SELECT severity, COUNT(*) AS n FROM seo_issues WHERE brand_code = ? AND status = 'open' GROUP BY severity", [$this->brandCode])->getResultArray() as $r) {
            $out[$r['severity']] = (int) $r['n'];
        }

        return $out;
    }

    private function closeWhere(\CodeIgniter\Database\BaseBuilder $q): int
    {
        $q->update(['status' => 'closed', 'closed_at' => $this->clock->sql()]);

        return $this->db->affectedRows();
    }
}
