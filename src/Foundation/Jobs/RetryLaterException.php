<?php

namespace Datacrest\Automation\Foundation\Jobs;

/**
 * Put the job back in the queue for later. With $countsAsAttempt = false (budget reached, module paused,
 * waiting for the importer) the try does not use up one of the job's attempts.
 */
class RetryLaterException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $delaySeconds = 300, public readonly bool $countsAsAttempt = false)
    {
        parent::__construct($message);
    }
}
