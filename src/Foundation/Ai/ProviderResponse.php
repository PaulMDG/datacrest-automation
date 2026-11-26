<?php

namespace Datacrest\Automation\Foundation\Ai;

/** Raw provider answer: text plus the token counts the provider reported. */
final class ProviderResponse
{
    public function __construct(
        public readonly string $text,
        public readonly int $tokensIn,
        public readonly int $tokensOut,
        public readonly string $model,
        public readonly ?string $requestId = null,
        public readonly ?string $finishReason = null,
    ) {
    }
}
