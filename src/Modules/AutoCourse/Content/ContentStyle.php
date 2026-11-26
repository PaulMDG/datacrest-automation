<?php

namespace Datacrest\Automation\Modules\AutoCourse\Content;

use Datacrest\Automation\Foundation\Settings\SettingsRepository;

/**
 * Brand house style for the document layout and size rules (setting auto_course.content.style).
 * Defaults follow what recent courses on both sites look like: 5-day = 10 modules, 10-day = 18 modules,
 * about 5 topics each, "Objectives" (SFA) / "Course Objectives" (DA) with a "By the end…" lead line.
 */
final class ContentStyle
{
    public const DEFAULT = [
        'intro_heading'       => true,
        'objectives_label'    => 'Objectives',
        'objectives_lead'     => 'By the end of this training course, participants will be able to:',
        'include_outcomes'    => false,
        'include_methodology' => false,
        'modules'             => ['5' => [10, 10], '10' => [18, 18]],
        'topics_per_module'   => [4, 6],
        'audience_items'      => [6, 12],
        'objective_items'     => [8, 12],
        'outcome_items'       => [4, 8],
        'intro_paragraphs'    => [2, 3],
        'intro_words'         => [90, 320],
    ];

    private function __construct(
        public readonly bool $introHeading,
        public readonly string $objectivesLabel,
        public readonly string $objectivesLead,
        public readonly bool $includeOutcomes,
        public readonly bool $includeMethodology,
        private readonly array $rules,
    ) {
    }

    public static function fromSettings(SettingsRepository $s): self
    {
        return self::fromArray((array) $s->get('auto_course.content.style', []));
    }

    public static function fromArray(array $a): self
    {
        $r     = array_replace(self::DEFAULT, array_intersect_key($a, self::DEFAULT));
        $label = in_array($r['objectives_label'], ['Objectives', 'Course Objectives', 'Learning Outcomes'], true) ? $r['objectives_label'] : 'Objectives';
        $lead  = trim((string) $r['objectives_lead']);
        // The lead line must not look like a section label to the parser.
        if (preg_match('/^(target audience|objectives|course objectives|learning outcomes|course modules|modules|methodology|training methodology|duration\s*:|module\s+\d+)/i', $lead)) {
            $lead = self::DEFAULT['objectives_lead'];
        }

        return new self((bool) $r['intro_heading'], $label, mb_substr($lead, 0, 200), (bool) $r['include_outcomes'], (bool) $r['include_methodology'], $r);
    }

    /** @return array{0: int, 1: int} */
    public function range(string $rule, ?int $duration = null): array
    {
        $v = $rule === 'modules' ? ($this->rules['modules'][(string) $duration] ?? [5, 20]) : $this->rules[$rule];

        return [(int) $v[0], (int) $v[1]];
    }
}
