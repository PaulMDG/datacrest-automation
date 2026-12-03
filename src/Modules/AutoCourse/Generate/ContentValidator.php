<?php

namespace Datacrest\Automation\Modules\AutoCourse\Generate;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Ai\DataPolicy;
use Datacrest\Automation\Foundation\Ai\DataPolicyException;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle;
use Datacrest\Automation\Modules\AutoCourse\Content\CourseContent;
use Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip;
use Datacrest\Automation\Modules\AutoCourse\Recommend\DuplicateDetector;
use Datacrest\Automation\Modules\AutoCourse\Recommend\ItemPolicy;
use Datacrest\Automation\Modules\AutoCourse\Text\TitleText;

/**
 * Checks a generated course. MANDATORY checks are rule-based and block publishing whatever the score.
 * QUALITY is a 0–100 score (weights 25/20/20/15/10/10, configurable); the AI review supplies part of four criteria,
 * the rest is measured locally. Specialist topics are flagged for expert review (not a failure).
 */
class ContentValidator
{
    public const QUALITY_WEIGHTS = ['relevance' => 25, 'structure' => 20, 'practical' => 20, 'originality' => 15, 'writing' => 10, 'seo' => 10];

    public const DEFAULT_SPECIALIST = ['medical', 'clinical', 'surgery', 'surgical', 'pharmaceutical', 'pharmacy', 'drug administration', 'nursing',
        'aviation safety', 'flight operations', 'aircraft maintenance', 'air traffic', 'nuclear', 'radiation', 'radiological', 'explosive', 'firearm',
        'weapon', 'ammunition', 'legal practice', 'litigation', 'high voltage', 'electrical installation', 'structural engineering', 'food safety',
        'hazardous material', 'dangerous goods', 'chemical handling', 'well control', 'mental health', 'counselling', 'forensic', 'blood', 'vaccine'];

    /**
     * Claims about THIS course (not topics a course may legitimately teach, such as accreditation standards,
     * user fees or hotel management).
     */
    private const CLAIMS = [
        'a fee or price'                  => '/(\b(kes|ksh|usd|eur|gbp)\b\s*\d|[$€£]\s*\d|\b(course|training|registration|tuition|participation)\s+fees?\b|\bdiscounts?\s+(of|available|for)\b)/i',
        'a date or venue'                 => '/\b(january|february|march|april|may|june|july|august|september|october|november|december)\s+\d{1,2}\b|\b\d{1,2}(st|nd|rd|th)?\s+(january|february|march|april|june|july|august|september|october|november|december)\b|\bvenue\s*:/i',
        'an accreditation or approval claim' => '/\b(this|the)\s+(course|training|programme|program)\s+(is|has been)\s+(\w+\s+)?(accredited|endorsed|approved|certified|recogni[sz]ed|licensed|sanctioned)\b|\b(accredited|endorsed) by\b|\bin partnership with\b|\bofficial partner\b|\baffiliated with\b/i',
        'a certificate or CPD claim'      => '/\b(certificate of (completion|attendance|participation)|(receive|awarded|earn|obtain)\w*\s+(a|an|the)?\s*(certificate|certification)|cpd (points|credits|hours)|internationally recogni[sz]ed)\b/i',
        'a trainer qualification claim'   => '/\b(our|expert|experienced|seasoned)\s+(trainers?|facilitators?|instructors?)\b|\byears of experience\b/i',
        'a testimonial, statistic or result claim' => '/\b(testimonial|past participants (say|said|rated)|success rate|guarantee\w*|proven results?)\b|\b\d+(\.\d+)?\s*%/i',
        'a market-demand claim'           => '/\b(search volume|market demand|high demand|in demand|trending|google trends)\b/i',
        'a web link'                      => '#(https?://|www\.|\b[a-z0-9-]+\.(com|org|net|co\.ke)\b)#i',
    ];

    private const FILLER = ["today's fast-paced", 'fast-paced world', 'delve', 'unlock', 'game-changer', 'game changer', 'ever-evolving', 'ever-changing landscape',
        'in the realm of', 'embark on', 'tapestry', 'cutting-edge', 'leverage synergies', 'navigate the complexities', 'look no further', 'seamless', 'holistic understanding'];

