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

    /** The document that is uploaded: an area heading line ("<Area> Courses") above the course, like the staff files. */
    public static function uploadDocx(CourseContent $c, ContentStyle $style, string $areaName): string
    {
        return DocxWriter::build(array_merge([['text' => self::areaHeading($areaName), 'list' => false, 'bold' => true]], $c->paragraphs($style)),
            ['title' => $c->title]);
    }

    /**
     * Always appends " Courses", even when the area name already ends in "Courses" (Macskills .com: "Banking Courses"
     * gives "Banking Courses Courses"). This is deliberate: the sites' CourseDocParser treats the first line as the
     * area heading only if it ends in "Courses", then strips ONE trailing "Courses" to get the area name. Dropping the
     * suffix would turn "Banking Courses" into the area "Banking". The heading line is never published.
     */
    public static function areaHeading(string $areaName): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $areaName)) . ' Courses';
    }

    /** @return array{ok: bool, problems: list<string>, html: string} */
    public function check(CourseContent $c, ContentStyle $style): array
    {
        if (! $this->available()) {
            return ['ok' => true, 'problems' => [], 'html' => '', 'skipped' => true];
        }

        return $this->inspect(DocxWriter::build($c->paragraphs($style), ['title' => $c->title]), $c, $style, null);
    }

    /**
     * Reads already-built .docx bytes with the site's parser. $expectArea null = no heading expected;
     * otherwise the parser must report that heading (the caller checks it maps to the right training area).
     *
     * @return array{ok: bool, problems: list<string>, html: string, area: string}
     */
    public function inspect(string $docx, CourseContent $c, ContentStyle $style, ?string $expectArea): array
    {
        if (! $this->available()) {
            return ['ok' => false, 'problems' => ['the site importer is not available here'], 'html' => '', 'area' => ''];
        }
        try {
            $parsed = (new ($this->parserClass)())->parse($docx);
        } catch (Throwable $e) {
            return ['ok' => false, 'problems' => ['the importer could not read the document (' . mb_substr($e->getMessage(), 0, 120) . ')'], 'html' => '', 'area' => ''];
        }
        $p = $parsed['problems'];
        if (count($parsed['courses']) !== 1) {
            $p[] = 'the importer found ' . count($parsed['courses']) . ' courses instead of 1';

            return ['ok' => false, 'problems' => $p, 'html' => '', 'area' => (string) $parsed['area']];
        }
        $got = $parsed['courses'][0];
        if ($expectArea === null && $parsed['area'] !== '') {
            $p[] = 'the importer read the first line as an area heading';
        }
        if ($expectArea !== null && $parsed['area'] !== $expectArea) {
            $p[] = 'the importer read the area heading as "' . mb_substr((string) $parsed['area'], 0, 80) . '"';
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

        return ['ok' => $p === [], 'problems' => $p, 'html' => (string) $got['html'], 'area' => (string) $parsed['area']];
    }
}
