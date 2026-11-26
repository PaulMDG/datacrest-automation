<?php

namespace Datacrest\Automation\Foundation\Ai;

/**
 * An AI call failed. $errorCode is a short stable code (stored in ai_usage_logs and job errors);
 * $retryable tells the job queue whether trying again later can help.
 */
class AiException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $retryable = false,
        public readonly ?ProviderResponse $response = null,
    ) {
        parent::__construct($message);
    }
}
