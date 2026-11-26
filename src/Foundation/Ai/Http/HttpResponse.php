<?php

namespace Datacrest\Automation\Foundation\Ai\Http;

final class HttpResponse
{
    /** @param array<string, string> $headers lower-case names */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly ?string $transportError = null,
    ) {
    }
}
