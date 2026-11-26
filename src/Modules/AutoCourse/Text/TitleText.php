<?php

namespace Datacrest\Automation\Modules\AutoCourse\Text;

/**
 * Title handling shared by the catalogue index, duplicate checks and recommendations.
 * normalise() and slug() are byte-for-byte the same rules as the sites' CourseImporter, so "exact duplicate" here
 * means exactly what the importer's own duplicate check means.
 */
final class TitleText
{
    private const STOP = [
        'a', 'an', 'and', 'the', 'of', 'for', 'in', 'on', 'to', 'with', 'at', 'by', 'from', 'into', 'using', 'via',
        'its', 'their', 'your', 'our', 'as', 'or', 'vs', 'versus', 'through', 'within', 'across', 'towards',
        'training', 'course', 'courses', 'workshop', 'seminar', 'programme', 'program', 'masterclass',
    ];

    public const LEVELS = ['beginner', 'intermediate', 'advanced', 'unspecified'];

    /** Same as CourseImporter::normalise(). */
    public static function normalise(string $title): string
    {
        $t = mb_strtolower(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $t = preg_replace('/\b(training course|course|training|workshop|seminar|programme|program)\b/u', ' ', $t);
        $t = str_replace('&', ' and ', $t);

        return (string) preg_replace('/[^a-z0-9]+/', '', $t);
    }

    /** Same as CourseImporter::slug(). */
    public static function slug(string $title): string
    {
        return trim((string) preg_replace('/-+/', '-', strtolower((string) preg_replace('/[^A-Za-z0-9-]+/', '-', $title))), '-');
    }

    /**
     * Meaningful words, lightly stemmed, unique, sorted. "Health Data Analysis" and "Data Analysis for Health"
     * give the same set.
     *
     * @return list<string>
     */
    public static function tokens(string $title): array
    {
        $t = mb_strtolower(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $t = str_replace('&', ' and ', str_replace('m&e', ' monitoring evaluation ', $t));
        $out = [];
        foreach (preg_split('/[^a-z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (in_array($w, self::STOP, true)) {
                continue;
            }
            $out[self::stem($w)] = true;
        }
        $words = array_keys($out);
        sort($words, SORT_STRING);

        return array_map('strval', $words);
    }

    public static function stem(string $w): string
    {
        $n = strlen($w);
        if ($n > 5 && str_ends_with($w, 'yses')) {
            return substr($w, 0, -4) . 'ysis'; // analyses → analysis
        }
        if ($n > 4 && str_ends_with($w, 'ies')) {
            return substr($w, 0, -3) . 'y';
        }
        if ($n > 4 && preg_match('/(ss|us|is|sis)$/', $w)) {
            return $w; // business, systems analysis, status …
        }
        if ($n > 4 && preg_match('/(ches|shes|xes|sses)$/', $w)) {
            return substr($w, 0, -2);
        }
        if ($n > 3 && str_ends_with($w, 's')) {
            return substr($w, 0, -1);
        }

        return $w;
    }

    /** Same set of words → same fingerprint (word order and filler words ignored). */
    public static function fingerprint(string $title): string
    {
        return sha1(implode(' ', self::tokens($title)));
    }

    /** Tokens encoded for an InnoDB FULLTEXT index: prefix "x" so 2-letter words (ai, hr, it) are indexed and no word hits MySQL's stopword list. */
    public static function ftTokens(array $tokens): string
    {
        return implode(' ', array_map(static fn (string $t): string => 'x' . $t, $tokens));
    }

    /** Level cue from the title wording only (no guessing beyond the words used). */
    public static function level(string $title): string
    {
        $t = mb_strtolower($title);

        return match (true) {
            (bool) preg_match('/\b(advanced|expert|mastery|master|strategic|executive|senior)\b/', $t)                   => 'advanced',
            (bool) preg_match('/\b(intermediate|practitioner|applied)\b/', $t)                                         => 'intermediate',
            (bool) preg_match('/\b(introduction|introductory|intro|fundamentals?|basics?|beginners?|foundations?|essentials)\b/', $t) => 'beginner',
            default                                                                                                    => 'unspecified',
        };
    }

    /** Jaccard similarity of two token lists (0–1). */
    public static function jaccard(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $a = array_flip($a);
        $b = array_flip($b);
        $i = count(array_intersect_key($a, $b));

        return $i / (count($a) + count($b) - $i);
    }

    /** Character similarity of normalised titles (0–1), catches spelling variants token matching misses. */
    public static function charSimilarity(string $normA, string $normB): float
    {
        if ($normA === '' || $normB === '') {
            return 0.0;
        }
        similar_text($normA, $normB, $pct);

        return $pct / 100;
    }
}
