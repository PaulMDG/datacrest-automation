<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Modules\ModuleRegistry;
use Datacrest\Automation\Foundation\Support\Actor;
use Throwable;

/**
 * Creates the automation tables (migrations in the module namespace), registers AUTO_COURSE and AUTO_SEO_GEO, writes the
 * brand row from .env and creates DISABLED entitlements. Safe to run again. Changes no existing site table.
 */
class Install extends AutomationCommand
{
    protected $name        = 'automation:install';
    protected $description = 'Create/upgrade the automation tables and register the brand, AUTO_COURSE and AUTO_SEO_GEO (both stay OFF).';
    protected $usage       = 'automation:install';

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $c = $this->c();

        try {
            $runner = service('migrations');
            $runner->setNamespace('Datacrest\Automation');
            if (! $runner->latest()) {
                return $this->fail('Migrations did not complete.');
            }
            CLI::write('Tables: up to date', 'green');

            $sheet = class_exists(\Config\CourseImport::class) ? (string) (config(\Config\CourseImport::class)->spreadsheetId ?? '') : '';
            [$before, $after] = $c->brands()->syncFromConfig($sheet);
            $c->audit()->log(Actor::cli(), $before ? 'brand.updated' : 'brand.created', 'brand', $after['code'], $before, $after);
            CLI::write("Brand: {$after['code']} — {$after['name']} ({$after['base_url']})", 'green');

            foreach (array_keys(ModuleRegistry::KNOWN) as $code) {
                $m = $c->registry()->register($code);
                $e = $c->entitlements()->ensure($code);
                CLI::write("Module: {$code} v{$m['version']} registered; for this brand: " . ((int) $e['enabled'] ? 'ENABLED' : 'disabled'), 'green');
            }
            $c->audit()->log(Actor::cli(), 'automation.installed', 'module', 'AUTO_COURSE');
        } catch (Throwable $e) {
            return $this->fail('Install failed: ' . $e->getMessage());
        }

        CLI::newLine();
        CLI::write('Next steps (nothing runs until you do them):');
        CLI::write('  php spark automation:permission grant <userID> auto_course.view');
        CLI::write('  php spark automation:setting set ai.prices \'{"gpt-4o-mini":{"input_per_1m":…,"output_per_1m":…}}\'');
        CLI::write('  php spark automation:setting set ai.budget.daily_usd 2   (and ai.budget.monthly_usd)');
        CLI::write('  php spark automation:module enable AUTO_COURSE');
        CLI::write('  php spark automation:health');
        CLI::write('SEO (AUTO_SEO_GEO, also off): automation:permission grant <userID> auto_seo_geo.view, then automation:module enable AUTO_SEO_GEO');

        return EXIT_SUCCESS;
    }
}
