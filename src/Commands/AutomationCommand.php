<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Container;

/** Shared helpers for the automation:* commands. */
abstract class AutomationCommand extends BaseCommand
{
    protected $group = 'Automation';

    protected function c(): Container
    {
        return Container::shared();
    }

    protected function fail(string $msg): int
    {
        CLI::error($msg);

        return EXIT_ERROR;
    }

    protected function brandOrFail(): ?string
    {
        $code = $this->c()->brandCode();
        if ($code === '') {
            CLI::error('automation.brandCode is not set in this site\'s .env — the automation module is not configured here.');

            return null;
        }

        return $code;
    }
}
