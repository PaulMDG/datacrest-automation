<?php

namespace Datacrest\Automation\Foundation\Ai;

use Closure;
use Datacrest\Automation\Foundation\Ai\Http\HttpResponse;
use Datacrest\Automation\Foundation\Ai\Http\HttpTransport;
use Datacrest\Automation\Foundation\Support\Util;

/**
 * OpenAI Chat Completions with Structured Outputs (response_format json_schema, strict).
 *
 * Retries 408/409/429/5xx and transport errors with exponential backoff + jitter, honouring Retry-After (capped).
 * 429 "insufficient_quota" and other 4xx are not retried. The API key is only ever placed in the Authorization
 * header; it never appears in exceptions, logs or stored errors.
 */
class OpenAiProvider implements AiProvider, EmbeddingProvider
{
    private const RETRY_STATUS = [0, 408, 409, 429, 500, 502, 503, 504];

    private Closure $sleep;

    public function __construct(
        private readonly string $apiKey,
        private readonly HttpTransport $http,
        private readonly string $baseUrl = 'https://api.openai.com/v1',
        private readonly int $timeout = 90,
        private readonly int $maxRetries = 3,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (float $s): void { usleep((int) ($s * 1_000_000)); };
    }

    public function complete(AiRequest $request, string $model): ProviderResponse
    {
        $body = [
            'model'                 => $model,
            'messages'              => [
                ['role' => 'system', 'content' => $request->system],
                ['role' => 'user', 'content' => $request->user],
            ],
            'response_format'       => ['type' => 'json_schema', 'json_schema' => [
                'name' => $request->schemaName, 'schema' => self::providerSchema($request->schema), 'strict' => true,
            ]],
            'max_completion_tokens' => $request->maxOutputTokens,
        ];
        if ($request->temperature !== null) {
            $body['temperature'] = $request->temperature;
        }

        $r = $this->send('POST', '/chat/completions', Util::json($body));
        $j = json_decode($r->body, true);
        if (! is_array($j) || ! isset($j['choices'][0]['message'])) {
            throw new AiException('bad_response', 'The AI provider returned an unreadable answer.', true);
        }

        $msg  = $j['choices'][0]['message'];
        $resp = new ProviderResponse(
            (string) ($msg['content'] ?? ''),
            (int) ($j['usage']['prompt_tokens'] ?? 0),
            (int) ($j['usage']['completion_tokens'] ?? 0),
            (string) ($j['model'] ?? $model),
            $j['id'] ?? null,
            $j['choices'][0]['finish_reason'] ?? null,
        );
        if (! empty($msg['refusal'])) {
            throw new AiException('refused', 'The model refused: ' . mb_substr((string) $msg['refusal'], 0, 200), false, $resp);
        }
        if ($resp->finishReason === 'length') {
            throw new AiException('truncated', 'The answer was cut off at the output-token limit.', false, $resp);
        }

        return $resp;
    }

    /**
     * Strict mode does not accept every JSON-Schema keyword (string lengths in particular). They are removed from what
     * is sent; AiClient still enforces the full schema locally on the answer.
     */
    public static function providerSchema(array $schema): array
    {
        $out = [];
        foreach ($schema as $k => $v) {
            if ($k === 'minLength' || $k === 'maxLength') {
                continue;
            }
            $out[$k] = is_array($v) && $k !== 'enum' && $k !== 'required' && $k !== 'type' ? self::providerSchema($v) : $v;
        }

        return $out;
    }

    public function embed(array $inputs, string $model, int $dimensions): array
    {
        $r = $this->send('POST', '/embeddings', Util::json(['model' => $model, 'input' => array_values($inputs), 'dimensions' => $dimensions]));
        $j = json_decode($r->body, true);
        if (! is_array($j) || ! isset($j['data']) || count($j['data']) !== count($inputs)) {
            throw new AiException('bad_response', 'The AI provider returned an unreadable embedding answer.', true);
        }
        $vectors = [];
        foreach ($j['data'] as $d) {
            $v = $d['embedding'] ?? null;
            if (! is_array($v) || count($v) !== $dimensions) {
                throw new AiException('bad_response', 'The AI provider returned an embedding of the wrong size.', true);
            }
            $vectors[(int) ($d['index'] ?? count($vectors))] = array_map('floatval', $v);
        }
        ksort($vectors);

        return ['vectors' => array_values($vectors), 'tokens' => (int) ($j['usage']['prompt_tokens'] ?? 0), 'model' => (string) ($j['model'] ?? $model)];
    }

    public function ping(): ?string
    {
        try {
            $this->send('GET', '/models?limit=1', null, 0);

            return null;
        } catch (AiException $e) {
            return $e->getMessage();
        }
    }

    private function send(string $method, string $path, ?string $body, ?int $retries = null): HttpResponse
    {
        // Automated tests set this to 0: the real network transport is then refused (fake transports still work).
        if (getenv('AUTOMATION_ALLOW_REAL_INTEGRATIONS') === '0' && $this->http instanceof \Datacrest\Automation\Foundation\Ai\Http\CurlTransport) {
            throw new AiException('integrations_disabled', 'Real AI calls are disabled in this environment.', false);
        }
        if ($this->apiKey === '') {
            throw new AiConfigException('OpenAI API key is not set for this site.');
        }
        $retries ??= $this->maxRetries;
        $headers  = ['Authorization: Bearer ' . $this->apiKey, 'Content-Type: application/json'];

        for ($attempt = 0; ; $attempt++) {
            $r = $this->http->request($method, rtrim($this->baseUrl, '/') . $path, $headers, $body, $this->timeout);
            if ($r->status >= 200 && $r->status < 300) {
                return $r;
            }

            $err       = json_decode($r->body, true)['error'] ?? [];
            $code      = (string) ($err['code'] ?? $err['type'] ?? '');
            $retryable = in_array($r->status, self::RETRY_STATUS, true) && $code !== 'insufficient_quota';
            if (! $retryable || $attempt >= $retries) {
                $what = $r->status === 0 ? 'network error (' . Util::safeError((string) $r->transportError, 120) . ')' : "HTTP {$r->status}";
                $msg  = Util::safeError((string) ($err['message'] ?? ''), 200);

                throw new AiException(
                    $r->status === 0 ? 'network' : ($code !== '' ? substr($code, 0, 40) : 'http_' . $r->status),
                    "AI provider error: {$what}" . ($msg !== '' ? " — {$msg}" : ''),
                    $retryable || $r->status === 0,
                );
            }

            $wait = min(30.0, 2 ** $attempt + mt_rand(0, 500) / 1000);
            $ra   = $r->headers['retry-after'] ?? null;
            if ($ra !== null && is_numeric($ra)) {
                $wait = min(60.0, max($wait, (float) $ra));
            }
            ($this->sleep)($wait);
        }
    }
}
