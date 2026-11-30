<?php

namespace Datacrest\Automation\Tests\Support;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Datacrest\Automation\Config\Automation;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Support\Clock;

/**
 * Base for foundation tests: fresh automation tables in the auto_test database for every test,
 * a frozen UTC clock, a fake AI provider, a fake mailer and a fake staff list (users 1 and 2 are staff).
 */
abstract class AutomationTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace = 'Datacrest\Automation';
    protected $refresh   = true;
    protected $DBGroup   = 'tests';

    protected Container $c;
    protected Clock $clock;
    protected FakeAiProvider $ai;

    /** @var list<array{to: string, subject: string, html: string}> */
    protected array $mails = [];

    protected function setUp(): void
    {
        // The S4 migration refuses to drop its tables while SEO changes are applied; a crashed earlier test may have left some.
        $db = \Config\Database::connect('tests');
        if ($db->tableExists('seo_change_requests', false)) {
            $db->query("UPDATE seo_change_requests SET status = 'reverted'");
        }
        parent::setUp();
        $this->clock = Clock::frozenAt('2026-11-26 09:00:00'); // 12:00 in Nairobi
        $this->ai    = new FakeAiProvider();
        $this->c     = $this->makeContainer('SFA');
    }

    protected function makeContainer(string $brand): Container
    {
        $cfg             = new Automation();
        $cfg->brandCode  = $brand;
        $cfg->brandName  = $brand === 'SFA' ? 'Skills for Africa' : 'Data-Afrique';
        $cfg->domain     = $brand === 'SFA' ? 'skillsforafrica.org' : 'data-afriqueconsultancy.org';
        $cfg->baseURL    = 'https://' . $cfg->domain . '/';
        $cfg->scheduler  = $brand === 'SFA' ? 'schedulekeeper' : 'coursescheduler';
        $cfg->openaiApiKey = '';

        return new Container(
            db_connect($this->DBGroup),
            $cfg,
            $this->clock,
            $this->ai,
            function (string $to, string $subject, string $html): bool {
                $this->mails[] = compact('to', 'subject', 'html');

                return true;
            },
            static fn (int $id): bool => in_array($id, [1, 2], true),
        );
    }

    /** Installs brand + module and turns AUTO_COURSE fully on, with prices and a budget. */
    protected function enableAll(float $daily = 1.0, float $monthly = 10.0): void
    {
        $this->c->brands()->syncFromConfig('sheet123');
        $this->c->registry()->register('AUTO_COURSE');
        $actor = \Datacrest\Automation\Foundation\Support\Actor::cli();
        $this->c->entitlements()->setEnabled('AUTO_COURSE', true, $actor);
        $this->c->settings()->set('auto_course.enabled', true, $actor);
        $this->c->settings()->set('ai.prices', ['gpt-test' => ['input_per_1m' => 1.0, 'output_per_1m' => 2.0]], $actor);
        $this->c->settings()->set('ai.models', ['default' => 'gpt-test'], $actor);
        $this->c->settings()->set('ai.budget.daily_usd', $daily, $actor);
        $this->c->settings()->set('ai.budget.monthly_usd', $monthly, $actor);
    }
}
