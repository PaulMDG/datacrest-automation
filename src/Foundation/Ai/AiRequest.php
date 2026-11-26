<?php

namespace Datacrest\Automation\Foundation\Ai;

use InvalidArgumentException;

/**
 * One structured AI call. The answer must match $schema (OpenAI json_schema, strict mode) and is validated again
 * locally. $user carries only catalogue data / admin instructions, quoted as data by the prompt templates.
 */
final class AiRequest
{
    public function __construct(
        public readonly string $task,            // e.g. auto_course.recommend (selects the model in settings ai.models)
        public readonly string $promptVersion,   // e.g. recommend.v1 — stored with usage for traceability
        public readonly string $system,
        public readonly string $user,
        public readonly string $schemaName,
        public readonly array $schema,
        public readonly int $maxOutputTokens = 2000,
        public readonly ?float $temperature = null,
        public readonly string $module = 'AUTO_COURSE',
        public readonly ?int $jobId = null,
        public readonly ?string $correlationId = null,
    ) {
        if (! preg_match('/^[a-z0-9_.]{3,64}$/', $task) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $schemaName)) {
            throw new InvalidArgumentException('Invalid AI task or schema name.');
        }
        if ($maxOutputTokens < 1 || $maxOutputTokens > 32000) {
            throw new InvalidArgumentException('maxOutputTokens out of range.');
        }
    }

    /** Rough input-token estimate used for the budget reservation (≈ 3.5 characters per token, rounded up). */
    public function estimatedInputTokens(): int
    {
        return (int) ceil((mb_strlen($this->system) + mb_strlen($this->user) + strlen(json_encode($this->schema))) / 3.5) + 50;
    }
}
