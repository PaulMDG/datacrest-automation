<?php

namespace Datacrest\Automation\Foundation\Modules;

use Datacrest\Automation\Foundation\Auth\PermissionService;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;

/**
 * Single place that decides whether a module may be used. Checked by the route filter, controller actions,
 * jobs and CLI commands.
 *
 *  available   = module registered + enabled, brand entitlement on, feature flag "<module>.enabled" on
 *  operational = available AND not paused (global "automation.paused", "<module>.paused", entitlement paused)
 *
 * Viewing needs "available"; anything that changes data, calls AI or runs jobs needs "operational".
 */
class ModuleGate
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly EntitlementRepository $entitlements,
        private readonly SettingsRepository $settings,
        private readonly PermissionService $permissions,
    ) {
    }

    public static function flagPrefix(string $module): string
    {
        return strtolower($module);
    }

    /** @return string|null reason it is unavailable, or null when available */
    public function unavailableReason(string $module): ?string
    {
        if ($module === ModuleRegistry::FOUNDATION) {
            return null;
        }
        if (! $this->registry->isEnabled($module)) {
            return "{$module} is not installed";
        }
        $e = $this->entitlements->get($module);
        if (! $e || ! (int) $e['enabled']) {
            return "{$module} is not enabled for this brand";
        }
        if (! $this->settings->bool(self::flagPrefix($module) . '.enabled')) {
            return "{$module} feature flag is off";
        }

        return null;
    }

    /** @return string|null reason it cannot run work now, or null when it can */
    public function pausedReason(string $module): ?string
    {
        if ($this->settings->bool('automation.paused')) {
            return 'automation is paused (emergency stop)';
        }
        if ($module === ModuleRegistry::FOUNDATION) {
            return null;
        }
        if ($r = $this->unavailableReason($module)) {
            return $r;
        }
        if ($this->settings->bool(self::flagPrefix($module) . '.paused') || (int) ($this->entitlements->get($module)['paused'] ?? 0)) {
            return "{$module} is paused";
        }

        return null;
    }

    public function isAvailable(string $module): bool
    {
        return $this->unavailableReason($module) === null;
    }

    public function isOperational(string $module): bool
    {
        return $this->pausedReason($module) === null;
    }

    /** For viewing. */
    public function assertAvailable(string $module, ?int $userId = null, ?string $permission = null): void
    {
        if ($r = $this->unavailableReason($module)) {
            throw new ModuleUnavailableException($r);
        }
        $this->assertPermission($userId, $permission);
    }

    /** For changes, AI calls, jobs. $userId null = system/CLI actor (module state still enforced). */
    public function assert(string $module, ?int $userId = null, ?string $permission = null): void
    {
        if ($r = $this->pausedReason($module)) {
            throw new ModuleUnavailableException($r);
        }
        $this->assertPermission($userId, $permission);
    }

    private function assertPermission(?int $userId, ?string $permission): void
    {
        if ($permission !== null && $userId !== null && ! $this->permissions->has($userId, $permission)) {
            throw new PermissionDeniedException("Missing permission {$permission}");
        }
    }
}
