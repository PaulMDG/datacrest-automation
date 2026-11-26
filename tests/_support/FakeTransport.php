<?php

namespace Datacrest\Automation\Tests\Support;

use Datacrest\Automation\Foundation\Ai\Http\HttpResponse;
use Datacrest\Automation\Foundation\Ai\Http\HttpTransport;

/** Scripted HTTP transport (no network). */
final class FakeTransport implements HttpTransport
{
    /** @var list<HttpResponse> */
    public array $queue = [];

    /** @var list<array{method: string, url: string, headers: list<string>, body: ?string}> */
    public array $requests = [];

    public function push(int $status, array|string $body, array $headers = []): self
    {
        $this->queue[] = new HttpResponse($status, is_array($body) ? json_encode($body) : $body, $headers, $status === 0 ? 'Operation timed out' : null);

        return $this;
    }

    public function request(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');

        return array_shift($this->queue) ?? throw new \LogicException('FakeTransport: no scripted response left');
    }
}
