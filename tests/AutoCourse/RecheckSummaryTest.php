<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use CodeIgniter\Test\CIUnitTestCase;
use Datacrest\Automation\Commands\Publish;

/**
 * automation:publish --recheck output: "Published" needs only the critical checks, so the line must not claim
 * "all checks pass" when an advisory check (fee, meta, FAQ, page) failed. No database needed.
 */
final class RecheckSummaryTest extends CIUnitTestCase
{
    private static function c(string $key, bool $ok, string $detail = ''): array
    {
        return ['key' => $key, 'label' => ucfirst($key), 'ok' => $ok, 'detail' => $detail];
    }

    private static function critical(): array
    {
        return array_map(static fn ($k) => self::c($k, true), ['course', 'title', 'area', 'duration', 'content', 'schedule']);
    }

    public function testAllPass(): void
    {
        [$line, $failed] = Publish::recheckSummary(true, [...self::critical(), self::c('fee', true), self::c('page', true)]);
        $this->assertSame('published, all 8 checks pass', $line);
        $this->assertSame([], $failed);
    }

    public function testAdvisoryFailureIsNamed(): void
    {
        [$line, $failed] = Publish::recheckSummary(true, [...self::critical(), self::c('fee', false, 'Website: 0 (standard 1500)'), self::c('page', true)]);
        $this->assertStringNotContainsString('all checks pass', $line);
        $this->assertSame('published, all critical checks pass, but 1 advisory check failed:', $line);
        $this->assertSame(['advisory Fee: Website: 0 (standard 1500)'], $failed);
    }

    public function testCriticalFailure(): void
    {
        $checks    = self::critical();
        $checks[5] = self::c('schedule', false, '0 dates');
        [$line, $failed] = Publish::recheckSummary(false, [...$checks, self::c('meta', false, 'missing')]);
        $this->assertSame('not (yet) fully published, a critical check failed', $line);
        $this->assertSame(['CRITICAL Schedule: 0 dates', 'advisory Meta: missing'], $failed);
    }

    public function testNoChecksYet(): void
    {
        [$line, $failed] = Publish::recheckSummary(false, []);
        $this->assertStringContainsString('no checks yet', $line);
        $this->assertSame([], $failed);
    }
}
