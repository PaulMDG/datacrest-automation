<?php

namespace Datacrest\Automation\Modules\AutoCourse\Jobs;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Jobs\Job;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Recommend\RecommendationService;

/** auto_course.recommend — asks the AI for lightweight proposals for one area and stores them for review. */
final class RecommendHandler implements JobHandler
{
    public function __construct(private readonly RecommendationService $service)
    {
    }

    public static function fromContainer(Container $c): self
    {
        return new self(AutoCourseServices::for($c)->recommendations());
    }

    public function handle(Job $job): ?array
    {
        return $this->service->runJob($job);
    }
}
