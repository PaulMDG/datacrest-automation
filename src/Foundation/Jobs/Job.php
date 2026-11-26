<?php

namespace Datacrest\Automation\Foundation\Jobs;

/** A claimed job as seen by a handler. */
final class Job
{
    public function __construct(
        public readonly int $id,
        public readonly string $brandCode,
        public readonly string $moduleCode,
        public readonly string $type,
        public readonly array $payload,
        public readonly int $attempt,      // 1 = first try
        public readonly int $maxAttempts,
        public readonly ?string $correlationId,
        public readonly int $attemptRowId,
    ) {
    }

    public static function fromRow(array $r, int $attemptRowId): self
    {
        return new self((int) $r['id'], $r['brand_code'], $r['module_code'], $r['type'],
            json_decode((string) $r['payload'], true) ?: [], (int) $r['attempts'], (int) $r['max_attempts'],
            $r['correlation_id'], $attemptRowId);
    }
}
