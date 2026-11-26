<?php

namespace Datacrest\Automation\Modules\AutoCourse\Content;

/**
 * A generated course, as plain text only (never HTML from the AI). It maps 1:1 onto the Word layout the sites'
 * CourseDocParser reads:
 *
 *   <title>
 *   [Introduction]                       (brand style)
 *   intro paragraph × 1–3
 *   Duration: N Days
 *   Target Audience            + bullet list
 *   <Objectives label>         + lead sentence + bullet list
 *   [Learning Outcomes         + bullet list]        (brand style)
 *   [Training Methodology      + paragraph]          (brand style)
 *   Course Modules
 *   Module 1: <title>          + bullet list of topics   …
 *
 * Fees, dates, venues, trainers, FAQs and meta tags are NOT part of it: those come from the site's own records and
 * from the existing importer (meta) and FAQ queue.
 */
final class CourseContent
{
    /**
     * @param list<string> $intro
     * @param list<string> $audience
     * @param list<string> $objectives
     * @param list<string> $outcomes
     * @param list<array{title: string, topics: list<string>}> $modules
     */
    public function __construct(
        public readonly string $title,
        public readonly int $duration,
        public readonly array $intro,
        public readonly array $audience,
        public readonly array $objectives,
        public readonly array $outcomes,
        public readonly string $methodology,
        public readonly array $modules,
    ) {
    }

    /** Builds from AI output or an admin edit. Strings are trimmed and whitespace-collapsed; nothing else is "fixed". */
    public static function fromArray(string $title, int $duration, array $a): self
    {
        $s    = static fn ($v): string => trim((string) preg_replace('/\s+/u', ' ', (string) $v));
        $list = static fn ($v): array => array_values(array_filter(array_map($s, is_array($v) ? $v : []), 'strlen'));
        $mods = [];
        foreach (is_array($a['modules'] ?? null) ? $a['modules'] : [] as $m) {
            $mods[] = ['title' => (string) preg_replace('/^module\s*\d+\s*[:.\-–]\s*/i', '', $s($m['title'] ?? '')), 'topics' => $list($m['topics'] ?? [])];
        }

        return new self($s($title), $duration, $list($a['intro'] ?? []), $list($a['target_audience'] ?? []), $list($a['objectives'] ?? []),
            $list($a['learning_outcomes'] ?? []), $s($a['methodology'] ?? ''), $mods);
    }

    /** Drops sections this brand does not publish, so unpublished text is never stored, checked or shown. */
    public function forStyle(ContentStyle $style): self
    {
        return new self($this->title, $this->duration, $this->intro, $this->audience, $this->objectives,
            $style->includeOutcomes ? $this->outcomes : [], $style->includeMethodology ? $this->methodology : '', $this->modules);
    }

    public function toArray(): array
    {
        return ['title' => $this->title, 'duration' => $this->duration, 'intro' => $this->intro, 'target_audience' => $this->audience,
            'objectives' => $this->objectives, 'learning_outcomes' => $this->outcomes, 'methodology' => $this->methodology, 'modules' => $this->modules];
    }

    public function hash(): string
    {
        return sha1(json_encode($this->toArray(), JSON_UNESCAPED_UNICODE));
    }

    /** Every human-readable string (for claim/safety scans). @return list<string> */
    public function allText(): array
    {
        $out = [$this->title, ...$this->intro, ...$this->audience, ...$this->objectives, ...$this->outcomes, $this->methodology];
        foreach ($this->modules as $m) {
            array_push($out, $m['title'], ...$m['topics']);
        }

        return array_values(array_filter($out, 'strlen'));
    }

    /**
     * The Word document's paragraphs in order (what Milestone 4 writes to .docx).
     *
     * @return list<array{text: string, list: bool, bold: bool}>
     */
    public function paragraphs(ContentStyle $style): array
    {
        $p   = [];
        $add = static function (string $text, bool $list = false, bool $bold = false) use (&$p): void {
            $p[] = ['text' => $text, 'list' => $list, 'bold' => $bold];
        };
        $add($this->title, false, true);
        if ($style->introHeading) {
            $add('Introduction', false, true);
        }
        foreach ($this->intro as $t) {
            $add($t);
        }
        $add('Duration: ' . $this->duration . ' Days', false, true);
        $add('Target Audience', false, true);
        foreach ($this->audience as $t) {
            $add($t, true);
        }
        $add($style->objectivesLabel, false, true);
        if ($style->objectivesLead !== '') {
            $add($style->objectivesLead);
        }
        foreach ($this->objectives as $t) {
            $add($t, true);
        }
        if ($style->includeOutcomes && $this->outcomes) {
            $add('Learning Outcomes', false, true);
            foreach ($this->outcomes as $t) {
                $add($t, true);
            }
        }
        if ($style->includeMethodology && $this->methodology !== '') {
            $add('Training Methodology', false, true);
            $add($this->methodology);
        }
        $add('Course Modules', false, true);
        foreach ($this->modules as $i => $m) {
            $add('Module ' . ($i + 1) . ': ' . $m['title'], false, true);
            foreach ($m['topics'] as $t) {
                $add($t, true);
            }
        }

        return $p;
    }

    /** HTML exactly as the site's parser would produce it from those paragraphs (for the review preview). */
    public function previewHtml(ContentStyle $style): string
    {
        $paras = $this->paragraphs($style);
        array_shift($paras); // title is not part of the course body
        $out    = [];
        $open   = false;
        $inBody = false;
        foreach ($paras as $p) {
            $e = htmlspecialchars($p['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($p['list']) {
                if (! $open) {
                    $out[] = '<ul>';
                    $open  = true;
                }
                $out[] = '<li>' . $e . '</li>';

                continue;
            }
            if ($open) {
                $out[] = '</ul>';
                $open  = false;
            }
            if (str_starts_with($p['text'], 'Duration: ')) {
                $out[]  = '<p><strong>Duration:</strong> ' . htmlspecialchars(substr($p['text'], 10), ENT_QUOTES) . '</p>';
                $inBody = true;
            } elseif ($p['bold'] && ($inBody || $p['text'] === 'Introduction')) {
                $out[] = '<p><strong>' . $e . '</strong></p>';
            } else {
                $out[] = '<p>' . $e . '</p>';
            }
        }
        if ($open) {
            $out[] = '</ul>';
        }

        return implode("\n", $out);
    }
}
