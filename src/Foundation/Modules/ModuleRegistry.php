<?php

namespace Datacrest\Automation\Foundation\Modules;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use InvalidArgumentException;

/**
 * Registry of automation modules installed in this site: AUTO_COURSE (Phase One) and AUTO_SEO_GEO (Phase Two, from
 * milestone S1). The other future modules (AUTO_SOCIAL, AUTO_CONTENT, AUTO_MARKET, AUTO_LEAD) are NOT registered.
 * Registering only creates the module row; every module still starts disabled for the brand.
 */
class ModuleRegistry
{
    /** Pseudo-module for foundation housekeeping jobs (never shown in menus, no permissions). */
    public const FOUNDATION = 'FOUNDATION';

    /** @var array<string, array{name: string, version: string, depends_on: list<string>}> */
    public const KNOWN = [
        'AUTO_COURSE'  => ['name' => 'AI course recommendations and generation', 'version' => '0.1.0', 'depends_on' => []],
        'AUTO_SEO_GEO' => ['name' => 'SEO and AI-search monitoring', 'version' => '0.1.0', 'depends_on' => []],
    ];

    public function __construct(private readonly BaseConnection $db, private readonly Clock $clock)
    {
    }

    /** Idempotent: inserts the module (enabled = code available) or updates its version. */
    public function register(string $code): array
    {
        $def = self::KNOWN[$code] ?? throw new InvalidArgumentException("Unknown module {$code}. Only AUTO_COURSE and AUTO_SEO_GEO can be registered.");
        $now = $this->clock->sql();
        $this->db->query(
            'INSERT INTO automation_modules (code, name, version, enabled, depends_on, installed_at, updated_at)
             VALUES (?, ?, ?, 1, ?, ?, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), version = VALUES(version), depends_on = VALUES(depends_on), updated_at = VALUES(updated_at)',
            [$code, $def['name'], $def['version'], Util::json($def['depends_on']), $now, $now]
        );

        return $this->get($code);
    }

    public function get(string $code): ?array
    {
        return $this->db->table('automation_modules')->where('code', $code)->get()->getRowArray() ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->table('automation_modules')->orderBy('code')->get()->getResultArray();
    }

    public function isEnabled(string $code): bool
    {
        $m = $this->get($code);
        if (! $m || ! (int) $m['enabled']) {
            return false;
        }
        foreach (json_decode((string) $m['depends_on'], true) ?: [] as $dep) {
            if (! $this->isEnabled($dep)) {
                return false;
            }
        }

        return true;
    }
}
