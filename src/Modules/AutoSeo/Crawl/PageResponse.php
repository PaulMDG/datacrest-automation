<?php

namespace Datacrest\Automation\Modules\AutoSeo\Crawl;

final class PageResponse
{
    /** @param array<string, string> $headers lower-case names */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
        public readonly int $ttfbMs = 0,
        public readonly ?string $error = null,
    ) {
    }
}
