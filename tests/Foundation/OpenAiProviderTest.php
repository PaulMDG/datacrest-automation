<?php

namespace Datacrest\Automation\Tests\Foundation;

use CodeIgniter\Test\CIUnitTestCase;
use Datacrest\Automation\Foundation\Ai\AiConfigException;
use Datacrest\Automation\Foundation\Ai\AiException;
use Datacrest\Automation\Foundation\Ai\AiRequest;
use Datacrest\Automation\Foundation\Ai\Http\CurlTransport;
use Datacrest\Automation\Foundation\Ai\OpenAiProvider;
use Datacrest\Automation\Tests\Support\FakeTransport;

final class OpenAiProviderTest extends CIUnitTestCase
{
    private const KEY = 'sk-test-abcdefghijklmnopqrstuvwxyz0123';

    private FakeTransport $http;
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->http   = new FakeTransport();
        $this->sleeps = [];
    }

    private function provider(int $retries = 3): OpenAiProvider
    {
        return new OpenAiProvider(self::KEY, $this->http, 'https://api.example.test/v1', 30, $retries,
            function (float $s): void { $this->sleeps[] = $s; });
    }

    private function req(): AiRequest
    {
        return new AiRequest('auto_course.recommend', 'v1', 'sys', 'user', 'out',
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a'], 'additionalProperties' => false], 300, 0.2);
    }

    private function ok(string $content = '{"a":"b"}', string $finish = 'stop'): array
    {
        return ['id' => 'chatcmpl-1', 'model' => 'gpt-x-2026', 'choices' => [['message' => ['content' => $content], 'finish_reason' => $finish]],
            'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 7]];
    }

    public function testSendsStrictJsonSchemaRequest(): void
    {
        $this->http->push(200, $this->ok());
        $r = $this->provider()->complete($this->req(), 'gpt-x');

        $this->assertSame('{"a":"b"}', $r->text);
        $this->assertSame([11, 7], [$r->tokensIn, $r->tokensOut]);
        $sent = json_decode($this->http->requests[0]['body'], true);
        $this->assertSame('https://api.example.test/v1/chat/completions', $this->http->requests[0]['url']);
        $this->assertSame('json_schema', $sent['response_format']['type']);
        $this->assertTrue($sent['response_format']['json_schema']['strict']);
        $this->assertSame(300, $sent['max_completion_tokens']);
        $this->assertSame(0.2, $sent['temperature']);
        $this->assertSame(['system', 'user'], array_column($sent['messages'], 'role'));
        $this->assertContains('Authorization: Bearer ' . self::KEY, $this->http->requests[0]['headers']);
    }

    public function testRetries429HonouringRetryAfter(): void
    {
        $this->http->push(429, ['error' => ['message' => 'Rate limit', 'code' => 'rate_limit_exceeded']], ['retry-after' => '7'])
                   ->push(503, 'oops')
                   ->push(200, $this->ok());
        $this->provider()->complete($this->req(), 'gpt-x');
        $this->assertCount(3, $this->http->requests);
        $this->assertGreaterThanOrEqual(7.0, $this->sleeps[0]);
        $this->assertCount(2, $this->sleeps);
    }

    public function testGivesUpAfterMaxRetriesAsRetryable(): void
    {
        $this->http->push(0, '')->push(0, '')->push(0, '');
        try {
            $this->provider(2)->complete($this->req(), 'gpt-x');
            $this->fail('expected');
        } catch (AiException $e) {
            $this->assertSame('network', $e->errorCode);
            $this->assertTrue($e->retryable);
        }
        $this->assertCount(3, $this->http->requests);
    }

    public function testQuotaExhaustedIsNotRetried(): void
    {
        $this->http->push(429, ['error' => ['message' => 'You exceeded your current quota', 'code' => 'insufficient_quota']]);
        try {
            $this->provider()->complete($this->req(), 'gpt-x');
            $this->fail('expected');
        } catch (AiException $e) {
            $this->assertSame('insufficient_quota', $e->errorCode);
            $this->assertFalse($e->retryable);
        }
        $this->assertCount(1, $this->http->requests);
    }

    public function testBadRequestNotRetriedAndKeyNeverInMessage(): void
    {
        $this->http->push(401, ['error' => ['message' => 'Incorrect API key provided: ' . self::KEY, 'code' => 'invalid_api_key']]);
        try {
            $this->provider()->complete($this->req(), 'gpt-x');
            $this->fail('expected');
        } catch (AiException $e) {
            $this->assertStringNotContainsString(substr(self::KEY, 3), $e->getMessage());
            $this->assertFalse($e->retryable);
        }
    }

    public function testRefusalAndTruncationAreErrors(): void
    {
        $this->http->push(200, ['choices' => [['message' => ['content' => null, 'refusal' => 'I cannot help'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2]]);
        try {
            $this->provider()->complete($this->req(), 'gpt-x');
            $this->fail('expected');
        } catch (AiException $e) {
            $this->assertSame('refused', $e->errorCode);
            $this->assertSame(5, $e->response->tokensIn);
        }

        $this->http->push(200, $this->ok('{"a":"b', 'length'));
        $this->expectExceptionObject(new AiException('truncated', 'The answer was cut off at the output-token limit.'));
        $this->provider()->complete($this->req(), 'gpt-x');
    }

    public function testMissingKeyAndRealNetworkAreRefusedInTests(): void
    {
        try {
            (new OpenAiProvider('', $this->http))->complete($this->req(), 'gpt-x');
            $this->fail('expected');
        } catch (AiConfigException) {
        }
        $this->expectExceptionObject(new AiException('integrations_disabled', 'Real AI calls are disabled in this environment.'));
        (new OpenAiProvider(self::KEY, new CurlTransport()))->complete($this->req(), 'gpt-x');
    }

    public function testEmbeddingsRequestAndAnswer(): void
    {
        $this->http->push(200, ['model' => 'text-embedding-3-small', 'usage' => ['prompt_tokens' => 7],
            'data' => [['index' => 1, 'embedding' => [0.0, 1.0, 0.0]], ['index' => 0, 'embedding' => [1.0, 0.0, 0.0]]]]);
        $r = $this->provider()->embed(['first title', 'second title'], 'text-embedding-3-small', 3);
        $body = json_decode($this->http->requests[0]['body'], true);
        $this->assertStringEndsWith('/embeddings', $this->http->requests[0]['url']);
        $this->assertSame(['model' => 'text-embedding-3-small', 'input' => ['first title', 'second title'], 'dimensions' => 3], $body);
        $this->assertSame([[1.0, 0.0, 0.0], [0.0, 1.0, 0.0]], $r['vectors'], 'kept in input order');
        $this->assertSame(7, $r['tokens']);

        $this->http->push(200, ['data' => [['index' => 0, 'embedding' => [1.0, 0.0]]]]);
        $this->expectException(AiException::class);
        $this->provider()->embed(['x'], 'text-embedding-3-small', 3);
    }
}
