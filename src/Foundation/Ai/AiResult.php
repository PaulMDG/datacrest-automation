<?php

namespace Datacrest\Automation\Foundation\Ai;

/** Validated AI output. $data matched the request's JSON schema; treat its strings as untrusted text all the same. */
final class AiResult
{
    public function __construct(
        public readonly array $data,
        public readonly string $model,
        public readonly int $tokensIn,
        public readonly int $tokensOut,
        public readonly float $costUsd,
        public readonly int $durationMs,
        public readonly int $usageLogId,
    ) {
    }
}
