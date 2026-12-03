<?php

namespace Datacrest\Automation\Modules\AutoCourse\Recommend;

use Datacrest\Automation\Modules\AutoCourse\Text\TitleText;

/**
 * Checks one AI-proposed (or admin-edited) recommendation before it is stored. AI output is untrusted text:
 * anything that looks like an answer instead of a title, a link, a price, a date, an accreditation or a
 * market-demand claim is refused with a reason.
 */
final class ItemPolicy
{
    private const BANNED = [
        'a web link'                  => '#(https?://|www\.)#i',
        'a price or fee'              => '/(\b(kes|ksh|usd|eur|gbp)\b\s*\d|[$€£]\s*\d)/i',
        'an accreditation claim'      => '/\b(accredit\w*|certified by|endorsed by|approved by|licensed by|in partnership with|official partner)\b/i',
        'a market-demand claim'       => '/\b(search volume|market demand|high demand|trending|google trends|competitors? (offer|charge))\b/i',
        'a guarantee'                 => '/\bguarantee\w*\b/i',
        'a date or venue'             => '/\b(january|february|march|april|june|july|august|september|october|november|december)\s+\d{1,2}\b|\bvenue\b/i',
    ];

    /** Claims that may appear in a title a person typed when they name the subject itself ("Transit Guarantee Systems",
     *  "Product Certification and Accreditation"): accepted there, but the course is always held for a person. */
    public const TOPIC_WORDS = ['an accreditation claim', 'a market-demand claim', 'a guarantee'];

    /** @return list<string> the kinds of banned wording found in the text, e.g. ['a guarantee'] */
    public static function hits(string $text): array
    {
        $out = [];
        foreach (self::BANNED as $what => $re) {
            if (preg_match($re, $text)) {
                $out[] = $what;
            }
        }

        return $out;
    }

    /**
     * @param array{title: string, duration: int, concept: string, reason: string, gap: string, target_audience: string, outcomes: list<string>} $item
     *
     * @return list<string> problems (empty = acceptable)
     */
    public static function problems(array $item, array $allowedDurations): array
    {
        $p     = [];
        $title = trim($item['title']);
        if ($title === '' || mb_strlen($title) > 150) {
            $p[] = 'title is empty or longer than 150 characters';
        }
        if (count(preg_split('/\s+/u', $title)) > 20 || preg_match("/^(here is|here's|here are|below|sure\\b|certainly\\b|this course|participants)/i", $title)
            || preg_match('/[.!?]\s+[A-Z]/u', $title) || TitleText::tokens($title) === []) {
            $p[] = 'title does not look like a course title';
        }
        if (! in_array((int) $item['duration'], array_map('intval', $allowedDurations), true)) {
            $p[] = 'duration must be one of ' . implode('/', $allowedDurations) . ' days';
        }
        $text = implode("\n", [$title, $item['concept'], $item['reason'], $item['gap'], $item['target_audience'], ...$item['outcomes']]);
        foreach (self::BANNED as $what => $re) {
            if (preg_match($re, $text)) {
                $p[] = "contains {$what}";
            }
        }
        if (preg_match('/<[a-z\/!][^>]*>/i', $text)) {
            $p[] = 'contains HTML';
        }

        return $p;
    }
}
