<?php

namespace Datacrest\Automation\Foundation\Ai;

/** The call would exceed the daily or monthly budget. Jobs stay queued (not failed) until the budget allows. */
class BudgetExceededException extends AiException
{
    public function __construct(string $message, public readonly int $retryAfterSeconds)
    {
        parent::__construct('budget_exceeded', $message, true);
    }
}
