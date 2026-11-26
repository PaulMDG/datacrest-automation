<?php

namespace Datacrest\Automation\Foundation\Jobs;

/**
 * Handles one job type. Must be idempotent: a job can run again after a crash or lease expiry, so check what is
 * already done before doing it (e.g. look up an existing upload by its automation id).
 *
 * Throw RetryLaterException to try again later, PermanentJobException to stop at once (dead-letter),
 * any other exception counts as a failed attempt and is retried with backoff until max_attempts.
 */
interface JobHandler
{
    /** @return array|null small JSON-able result stored on the job */
    public function handle(Job $job): ?array;
}
