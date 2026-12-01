<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Throwable;

/**
 * Runs due automation jobs, then exits. Meant for cron every minute; a lock file stops overlapping runs:
 *   * * * * * cd <site>/core && php8.5 spark automation:work --max-seconds 55 >> writable/logs/automation-worker.log 2>&1
 */
class Work extends AutomationCommand
{
    protected $name        = 'automation:work';
    protected $description = 'Process queued automation jobs for up to --max-seconds (default 55).';
    protected $usage       = 'automation:work [--max-seconds 55] [--max-jobs 50] [--quiet]';
    protected $options     = ['--max-seconds' => 'Stop after this many seconds (default 55)', '--max-jobs' => 'Stop after this many jobs (default 50)', '--quiet' => 'Only print a summary when something happened'];

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $lockFile = WRITEPATH . 'automation-worker.lock';
        $fh       = fopen($lockFile, 'c');
        if ($fh === false || ! flock($fh, LOCK_EX | LOCK_NB)) {
            return EXIT_SUCCESS; // another worker is still running — normal under cron
        }

        $quiet = CLI::getOption('quiet') !== null;
        try {
            $sum = $this->c()->worker($quiet ? null : static function (string $m): string {
                CLI::write(gmdate('H:i:s') . ' ' . $m);

                return $m;
            })->run(
                max(1, (int) (CLI::getOption('max-seconds') ?? 55)),
                max(1, (int) (CLI::getOption('max-jobs') ?? 50)),
                (int) $this->c()->settings()->get('jobs.lease_seconds', 300),
            );
        } catch (Throwable $e) {
            return $this->fail('Worker error: ' . $e->getMessage());
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }

        // Title list: start waiting titles while today's generation limit has room (they run on the next worker pass).
        try {
            $list = AutoCourseServices::for($this->c())->titleList();
            if ($list->hasWaiting()) {
                $f = $list->feed();
                if ($f['queued'] || $f['skipped']) {
                    CLI::write(gmdate('Y-m-d H:i:s') . " UTC title list: started {$f['queued']}, skipped {$f['skipped']}, waiting {$f['waiting']}");
                }
            }
        } catch (Throwable $e) {
            CLI::write(gmdate('Y-m-d H:i:s') . ' UTC title list: ' . \Datacrest\Automation\Foundation\Support\Util::safeError($e, 300));
        }

        if (! $quiet || $sum['processed'] > 0 || $sum['recovered'] > 0) {
            CLI::write(gmdate('Y-m-d H:i:s') . " UTC worker: processed {$sum['processed']} (done {$sum['done']}, retry {$sum['retried']}, dead {$sum['dead']}, put back {$sum['released']}), recovered {$sum['recovered']}, stopped: {$sum['stopped']}");
        }

        return EXIT_SUCCESS;
    }
}
