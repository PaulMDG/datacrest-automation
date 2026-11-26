<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Throwable;

/**
 * Queue recommendation requests from the command line, or run the schedule (mode C) from cron:
 *   automation:recommend --area 12 --count 3 [--duration 5] [--mode gap]
 *   automation:recommend --mode gap --count 5            (whole catalogue)
 *   automation:recommend --scheduled                     (does nothing unless scheduled recommendations are enabled)
 * The worker (automation:work) then runs the queued job.
 */
class Recommend extends AutomationCommand
{
    protected $name        = 'automation:recommend';
    protected $description = 'Queue AUTO_COURSE recommendations (or run the schedule with --scheduled).';
    protected $usage       = 'automation:recommend --area <facultyID> --count <n> [--duration 5|10] [--mode manual|gap] [--audience ..] [--industry ..] [--instructions ..] | --scheduled';

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $svc = AutoCourseServices::for($this->c())->recommendations();
        try {
            if (CLI::getOption('scheduled') !== null) {
                $r = $svc->runSchedule();
                CLI::write('Schedule: ' . $r['status'] . (isset($r['jobs']) ? ' (jobs ' . implode(', ', $r['jobs']) . ')' : ''));

                return EXIT_SUCCESS;
            }
            $ids = $svc->request([
                'mode'         => (string) (CLI::getOption('mode') ?? 'manual'),
                'area_id'      => (int) (CLI::getOption('area') ?? 0),
                'count'        => (int) (CLI::getOption('count') ?? 3),
                'duration'     => (int) (CLI::getOption('duration') ?? 0),
                'audience'     => (string) (CLI::getOption('audience') ?? ''),
                'industry'     => (string) (CLI::getOption('industry') ?? ''),
                'instructions' => (string) (CLI::getOption('instructions') ?? ''),
            ], Actor::cli());
            CLI::write('Queued job(s): ' . implode(', ', $ids) . '. Run automation:work (or wait for the worker cron).', 'green');
        } catch (Throwable $e) {
            return $this->fail($e->getMessage());
        }

        return EXIT_SUCCESS;
    }
}
