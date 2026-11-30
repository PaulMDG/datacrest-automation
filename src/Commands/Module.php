<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Modules\ModuleRegistry;
use Datacrest\Automation\Foundation\Support\Actor;
use Throwable;

/**
 * Turn a module on/off or pause it for this brand (audited).
 *   enable  = entitlement on + feature flag "<module>.enabled" on
 *   disable = both off (menu hidden, pages 404, its jobs wait)
 *   pause / resume = keep pages visible but stop new AI work and jobs
 *   stop / start   = EMERGENCY stop for all automation (automation.paused)
 */
class Module extends AutomationCommand
{
    protected $name        = 'automation:module';
    protected $description = 'Show, enable, disable, pause or resume an automation module; stop/start = emergency stop.';
    protected $usage       = 'automation:module status | enable|disable|pause|resume AUTO_COURSE|AUTO_SEO_GEO | stop | start';

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $c      = $this->c();
        $action = $params[0] ?? 'status';
        $code   = strtoupper((string) ($params[1] ?? 'AUTO_COURSE'));
        $actor  = Actor::cli();

        try {
            if (in_array($action, ['enable', 'disable', 'pause', 'resume'], true) && ! isset(ModuleRegistry::KNOWN[$code])) {
                return $this->fail("Unknown module {$code}.");
            }
            switch ($action) {
                case 'enable':
                case 'disable':
                    $on = $action === 'enable';
                    $c->entitlements()->setEnabled($code, $on, $actor);
                    $c->settings()->set(ModuleGate::flagPrefix($code) . '.enabled', $on, $actor);
                    break;

                case 'pause':
                case 'resume':
                    $c->entitlements()->setPaused($code, $action === 'pause', $actor);
                    break;

                case 'stop':
                case 'start':
                    $c->settings()->set('automation.paused', $action === 'stop', $actor);
                    break;

                case 'status':
                    break;

                default:
                    return $this->fail($this->usage);
            }
        } catch (Throwable $e) {
            return $this->fail($e->getMessage());
        }

        $c->settings()->refresh();
        foreach (array_keys(ModuleRegistry::KNOWN) as $m) {
            $why = $c->gate()->pausedReason($m);
            CLI::write(str_pad($m, 14) . ($why === null ? 'ON and running' : $why), $why === null ? 'green' : 'yellow');
        }
        CLI::write('Emergency stop: ' . ($c->settings()->bool('automation.paused') ? 'ON' : 'off'));

        return EXIT_SUCCESS;
    }
}
