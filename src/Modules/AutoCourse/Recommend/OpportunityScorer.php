<?php

namespace Datacrest\Automation\Modules\AutoCourse\Recommend;

use Datacrest\Automation\Foundation\Settings\SettingsRepository;

/**
 * Explainable opportunity score (0–100) and a separate confidence score (0–100).
 *
 *  catalogue_gap (30)          LOCAL: how little the area already covers this topic
 *  industry_relevance (25)     AI-rated against the brand's configured priority industries (unknown if none set)
 *  professional_relevance (20) AI-rated, with a stated reason
 *  originality (15)            LOCAL: distance from every existing course/recommendation
 *  feasibility (10)            AI-rated: deliverable in the proposed days without special licences/equipment
 *
 * A criterion that cannot be rated is "unknown": it is left out of the score and LOWERS confidence — nothing is
 * invented. Evidence type is always "catalogue+business priorities": this is not market-demand data.
 */
class OpportunityScorer
{
    public const CRITERIA = ['catalogue_gap', 'industry_relevance', 'professional_relevance', 'originality', 'feasibility'];
    public const DEFAULT_WEIGHTS = ['catalogue_gap' => 30, 'industry_relevance' => 25, 'professional_relevance' => 20, 'originality' => 15, 'feasibility' => 10];
    public const EVIDENCE_TYPE = 'catalogue+business priorities';

    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    /** @return array<string, float> */
    public function weights(): array
    {
        $w = array_intersect_key((array) $this->settings->get('auto_course.scoring.weights', []), self::DEFAULT_WEIGHTS) + self::DEFAULT_WEIGHTS;

        return array_map(static fn ($v) => max(0.0, (float) $v), $w);
    }

    /**
     * @param array $dup      DuplicateDetector::check() result
     * @param int   $relatedInArea number of same-area courses with ≥ "related" similarity
     * @param array $aiRatings ['industry_relevance' => ['score' => ?int, 'reason' => string], ...]
     *
     * @return array{total: ?float, confidence: float, breakdown: array<string, array{score: ?float, weight: float, source: string, reason: string}>}
     */
    public function score(array $dup, int $relatedInArea, array $aiRatings, bool $industriesConfigured): array
    {
        $sameAreaMax = 0.0;
        $anyMax      = 0.0;
        foreach ($dup['matches'] as $m) {
            if ($m['other_brand']) {
                continue;
            }
            $anyMax = max($anyMax, $m['score'] / 100);
            if ($m['same_area']) {
                $sameAreaMax = max($sameAreaMax, $m['score'] / 100);
            }
        }

        $b = [];
        $gap                 = 100 * (0.7 * (1 - $sameAreaMax) + 0.3 * (1 - min(1, $relatedInArea / 10)));
        $b['catalogue_gap']  = ['score' => round($gap, 1), 'source' => 'catalogue',
            'reason' => sprintf('Closest course in this area is %d%% similar; %d course(s) in the area are related.', round($sameAreaMax * 100), $relatedInArea)];
        $b['originality']    = ['score' => round(100 * (1 - $anyMax), 1), 'source' => 'catalogue',
            'reason' => sprintf('Closest existing course or recommendation anywhere in this brand is %d%% similar.', round($anyMax * 100))];

        foreach (['industry_relevance', 'professional_relevance', 'feasibility'] as $k) {
            $r     = $aiRatings[$k] ?? null;
            $score = is_array($r) && is_int($r['score'] ?? null) ? max(0, min(100, $r['score'])) : null;
            $why   = is_array($r) ? mb_substr(trim((string) ($r['reason'] ?? '')), 0, 300) : '';
            if ($k === 'industry_relevance' && ! $industriesConfigured) {
                [$score, $why] = [null, 'No priority industries are configured for this brand, so this was not rated.'];
            }
            $b[$k] = ['score' => $score === null ? null : (float) $score, 'source' => 'ai_rating', 'reason' => $score === null && $why === '' ? 'Not rated.' : $why];
        }

        $weights = $this->weights();
        $sum     = 0.0;
        $known   = 0.0;
        $all     = array_sum($weights) ?: 1.0;
        foreach (self::CRITERIA as $k) {
            $b[$k]['weight'] = $weights[$k];
            if ($b[$k]['score'] !== null) {
                $sum   += $b[$k]['score'] * $weights[$k];
                $known += $weights[$k];
            }
        }
        $total      = $known > 0 ? round($sum / $known, 1) : null;
        $confidence = 100 * $known / $all;
        if (in_array($dup['verdict'], ['possible_duplicate', 'duplicate', 'previously_rejected'], true)) {
            $confidence -= 15;
        }

        return ['total' => $total, 'confidence' => round(max(0, $confidence), 1), 'breakdown' => $b];
    }
}
