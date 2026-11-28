<?php

namespace Datacrest\Automation\Modules\AutoCourse\Catalogue;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Ai\AiClient;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Tx;

/**
 * "Same meaning" layer of the duplicate check: one embedding vector per course title, kept in course_title_embeddings.
 *
 *  - Only TITLES are embedded (never course text, customer or registration data).
 *  - Off unless the setting auto_course.embeddings is true AND the embedding model has a price (so every call is
 *    budgeted and logged like any other AI call, task auto_course.embed).
 *  - sync() embeds new or renamed courses in batches (nightly with automation:index); unchanged titles are never re-sent.
 *  - nearest() compares one title with the courses of an area (plus given candidates) — milliseconds in PHP.
 * It only REPORTS similarity. It never changes, merges or deletes a course.
 */
class TitleEmbeddings
{
    public const TASK  = 'auto_course.embed';
    private const BATCH = 500;

    /** @var array<string, list<float>> text hash => vector, for this request */
    private array $memo = [];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly SettingsRepository $settings,
        private readonly AiClient $ai,
        private readonly Clock $clock,
        private readonly string $brandCode,
    ) {
    }

    public function enabled(): bool
    {
        if (! $this->settings->bool('auto_course.embeddings')) {
            return false;
        }
        $p = ((array) $this->settings->get('ai.prices', []))[$this->model()] ?? null;

        return is_array($p) && is_numeric($p['input_per_1m'] ?? null);
    }

    public function model(): string
    {
        return (string) $this->settings->get('auto_course.embeddings.model', 'text-embedding-3-small');
    }

    public function dimensions(): int
    {
        return max(64, min(3072, (int) $this->settings->get('auto_course.embeddings.dimensions', 512)));
    }

    /** @return array{related: float, possible: float} cosine levels for "related" and "possible duplicate" */
    public function thresholds(): array
    {
        $t = (array) $this->settings->get('auto_course.embeddings.thresholds', []);

        return ['related' => (float) ($t['related'] ?? 0.80), 'possible' => (float) ($t['possible'] ?? 0.88)];
    }

    /** The text that is embedded for a title: generic words removed, so "X Training Course" and "X Course" match. */
    public static function text(string $title): string
    {
        $t = mb_strtolower(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $t = str_replace('m&e', 'monitoring and evaluation', $t);
        $t = preg_replace('/\b(training courses?|courses?|training|workshop|seminar|masterclass)\b/u', ' ', $t);

        return trim((string) preg_replace('/\s+/u', ' ', str_replace('&', ' and ', (string) $t)));
    }

    /**
     * Embeds catalogue courses that have no vector yet or whose title/area changed; drops vectors of courses that left
     * the index. Reads course_catalogue_index only.
     *
     * @return array{embedded: int, removed: int, calls: int, cost: float, remaining: int}
     */
    public function sync(int $max = 100000, ?int $jobId = null): array
    {
        $model = $this->model();
        $out   = ['embedded' => 0, 'removed' => 0, 'calls' => 0, 'cost' => 0.0, 'remaining' => 0];

        $this->db->query(
            "DELETE e FROM course_title_embeddings e
               LEFT JOIN course_catalogue_index ci ON ci.brand_code = e.brand_code AND ci.course_id = e.ref_id
              WHERE e.brand_code = ? AND e.source = 'course' AND ci.course_id IS NULL",
            [$this->brandCode]
        );
        $out['removed'] = $this->db->affectedRows();

        $pending = $this->db->query(
            "SELECT ci.course_id, ci.area_id, ci.title, e.text_hash, e.area_id AS e_area, e.dims
               FROM course_catalogue_index ci
               LEFT JOIN course_title_embeddings e ON e.brand_code = ci.brand_code AND e.source = 'course' AND e.ref_id = ci.course_id AND e.model = ?
              WHERE ci.brand_code = ?
              ORDER BY ci.course_id",
            [$model, $this->brandCode]
        )->getResultArray();

        $todo = [];
        foreach ($pending as $r) {
            $text = self::text($r['title']);
            if ($text === '') {
                continue;
            }
            if ($r['text_hash'] === sha1($text) && (int) $r['dims'] === $this->dimensions()) {
                if ((int) $r['e_area'] !== (int) $r['area_id']) {   // moved to another area: no new vector needed
                    $this->db->table('course_title_embeddings')
                        ->where(['brand_code' => $this->brandCode, 'source' => 'course', 'ref_id' => (int) $r['course_id'], 'model' => $model])
                        ->update(['area_id' => (int) $r['area_id'], 'updated_at' => $this->clock->sql()]);
                }
                continue;
            }
            $todo[] = ['ref' => (int) $r['course_id'], 'area' => (int) $r['area_id'], 'text' => $text];
        }
        $out['remaining'] = max(0, count($todo) - $max);
        foreach (array_chunk(array_slice($todo, 0, $max), self::BATCH) as $chunk) {
            $r = $this->ai->embed(self::TASK, array_column($chunk, 'text'), $model, $this->dimensions(), 'AUTO_COURSE', $jobId);
            Tx::begin($this->db);   // one commit per batch instead of one per title
            try {
                foreach ($chunk as $i => $item) {
                    $this->store('course', $item['ref'], $item['area'], $item['text'], $r['vectors'][$i]);
                }
                Tx::commit($this->db);
            } catch (\Throwable $e) {
                Tx::rollback($this->db);

                throw $e;
            }
            $out['embedded'] += count($chunk);
            $out['calls']++;
            $out['cost'] += $r['cost'];
        }
        $out['cost'] = round($out['cost'], 6);

        return $out;
    }

    /** @return list<float> unit vector for a title (one AI call unless already known) */
    public function vector(string $title): array
    {
        $text = self::text($title);
        $hash = sha1($text);
        if (isset($this->memo[$hash])) {
            return $this->memo[$hash];
        }
        $row = $this->db->query('SELECT vec FROM course_title_embeddings WHERE brand_code = ? AND model = ? AND text_hash = ? AND dims = ? LIMIT 1',
            [$this->brandCode, $this->model(), $hash, $this->dimensions()])->getRowArray();
        if ($row) {
            return $this->memo[$hash] = self::unpack($row['vec']);
        }
        $r = $this->ai->embed(self::TASK, [$text], $this->model(), $this->dimensions());

        return $this->memo[$hash] = self::unit($r['vectors'][0]);
    }

    /**
     * Cosine similarity of $vec with the courses of $areaId and with the given extra course ids (any area).
     *
     * @param list<int> $extraCourseIds
     *
     * @return array<int, float> course id => cosine, best first, only >= $min
     */
    public function nearestCourses(array $vec, int $areaId, array $extraCourseIds = [], float $min = 0.0, int $limit = 20): array
    {
        $ids  = array_values(array_unique(array_map('intval', $extraCourseIds)));
        $sql  = "SELECT ref_id, vec FROM course_title_embeddings WHERE brand_code = ? AND source = 'course' AND model = ? AND dims = ? AND (area_id = ?";
        $args = [$this->brandCode, $this->model(), $this->dimensions(), $areaId];
        if ($ids !== []) {
            $sql .= ' OR ref_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $args = [...$args, ...$ids];
        }

        return $this->rank($this->db->query($sql . ')', $args)->getResultArray(), $vec, $min, $limit);
    }

    /**
     * Cosine similarity with this brand's recommendations (vectors are created for any that lack one).
     *
     * @param list<array{id: int, title: string, area_id: int}> $recs
     *
     * @return array<int, float> recommendation id => cosine
     */
    public function nearestRecommendations(array $vec, array $recs, float $min = 0.0): array
    {
        if ($recs === []) {
            return [];
        }
        $model = $this->model();
        $have  = [];
        foreach ($this->db->query("SELECT ref_id, text_hash, dims FROM course_title_embeddings WHERE brand_code = ? AND source = 'recommendation' AND model = ?",
            [$this->brandCode, $model])->getResultArray() as $r) {
            $have[(int) $r['ref_id']] = [$r['text_hash'], (int) $r['dims']];
        }
        $missing = array_values(array_filter($recs, fn ($r) => ($have[(int) $r['id']] ?? null) !== [sha1(self::text($r['title'])), $this->dimensions()]));
        foreach (array_chunk($missing, self::BATCH) as $chunk) {
            $texts = array_map(static fn ($r) => self::text($r['title']), $chunk);
            $res   = $this->ai->embed(self::TASK, $texts, $model, $this->dimensions());
            foreach ($chunk as $i => $r) {
                $this->store('recommendation', (int) $r['id'], (int) $r['area_id'], $texts[$i], $res['vectors'][$i]);
            }
        }
        $ids  = array_map(static fn ($r) => (int) $r['id'], $recs);
        $rows = $this->db->query("SELECT ref_id, vec FROM course_title_embeddings WHERE brand_code = ? AND source = 'recommendation' AND model = ? AND dims = ? AND ref_id IN ("
            . implode(',', array_fill(0, count($ids), '?')) . ')', [$this->brandCode, $model, $this->dimensions(), ...$ids])->getResultArray();

        return $this->rank($rows, $vec, $min, 50);
    }

    /** @return array{courses: int, recommendations: int, model: string, dims: int, enabled: bool} */
    public function stats(): array
    {
        $n = fn (string $s): int => (int) $this->db->table('course_title_embeddings')
            ->where(['brand_code' => $this->brandCode, 'source' => $s, 'model' => $this->model()])->countAllResults();

        return ['courses' => $n('course'), 'recommendations' => $n('recommendation'), 'model' => $this->model(), 'dims' => $this->dimensions(), 'enabled' => $this->enabled()];
    }

    public static function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        foreach ($a as $i => $x) {
            $dot += $x * ($b[$i] ?? 0.0);
        }

        return $dot;   // both are unit vectors
    }

    private function rank(array $rows, array $vec, float $min, int $limit): array
    {
        $out = [];
        foreach ($rows as $r) {
            $cos = self::cosine($vec, self::unpack($r['vec']));
            if ($cos >= $min) {
                $out[(int) $r['ref_id']] = $cos;
            }
        }
        arsort($out);

        return array_slice($out, 0, $limit, true);
    }

    private function store(string $source, int $ref, int $area, string $text, array $vector): void
    {
        $unit = self::unit($vector);
        $now  = $this->clock->sql();
        $this->db->query(
            'INSERT INTO course_title_embeddings (brand_code, source, ref_id, area_id, model, dims, text_hash, vec, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE area_id = VALUES(area_id), dims = VALUES(dims), text_hash = VALUES(text_hash), vec = VALUES(vec), updated_at = VALUES(updated_at)',
            [$this->brandCode, $source, $ref, $area, $this->model(), count($unit), sha1($text), pack('g*', ...$unit), $now, $now]
        );
        $this->memo[sha1($text)] = $unit;
    }

    /** @return list<float> */
    private static function unit(array $v): array
    {
        $n = sqrt(array_sum(array_map(static fn ($x) => $x * $x, $v)));

        return $n > 0 ? array_map(static fn ($x) => $x / $n, array_values($v)) : array_values($v);
    }

    /** @return list<float> */
    private static function unpack(string $bin): array
    {
        return array_values(unpack('g*', $bin));
    }
}
