<?php

namespace Datacrest\Automation\Tests\Foundation;

use Datacrest\Automation\Foundation\Ai\AiConfigException;
use Datacrest\Automation\Foundation\Ai\AiException;
use Datacrest\Automation\Foundation\Ai\AiRequest;
use Datacrest\Automation\Foundation\Ai\BudgetExceededException;
use Datacrest\Automation\Foundation\Ai\DataPolicyException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Tests\Support\AutomationTestCase;

final class AiClientTest extends AutomationTestCase
{
    private const SCHEMA = [
        'type' => 'object', 'additionalProperties' => false, 'required' => ['titles'],
        'properties' => ['titles' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'maxLength' => 120]]],
    ];

    private function req(string $user = 'Area: Monitoring and Evaluation. Existing titles: ...', int $maxOut = 1000): AiRequest
    {
        return new AiRequest('auto_course.recommend', 'recommend.v1', 'You suggest course titles.', $user, 'titles', self::SCHEMA, $maxOut, null, 'AUTO_COURSE', 42);
    }

    public function testSuccessfulCallIsValidatedAndCosted(): void
    {
        $this->enableAll();
        $this->ai->willReturn(['titles' => ['Advanced Data Visualisation for M&E']], 1000, 500);

        $r = $this->c->ai()->run($this->req());

        $this->assertSame(['titles' => ['Advanced Data Visualisation for M&E']], $r->data);
        $this->assertEqualsWithDelta(0.002, $r->costUsd, 1e-9); // 1000×1 + 500×2 per 1M
        $this->assertSame('gpt-test', $this->ai->calls[0]['model']);
        $this->seeInDatabase('ai_usage_logs', ['id' => $r->usageLogId, 'status' => 'ok', 'tokens_in' => 1000, 'tokens_out' => 500,
            'job_id' => 42, 'task' => 'auto_course.recommend', 'prompt_version' => 'recommend.v1']);
    }

    public function testUsageLogNeverStoresPromptText(): void
    {
        $this->enableAll();
        $this->ai->willReturn(['titles' => ['x']]);
        $this->c->ai()->run($this->req('UNIQUE-PROMPT-MARKER'));
        $row = $this->db->table('ai_usage_logs')->get()->getRowArray();
        $this->assertStringNotContainsString('UNIQUE-PROMPT-MARKER', json_encode($row));
    }

    public function testSchemaMismatchIsRejectedAndTokensStillBilled(): void
    {
        $this->enableAll();
        $this->ai->willReturn(['titles' => 'not a list', 'evil' => '<script>'], 800, 200);
        try {
            $this->c->ai()->run($this->req());
            $this->fail('expected exception');
        } catch (AiException $e) {
            $this->assertSame('schema_mismatch', $e->errorCode);
        }
        $this->seeInDatabase('ai_usage_logs', ['status' => 'error', 'error_code' => 'schema_mismatch', 'tokens_in' => 800, 'tokens_out' => 200]);
    }

    public function testInvalidJsonRejected(): void
    {
        $this->enableAll();
        $this->ai->willReturnText('Sure! Here are some titles: ...');
        $this->expectExceptionObject(new AiException('invalid_json', 'The AI answer was not valid JSON.'));
        $this->c->ai()->run($this->req());
    }

    public function testPersonalDataNeverLeaves(): void
    {
        $this->enableAll();
        foreach (['Contact jane.doe@example.com', 'Call +254 712 345 678', 'key sk-abcdefghijklmnopqrstuvwxyz', 'password: hunter2'] as $bad) {
            try {
                $this->c->ai()->run($this->req($bad));
                $this->fail("not refused: {$bad}");
            } catch (DataPolicyException) {
            }
        }
        $this->assertSame([], $this->ai->calls, 'provider must not be called');
        $this->seeNumRecords(0, 'ai_usage_logs', []);
    }

    public function testCourseTextWithNumbersIsNotMistakenForPhones(): void
    {
        $this->enableAll();
        $this->ai->willReturn(['titles' => ['ok']]);
        $this->c->ai()->run($this->req('ISO 27001:2022 and ISO 9001 for 2026; 5 days; KES 120,000 not used.'));
        $this->assertCount(1, $this->ai->calls);
    }

    public function testRefusesWithoutPriceOrBudget(): void
    {
        $this->expectException(AiConfigException::class);
        $this->c->ai()->run($this->req());
    }

    public function testRefusesWithoutBudget(): void
    {
        $this->c->settings()->set('ai.prices', ['gpt-4o-mini' => ['input_per_1m' => 1, 'output_per_1m' => 1]], Actor::cli());
        $this->expectException(AiConfigException::class);
        $this->expectExceptionMessageMatches('/budget not set/');
        $this->c->ai()->run($this->req());
    }

    public function testDailyBudgetStopsCallsBeforeTheyHappen(): void
    {
        // Each call really costs 0.0015 (500 in + 500 out); worst case reserved ≈ 0.0021. Budget 0.005:
        // after two calls 0.003 is spent and 0.003 + 0.0021 > 0.005 → the third is refused before calling the model.
        $this->enableAll(0.005, 10);
        $this->ai->willReturn(['titles' => ['a']], 500, 500)->willReturn(['titles' => ['b']], 500, 500);
        $this->c->ai()->run($this->req());
        $this->c->ai()->run($this->req());
        try {
            $this->c->ai()->run($this->req());
            $this->fail('expected budget stop');
        } catch (BudgetExceededException $e) {
            $this->assertTrue($e->retryable);
            // Nairobi midnight is 21:00 UTC; now is 09:00 UTC → 12 h.
            $this->assertSame(12 * 3600, $e->retryAfterSeconds);
        }
        $this->assertCount(2, $this->ai->calls);
    }

    public function testBudgetDayFollowsBrandTimezone(): void
    {
        $this->enableAll(0.003, 10);
        $this->ai->willReturn(['titles' => ['a']], 1000, 1000)->willReturn(['titles' => ['b']], 1000, 1000);
        $this->c->ai()->run($this->req());
        $this->clock->advance(12 * 3600 + 1); // 21:00:01 UTC = 00:00:01 next day in Nairobi
        $this->c->ai()->run($this->req());
        $this->assertCount(2, $this->ai->calls);
    }

    public function testReservationCountsWhileACallIsInFlight(): void
    {
        $this->enableAll(0.003, 10);
        // Simulate another worker's unfinished call.
        $this->db->table('ai_usage_logs')->insert(['brand_code' => 'SFA', 'module_code' => 'AUTO_COURSE', 'task' => 't', 'model' => 'gpt-test',
            'prompt_version' => 'v', 'status' => 'reserved', 'reserved_usd' => 0.0029, 'created_at' => $this->clock->sql(), 'updated_at' => $this->clock->sql()]);
        $this->expectException(BudgetExceededException::class);
        $this->c->ai()->run($this->req());
    }

    public function testOtherBrandSpendingDoesNotCount(): void
    {
        $this->enableAll(0.003, 10);
        $this->db->table('ai_usage_logs')->insert(['brand_code' => 'DA', 'module_code' => 'AUTO_COURSE', 'task' => 't', 'model' => 'gpt-test',
            'prompt_version' => 'v', 'status' => 'ok', 'cost_usd' => 5, 'created_at' => $this->clock->sql(), 'updated_at' => $this->clock->sql()]);
        $this->ai->willReturn(['titles' => ['a']]);
        $this->c->ai()->run($this->req());
        $this->assertCount(1, $this->ai->calls);
    }

    public function testNetworkErrorKeepsReservedCostAsCost(): void
    {
        $this->enableAll();
        $this->ai->willThrow(new AiException('network', 'timeout', true));
        try {
            $this->c->ai()->run($this->req());
        } catch (AiException) {
        }
        $row = $this->db->table('ai_usage_logs')->get()->getRowArray();
        $this->assertSame('error', $row['status']);
        $this->assertSame($row['reserved_usd'], $row['cost_usd']);
    }

    public function testBudgetAlertsOncePerThreshold(): void
    {
        $this->enableAll(0.004, 10);
        $this->c->settings()->set('notify.recipients', ['ops@example.org'], Actor::cli());
        $this->ai->willReturn(['titles' => ['a']], 1000, 500)  // 0.002 = 50 %
                 ->willReturn(['titles' => ['b']], 100, 50);   // 0.0002 → 55 %, no new threshold
        $this->c->ai()->run($this->req('Area A', 500));
        $this->c->ai()->run($this->req('Area B', 500));

        $daily = array_values(array_filter($this->mails, static fn ($m) => str_contains($m['subject'], 'Daily AI budget')));
        $this->assertCount(1, $daily);
        $this->assertStringContainsString('50%', $daily[0]['subject']);
    }

    public function testEmergencyStopRefusesAiCalls(): void
    {
        $this->enableAll();
        $this->c->settings()->set('automation.paused', true, Actor::cli());
        $this->expectExceptionMessage('paused');
        $this->c->ai()->run($this->req());
    }
}
