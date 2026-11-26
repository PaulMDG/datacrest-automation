<?php

namespace Datacrest\Automation\Foundation\Google;

use RuntimeException;

/** A Google call failed. The message never contains tokens or keys; $retryable is true for 429/5xx/timeouts. */
final class GoogleException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly bool $retryable = false)
    {
        parent::__construct($message, $status);
    }
}
