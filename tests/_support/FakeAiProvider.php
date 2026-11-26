<?php

namespace Datacrest\Automation\Tests\Support;

use Datacrest\Automation\Foundation\Ai\AiProvider;
use Datacrest\Automation\Foundation\Ai\AiRequest;
use Datacrest\Automation\Foundation\Ai\ProviderResponse;

/** Scripted AI provider: returns queued responses (or throws queued exceptions) and records every call. */
final class FakeAiProvider implements AiProvider
{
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

    public function ping(): ?string
    {
        return null;
    }
}
