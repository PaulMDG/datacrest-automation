<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use CodeIgniter\Test\CIUnitTestCase;
use Datacrest\Automation\Modules\AutoCourse\Text\TitleText;

final class TitleTextTest extends CIUnitTestCase
{
    /** Must stay identical to the sites' CourseImporter::normalise()/slug() (copied here as the reference). */
    public function testNormaliseAndSlugMatchTheImporter(): void
    {
        $importerNormalise = static function (string $title): string {
            $t = mb_strtolower(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $t = preg_replace('/\b(training course|course|training|workshop|seminar|programme|program)\b/u', ' ', $t);
            $t = str_replace('&', ' and ', $t);

            return preg_replace('/[^a-z0-9]+/', '', $t);
        };
        $importerSlug = static fn (string $title): string => trim(preg_replace('/-+/', '-', strtolower(preg_replace('/[^A-Za-z0-9-]+/', '-', $title))), '-');
        foreach (['Monitoring &amp; Evaluation Training Course', 'GIS – Advanced Workshop', 'Data Analysis for M&E Programme', 'ISO 27001:2022 Lead Auditor'] as $t) {
            $this->assertSame($importerNormalise($t), TitleText::normalise($t));
            $this->assertSame($importerSlug($t), TitleText::slug($t));
        }
    }

    public function testTokensIgnoreOrderFillerAndPlurals(): void
    {
        $this->assertSame(TitleText::tokens('Health Data Analysis Training Course'), TitleText::tokens('Data Analyses for Health'));
        $this->assertSame(TitleText::fingerprint('Budgeting and Planning Workshop'), TitleText::fingerprint('Planning & Budgeting'));
        $this->assertSame(['ai', 'business', 'hr'], TitleText::tokens('AI in HR Business Training'));
        $this->assertSame(['evaluation', 'monitoring'], TitleText::tokens('M&E Course'));
        $this->assertSame(['xai', 'xhr'], explode(' ', TitleText::ftTokens(['ai', 'hr'])));
    }

    public function testLevelCues(): void
    {
        $this->assertSame('beginner', TitleText::level('Introduction to GIS'));
        $this->assertSame('advanced', TitleText::level('Advanced Impact Evaluation'));
        $this->assertSame('intermediate', TitleText::level('Applied Econometrics'));
        $this->assertSame('unspecified', TitleText::level('Public Debt Management'));
    }

    public function testJaccard(): void
    {
        $this->assertSame(1.0, TitleText::jaccard(['a', 'b'], ['b', 'a']));
        $this->assertSame(0.5, TitleText::jaccard(['a', 'b'], ['a', 'b', 'c', 'd']));
        $this->assertSame(0.0, TitleText::jaccard([], ['a']));
    }
}
