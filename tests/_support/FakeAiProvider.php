<?php

namespace Datacrest\Automation\Tests\Support;

use Datacrest\Automation\Foundation\Ai\AiProvider;
use Datacrest\Automation\Foundation\Ai\AiRequest;
use Datacrest\Automation\Foundation\Ai\EmbeddingProvider;
use Datacrest\Automation\Foundation\Ai\ProviderResponse;

/**
 * Scripted AI provider: returns queued responses (or throws queued exceptions) and records every call.
 * Embeddings are deterministic "concept" vectors: words are mapped through CONCEPTS (so "government money" and
 * "public finance" mean the same), then hashed into the vector. Set $embedError to make embedding calls fail.
 */
final class FakeAiProvider implements AiProvider, EmbeddingProvider
{
    private const CONCEPTS = [
        'government' => 'public', 'state' => 'public', 'money' => 'finance', 'fiscal' => 'finance', 'financial' => 'finance',
        'managing' => 'manage', 'management' => 'manage', 'manager' => 'manage', 'and' => '', 'of' => '', 'for' => '', 'the' => '', 'in' => '',
    ];

    /** @var list<array{inputs: list<string>, model: string, dims: int}> */
    public array $embedCalls = [];

    public ?\Throwable $embedError = null;

    /** @var list<ProviderResponse|\Throwable> */
    public array $queue = [];

    /** @var list<array{request: AiRequest, model: string}> */
    public array $calls = [];

    public function willReturn(array $data, int $in = 1000, int $out = 500): self
    {
        $this->queue[] = new ProviderResponse(json_encode($data), $in, $out, 'gpt-test', 'req_1', 'stop');

        return $this;
    }

    public function willReturnText(string $text, int $in = 1000, int $out = 500): self
    {
        $this->queue[] = new ProviderResponse($text, $in, $out, 'gpt-test', 'req_1', 'stop');

        return $this;
    }

    public function willThrow(\Throwable $e): self
    {
        $this->queue[] = $e;

        return $this;
    }

    public function complete(AiRequest $request, string $model): ProviderResponse
    {
        $this->calls[] = compact('request', 'model');
        $next          = array_shift($this->queue) ?? throw new \LogicException('FakeAiProvider: no scripted response left');
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function embed(array $inputs, string $model, int $dimensions): array
    {
        $this->embedCalls[] = ['inputs' => $inputs, 'model' => $model, 'dims' => $dimensions];
        if ($this->embedError !== null) {
            throw $this->embedError;
        }
        $vectors = [];
        $tokens  = 0;
        foreach ($inputs as $text) {
            $v = array_fill(0, $dimensions, 0.0);
            foreach (preg_split('/[^a-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $w) {
                $c = self::CONCEPTS[$w] ?? $w;
                if ($c !== '') {
                    $v[crc32($c) % $dimensions] += 1.0;
                }
                $tokens++;
            }
            $vectors[] = $v;
        }

        return ['vectors' => $vectors, 'tokens' => $tokens, 'model' => $model];
    }

    public function ping(): ?string
    {
        return null;
    }
}
