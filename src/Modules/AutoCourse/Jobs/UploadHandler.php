<?php

namespace Datacrest\Automation\Modules\AutoCourse\Jobs;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Publish\PublishService;

/** auto_course.upload — builds the Word file and puts it in the folder the importer scans. */
final class UploadHandler implements JobHandler
{
    public function __construct(private readonly PublishService $service)
    {
    }

    public static function fromContainer(Container $c): self
    {
        return new self(AutoCourseServices::for($c)->publisher());
    }

    public function handle(Job $job): ?array
    {
        return $this->service->runUpload($job);
    }
}
