<?php

namespace Datacrest\Automation\Modules\AutoCourse\Recommend;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\TitleEmbeddings;
use Datacrest\Automation\Modules\AutoCourse\Text\TitleText;
use Throwable;

/**
 * Finds existing courses and recommendations similar to a proposed title:
 *  1. exact normalised title (the importer's own rule)   2. same slug   3. same word set (fingerprint)
 *  4. fuzzy: word overlap (Jaccard) + character similarity, candidates found through a FULLTEXT index
 *  5. optional, same meaning: title embeddings (auto_course.embeddings). Catches reworded titles that share few
 *     words. Its score is mapped onto the same scale as layer 4 and capped just below "duplicate": meaning alone
 *     can make a title a POSSIBLE duplicate for a person to judge, never block it. If the AI is unavailable
 *     (budget, network), layers 1–4 still decide and the result says meaning = unavailable.
 * Thresholds are category-aware (same area = stricter) and configurable (auto_course.duplicates.thresholds).
 * It only REPORTS matches — it never changes, merges or deletes a course.
 *
 * Verdicts: none | related | possible_duplicate | duplicate | previously_rejected
 * Matches in the other brand are shown (flag other_brand) but never decide the verdict.
 */
class DuplicateDetector
{
    public const VERDICTS = ['none', 'related', 'possible_duplicate', 'duplicate', 'previously_rejected'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly SettingsRepository $settings,
        private readonly string $brandCode,
        private readonly string $crossBrandCode = '',
        private readonly ?TitleEmbeddings $meaning = null,
    ) {
    }

