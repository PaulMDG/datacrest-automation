<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Health\HealthCheck;

/** Read-only status report. Exit code 1 when a check fails (usable from monitoring). */
class Health extends AutomationCommand
{
    protected $name        = 'automation:health';
    protected $description = 'Show automation status (read-only). --live also checks that OpenAI answers.';
    protected $usage       = 'automation:health [--live]';
    protected $options     = ['--live' => 'Also contact OpenAI (no tokens used)'];

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $results = $this->c()->health()->run(CLI::getOption('live') !== null);
        $colour  = ['ok' => 'green', 'warn' => 'yellow', 'fail' => 'red'];
        foreach ($results as $r) {
            CLI::write(str_pad(strtoupper($r['status']), 5) . ' ' . str_pad($r['check'], 20) . ' ' . $r['detail'], $colour[$r['status']]);
        }

        return HealthCheck::worst($results) === 'fail' ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
