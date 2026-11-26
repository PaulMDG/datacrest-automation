<?php

namespace Datacrest\Automation\Foundation\Jobs;

/** Retrying cannot help (bad input, policy refusal): the job goes straight to "dead" for an admin to review. */
class PermanentJobException extends \RuntimeException
{
}
