<?php

namespace Datacrest\Automation\Foundation\Ai;

/** The prompt contained data that must never be sent to an AI provider (personal data, credentials). */
class DataPolicyException extends AiException
{
    public function __construct(string $message)
    {
        parent::__construct('data_policy', $message, false);
    }
}
