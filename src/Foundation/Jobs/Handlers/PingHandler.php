<?php

namespace Datacrest\Automation\Foundation\Jobs\Handlers;

use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;

/** Foundation self-test job: proves the queue and worker run end to end. Touches nothing else. */
final class PingHandler implements JobHandler
{
    public function handle(Job $job): ?array
    {
        return ['pong' => true, 'attempt' => $job->attempt];
    }
}
