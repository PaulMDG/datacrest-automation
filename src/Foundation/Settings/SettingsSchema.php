<?php

namespace Datacrest\Automation\Foundation\Settings;

use InvalidArgumentException;

/**
 * The settings an administrator may change on the Settings page, with their type and limits.
 * Anything not listed here (publishing destinations, keys, the brand) is trusted configuration in .env and is
 * shown read-only. Every value is validated here before it is saved; nothing is passed through unchecked.
 */
final class SettingsSchema
{
    public const AI_TASKS = ['default', 'auto_course.recommend', 'auto_course.generate', 'auto_course.revise', 'auto_course.review'];

    /** key => [group, label, type, options]. Types: bool, int, float, enum, lines, emails, text, models, prices, weights, ids, style. */
    public const FIELDS = [
        'auto_course.publishing_mode'               => ['Publishing', 'Publishing mode', 'enum', ['values' => ['review' => 'Review (staff approve every course)', 'controlled_auto' => 'Controlled automatic (passing courses approve themselves)', 'manual' => 'Manual (staff upload the Word file)']]],
        'auto_course.publishing.enabled'            => ['Publishing', 'Send approved courses to the website', 'bool', []],
        'auto_course.publishing.auto_send'          => ['Publishing', 'Review mode: send as soon as content is approved', 'bool', []],
        'auto_course.publishing.as_is'              => ['Publishing', 'Publish as generated: no AI revisions and no review — every course that passes the safety checks is approved and sent (house-style lengths/counts and the quality score do not hold it; specialist topics and safety failures still wait for a person)', 'bool', []],
        'auto_course.publishing.stall_minutes'      => ['Publishing', 'Alert when the importer has not listed an upload after (minutes)', 'int', ['min' => 15, 'max' => 1440]],
        'auto_course.publishing.min_dates'          => ['Publishing', 'Upcoming dates required for "Published"', 'int', ['min' => 1, 'max' => 100]],
        'auto_course.publishing.verify_page'        => ['Publishing', 'Load the public course page during checks', 'bool', []],
        'auto_course.scheduled_recommendations'     => ['Recommendations', 'Scheduled recommendations', 'bool', []],
        'auto_course.schedule.every_days'           => ['Recommendations', 'Scheduled recommendations every (days)', 'int', ['min' => 1, 'max' => 90]],
        'auto_course.schedule.per_run'              => ['Recommendations', 'Scheduled recommendations per run', 'int', ['min' => 1, 'max' => 10]],
        'auto_course.auto_queue_on_approval'        => ['Recommendations', 'Write the course as soon as a recommendation is approved', 'bool', []],
        'auto_course.limits.recommendations_per_day' => ['Recommendations', 'Recommendations per day', 'int', ['min' => 0, 'max' => 500]],
        'auto_course.limits.max_per_request'        => ['Recommendations', 'Recommendations per request', 'int', ['min' => 1, 'max' => 20]],
        'auto_course.require_reject_reason'         => ['Recommendations', 'A reason is required to reject', 'bool', []],
        'auto_course.embeddings'                    => ['Recommendations', 'Duplicate check by meaning (AI title comparison; needs a price for the embedding model)', 'bool', []],
        'auto_course.durations'                     => ['Recommendations', 'Allowed durations (days)', 'ids', ['allowed' => [5, 10]]],
        'auto_course.priority_areas'                => ['Recommendations', 'Priority training areas', 'areas', []],
        'auto_course.avoid_areas'                   => ['Recommendations', 'Never recommend in these areas', 'areas', []],
        'auto_course.scoring.weights'               => ['Recommendations', 'Opportunity score weights (%)', 'weights', ['keys' => ['catalogue_gap', 'industry_relevance', 'professional_relevance', 'originality', 'feasibility']]],
        'auto_course.limits.generations_per_day'    => ['Generation', 'Courses written per day', 'int', ['min' => 0, 'max' => 200]],
        'auto_course.generation.max_revisions'      => ['Generation', 'Automatic AI revisions per course', 'int', ['min' => 0, 'max' => 5]],
        'auto_course.generation.max_manual_revisions' => ['Generation', 'Staff-requested AI revisions per course', 'int', ['min' => 0, 'max' => 10]],
        'auto_course.quality.threshold'             => ['Generation', 'Quality score needed (0–100)', 'int', ['min' => 50, 'max' => 100]],
        'auto_course.quality.weights'               => ['Generation', 'Quality score weights (%)', 'weights', ['keys' => ['relevance', 'structure', 'practical', 'originality', 'writing', 'seo']]],
        'auto_course.specialist_topics'             => ['Generation', 'Specialist topics (one per line; never auto-approved)', 'lines', ['max_items' => 200, 'max_len' => 80]],
        'auto_course.content.style'                 => ['Generation', 'House style', 'style', []],
        'auto_course.content.avoid_words'           => ['Generation', 'Words never used in course content (one per line, e.g. Kenya)', 'lines', ['max_items' => 30, 'max_len' => 60]],
        'auto_course.title_list.enabled'            => ['Generation', 'Start titles from the Title list automatically', 'bool', []],
        'auto_course.brand.writing_guidelines'      => ['Brand', 'Writing guidelines (sent to the AI)', 'text', ['max_len' => 4000]],
        'auto_course.brand.audiences'               => ['Brand', 'Typical audiences (one per line)', 'lines', ['max_items' => 30, 'max_len' => 120]],
        'auto_course.brand.priority_industries'     => ['Brand', 'Priority industries (one per line)', 'lines', ['max_items' => 30, 'max_len' => 120]],
        'ai.models'                                 => ['AI and budget', 'Model per task', 'models', []],
        'ai.prices'                                 => ['AI and budget', 'Prices per 1M tokens (USD), from the provider\'s price page', 'prices', []],
        'ai.budget.daily_usd'                       => ['AI and budget', 'Daily AI budget (USD)', 'float', ['min' => 0.01, 'max' => 1000]],
        'ai.budget.monthly_usd'                     => ['AI and budget', 'Monthly AI budget (USD)', 'float', ['min' => 0.01, 'max' => 20000]],
        'auto_seo_geo.inventory.schedule'           => ['SEO', 'Refresh the URL list every night (needs the cron line)', 'bool', []],
        'auto_seo_geo.crawl.schedule'               => ['SEO', 'Nightly technical check (needs the cron line)', 'bool', []],
        'auto_seo_geo.crawl.courses_per_run'        => ['SEO', 'Course pages checked per night (least recently checked first)', 'int', ['min' => 0, 'max' => 5000]],
        'auto_seo_geo.crawl.delay_ms'               => ['SEO', 'Pause between page requests (milliseconds)', 'int', ['min' => 500, 'max' => 10000]],
        'auto_seo_geo.crawl.link_checks'            => ['SEO', 'Unknown internal link targets checked per run', 'int', ['min' => 0, 'max' => 2000]],
        'auto_seo_geo.duplicates.schedule'          => ['SEO', 'Weekly duplicate-course search (needs the cron line)', 'bool', []],
        'auto_seo_geo.duplicates.min_similarity'    => ['SEO', 'Title similarity for "same meaning" duplicates (0.90–0.99)', 'float', ['min' => 0.9, 'max' => 0.99]],
        'auto_seo_geo.changes.enabled'              => ['SEO', 'Allow approvers to apply approved duplicate decisions to the website (undo always works)', 'bool', []],
        'auto_seo_geo.changes.daily_cap'            => ['SEO', 'Courses unpublished per day at most', 'int', ['min' => 1, 'max' => 500]],
        'auto_seo_geo.changes.cooldown_days'        => ['SEO', 'Days before a course changed by S4 may be changed again', 'int', ['min' => 0, 'max' => 90]],
        'notify.recipients'                         => ['Notifications', 'Alert and digest recipients (one e-mail per line)', 'emails', ['max_items' => 10]],
        'notify.digest'                             => ['Notifications', 'Summary e-mail', 'enum', ['values' => ['off' => 'Off', 'daily' => 'Daily', 'weekly' => 'Weekly (Mondays)']]],
    ];