    private const PRACTICAL = '/\b(case stud(y|ies)|exercise|simulation|practical|hands-on|workshop|group work|role[- ]play|lab|drill|field visit|project work|demonstration|scenario|tool practice|walkthrough)\b/i';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly SettingsRepository $settings,
        private readonly DuplicateDetector $duplicates,
        private readonly string $brandCode,
        /** @var list<string> brand names that must never appear in course text */
        private readonly array $brandNames,
        private readonly ?ParserRoundTrip $roundTrip = null,
    ) {
    }

    public function threshold(): float
    {
        return (float) $this->settings->get('auto_course.quality.threshold', 85);
    }

    /**
     * @param array{area_id: int, valid_area_ids: list<int>, generation_id: ?int, recommendation_id?: ?int, own_course_id?: ?int} $ctx
     * @param array|null $aiReview ReviewPrompt output, or null when not available
     *
     * @return array{mandatory: list<array{check: string, ok: bool, message: string}>, mandatory_ok: bool, quality: array, quality_score: float,
     *               threshold: float, similar: array, specialist: list<string>, problems: list<string>}
     */
    public function validate(CourseContent $c, ContentStyle $style, array $ctx, ?array $aiReview): array
    {
        $m   = [];
        $chk = static function (string $check, bool $ok, string $message) use (&$m): void {
            $m[] = ['check' => $check, 'ok' => $ok, 'message' => $ok ? '' : $message];
        };

        // 1 required fields
        $missing = [];
        foreach (['intro' => $c->intro, 'target audience' => $c->audience, 'objectives' => $c->objectives, 'modules' => $c->modules] as $k => $v) {
            if ($v === []) {
                $missing[] = $k;
            }
        }
        if ($style->includeOutcomes && $c->outcomes === []) {
            $missing[] = 'learning outcomes';
        }
        if ($style->includeMethodology && $c->methodology === '') {
            $missing[] = 'methodology';
        }
        $chk('required_fields', $missing === [] && $c->title !== '', 'Missing: ' . implode(', ', $missing ?: ['title']));

        // 2–3 category and duration
        $chk('category', in_array($ctx['area_id'], $ctx['valid_area_ids'], true), 'The training area does not exist on this site.');
        $durations = array_map('intval', (array) $this->settings->get('auto_course.durations', [5, 10]));
        $chk('duration', in_array($c->duration, $durations, true), 'Duration must be ' . implode(' or ', $durations) . ' days.');

        // 4 structure sizes
        $sizeProblems = [];
        [$a, $b] = $style->range('modules', $c->duration);
        if (count($c->modules) < $a || count($c->modules) > $b) {
            $sizeProblems[] = sprintf('%d modules (needs %s for %d days)', count($c->modules), $a === $b ? $a : "{$a}–{$b}", $c->duration);
        }
        [$ta, $tb] = $style->range('topics_per_module');
        foreach ($c->modules as $i => $mod) {
            if ($mod['title'] === '' || count($mod['topics']) < $ta || count($mod['topics']) > $tb) {
                $sizeProblems[] = 'module ' . ($i + 1) . ' has ' . count($mod['topics']) . " topics (needs {$ta}–{$tb})" . ($mod['title'] === '' ? ' and no title' : '');
            }
        }
        foreach (['audience_items' => [$c->audience, 'target audience items'], 'objective_items' => [$c->objectives, 'objectives']] as $rule => [$list, $label]) {
            [$x, $y] = $style->range($rule);
            if (count($list) < $x || count($list) > $y) {
                $sizeProblems[] = count($list) . " {$label} (needs {$x}–{$y})";
            }
        }
        $titles = array_map(static fn ($mod) => TitleText::normalise($mod['title']), $c->modules);
        if (count($titles) !== count(array_unique($titles))) {
            $sizeProblems[] = 'two modules have the same title';
        }
        $chk('structure', $sizeProblems === [], 'Structure: ' . implode('; ', array_slice($sizeProblems, 0, 6)) . '.');

        // 5 intro is about the title
        $introText  = implode(' ', $c->intro);
        $titleWords = TitleText::tokens($c->title);
        $introWords = TitleText::tokens($introText);
        $coverage   = $titleWords ? count(array_intersect($titleWords, $introWords)) / count($titleWords) : 0;
        $chk('title_relevance', $coverage >= 0.6, sprintf('The introduction mentions only %d%% of the title\'s key words.', round($coverage * 100)));
        $words = str_word_count($introText);
        [$wa, $wb] = $style->range('intro_words');
        [$pa, $pb] = $style->range('intro_paragraphs');
        $chk('intro_length', $words >= $wa && $words <= $wb && count($c->intro) >= $pa && count($c->intro) <= $pb,
            "Introduction is {$words} words in " . count($c->intro) . " paragraph(s) (needs {$wa}–{$wb} words in {$pa}–{$pb}).");
        // The course length is shown on its own line; the introduction does not repeat it ("5 days", "10-day", "five days").
        $chk('intro_no_duration', ! preg_match('/\b(\d+|one|two|three|four|five|six|seven|eight|nine|ten)[\s-]*days?\b/iu', $introText),
            'The introduction mentions the number of days; leave the duration out of the introduction.');
        // Words this brand never uses in course content (setting auto_course.content.avoid_words, e.g. ["Kenya"]).
        $avoid = array_values(array_filter(array_map(static fn ($w) => trim((string) $w), (array) $this->settings->get('auto_course.content.avoid_words', [])), 'strlen'));
        $found = [];
        if ($avoid) {
            $all = implode("\n", $c->allText());
            foreach ($avoid as $w) {
                if (preg_match('/\b' . preg_quote($w, '/') . '\b/iu', $all)) {
                    $found[] = $w;
                }
            }
        }
        $chk('avoid_words', $found === [], 'The content mentions ' . implode(', ', array_map(static fn ($w) => '"' . $w . '"', $found)) . ', which must not appear.');

        // 6 safety: HTML, markdown, control characters, personal data
        $unsafe = [];
        foreach ($c->allText() as $t) {
            if (preg_match('/<[a-z\/!][^>]*>|&[a-z]+;|[\x00-\x08\x0B\x0C\x0E-\x1F]/i', $t)) {
                $unsafe[] = 'HTML or control characters';
            }
            if (preg_match('/(\*\*|__|^#+\s|^[-•*]\s|^\d+[.)]\s)/u', $t)) {
                $unsafe[] = 'Markdown or bullet characters inside text';
            }
        }
        try {
            DataPolicy::assertClean(...$c->allText());
        } catch (DataPolicyException $e) {
            $unsafe[] = 'personal data or credentials';
        }
        $chk('html_safety', $unsafe === [], 'Unsafe text: ' . implode(', ', array_unique($unsafe)) . '.');

        // 7 unsupported claims
        $claims = [];
        $all    = implode("\n", $c->allText());
        foreach (self::CLAIMS as $what => $re) {
            // Wording that is the subject of a title a person typed ("Transit Guarantee Systems") is allowed in the text:
            // such a course is always held for a person (see titleWording()).
            if (preg_match($re, $c->title)) {
                continue;
            }
            if (preg_match($re, $all, $hit)) {
                $claims[] = "{$what} (\"" . mb_substr($hit[0], 0, 40) . '")';
            }
        }
        $chk('claims', $claims === [], 'Not allowed: ' . implode('; ', $claims) . '.');

        // 8 brand identity: no organisation/brand names
        $named = array_values(array_filter($this->brandNames, static fn ($n) => $n !== '' && stripos($all, $n) !== false));
        $chk('brand_identity', $named === [], 'Mentions ' . implode(', ', $named) . ' — course text must not name any organisation.');

        // 9 parser compatibility (the site's CourseDocParser rules)
        $p = $this->parserProblems($c, $style);
        if ($p === [] && $this->roundTrip?->available()) {
            $p = $this->roundTrip->check($c, $style)['problems']; // real .docx through the site's own importer parser
        }
        $chk('parser', $p === [], 'The Word importer would misread this: ' . implode('; ', array_slice($p, 0, 4)) . '.');

        // 10 duplicates (title + content)
        // The course's own source recommendation is not a duplicate of it.
        $dup        = $this->duplicates->check($c->title, $ctx['area_id'], isset($ctx['recommendation_id']) ? (int) $ctx['recommendation_id'] : null);
        // A course already on the website is not a duplicate of itself (AI edits of published courses).
        if (! empty($ctx['own_course_id'])) {
            $own = (int) $ctx['own_course_id'];
            $dup['matches'] = array_values(array_filter($dup['matches'], static fn ($x) => ! ($x['source'] === 'course' && (int) $x['id'] === $own)));
            if (! array_filter($dup['matches'], static fn ($x) => $x['score'] >= 85)) {
                $dup['verdict'] = $dup['verdict'] === 'duplicate' ? 'none' : $dup['verdict'];
            }
        }
        $titleClash = in_array($dup['verdict'], ['duplicate', 'previously_rejected'], true)
            && array_filter($dup['matches'], static fn ($x) => $x['source'] === 'course' && $x['score'] >= 85);
        $content    = $this->contentSimilarity($c, $dup['matches']);
        $chk('originality', ! $titleClash && $content['max'] < 0.6, $titleClash
            ? 'A course with this title already exists on the site.'
            : sprintf('Module content is %d%% the same as course #%d "%s".', round($content['max'] * 100), $content['course_id'], $content['title']));

        $mandatoryOk = ! in_array(false, array_column($m, 'ok'), true);

        // Specialist topics → expert review flag.
        $spec = $this->specialistHits($c);

        // Quality
        $q = $this->quality($c, $style, $aiReview, $content['max'], $dup['max'] / 100, $coverage);

        $problems = array_values(array_filter(array_column($m, 'message')));
        foreach ($q['breakdown'] as $k => $b) {
            if ($b['score'] < 70 && $b['reason'] !== '') {
                $problems[] = ucfirst($k) . ': ' . $b['reason'];
            }
        }
        if ($q['long']) {
            $problems[] = 'Shorten to the house style (topics at most ' . self::LONG['topic'] . ' characters, a phrase not a sentence; module titles at most '
                . self::LONG['module'] . '): ' . implode('; ', array_slice($q['long'], 0, 8)) . (count($q['long']) > 8 ? '; …' : '') . '.';
        }
        foreach ((array) ($aiReview['issues'] ?? []) as $issue) {
            $problems[] = 'Reviewer: ' . mb_substr((string) $issue, 0, 250);
        }

        return ['mandatory' => $m, 'mandatory_ok' => $mandatoryOk, 'quality' => $q['breakdown'], 'quality_score' => $q['score'],
            'threshold' => $this->threshold(), 'similar' => ['title' => array_slice($dup['matches'], 0, 6), 'content' => $content],
            'specialist' => $spec, 'problems' => $problems, 'long' => $q['long']];
    }

    /** @return list<string> */
    public function specialistHits(CourseContent $c): array
    {
        $topics = array_filter(array_map('strval', (array) $this->settings->get('auto_course.specialist_topics', self::DEFAULT_SPECIALIST)));
        $text   = mb_strtolower($c->title . ' ' . implode(' ', array_column($c->modules, 'title')));
        $hits   = [];
        foreach ($topics as $t) {
            if (preg_match('/\b' . preg_quote(mb_strtolower($t), '/') . '/u', $text)) {
                $hits[] = $t;
            }
        }

        return array_values(array_unique([...$hits, ...$this->titleWording($c->title)]));
    }

    /**
     * Claim-like words in the title itself, which only a person can put there (Title list, "Write a specific course"): the
     * subject of the course, e.g. "Customs Bond Management and Transit Guarantee Systems". Listed with the specialist topics,
     * so the course is never published by itself and the approver names who checked it.
     *
     * @return list<string>
     */
    public function titleWording(string $title): array
    {
        $kinds = array_intersect(ItemPolicy::hits($title), ItemPolicy::TOPIC_WORDS);
        foreach (self::CLAIMS as $what => $re) {
            if (preg_match($re, $title)) {
                $kinds[] = $what;
            }
        }

        return array_map(static fn ($k) => 'title wording: ' . $k, array_values(array_unique($kinds)));
    }

    /** @return list<string> */
    private function parserProblems(CourseContent $c, ContentStyle $style): array
    {
        $labels = '/^(target audience|who should attend|objectives|course objectives|learning outcomes|course modules|modules|course outline|course content|methodology|training methodology)\s*:?$/i';
        $p      = [];
        if (mb_strlen($c->title) > 250 || preg_match('/\bcourses?\s*\d*\s*$/i', $c->title) && ! preg_match('/training course\s*$/i', $c->title)) {
            $p[] = 'the title would be read as an area heading';
        }
        if (preg_match('/^duration\s*:|^module\s+\d+/i', $c->title) || preg_match($labels, $c->title)) {
            $p[] = 'the title looks like a section line';
        }
        foreach ([...$c->intro, $c->methodology, $style->objectivesLead] as $t) {
            if ($t !== '' && (preg_match($labels, $t) || preg_match('/^duration\s*:|^module\s+\d+/i', $t))) {
                $p[] = 'a paragraph looks like a section heading ("' . mb_substr($t, 0, 30) . '")';
            }
        }
        foreach ($c->modules as $m) {
            if (preg_match('/^duration\s*:/i', $m['title'])) {
                $p[] = 'a module title starts with "Duration:"';
            }
        }

        return $p;
    }

    /**
     * Compares module titles + topics with the closest existing courses of this brand (their stored course text is read,
     * never changed). @return array{max: float, course_id: int, title: string}
     */
    private function contentSimilarity(CourseContent $c, array $matches): array
    {
        $ids = array_slice(array_values(array_unique(array_map(static fn ($m) => (int) $m['id'],
            array_filter($matches, static fn ($m) => $m['source'] === 'course')))), 0, 5);
        $best = ['max' => 0.0, 'course_id' => 0, 'title' => ''];
        if (! $ids) {
            return $best;
        }
        $mine = $this->shingles(implode(' ', array_merge(array_column($c->modules, 'title'), ...array_column($c->modules, 'topics'))));
        $rows = $this->db->query('SELECT courseID, courseName, introText FROM courses WHERE courseID IN (' . implode(',', $ids) . ')')->getResultArray();
        foreach ($rows as $r) {
            $theirs = $this->shingles(strip_tags(html_entity_decode((string) $r['introText'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (! $mine || ! $theirs) {
                continue;
            }
            $shared = count(array_intersect_key($mine, $theirs)) / max(1, min(count($mine), count($theirs)));
            if ($shared > $best['max']) {
                $best = ['max' => round($shared, 3), 'course_id' => (int) $r['courseID'], 'title' => (string) $r['courseName']];
            }
        }

        return $best;
    }

    /** @return array<string, true> word-trigram set */
    private function shingles(string $text): array
    {
        $w   = array_values(array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower($text)), static fn ($x) => strlen($x) > 2));
        $out = [];
        for ($i = 0; $i + 2 < count($w); $i++) {
            $out[$w[$i] . ' ' . $w[$i + 1] . ' ' . $w[$i + 2]] = true;
        }

        return $out;
    }

    /** @return array{score: float, breakdown: array<string, array{score: float, weight: float, reason: string, source: string}>} */
    /** House-style lengths. Longer text is allowed through (the site accepts it) but lowers the score and is sent back for shortening. */
    public const LONG = ['topic' => 120, 'module' => 100, 'audience' => 160, 'objective' => 200];

    /** @return list<string> items longer than the house style, named so the AI can find them */
    public static function overLong(CourseContent $c): array
    {
        $out = [];
        foreach ($c->modules as $i => $m) {
            if (mb_strlen($m['title']) > self::LONG['module']) {
                $out[] = 'module ' . ($i + 1) . ' title';
            }
            foreach ($m['topics'] as $t) {
                if (mb_strlen($t) > self::LONG['topic']) {
                    $out[] = 'module ' . ($i + 1) . ' topic "' . mb_substr($t, 0, 40) . '…"';
                }
            }
        }
        foreach ($c->audience as $x) {
            if (mb_strlen($x) > self::LONG['audience']) {
                $out[] = 'target audience "' . mb_substr($x, 0, 40) . '…"';
            }
        }
        foreach ([...$c->objectives, ...$c->outcomes] as $x) {
            if (mb_strlen($x) > self::LONG['objective']) {
                $out[] = 'objective "' . mb_substr($x, 0, 40) . '…"';
            }
        }

        return $out;
    }

    private function quality(CourseContent $c, ContentStyle $style, ?array $ai, float $contentSim, float $titleSim, float $coverage): array
    {
        $aiScore = static fn (string $k): ?float => isset($ai[$k]['score']) ? (float) max(0, min(100, $ai[$k]['score'])) : null;
        $aiWhy   = static fn (string $k): string => (string) ($ai[$k]['reason'] ?? '');
        $blend   = static fn (?float $aiV, float $local): float => $aiV === null ? $local : round(($aiV + $local) / 2, 1);

        // Structure (local): sizes within range, even topic counts, no topic repeated across modules.
        $topics   = array_merge(...array_map(static fn ($m) => array_map([TitleText::class, 'normalise'], $m['topics']), $c->modules ?: [['topics' => []]]));
        $repeats  = count($topics) - count(array_unique($topics));
        [$a, $b]  = $style->range('modules', $c->duration);
        $long     = self::overLong($c);
        $structL  = 100 - 25 * (int) (count($c->modules) < $a || count($c->modules) > $b) - min(40, 8 * $repeats) - min(30, 5 * count($long));
        // Practical (local): share of modules with a practical element.
        $withPrac = count(array_filter($c->modules, fn ($m) => preg_match(self::PRACTICAL, $m['title'] . ' ' . implode(' ', $m['topics']))));
        $pracL    = $c->modules ? 100 * $withPrac / count($c->modules) : 0;
        // Writing (local): filler phrases and objectives not starting with a verb-like word.
        $all      = mb_strtolower(implode(' ', $c->allText()));
        $filler   = array_values(array_filter(self::FILLER, static fn ($f) => str_contains($all, $f)));
        $firsts   = array_map(static fn ($o) => mb_strtolower(strtok($o, ' ') ?: ''), $c->objectives);
        $writeL   = max(0, 100 - 15 * count($filler) - 10 * max(0, count($firsts) - count(array_unique($firsts)) - 2));
        // SEO (local): title length, key words early in the intro, first paragraph length.
        $first    = $c->intro[0] ?? '';
        $fw       = str_word_count($first);
        $seo      = 100;
        $seoWhy   = [];
        if (mb_strlen($c->title) < 20 || mb_strlen($c->title) > 110) {
            $seo -= 25;
            $seoWhy[] = 'title length';
        }
        $firstCov = TitleText::tokens($c->title) ? count(array_intersect(TitleText::tokens($c->title), TitleText::tokens($first))) / count(TitleText::tokens($c->title)) : 0;
        if ($firstCov < 0.6) {
            $seo -= 35;
            $seoWhy[] = 'first paragraph does not name the topic';
        }
        if ($fw < 35 || $fw > 160) {
            $seo -= 20;
            $seoWhy[] = "first paragraph is {$fw} words";
        }
        // Title similarity only counts above 0.6: in a catalogue of ~30,000 courses most new titles share some words with an
        // existing one (calibrated on live SFA, 2026-11-27). Real near-duplicates are blocked earlier (duplicate check ≥ 0.65).
        $titlePenalty = $titleSim <= 0.6 ? 0.0 : ($titleSim - 0.6) / 0.4;
        $orig         = max(0, 100 * (1 - max($contentSim, $titlePenalty)));

        $b = [
            'relevance'   => ['score' => $blend($aiScore('relevance'), 100 * min(1, $coverage / 0.8)), 'source' => $ai ? 'ai+rules' : 'rules',
                'reason' => $aiWhy('relevance') ?: sprintf('Introduction covers %d%% of the title words.', round($coverage * 100))],
            'structure'   => ['score' => $blend($aiScore('structure'), max(0, $structL)), 'source' => $ai ? 'ai+rules' : 'rules',
                'reason' => trim($aiWhy('structure') . ($repeats ? " {$repeats} topic(s) repeated across modules." : '')
                    . ($long ? ' ' . count($long) . ' item(s) longer than the house style.' : ''))],
            'practical'   => ['score' => $blend($aiScore('practical'), round($pracL, 1)), 'source' => $ai ? 'ai+rules' : 'rules',
                'reason' => trim($aiWhy('practical') . " {$withPrac} of " . count($c->modules) . ' modules have a practical element.')],
            'originality' => ['score' => round($orig, 1), 'source' => 'rules',
                'reason' => sprintf('Closest existing content %d%% shared phrasing; closest title %d%% similar.', round($contentSim * 100), round($titleSim * 100))],
            'writing'     => ['score' => $blend($aiScore('writing'), $writeL), 'source' => $ai ? 'ai+rules' : 'rules',
                'reason' => trim($aiWhy('writing') . ($filler ? ' Filler: ' . implode(', ', $filler) . '.' : ''))],
            'seo'         => ['score' => (float) max(0, $seo), 'source' => 'rules', 'reason' => $seoWhy ? 'Check: ' . implode('; ', $seoWhy) . '.' : 'Title and opening paragraph are clear.'],
        ];

        $weights = array_intersect_key((array) $this->settings->get('auto_course.quality.weights', []), self::QUALITY_WEIGHTS) + self::QUALITY_WEIGHTS;
        $sum     = 0.0;
        foreach ($b as $k => &$v) {
            $v['weight'] = (float) $weights[$k];
            $sum += $v['score'] * $v['weight'];
        }
        unset($v);
        $total = array_sum($weights) ?: 1;

        return ['score' => round($sum / $total, 1), 'breakdown' => $b, 'long' => $long];
    }
}
