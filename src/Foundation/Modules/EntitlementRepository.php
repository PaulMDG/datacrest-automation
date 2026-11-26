<?php

namespace Datacrest\Automation\Foundation\Modules;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;

/**
 * Which modules this brand may use. Local only: there is no remote licence server and nothing here can
 * switch off existing site features — it only controls the automation module itself.
 */
class EntitlementRepository
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    public function get(string $module): ?array
    {
        return $this->db->table('automation_module_entitlements')
            ->where(['brand_code' => $this->brandCode, 'module_code' => $module])->get()->getRowArray() ?: null;
    }

    /** Creates a disabled entitlement if none exists (install). */
    public function ensure(string $module): array
    {
        $now = $this->clock->sql();
        $this->db->query(
            'INSERT IGNORE INTO automation_module_entitlements (brand_code, module_code, enabled, paused, created_at, updated_at)
             VALUES (?, ?, 0, 0, ?, ?)',
            [$this->brandCode, $module, $now, $now]
        );

        return $this->get($module);
    }

    public function setEnabled(string $module, bool $on, Actor $actor): void
    {
        $this->change($module, ['enabled' => $on ? 1 : 0], $actor, $on ? 'module.enabled' : 'module.disabled');
    }

    public function setPaused(string $module, bool $paused, Actor $actor): void
    {
        $this->change($module, ['paused' => $paused ? 1 : 0], $actor, $paused ? 'module.paused' : 'module.resumed');
    }

    private function change(string $module, array $fields, Actor $actor, string $action): void
    {
        $before = $this->ensure($module);
        $this->db->table('automation_module_entitlements')
            ->where(['brand_code' => $this->brandCode, 'module_code' => $module])
            ->update($fields + ['updated_by' => $actor->userId, 'updated_at' => $this->clock->sql()]);
        $this->audit?->log($actor, $action, 'module', $module,
            array_intersect_key($before, $fields), $fields);
    }
}
