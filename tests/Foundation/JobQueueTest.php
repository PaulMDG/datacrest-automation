<?php

namespace Datacrest\Automation\Tests\Foundation;

use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Tests\Support\AutomationTestCase;

final class JobQueueTest extends AutomationTestCase
{
    public function testIdempotencyKeyPreventsDuplicates(): void
    {
        $q = $this->c->queue();
        $a = $q->enqueue('FOUNDATION', 'automation.ping', ['x' => 1], ['idempotency_key' => 'k1']);
        $b = $q->enqueue('FOUNDATION', 'automation.ping', ['x' => 2], ['idempotency_key' => 'k1']);
        $this->assertTrue($a['created']);
        $this->assertFalse($b['created']);
        $this->assertSame($a['id'], $b['id']);
        $this->seeNumRecords(1, 'automation_jobs', []);
    }

    public function testSameKeyAllowedForOtherBrand(): void
    {
        $this->c->queue()->enqueue('FOUNDATION', 'automation.ping', [], ['idempotency_key' => 'k1']);
        $r = $this->makeContainer('DA')->queue()->enqueue('FOUNDATION', 'automation.ping', [], ['idempotency_key' => 'k1']);
        $this->assertTrue($r['created']);
    }

    public function testClaimOrderAndDelay(): void
    {
        $q    = $this->c->queue();
        $low  = $q->enqueue('FOUNDATION', 'automation.ping', [])['id'];
        $high = $q->enqueue('FOUNDATION', 'automation.ping', [], ['priority' => 5])['id'];
        $q->enqueue('FOUNDATION', 'automation.ping', [], ['delay_seconds' => 600, 'priority' => 9]);

        $this->assertSame($high, $q->claim('w1')->id);
        $this->assertSame($low, $q->claim('w1')->id);
        $this->assertNull($q->claim('w1'), 'delayed job is not due yet');

        $this->clock->advance(601);
        $this->assertNotNull($q->claim('w1'));
    }

    public function testOtherBrandsJobsAreNeverClaimed(): void
    {
        $this->makeContainer('DA')->queue()->enqueue('FOUNDATION', 'automation.ping', []);
        $this->assertNull($this->c->queue()->claim('w1'));
    }

    public function testSkipLockedLetsParallelWorkersTakeDifferentJobs(): void
    {
        $q  = $this->c->queue();
        $j1 = $q->enqueue('FOUNDATION', 'automation.ping', [])['id'];
        $j2 = $q->enqueue('FOUNDATION', 'automation.ping', [])['id'];

        // Worker A holds a row lock on the first job in an open transaction (as if mid-claim).
        $other = db_connect('tests', false);
        $other->transBegin();
        $locked = (int) $other->query("SELECT id FROM automation_jobs WHERE status='queued' ORDER BY id LIMIT 1 FOR UPDATE")->getRow()->id;
        $this->assertSame($j1, $locked);

        // Worker B must not wait for it, and must get the other job.
        $t   = microtime(true);
        $job = $q->claim('w2');
        $this->assertLessThan(2.0, microtime(true) - $t, 'claim blocked on a locked row');
        $this->assertSame($j2, $job->id);

        $other->transRollback();
        $other->close();
    }

    public function testFailRetriesWithBackoffThenDies(): void
    {
        $q  = $this->c->queue();
        $id = $q->enqueue('FOUNDATION', 'automation.ping', [], ['max_attempts' => 2])['id'];

        $this->assertSame('queued', $q->fail($q->claim('w'), 'boom 1'));
        $row = $q->get($id);
        $this->assertGreaterThanOrEqual($this->clock->sql(30), $row['available_at']);
        $this->assertNull($q->claim('w'), 'not before the backoff');

        $this->clock->advance(3600);
        $this->assertSame('dead', $q->fail($q->claim('w'), 'boom 2'));
        $this->assertSame('dead', $q->get($id)['status']);
        $this->seeNumRecords(2, 'automation_job_attempts', ['job_id' => $id, 'status' => 'error']);

        $this->assertTrue($q->retryDead($id));
        $job = $q->claim('w');
        $this->assertSame(3, $job->attempt);
        $q->complete($job, ['ok' => true]);
        $this->assertSame('done', $q->get($id)['status']);
    }

    public function testNonRetryableFailureDiesImmediately(): void
    {
        $q  = $this->c->queue();
        $id = $q->enqueue('FOUNDATION', 'automation.ping', [], ['max_attempts' => 5])['id'];
        $this->assertSame('dead', $q->fail($q->claim('w'), 'bad input', false));
    }

    public function testReleaseDoesNotUseAnAttempt(): void
    {
        $q  = $this->c->queue();
        $id = $q->enqueue('FOUNDATION', 'automation.ping', [], ['max_attempts' => 1])['id'];
        $q->release($q->claim('w'), 60, 'budget');
        $this->assertSame(0, (int) $q->get($id)['attempts']);
        $this->clock->advance(61);
        $this->assertSame(1, $q->claim('w')->attempt);
    }

    public function testStaleLeaseIsRecovered(): void
    {
        $q  = $this->c->queue();
        $id = $q->enqueue('FOUNDATION', 'automation.ping', [], ['max_attempts' => 2])['id'];
        $q->claim('crashed-worker', 60);
        $this->assertSame(0, $q->recoverStale(), 'lease still valid');

        $this->clock->advance(61);
        $this->assertSame(1, $q->recoverStale());
        $this->assertSame('queued', $q->get($id)['status']);
        $this->seeInDatabase('automation_job_attempts', ['job_id' => $id, 'status' => 'lost']);

        $q->claim('w2', 60);
        $this->clock->advance(61);
        $q->recoverStale();
        $this->assertSame('dead', $q->get($id)['status'], 'out of attempts');
    }

    public function testCancelOnlyQueued(): void
    {
        $q  = $this->c->queue();
        $id = $q->enqueue('FOUNDATION', 'automation.ping', [])['id'];
        $this->assertTrue($q->cancel($id));
        $this->assertFalse($q->cancel($id));
        $this->assertNull($q->claim('w'));
    }

    public function testBackoffGrowsAndIsCapped(): void
    {
        $this->assertGreaterThanOrEqual(30, JobQueue::backoff(1));
        $this->assertGreaterThanOrEqual(120, JobQueue::backoff(3));
        $this->assertLessThanOrEqual(3960, JobQueue::backoff(30));
    }
}
