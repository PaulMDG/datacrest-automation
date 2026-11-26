<?php

namespace Datacrest\Automation\Modules\AutoCourse\Catalogue;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Modules\AutoCourse\Text\TitleText;
use InvalidArgumentException;

/**
 * Keeps course_catalogue_index in step with the site's `courses` table (READ-ONLY on courses/faculties).
 * Optionally also indexes the other brand's titles from its database (read-only SELECT grant) so cross-brand
 * similarity can be shown. Incremental: new course ids + rows whose dateModified changed; --full also drops
 * index rows of courses that no longer exist (only index rows — courses are never touched).
 */
class CatalogueIndex
{
    private const CHUNK = 2000;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly SettingsRepository $settings,
        private readonly string $brandCode,
        private readonly string $crossBrandCode = '',
        private readonly string $crossBrandDatabase = '',
    ) {
        if ($crossBrandDatabase !== '' && ! preg_match('/^[A-Za-z0-9_]{1,64}$/', $crossBrandDatabase)) {
            throw new InvalidArgumentException('Invalid automation.crossBrandDatabase');
        }
    }

    /** @return array<string, array{indexed: int, removed: int}> per brand */
    public function refresh(bool $full = false): array
    {
        $out = [$this->brandCode => $this->refreshSource($this->brandCode, '', $full)];
        if ($this->crossBrandCode !== '' && $this->crossBrandDatabase !== '') {
            $out[$this->crossBrandCode] = $this->refreshSource($this->crossBrandCode, '`' . $this->crossBrandDatabase . '`.', $full);
        }

        return $out;
    }

    /** @return array{own: int, other: int, last_refresh: ?string} */
    public function stats(): array
    {
        $count = fn (string $b): int => (int) $this->db->table('course_catalogue_index')->where('brand_code', $b)->countAllResults();

        return [
            'own'          => $count($this->brandCode),
            'other'        => $this->crossBrandCode !== '' ? $count($this->crossBrandCode) : 0,
            'last_refresh' => $this->settings->getSystem('index.' . $this->brandCode, [])['at'] ?? null,
        ];
    }

    /** @return array{indexed: int, removed: int} */
    private function refreshSource(string $brand, string $prefix, bool $full): array
    {
        $state   = (array) $this->settings->getSystem('index.' . $brand, []);
        $runAt   = $this->clock->sql();
        $areas   = $this->areaNames($prefix);
        $indexed = 0;
        $removed = 0;

        if ($full || ! isset($state['max_id'])) {
            $after = 0;
            while (true) {
                $rows = $this->db->query(
                    "SELECT courseID, facultyID, courseName, slug, duration, status, dateModified FROM {$prefix}courses
                      WHERE courseID > ? ORDER BY courseID LIMIT " . self::CHUNK, [$after]
                )->getResultArray();
                if (! $rows) {
                    break;
                }
                $indexed += $this->upsert($brand, $rows, $areas, $runAt);
                $after = (int) end($rows)['courseID'];
            }
            $this->db->query('DELETE FROM course_catalogue_index WHERE brand_code = ? AND indexed_at < ?', [$brand, $runAt]);
            $removed = $this->db->affectedRows();
        } else {
            $after = (int) $state['max_id'];
            while (true) {
                $rows = $this->db->query(
                    "SELECT courseID, facultyID, courseName, slug, duration, status, dateModified FROM {$prefix}courses
                      WHERE courseID > ? ORDER BY courseID LIMIT " . self::CHUNK, [$after]
                )->getResultArray();
                if (! $rows) {
                    break;
                }
                $indexed += $this->upsert($brand, $rows, $areas, $runAt);
                $after = (int) end($rows)['courseID'];
            }
            if (! empty($state['modified'])) {
                $rows = $this->db->query(
                    "SELECT courseID, facultyID, courseName, slug, duration, status, dateModified FROM {$prefix}courses
                      WHERE dateModified > ? AND courseID <= ? ORDER BY courseID LIMIT 20000", [$state['modified'], (int) $state['max_id']]
                )->getResultArray();
                $indexed += $this->upsert($brand, $rows, $areas, $runAt);
            }
        }

        $max = $this->db->query("SELECT MAX(courseID) AS m, MAX(dateModified) AS d FROM {$prefix}courses")->getRow();
        $this->settings->setSystem('index.' . $brand, ['at' => $runAt, 'max_id' => (int) $max->m, 'modified' => $max->d]);

        return ['indexed' => $indexed, 'removed' => $removed];
    }

    /** @return array<int, string> facultyID → name */
    private function areaNames(string $prefix): array
    {
        $map = [];
        foreach ($this->db->query("SELECT facultyID, facultyName FROM {$prefix}faculties")->getResultArray() as $r) {
            $map[(int) $r['facultyID']] = (string) $r['facultyName'];
        }

        return $map;
    }

    private function upsert(string $brand, array $rows, array $areas, string $runAt): int
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $r) {
                $title  = trim(html_entity_decode((string) $r['courseName'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $tokens = TitleText::tokens($title);
                $values[] = '(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
                array_push($params,
                    $brand, (int) $r['courseID'], (int) $r['facultyID'], mb_substr($areas[(int) $r['facultyID']] ?? '', 0, 255),
                    mb_substr($title, 0, 255), mb_substr((string) $r['slug'], 0, 250), mb_substr(TitleText::normalise($title), 0, 255),
                    sha1(implode(' ', $tokens)), mb_substr(implode(' ', $tokens), 0, 1000), mb_substr(TitleText::ftTokens($tokens), 0, 1200),
                    (int) round((float) $r['duration']), TitleText::level($title), (int) $r['status'], $r['dateModified'] ?: null, $runAt,
                );
            }
            $this->db->query(
                'INSERT INTO course_catalogue_index (brand_code, course_id, area_id, area_name, title, slug, norm_title, fingerprint, tokens, ft_tokens, duration, level, course_status, source_modified, indexed_at)
                 VALUES ' . implode(',', $values) . '
                 ON DUPLICATE KEY UPDATE area_id = VALUES(area_id), area_name = VALUES(area_name), title = VALUES(title), slug = VALUES(slug),
                   norm_title = VALUES(norm_title), fingerprint = VALUES(fingerprint), tokens = VALUES(tokens), ft_tokens = VALUES(ft_tokens),
                   duration = VALUES(duration), level = VALUES(level), course_status = VALUES(course_status),
                   source_modified = VALUES(source_modified), indexed_at = VALUES(indexed_at)',
                $params
            );
        }

        return count($rows);
    }
}
