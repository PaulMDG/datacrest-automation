<?php

namespace Datacrest\Automation\Modules\AutoCourse\Jobs;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;

/** auto_course.generate — writes, reviews, validates and (within limits) revises one course. */
final class GenerateHandler implements JobHandler
{
    public function __construct(private readonly GenerationService $service)
    {
    }

    public static function fromContainer(Container $c): self
    {
        return new self(AutoCourseServices::for($c)->generations());
    }

    public function handle(Job $job): ?array
    {
        return $this->service->runJob($job);
    }
}
