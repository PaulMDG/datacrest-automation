<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Support\Uninstaller;
use Datacrest\Automation\Foundation\Support\Util;
use Throwable;

/**
 * Safe rollback of the module's tables (never the site's):
 *   automation:uninstall                 lists what is installed
 *   automation:uninstall --steps 1 --yes undoes the newest module migration only
 *   automation:uninstall --all --yes     removes every automation table (their data is lost: dump first)
 * Do not use `spark migrate:rollback` for the module: it works by batch and can undo the site's own migrations.
 */
class Uninstall extends AutomationCommand
{
    protected $name        = 'automation:uninstall';
    protected $description = 'Roll back only the automation module\'s migrations (newest first).';
    protected $usage       = 'automation:uninstall [--steps N | --all] [--yes]';

    public function run(array $params)
    {
        $u    = new Uninstaller(db_connect());
        $list = $u->installed();
        CLI::write(count($list) . ' automation migration(s) installed' . ($list ? ': ' . implode(', ', array_map(static fn ($r) => substr(strrchr($r['class'], '\\'), 1), $list)) : '.'));
        $steps = CLI::getOption('all') !== null ? null : (int) (CLI::getOption('steps') ?? 0);
        if ($steps === 0 || $list === []) {
            return EXIT_SUCCESS;
        }
        if (CLI::getOption('yes') === null) {
            return $this->fail('This drops automation tables and their data. Take a database dump first, then add --yes.');
        }
        try {
            foreach ($u->rollback($steps) as $class) {
                CLI::write('Rolled back ' . $class, 'yellow');
            }
        } catch (Throwable $e) {
            return $this->fail(Util::safeError($e, 300));
        }

        return EXIT_SUCCESS;
    }
}
