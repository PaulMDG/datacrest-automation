<?php

namespace Datacrest\Automation\Foundation\Ai;

/** AI is not configured for this brand (key, model price or budget missing). Not retryable until an admin acts. */
class AiConfigException extends AiException
{
    public function __construct(string $message)
    {
        parent::__construct('not_configured', $message, false);
    }
}
