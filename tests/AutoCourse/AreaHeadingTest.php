<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use CodeIgniter\Test\CIUnitTestCase;
use Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip;

/**
 * The upload file's first line must survive the sites' parser rule: a first line ending in "Courses" is the area
 * heading, and ONE trailing "Courses" is stripped to get the area name (CourseDocParser on SFA, DA and Macskills).
 * No database needed.
 */
final class AreaHeadingTest extends CIUnitTestCase
{
    /** The parser's own rule, copied from CourseDocParser::parse(). */
    private static function parsedArea(string $firstLine): string
    {
        if (! preg_match('/\bcourses?\s*\d*\s*$/i', $firstLine) || preg_match('/training course\s*$/i', $firstLine)) {
            return '';
        }

        return trim((string) preg_replace('/\s*\bcourses?\s*\d*\s*$/i', '', $firstLine));
    }

    /** @return array<string, array{string}> */
    public static function areas(): array
    {
        return [
            'plain name (SFA/DA)'             => ['Software Engineering'],
            'name ending in Courses (MSC)'    => ['Banking Courses'],
            'extra spaces are tidied'         => ['  Monitoring   and Evaluation '],
        ];
    }

    /** @dataProvider areas */
    public function testTheParserGetsTheExactAreaNameBack(string $area): void
    {
        $tidy = trim((string) preg_replace('/\s+/u', ' ', $area));

        $this->assertSame($tidy, self::parsedArea(ParserRoundTrip::areaHeading($area)));
    }

    public function testCoursesIsAppendedEvenWhenTheNameAlreadyEndsWithIt(): void
    {
        $this->assertSame('Banking Courses Courses', ParserRoundTrip::areaHeading('Banking Courses'));
    }
}
