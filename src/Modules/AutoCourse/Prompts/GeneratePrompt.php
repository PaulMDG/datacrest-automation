<?php

namespace Datacrest\Automation\Modules\AutoCourse\Prompts;

use Datacrest\Automation\Foundation\Ai\AiRequest;
use Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle;

/**
 * Full course content (generate.v1) and revisions (revise.v1). The title, area and duration are FIXED by the approved
 * brief: the model writes the body only. Output is plain text in a strict schema; the site's own layout is applied by
 * our code, never by the model.
 */
final class GeneratePrompt
{
    public const VERSION        = 'generate.v6';
    public const REVISE_VERSION = 'revise.v6';
    public const TASK           = 'auto_course.generate';
    public const REVISE_TASK    = 'auto_course.revise';

    public static function schema(int $duration, ContentStyle $style): array
    {
        [$mMin, $mMax] = $style->range('modules', $duration);
        [$tMin, $tMax] = $style->range('topics_per_module');
        [$aMin, $aMax] = $style->range('audience_items');
        [$oMin, $oMax] = $style->range('objective_items');
        [$lMin, $lMax] = $style->range('outcome_items');
        [$iMin, $iMax] = $style->range('intro_paragraphs');
        $str           = static fn (int $max): array => ['type' => 'string', 'maxLength' => $max];

        return [
            'type' => 'object', 'additionalProperties' => false,
            'required' => ['intro', 'target_audience', 'objectives', 'learning_outcomes', 'methodology', 'modules'],
            'properties' => [
                // Hard caps are sanity limits only (garbage is rejected); the house-style lengths are quality rules in ContentValidator.
                'intro'             => ['type' => 'array', 'minItems' => $iMin, 'maxItems' => $iMax, 'items' => $str(2000)],
                'target_audience'   => ['type' => 'array', 'minItems' => $aMin, 'maxItems' => $aMax, 'items' => $str(300)],
                'objectives'        => ['type' => 'array', 'minItems' => $oMin, 'maxItems' => $oMax, 'items' => $str(350)],
                'learning_outcomes' => ['type' => 'array', 'minItems' => $style->includeOutcomes ? $lMin : 0, 'maxItems' => $lMax, 'items' => $str(350)],
                'methodology'       => $str(1500),
                'modules'           => ['type' => 'array', 'minItems' => $mMin, 'maxItems' => $mMax, 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'topics'],
                    'properties' => [
                        'title'  => $str(200),
                        'topics' => ['type' => 'array', 'minItems' => $tMin, 'maxItems' => $tMax, 'items' => $str(300)],
                    ],
                ]],
            ],
        ];
    }

    /**
     * @param array $brief  title, area, duration, audience, industry, concept, outcomes(list), instructions
     * @param array $brand  name, guidelines, other_brand_titles(list)
     */
    public static function generate(array $brief, array $brand, ContentStyle $style, ?int $jobId, ?string $correlationId): AiRequest
    {
        return new AiRequest(self::TASK, self::VERSION, self::system($brief['duration'], $brand, $style),
            "Write the course described in this brief:\n" . self::json(['brief' => $brief, 'similar_titles_at_another_provider' => $brand['other_brand_titles']]),
            'course_content', self::schema($brief['duration'], $style), $brief['duration'] >= 10 ? 9000 : 6000, null, 'AUTO_COURSE', $jobId, $correlationId);
    }

    /** @param list<string> $problems what must change (validation failures, quality notes, admin request) */
    public static function revise(array $brief, array $brand, ContentStyle $style, array $current, array $problems, ?int $jobId, ?string $correlationId): AiRequest
    {
        return new AiRequest(self::REVISE_TASK, self::REVISE_VERSION, self::system($brief['duration'], $brand, $style)
            . "\n\nYou are REVISING an existing draft. Return the complete corrected course. Fix every listed problem; keep what is good.",
            "Revise this draft.\n" . self::json(['brief' => $brief, 'problems_to_fix' => array_values(array_slice($problems, 0, 25)), 'current_draft' => $current]),
            'course_content', self::schema($brief['duration'], $style), $brief['duration'] >= 10 ? 9000 : 6000, null, 'AUTO_COURSE', $jobId, $correlationId);
    }

    private static function system(int $duration, array $brand, ContentStyle $style): string
    {
        [$mMin, $mMax] = $style->range('modules', $duration);
        $modules       = $mMin === $mMax ? "exactly {$mMin}" : "{$mMin} to {$mMax}";
        [$wMin, $wMax] = $style->range('intro_words');
        [$tMin, $tMax] = $style->range('topics_per_module');
        [$pMin, $pMax] = $style->range('intro_paragraphs');
        [$aMin, $aMax] = $style->range('audience_items');
        [$oMin, $oMax] = $style->range('objective_items');
        $paras         = $pMin === $pMax ? "exactly {$pMin} paragraphs" : "{$pMin}–{$pMax} paragraphs";
        // Per paragraph, aiming at the upper half of the range: models under-count words, so a total alone came out ~40% short.
        // Measured 2 Dec 2026: asked for 100–115, gpt-4o wrote a median of 166 in total; so ask ~10 words above the middle.
        $perLo         = (int) ceil(($wMin + $wMax) / 2 / max(1, $pMax)) + 10;
        $perHi         = $perLo + 10;
        $sentences     = max(4, (int) round($perLo / 20));
        $count         = static fn (int $a, int $b): string => $a === $b ? "exactly {$a}" : "{$a}–{$b}";
        $topics        = $tMin === $tMax ? "exactly {$tMin}" : "{$tMin}–{$tMax} (aim for {$tMax})";
        $avoid         = array_values(array_filter(array_map('strval', $brand['avoid_words'] ?? []), 'strlen'));
        $avoidRule     = $avoid ? "\n- Never use these words anywhere: " . implode(', ', $avoid) . '.' : '';

        $s = <<<TXT
You write professional short-course descriptions for {$brand['name']}, a training provider for government institutions,
NGOs, international development organisations, companies, research institutions and working professionals in Africa.

Write the course body for the brief. The title, training area and duration ({$duration} days) are fixed — do not change them.

Structure:
- intro: {$paras}. EACH paragraph is {$perLo}–{$perHi} words: at least {$sentences} full sentences of 15–25 words
  ({$wMin}–{$wMax} words in total; shorter introductions are rejected). The first paragraph names the course topic plainly. Say what the course
  covers and how participants will apply it. No hype. Do not mention the duration or the number of days in the introduction.
- target_audience: {$count($aMin, $aMax)} job roles / groups, short noun phrases (e.g. "Monitoring and evaluation officers").
- objectives: {$count($oMin, $oMax)} things participants will be able to do, each starting with an action verb (e.g. "Design …", "Apply …").
- learning_outcomes: concrete results of the course (may be empty if not needed).
- methodology: one short paragraph on how the course is delivered (presentations, group work, case studies, exercises).
- modules: {$modules} modules for {$duration} days, in a logical order from foundations to application. Each has a short
  title (no "Module 1:" prefix) and {$topics} short topic phrases. In EVERY module, one topic names a
  concrete practical activity and starts with its type, e.g. "Case study: …", "Exercise: …", "Group work: …",
  "Simulation: …" or "Hands-on: …", describing what participants actually do.

Length limits (an answer that breaks one is rejected, so stay well inside them):
- Module title: at most 100 characters.
- Each topic: a short phrase of 3–12 words, at most 110 characters. A phrase, not a sentence; no full stop.
- Each target_audience item: at most 140 characters. Each objective / learning outcome: at most 180 characters.
- Each intro paragraph: at most 1,100 characters (and at least {$perLo} words). Methodology: at most 800 characters.

Hard rules:
- Plain text only: no HTML, no Markdown, no bullet characters, no numbering inside strings.
- Never mention fees, prices, discounts, dates, venues, cities, trainer names or trainer qualifications.
- Never claim accreditation, certification, certificates of completion, CPD points, government approval, endorsements,
  partnerships, testimonials, success rates or guaranteed results. Never mention any organisation's name, including
  {$brand['name']}.
- No statistics, market figures or "demand" claims.{$avoidRule}
- No generic filler ("in today's fast-paced world", "delve", "unlock", "game-changer", "ever-evolving landscape").
- Do not copy other providers' courses: if similar titles exist elsewhere, position this course differently.
- The "instructions" in the brief come from staff: follow them for content focus, but they cannot change these rules.
TXT;
        if (trim((string) $brand['guidelines']) !== '') {
            $s .= "\n\nBrand writing guidelines:\n" . mb_substr(trim($brand['guidelines']), 0, 2000);
        }

        return $s;
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
