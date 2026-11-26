<?php

namespace Datacrest\Automation\Tests\Support;

/** Builds AI-style course content that passes every rule (tests then break one thing at a time). */
final class ContentFactory
{
    public static function valid(string $title, int $duration = 5, array $over = []): array
    {
        $topic   = preg_replace('/\s*training course$/i', '', $title);
        $modules = [];
        $names   = ['Foundations and key concepts', 'Frameworks and standards', 'Planning and design', 'Data collection methods', 'Analysis techniques',
            'Tools and software practice', 'Reporting and communication', 'Quality assurance', 'Stakeholder engagement', 'Institutional integration',
            'Risk management', 'Governance arrangements', 'Financing approaches', 'Digital innovation', 'Performance measurement', 'Sustainability planning',
            'Change management', 'Action planning'];
        $n = $duration >= 10 ? 18 : 10;
        for ($i = 0; $i < $n; $i++) {
            $modules[] = ['title' => $names[$i] . ' for ' . strtolower($topic), 'topics' => [
                "Core principles of {$names[$i]} in practice " . ($i + 1),
                "Methods and approaches for unit " . ($i + 1),
                "Common challenges and solutions in area " . ($i + 1),
                "Practical exercise on applying lesson " . ($i + 1),
                "Case study and group discussion number " . ($i + 1),
            ]];
        }

        return $over + [
            'intro' => [
                "The {$title} equips participants with practical skills in " . strtolower($topic) . " for programmes delivered by public institutions, NGOs and development partners. "
                . 'It explains the principles, frameworks and methods that professionals use to plan, implement and improve their work, with attention to evidence, accountability and learning.',
                'Participants work through realistic exercises, case studies and group tasks drawn from African programme settings. They practise using common tools, '
                . 'interpret results with colleagues, and prepare an action plan that they can apply in their own organisation immediately after the course, supported by templates and checklists.',
            ],
            'target_audience'   => ['Programme managers', 'Monitoring and evaluation officers', 'Project officers', 'Planning officers', 'Data analysts', 'Policy analysts', 'Consultants', 'Researchers'],
            'objectives'        => ['Explain the core concepts', 'Design a practical framework', 'Apply suitable methods', 'Analyse programme data', 'Interpret results',
                'Communicate findings', 'Strengthen quality assurance', 'Develop an action plan', 'Engage stakeholders', 'Integrate lessons into practice'],
            'learning_outcomes' => [],
            'methodology'       => 'Presentations, group discussions, case studies and hands-on exercises.',
            'modules'           => $modules,
        ];
    }

    public static function review(int $score = 92): array
    {
        $r = static fn () => ['score' => $score, 'reason' => 'Fine.'];

        return ['relevance' => $r(), 'structure' => $r(), 'practical' => $r(), 'writing' => $r(), 'issues' => []];
    }
}
