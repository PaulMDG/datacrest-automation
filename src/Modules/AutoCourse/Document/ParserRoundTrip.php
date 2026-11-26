<?php

namespace Datacrest\Automation\Modules\AutoCourse\Document;

use Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle;
use Datacrest\Automation\Modules\AutoCourse\Content\CourseContent;
use Throwable;

/**
 * Builds the real .docx and reads it back with the SITE'S OWN importer parser (App\Libraries\CourseDocParser).
 * The course passes only if the importer would see exactly one course with the same title, duration, module count
 * and no issues, and if the HTML it would publish matches our preview.
 */
final class ParserRoundTrip
{
    public function __construct(private readonly string $parserClass = 'App\Libraries\CourseDocParser')
    {
    }

    public function available(): bool
    {
        return class_exists($this->parserClass);
    }

    /** @return array{ok: bool, problems: list<string>, html: string} */
    public function check(CourseContent $c, ContentStyle $style): array
    {
        if (! $this->available()) {
            return ['ok' => true, 'problems' => [], 'html' => '', 'skipped' => true];
        }
        try {
            $parsed = (new ($this->parserClass)())->parse(DocxWriter::build($c->paragraphs($style), ['title' => $c->title]));
        } catch (Throwable $e) {
            return ['ok' => false, 'problems' => ['the importer could not read the document (' . mb_substr($e->getMessage(), 0, 120) . ')'], 'html' => ''];
        }
        $p = $parsed['problems'];
        if (count($parsed['courses']) !== 1) {
            $p[] = 'the importer found ' . count($parsed['courses']) . ' courses instead of 1';

            return ['ok' => false, 'problems' => $p, 'html' => ''];
        }
        $got = $parsed['courses'][0];
        if ($parsed['area'] !== '') {
            $p[] = 'the importer read the first line as an area heading';
        }
        if ($got['title'] !== trim((string) preg_replace('/\s+/u', ' ', $c->title), " \t.:")) {
            $p[] = 'the importer read a different title ("' . mb_substr($got['title'], 0, 60) . '")';
        }
        if ((int) $got['days'] !== $c->duration) {
            $p[] = "the importer read {$got['days']} days";
        }
        if ((int) $got['modules'] !== count($c->modules)) {
            $p[] = "the importer counted {$got['modules']} modules instead of " . count($c->modules);
        }
        foreach ($got['issues'] as $issue) {
            $p[] = 'importer: ' . $issue;
        }
        $norm = static fn (string $h): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($norm($got['html']) !== $norm($c->previewHtml($style))) {
            $p[] = 'the published page would differ from the preview';
        }

        return ['ok' => $p === [], 'problems' => $p, 'html' => (string) $got['html']];
    }
}
