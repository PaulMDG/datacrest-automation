<?php

namespace Datacrest\Automation\Foundation\Settings;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use InvalidArgumentException;

/**
 * Brand settings: values saved in automation_settings override Config\Automation::$defaults.
 * Keys starting with "system." are internal state (heartbeats, alert markers) and cannot be set by admins.
 * Secrets are never stored here.
 */
class SettingsRepository
{
    private ?array $cache = null;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly array $defaults,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->load();

        return array_key_exists($key, $all) ? $all[$key] : ($this->defaults[$key] ?? $default);
    }

    public function bool(string $key): bool
    {
        return filter_var($this->get($key, false), FILTER_VALIDATE_BOOL);
    }

    /** @return array<string, array{value: mixed, source: string}> defaults merged with saved values (system.* excluded) */
    public function all(): array
    {
        $out = [];
        foreach ($this->defaults as $k => $v) {
            $out[$k] = ['value' => $v, 'source' => 'default'];
        }
        foreach ($this->load() as $k => $v) {
            if (! str_starts_with($k, 'system.')) {
                $out[$k] = ['value' => $v, 'source' => 'saved'];
            }
        }
        ksort($out);

        return $out;
    }

    /** Admin change (audited). */
    public function set(string $key, mixed $value, Actor $actor): void
    {
        $this->assertAdminKey($key);
        $before = $this->get($key);
        $this->write($key, $value, $actor->userId);
        $this->audit?->log($actor, 'setting.changed', 'setting', $key, ['value' => $before], ['value' => $value]);
    }

    /** Admin reset to default (audited). */
    public function unset(string $key, Actor $actor): void
    {
        $this->assertAdminKey($key);
        $before = $this->get($key);
        $this->db->table('automation_settings')->where(['brand_code' => $this->brandCode, 'setting_key' => $key])->delete();
        $this->cache = null;
        $this->audit?->log($actor, 'setting.reset', 'setting', $key, ['value' => $before], ['value' => $this->defaults[$key] ?? null]);
    }

    /** Internal state (not audited, not admin-editable). Key is prefixed with "system.". */
    public function setSystem(string $name, mixed $value): void
    {
        $this->write('system.' . $name, $value, null);
    }

    public function getSystem(string $name, mixed $default = null): mixed
    {
        return $this->load()['system.' . $name] ?? $default;
    }

    public function refresh(): void
    {
        $this->cache = null;
    }

    private function write(string $key, mixed $value, ?int $userId): void
    {
        $now  = $this->clock->sql();
        $json = Util::json($value);
        $this->db->query(
            'INSERT INTO automation_settings (brand_code, setting_key, value, updated_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            [$this->brandCode, $key, $json, $userId, $now, $now]
        );
        $this->cache = null;
    }

    private function assertAdminKey(string $key): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $key) || str_starts_with($key, 'system.')) {
            throw new InvalidArgumentException("\"{$key}\" is not a setting that can be changed.");
        }
    }

    private function load(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            $rows = $this->db->table('automation_settings')->select('setting_key, value')
                ->where('brand_code', $this->brandCode)->get()->getResultArray();
            foreach ($rows as $r) {
                $this->cache[$r['setting_key']] = Util::decode($r['value']);
            }
        }

        return $this->cache;
    }
}
