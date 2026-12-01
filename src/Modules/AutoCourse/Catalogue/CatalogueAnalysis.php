<?php

namespace Datacrest\Automation\Modules\AutoCourse\Catalogue;

use CodeIgniter\Database\BaseConnection;

/**
 * Builds compact, explainable summaries of the catalogue from course_catalogue_index (never from AI).
 * An area profile is what the AI sees for one area — a few hundred words, never the whole catalogue.
 */
class CatalogueAnalysis
{
    private array $dfCache = [];

    public function __construct(private readonly BaseConnection $db, private readonly string $brandCode)
    {
    }

    /**
     * The site's training areas (its own `faculties` table, active ones only), with their published-course counts from the index.
     * Areas without courses are included (a new area can get its first course); courses filed under an area that no longer
     * exists are not offered as an "area" (it has no name and the importer could not file into it).
     *
     * @return list<array{area_id: int, area: string, courses: int, d5: int, d10: int, beginner: int, intermediate: int, advanced: int}>
     */
    public function areas(): array
    {
        $active = $this->db->query("SHOW COLUMNS FROM faculties LIKE 'facultyStatus'")->getRowArray() ? 'WHERE f.facultyStatus = 1' : '';

        return array_map(static fn (array $r): array => array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $r), $this->db->query(
            "SELECT f.facultyID AS area_id, TRIM(f.facultyName) AS area, COUNT(i.course_id) AS courses,
                    COALESCE(SUM(i.duration = 5), 0) AS d5, COALESCE(SUM(i.duration = 10), 0) AS d10,
                    COALESCE(SUM(i.level = 'beginner'), 0) AS beginner, COALESCE(SUM(i.level = 'intermediate'), 0) AS intermediate,
                    COALESCE(SUM(i.level = 'advanced'), 0) AS advanced
               FROM faculties f
               LEFT JOIN course_catalogue_index i ON i.area_id = f.facultyID AND i.brand_code = ? AND i.course_status = 1
              {$active}
              GROUP BY f.facultyID, f.facultyName
             HAVING area <> ''
              ORDER BY area", [$this->brandCode]
        )->getResultArray());
    }

    /** @return array<int, string> area id → name (the site's active training areas) */
    public function areaNames(): array
    {
        return array_column($this->areas(), 'area', 'area_id');
    }

    /**
     * Compact profile of one area for the recommendation prompt and the admin page.
     *
     * @return array<string, mixed>
     */
    public function areaProfile(int $areaId, int $sampleTitles = 80): array
    {
        $rows = $this->db->query(
            'SELECT title, tokens, duration, level FROM course_catalogue_index
              WHERE brand_code = ? AND area_id = ? AND course_status = 1 ORDER BY course_id',
            [$this->brandCode, $areaId]
        )->getResultArray();
        $name = (string) ($this->db->query('SELECT MAX(area_name) AS n FROM course_catalogue_index WHERE brand_code = ? AND area_id = ?',
            [$this->brandCode, $areaId])->getRow()->n ?? '');

        $n      = count($rows);
        $tf     = [];
        $levels = ['beginner' => 0, 'intermediate' => 0, 'advanced' => 0, 'unspecified' => 0];
        $dur    = [];
        $year   = (int) gmdate('Y');
        $old    = [];
        foreach ($rows as $r) {
            foreach (array_filter(explode(' ', $r['tokens'])) as $t) {
                if (! ctype_digit($t)) {
                    $tf[$t] = ($tf[$t] ?? 0) + 1;
                }
            }
            $levels[$r['level']] = ($levels[$r['level']] ?? 0) + 1;
            $dur[(int) $r['duration']] = ($dur[(int) $r['duration']] ?? 0) + 1;
            if (preg_match('/\b(19[89]\d|20[0-4]\d)\b/', $r['title'], $m) && (int) $m[1] <= $year - 5 && count($old) < 10) {
                $old[] = $r['title'];
            }
        }

        // Keywords that characterise this area: frequent here, relatively rare elsewhere (TF-IDF style).
        [$df, $docs] = $this->documentFrequency();
        $weight      = [];
        foreach ($tf as $t => $c) {
            $weight[$t] = $c * log(($docs + 1) / (($df[$t] ?? 0) + 1));
        }
        arsort($weight);
        $keywords = array_slice(array_keys($weight), 0, 30);

        $clusters = [];
        foreach (array_slice($keywords, 0, 12) as $k) {
            $clusters[] = ['keyword' => $k, 'courses' => $tf[$k]];
        }
        ksort($dur);

        $step    = $n > $sampleTitles ? $n / $sampleTitles : 1;
        $samples = [];
        for ($i = 0.0; (int) $i < $n && count($samples) < $sampleTitles; $i += $step) {
            $samples[] = $rows[(int) $i]['title'];
        }

        return [
            'area_id'           => $areaId,
            'area'              => $name,
            'courses'           => $n,
            'durations'         => $dur,
            'levels'            => $levels,
            'keywords'          => $keywords,
            'clusters'          => $clusters,
            'possibly_outdated' => $old,
            'sample_titles'     => $samples,
        ];
    }

    /**
     * Areas for gap discovery across the whole catalogue: admin priority areas first, then the least covered areas.
     *
     * @return list<int>
     */
    public function pickGapAreas(int $count, array $priorityIds = [], array $avoidIds = []): array
    {
        // Automatic gap discovery looks at areas that already have courses (as before 1 Dec 2026); an empty area is only
        // picked when it is a priority area.
        $areas = array_values(array_filter($this->areas(), static fn ($a) => $a['courses'] > 0 || in_array($a['area_id'], array_map('intval', $priorityIds), true)));
        usort($areas, static fn ($a, $b) => $a['courses'] <=> $b['courses']);
        $ids   = array_map('intval', array_values(array_intersect($priorityIds, array_column($areas, 'area_id'))));
        foreach ($areas as $a) {
            $ids[] = $a['area_id'];
        }
        $ids = array_values(array_diff(array_unique($ids), array_map('intval', $avoidIds)));

        return array_slice($ids, 0, max(1, $count));
    }

    /** @return array{0: array<string, int>, 1: int} token → number of titles containing it (whole brand), total titles */
    private function documentFrequency(): array
    {
        if (! isset($this->dfCache[$this->brandCode])) {
            $df   = [];
            $docs = 0;
            $last = 0;
            while (true) {
                $rows = $this->db->query('SELECT course_id, tokens FROM course_catalogue_index WHERE brand_code = ? AND course_id > ? ORDER BY course_id LIMIT 5000',
                    [$this->brandCode, $last])->getResultArray();
                if (! $rows) {
                    break;
                }
                foreach ($rows as $r) {
                    $docs++;
                    foreach (array_filter(explode(' ', $r['tokens'])) as $t) {
                        $df[$t] = ($df[$t] ?? 0) + 1;
                    }
                }
                $last = (int) end($rows)['course_id'];
            }
            $this->dfCache[$this->brandCode] = [$df, $docs];
        }

        return $this->dfCache[$this->brandCode];
    }
}
