<?php

namespace Datacrest\Automation\Foundation\Ai\Http;

/** Minimal HTTP client so providers can be tested with a fake transport (no network in tests). */
interface HttpTransport
{
    /** @param list<string> $headers */
    public function request(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse;
}
