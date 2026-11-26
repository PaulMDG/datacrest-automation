<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Throwable;

/**
 * Summary e-mail (setting notify.digest = daily | weekly). Cron once a day, e.g. 07:00:
 *   automation:digest            sends if due (weekly: Mondays), never twice for the same period
 *   automation:digest --preview  prints today's summary, sends nothing
 *   automation:digest --now      sends now (to notify.recipients), whatever the setting
 */
class Digest extends AutomationCommand
{
    protected $name        = 'automation:digest';
    protected $description = 'Send the AUTO_COURSE summary e-mail when it is due (or --preview / --now).';
    protected $usage       = 'automation:digest [--preview] [--now] [--weekly]';

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $d = AutoCourseServices::for($this->c())->digest();
        try {
            if (CLI::getOption('preview') !== null) {
                [$subject, $text] = $d->compose(CLI::getOption('weekly') !== null ? 7 : 1);
                CLI::write($subject, 'green');
                CLI::write($text);

                return EXIT_SUCCESS;
            }
            $r = $d->runIfDue(CLI::getOption('now') !== null);
            if (! in_array($r['status'], ['off', 'not_due', 'already_sent'], true)) {
                CLI::write(date('Y-m-d H:i:s') . ' digest: ' . $r['status'] . (isset($r['period']) ? ' (' . $r['period'] . ')' : ''));
            }

            return in_array($r['status'], ['failed', 'no_recipients'], true) ? EXIT_ERROR : EXIT_SUCCESS;
        } catch (Throwable $e) {
            return $this->fail(Util::safeError($e, 300));
        }
    }
}