    /**
     * @param list<array{title: string, area_id: int}> $batch titles already accepted earlier in the same run
     *
     * @return array{verdict: string, max: float, matches: list<array<string, mixed>>}
     */
    public function check(string $title, int $areaId, ?int $excludeRecId = null, array $batch = []): array
    {
        $norm   = TitleText::normalise($title);
        $slug   = TitleText::slug($title);
        $tokens = TitleText::tokens($title);
        $fp     = sha1(implode(' ', $tokens));
        $th     = $this->thresholds();
        $brands = array_values(array_filter([$this->brandCode, $this->crossBrandCode]));
        $found  = [];

        $add = function (array $m) use (&$found): void {
            $key = $m['source'] . ':' . $m['id'];
            if (! isset($found[$key]) || $found[$key]['score'] < $m['score']) {
                $found[$key] = $m;
            }
        };

        // Layers 1–3 on the catalogue (indexed equality lookups).
        $in    = implode(',', array_fill(0, count($brands), '?'));
        $exact = $this->db->query(
            "SELECT brand_code, course_id, area_id, area_name, title, norm_title, slug, fingerprint, course_status FROM course_catalogue_index
              WHERE brand_code IN ({$in}) AND (norm_title = ? OR slug = ? OR fingerprint = ?) LIMIT 50",
            [...$brands, $norm, $slug, $fp]
        )->getResultArray();
        foreach ($exact as $r) {
            $layer = $r['norm_title'] === $norm ? 'exact_title' : ($r['slug'] === $slug ? 'same_slug' : 'same_words');
            $add($this->courseMatch($r, 100.0, $layer, match ($layer) {
                'exact_title' => 'Same title once filler words are ignored (the importer would refuse it)',
                'same_slug'   => 'Same web address (slug)',
                default       => 'Same words in a different order',
            }, $areaId));
        }

        // Layer 4: fuzzy on catalogue candidates sharing words.
        $rows = [];
        if ($tokens !== []) {
            $q    = TitleText::ftTokens($tokens);
            $rows = $this->db->query(
                "SELECT brand_code, course_id, area_id, area_name, title, norm_title, tokens, course_status,
                        MATCH(ft_tokens) AGAINST(? IN BOOLEAN MODE) AS rel
                   FROM course_catalogue_index
                  WHERE brand_code IN ({$in}) AND MATCH(ft_tokens) AGAINST(? IN BOOLEAN MODE)
                  ORDER BY rel DESC LIMIT 300",
                [$q, ...$brands, $q]
            )->getResultArray();
            foreach ($rows as $r) {
                [$score, $why] = $this->fuzzy($tokens, $norm, explode(' ', $r['tokens']), $r['norm_title']);
                if ($score >= $th['related']) {
                    $add($this->courseMatch($r, $score * 100, 'similar_words', $why, $areaId));
                }
            }
        }

        // Recommendations of this brand (any status except ones already marked duplicate).
        $recs = $this->db->query(
            "SELECT id, title, norm_title, fingerprint, tokens, area_id, status FROM course_recommendations
              WHERE brand_code = ? AND status <> 'duplicate'" . ($excludeRecId ? ' AND id <> ' . (int) $excludeRecId : ''),
            [$this->brandCode]
        )->getResultArray();
        foreach ($recs as $r) {
            if ($r['norm_title'] === $norm || $r['fingerprint'] === $fp) {
                [$score, $why] = [1.0, 'Same title as an earlier recommendation'];
            } else {
                [$score, $why] = $this->fuzzy($tokens, $norm, explode(' ', $r['tokens']), $r['norm_title']);
            }
            if ($score >= $th['related']) {
                $add(['source' => 'recommendation', 'id' => (int) $r['id'], 'title' => $r['title'], 'area_id' => (int) $r['area_id'],
                    'status' => $r['status'], 'score' => round($score * 100, 1), 'layer' => $score >= 1.0 ? 'exact_title' : 'similar_words',
                    'reason' => $why, 'same_area' => (int) $r['area_id'] === $areaId, 'other_brand' => false]);
            }
        }

        // Earlier items of the same batch.
        foreach ($batch as $i => $b) {
            $bt = TitleText::tokens($b['title']);
            [$score, $why] = TitleText::normalise($b['title']) === $norm ? [1.0, 'Same title earlier in this batch']
                : $this->fuzzy($tokens, $norm, $bt, TitleText::normalise($b['title']));
            if ($score >= $th['related']) {
                $add(['source' => 'batch', 'id' => $i, 'title' => $b['title'], 'area_id' => (int) $b['area_id'], 'status' => 'new',
                    'score' => round($score * 100, 1), 'layer' => 'similar_words', 'reason' => $why,
                    'same_area' => (int) $b['area_id'] === $areaId, 'other_brand' => false]);
            }
        }

        // Layer 5: same meaning (embeddings), own brand only.
        $meaning = 'off';
        if ($this->meaning !== null && $this->meaning->enabled()) {
            try {
                $vec   = $this->meaning->vector($title);
                $cos   = $this->meaning->thresholds();
                $index = [];
                foreach ($rows as $r) {
                    if ($r['brand_code'] === $this->brandCode) {
                        $index[(int) $r['course_id']] = $r;
                    }
                }
                $near = $this->meaning->nearestCourses($vec, $areaId, array_keys($index), $cos['related']);
                $missing = array_diff(array_keys($near), array_keys($index));
                if ($missing !== []) {
                    $in2 = implode(',', array_fill(0, count($missing), '?'));
                    foreach ($this->db->query("SELECT brand_code, course_id, area_id, area_name, title, course_status FROM course_catalogue_index
                        WHERE brand_code = ? AND course_id IN ({$in2})", [$this->brandCode, ...$missing])->getResultArray() as $r) {
                        $index[(int) $r['course_id']] = $r;
                    }
                }
                foreach ($near as $id => $c) {
                    if (isset($index[$id])) {
                        $add($this->courseMatch($index[$id], $this->meaningScore($c, $th, $cos) * 100, 'similar_meaning',
                            sprintf('Similar meaning (%.0f%% by AI title comparison)', $c * 100), $areaId));
                    }
                }
                $recList = array_map(static fn ($r) => ['id' => (int) $r['id'], 'title' => $r['title'], 'area_id' => (int) $r['area_id']], $recs);
                $byId    = array_column($recs, null, 'id');
                foreach ($this->meaning->nearestRecommendations($vec, $recList, $cos['related']) as $id => $c) {
                    $r = $byId[$id] ?? null;
                    if ($r !== null) {
                        $add(['source' => 'recommendation', 'id' => (int) $id, 'title' => $r['title'], 'area_id' => (int) $r['area_id'],
                            'status' => $r['status'], 'score' => round($this->meaningScore($c, $th, $cos) * 100, 1), 'layer' => 'similar_meaning',
                            'reason' => sprintf('Similar meaning (%.0f%% by AI title comparison)', $c * 100),
                            'same_area' => (int) $r['area_id'] === $areaId, 'other_brand' => false]);
                    }
                }
                $meaning = 'on';
            } catch (Throwable $e) {
                $meaning = 'unavailable';
                log_message('warning', 'AUTO_COURSE: meaning check skipped: ' . \Datacrest\Automation\Foundation\Support\Util::safeError($e->getMessage(), 200));
            }
        }

        $matches = array_values($found);
        usort($matches, static fn ($a, $b) => [$b['other_brand'] ? 0 : 1, $b['score']] <=> [$a['other_brand'] ? 0 : 1, $a['score']]);
        $matches = array_slice($matches, 0, 12);

        return ['verdict' => $this->verdict($matches, $th), 'max' => $this->ownMax($matches), 'matches' => $matches, 'meaning' => $meaning];
    }

    /**
     * Cosine → the 0–1 scale of layer 4: the "related" cosine maps to the related threshold, the "possible" cosine to the
     * possible threshold (linear, beyond too), capped just under "duplicate" so meaning alone never blocks a title.
     */
    private function meaningScore(float $cos, array $th, array $levels): float
    {
        $span = max(0.01, $levels['possible'] - $levels['related']);
        $s    = $th['related'] + ($cos - $levels['related']) * ($th['possible'] - $th['related']) / $span;

        return max(0.0, min($th['duplicate'] - 0.01, $s));
    }

    /** @return array{duplicate: float, possible: float, related: float, other_area_extra: float} */
    public function thresholds(): array
    {
        $t = (array) $this->settings->get('auto_course.duplicates.thresholds', []);

        return [
            'duplicate'        => (float) ($t['duplicate'] ?? 0.85),
            'possible'         => (float) ($t['possible'] ?? 0.65),
            'related'          => (float) ($t['related'] ?? 0.45),
            'other_area_extra' => (float) ($t['other_area_extra'] ?? 0.07),
        ];
    }

    /** @return array{0: float, 1: string} combined 0–1 score and a plain explanation */
    private function fuzzy(array $tokens, string $norm, array $otherTokens, string $otherNorm): array
    {
        $otherTokens = array_values(array_filter($otherTokens, 'strlen'));
        $j           = TitleText::jaccard($tokens, $otherTokens);
        $c           = TitleText::charSimilarity($norm, $otherNorm);
        $score       = min(1.0, 0.6 * $j + 0.4 * $c);
        $shared      = array_values(array_intersect($tokens, $otherTokens));

        return [$score, sprintf('%d%% shared words (%s), %d%% similar spelling', round($j * 100), implode(', ', array_slice($shared, 0, 6)) ?: 'none', round($c * 100))];
    }

    private function courseMatch(array $r, float $score, string $layer, string $reason, int $areaId): array
    {
        $other = $r['brand_code'] !== $this->brandCode;

        return [
            'source'      => $other ? 'other_brand_course' : 'course',
            'id'          => (int) $r['course_id'],
            'brand'       => $r['brand_code'],
            'title'       => $r['title'],
            'area_id'     => (int) $r['area_id'],
            'area'        => $r['area_name'],
            'status'      => (int) $r['course_status'] === 1 ? 'published' : 'unpublished',
            'score'       => round($score, 1),
            'layer'       => $layer,
            'reason'      => $reason,
            'same_area'   => ! $other && (int) $r['area_id'] === $areaId,
            'other_brand' => $other,
        ];
    }

    private function ownMax(array $matches): float
    {
        $own = array_filter($matches, static fn ($m) => ! $m['other_brand']);

        return $own ? max(array_column($own, 'score')) : 0.0;
    }

    private function verdict(array $matches, array $th): string
    {
        $verdict = 'none';
        $rank    = array_flip(self::VERDICTS);
        foreach ($matches as $m) {
            if ($m['other_brand']) {
                continue;
            }
            $s     = $m['score'] / 100;
            $extra = $m['same_area'] ? 0.0 : $th['other_area_extra'];
            $v     = match (true) {
                in_array($m['layer'], ['exact_title', 'same_slug', 'same_words'], true), $s >= $th['duplicate'] + $extra => 'duplicate',
                $s >= $th['possible'] + $extra => 'possible_duplicate',
                default => 'related',
            };
            // "Previously rejected" blocks generation, so it needs a word-level match; meaning alone stays a warning.
            if ($m['source'] === 'recommendation' && $m['status'] === 'rejected' && $v !== 'related' && $m['layer'] !== 'similar_meaning') {
                $v = 'previously_rejected';
            }
            if ($rank[$v] > $rank[$verdict]) {
                $verdict = $v;
            }
        }

        return $verdict;
    }
}