    /** Switches handled by the pause controls, not the form. */
    public const PAUSE_KEYS = ['automation.paused', 'auto_course.paused', 'auto_seo_geo.paused'];

    /**
     * Turns raw form input for $key into a validated value. Throws InvalidArgumentException with an admin-readable message.
     *
     * @param array<int, string> $areaIds existing facultyIDs (for "areas")
     */
    /** House-style counts editable on the settings page: key => [lowest, highest, label]. */
    public const STYLE_RANGES = [
        'topics_per_module' => [1, 10, 'Topics per module'],
        'audience_items'    => [1, 20, 'Target audience items'],
        'objective_items'   => [1, 20, 'Objectives'],
        'intro_paragraphs'  => [1, 5, 'Introduction paragraphs'],
        'intro_words'       => [40, 800, 'Introduction words'],
    ];

    public static function parse(string $key, mixed $raw, array $areaIds = []): mixed
    {
        [, $label, $type, $o] = self::FIELDS[$key] ?? throw new InvalidArgumentException("{$key} cannot be changed here.");
        $str = is_string($raw) ? trim(str_replace("\r", '', $raw)) : $raw;
        $bad = static fn (string $why) => new InvalidArgumentException("{$label}: {$why}");

        switch ($type) {
            case 'bool':
                return in_array($str, ['1', 'on', 'true', true], true);

            case 'int':
            case 'float':
                if (! is_numeric($str)) {
                    throw $bad('enter a number.');
                }
                $v = $type === 'int' ? (int) $str : round((float) $str, 4);
                if ($type === 'int' && (string) $v !== ltrim((string) $str, '+')) {
                    throw $bad('enter a whole number.');
                }
                if ($v < $o['min'] || $v > $o['max']) {
                    throw $bad("must be between {$o['min']} and {$o['max']}.");
                }

                return $v;

            case 'enum':
                if (! isset($o['values'][$str])) {
                    throw $bad('choose one of the options.');
                }

                return $str;

            case 'text':
                if (mb_strlen((string) $str) > $o['max_len']) {
                    throw $bad("at most {$o['max_len']} characters.");
                }

                return strip_tags((string) $str);

            case 'lines':
            case 'emails':
                $items = array_values(array_unique(array_filter(array_map('trim', explode("\n", (string) $str)), 'strlen')));
                if (count($items) > ($o['max_items'] ?? 50)) {
                    throw $bad('too many lines (at most ' . ($o['max_items'] ?? 50) . ').');
                }
                foreach ($items as $i) {
                    if ($type === 'emails' && ! filter_var($i, FILTER_VALIDATE_EMAIL)) {
                        throw $bad('"' . mb_substr($i, 0, 60) . '" is not an e-mail address.');
                    }
                    if ($type === 'lines' && (mb_strlen($i) > $o['max_len'] || $i !== strip_tags($i))) {
                        throw $bad('each line must be plain text of at most ' . $o['max_len'] . ' characters.');
                    }
                }

                return $items;

            case 'ids':
                $ids = array_values(array_unique(array_map('intval', (array) $raw)));
                if ($ids === [] || array_diff($ids, $o['allowed'])) {
                    throw $bad('choose at least one of ' . implode(', ', $o['allowed']) . '.');
                }
                sort($ids);

                return $ids;

            case 'areas':
                $ids = array_values(array_unique(array_filter(array_map('intval', (array) $raw))));
                if (array_diff($ids, array_map('intval', $areaIds))) {
                    throw $bad('unknown training area.');
                }

                return $ids;

            case 'weights':
                $w = [];
                foreach ($o['keys'] as $k) {
                    $v = $raw[$k] ?? null;
                    if (! is_numeric($v) || (int) $v < 0 || (int) $v > 100) {
                        throw $bad("each weight must be 0–100 ({$k}).");
                    }
                    $w[$k] = (int) $v;
                }
                if (array_sum($w) !== 100) {
                    throw $bad('the weights must add up to 100 (now ' . array_sum($w) . ').');
                }

                return $w;

            case 'models':
                $m = [];
                foreach (self::AI_TASKS as $task) {
                    $v = trim((string) ($raw[$task] ?? ''));
                    if ($v === '') {
                        continue;
                    }
                    if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{1,63}$/', $v)) {
                        throw $bad("\"{$v}\" is not a model name.");
                    }
                    $m[$task] = $v;
                }
                if (! isset($m['default'])) {
                    throw $bad('a default model is required.');
                }

                return $m;

            case 'prices':
                $p = [];
                foreach ((array) $raw as $row) {
                    $model = trim((string) ($row['model'] ?? ''));
                    if ($model === '') {
                        continue;
                    }
                    if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{1,63}$/', $model)) {
                        throw $bad("\"{$model}\" is not a model name.");
                    }
                    foreach (['input_per_1m', 'output_per_1m'] as $k) {
                        if (! is_numeric($row[$k] ?? null) || (float) $row[$k] < 0 || (float) $row[$k] > 1000) {
                            throw $bad("enter both prices for {$model} (0–1000 USD per 1M tokens).");
                        }
                    }
                    $p[$model] = ['input_per_1m' => round((float) $row['input_per_1m'], 4), 'output_per_1m' => round((float) $row['output_per_1m'], 4)];
                }

