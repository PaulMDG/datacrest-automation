<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use App\Services\ComSchedules;
use App\Services\NairobiSchedules;
use CodeIgniter\Test\CIUnitTestCase;
use Datacrest\Automation\Foundation\Brand\BrandRepository;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;

require_once __DIR__ . '/../_support/MacskillsSchedulerStubs.php';

/**
 * Macskills adapter (A1): schedule recovery calls each Macskills site's own scheduler, exactly as its importer does,
 * with fees from the site's rules and "created by" 0 (the automation, not a staff member). No database needed.
 */
final class MacskillsSchedulerTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ComSchedules::$calls     = [];
        NairobiSchedules::$calls = [];
        NairobiSchedules::$error = null;
    }

    public function testMacskillsSchedulersAreAllowedBrandSettings(): void
    {
        $this->assertContains('comcentres', BrandRepository::SCHEDULERS);
        $this->assertContains('nairobiweekly', BrandRepository::SCHEDULERS);
        $this->assertContains('schedulekeeper', BrandRepository::SCHEDULERS, 'SFA unchanged');
        $this->assertContains('coursescheduler', BrandRepository::SCHEDULERS, 'DA unchanged');
    }

    public function testComCentresCallsTheDotComScheduler(): void
    {
        $added = (AutoCourseServices::schedulerFor('comcentres'))(21500, 'some-course', 5);

        $this->assertSame(53, $added);
        $this->assertSame([[21500, 5, 0]], ComSchedules::$calls);
        $this->assertSame([], NairobiSchedules::$calls);
    }

    public function testNairobiWeeklyUsesTheSitesOwnFee(): void
    {
        $added = (AutoCourseServices::schedulerFor('NairobiWeekly'))(3401, 'some-course', 10);

        $this->assertSame(52, $added);
        $this->assertSame([[3401, 10, 3000.0, 0, 0]], NairobiSchedules::$calls);
        $this->assertSame([], ComSchedules::$calls);
    }

    public function testNairobiWeeklyErrorIsRaisedNotHidden(): void
    {
        NairobiSchedules::$error = 'Duplicate schedule';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('NairobiSchedules: Duplicate schedule');
        (AutoCourseServices::schedulerFor('nairobiweekly'))(3401, 'some-course', 5);
    }

    public function testUnknownSchedulerIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        (AutoCourseServices::schedulerFor(''))(1, 'x', 5);
    }
}
