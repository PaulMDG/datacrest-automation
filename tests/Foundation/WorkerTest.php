<?php

namespace Datacrest\Automation\Tests\Foundation;

use Datacrest\Automation\Foundation\Ai\AiException;
use Datacrest\Automation\Foundation\Ai\BudgetExceededException;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Foundation\Jobs\PermanentJobException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Tests\Support\AutomationTestCase;

final class WorkerTest extends AutomationTestCase
{
    /** Job type → closure run by the test handler. */
    public static array $behaviour = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$behaviour = [];
        $this->c->config->jobHandlers['test.job'] = TestHandler::class;
    }

    public function testPingJobRunsEndToEnd(): void
    {
        $id  = $this->c->queue()->enqueue('FOUNDATION', 'automation.ping', [])['id'];
        $sum = $this->c->worker()->run(5, 10);
        $this->assertSame(1, $sum['done']);
        $row = $this->c->queue()->get($id);
        $this->assertSame('done', $row['status']);
        $this->assertSame(['pong' => true, 'attempt' => 1], json_decode($row['result'], true));
        $this->assertNotNull($this->c->settings()->getSystem('worker_heartbeat'));
    }

    public function testUnknownTypeGoesDead(): void
    {
        $id = $this->c->queue()->enqueue('FOUNDATION', 'no.such.type', [])['id'];
        $this->c->worker()->run(5, 10);
        $this->assertSame('dead', $this->c->queue()->get($id)['status']);
    }

    public function testDisabledModuleJobsArePutBackWithoutUsingAttempts(): void
    {
        $id  = $this->c->queue()->enqueue('AUTO_COURSE', 'test.job', [])['id'];
        $sum = $this->c->worker()->run(5, 10);
        $this->assertSame(1, $sum['released']);
        $row = $this->c->queue()->get($id);
        $this->assertSame('queued', $row['status']);
        $this->assertSame(0, (int) $row['attempts']);
    }

    public function testEmergencyStopClaimsNothing(): void
    {
        $this->c->settings()->set('automation.paused', true, Actor::cli());
        $id  = $this->c->queue()->enqueue('FOUNDATION', 'automation.ping', [])['id'];
        $sum = $this->c->worker()->run(5, 10);
        $this->assertSame('paused', $sum['stopped']);
        $this->assertSame('queued', $this->c->queue()->get($id)['status']);
    }

    public function testFailuresAreClassified(): void
    {
        $this->enableAll();
        $q = $this->c->queue();
        self::$behaviour = [
            'budget'    => static fn () => throw new BudgetExceededException('over', 7200),
            'permanent' => static fn () => throw new PermanentJobException('bad'),
            'ai_fatal'  => static fn () => throw new AiException('refused', 'no', false),
            'flaky'     => static fn () => throw new \RuntimeException('temporary'),
        ];
        $ids = [];
        foreach (array_keys(self::$behaviour) as $mode) {
            $ids[$mode] = $q->enqueue('AUTO_COURSE', 'test.job', ['mode' => $mode], ['max_attempts' => 3])['id'];
        }
        $this->c->worker()->run(5, 10);

        $budget = $q->get($ids['budget']);
        $this->assertSame('queued', $budget['status']);
        $this->assertSame(0, (int) $budget['attempts']);
        $this->assertSame($this->clock->sql(3600), $budget['available_at'], 'waits (max 1 h) for the budget');

        $this->assertSame('dead', $q->get($ids['permanent'])['status']);
        $this->assertSame('dead', $q->get($ids['ai_fatal'])['status']);

        $flaky = $q->get($ids['flaky']);
        $this->assertSame('queued', $flaky['status']);
        $this->assertSame(1, (int) $flaky['attempts']);
        $this->assertStringContainsString('temporary', $flaky['last_error']);
    }

    public function testMaxJobsLimit(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->c->queue()->enqueue('FOUNDATION', 'automation.ping', []);
        }
        $sum = $this->c->worker()->run(5, 2);
        $this->assertSame(2, $sum['processed']);
        $this->assertSame('max_jobs', $sum['stopped']);
    }
}

final class TestHandler implements JobHandler
{
    public function handle(Job $job): ?array
    {
        (WorkerTest::$behaviour[$job->payload['mode'] ?? ''] ?? static fn () => null)();

        return ['ok' => true];
    }
}