                return $p;

            case 'style':
                $s = [];
                $label2 = (string) ($raw['objectives_label'] ?? 'Objectives');
                if (! in_array($label2, ['Objectives', 'Course Objectives', 'Learning Outcomes'], true)) {
                    throw $bad('choose an objectives heading.');
                }
                $s['objectives_label'] = $label2;
                $lead = trim(strip_tags((string) ($raw['objectives_lead'] ?? '')));
                if ($lead === '' || mb_strlen($lead) > 200) {
                    throw $bad('the objectives lead line must be 1–200 characters.');
                }
                $s['objectives_lead'] = $lead;
                foreach (['intro_heading', 'include_outcomes', 'include_methodology'] as $k) {
                    $s[$k] = in_array($raw[$k] ?? '', ['1', 'on', true], true);
                }
                foreach (['5' => [4, 30], '10' => [6, 40]] as $d => [$lo, $hi]) {
                    $n = (int) ($raw['modules_' . $d] ?? 0);
                    if ($n < $lo || $n > $hi) {
                        throw $bad("modules for {$d} days must be {$lo}–{$hi}.");
                    }
                    $s['modules'][$d] = [$n, $n];
                }
                // Counts and lengths (added 1 Dec 2026). A rule missing from the form is left as it is (see Settings::save).
                foreach (self::STYLE_RANGES as $k => [$lo, $hi, $label]) {
                    if (! isset($raw[$k . '_min'], $raw[$k . '_max'])) {
                        continue;
                    }
                    [$a, $b] = [(int) $raw[$k . '_min'], (int) $raw[$k . '_max']];
                    if ($a < $lo || $b > $hi || $a > $b) {
                        throw $bad("{$label} must be from {$lo} to {$hi}, the first number not above the second.");
                    }
                    $s[$k] = [$a, $b];
                }

                return $s;
        }

        throw $bad('unsupported setting.');
    }

    /** @return array<string, list<string>> group => keys, in display order */
    public static function groups(): array
    {
        $g = [];
        foreach (self::FIELDS as $k => [$group]) {
            $g[$group][] = $k;
        }

        return $g;
    }
}
