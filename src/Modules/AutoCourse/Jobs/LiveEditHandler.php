<?php

namespace Datacrest\Automation\Modules\AutoCourse\Jobs;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Publish\LiveEditService;

/** auto_course.live_edit — the AI edits a course that is already on the website; applied when it passes (see LiveEditService). */
final class LiveEditHandler implements JobHandler
{
    public function __construct(private readonly LiveEditService $service)
    {
    }

    public static function fromContainer(Container $c): self
    {
        return new self(AutoCourseServices::for($c)->liveEdits());
    }

    public function handle(Job $job): ?array
    {
        return $this->service->runJob($job);
    }
}
