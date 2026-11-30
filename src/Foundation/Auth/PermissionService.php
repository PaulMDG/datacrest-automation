<?php

namespace Datacrest\Automation\Foundation\Auth;

use CodeIgniter\Database\BaseConnection;
use Closure;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use InvalidArgumentException;

/**
 * Per-user automation permissions, on top of the site's own staff login (userType 1/4).
 * Nobody has any automation permission until it is granted explicitly. "auto_course.*" grants all AUTO_COURSE ones, "auto_seo_geo.*" all AUTO_SEO_GEO ones.
 */
class PermissionService
{
    public const PERMISSIONS = [
        'auto_course.view'                   => 'See the automation pages and reports',
        'auto_course.recommend'              => 'Ask for course recommendations',
        'auto_course.approve_recommendation' => 'Approve or reject recommended courses',
        'auto_course.generate'               => 'Generate full course content',
        'auto_course.approve_content'        => 'Approve generated course content',
        'auto_course.publish'                => 'Send approved courses to the website',
        'auto_course.settings'               => 'Change automation settings, budgets and permissions',
        'auto_seo_geo.view'                  => 'See the SEO pages and reports',
        'auto_seo_geo.manage'                => 'Run SEO checks now; ignore issues',
        'auto_seo_geo.decide'                => 'Record decisions on duplicate courses',
        'auto_seo_geo.approve'               => 'Approve or reject duplicate-course decisions',
    ];

    private array $cache = [];

    /**
     * @param Closure(int): bool $isStaff checks the user is an active staff account in the site's users table
     */
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly Closure $isStaff,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    public function has(int $userId, string $permission): bool
    {
        $granted = $this->forUser($userId);
        if (in_array($permission, $granted, true)) {
            return true;
        }
        $prefix = strstr($permission, '.', true);

        return $prefix !== false && in_array($prefix . '.*', $granted, true);
    }

    /** @return list<string> */
    public function forUser(int $userId): array
    {
        return $this->cache[$userId] ??= array_column(
            $this->db->table('automation_user_permissions')->select('permission')
                ->where(['brand_code' => $this->brandCode, 'user_id' => $userId])->get()->getResultArray(),
            'permission'
        );
    }

    /** @return list<array{user_id: int, permission: string, granted_by: ?int, created_at: string}> */
    public function holders(): array
    {
        return $this->db->table('automation_user_permissions')->where('brand_code', $this->brandCode)
            ->orderBy('user_id')->orderBy('permission')->get()->getResultArray();
    }

    public function grant(int $userId, string $permission, Actor $actor): bool
    {
        $this->assertKnown($permission);
        if (! ($this->isStaff)($userId)) {
            throw new InvalidArgumentException("User {$userId} is not a staff account (userType 1 or 4) on this site.");
        }
        $this->db->query(
            'INSERT IGNORE INTO automation_user_permissions (brand_code, user_id, permission, granted_by, created_at) VALUES (?, ?, ?, ?, ?)',
            [$this->brandCode, $userId, $permission, $actor->userId, $this->clock->sql()]
        );
        $added = $this->db->affectedRows() > 0;
        unset($this->cache[$userId]);
        if ($added) {
            $this->audit?->log($actor, 'permission.granted', 'user', $userId, null, ['permission' => $permission]);
        }

        return $added;
    }

    public function revoke(int $userId, string $permission, Actor $actor): bool
    {
        $this->db->table('automation_user_permissions')
            ->where(['brand_code' => $this->brandCode, 'user_id' => $userId, 'permission' => $permission])->delete();
        $removed = $this->db->affectedRows() > 0;
        unset($this->cache[$userId]);
        if ($removed) {
            $this->audit?->log($actor, 'permission.revoked', 'user', $userId, ['permission' => $permission], null);
        }

        return $removed;
    }

    private function assertKnown(string $permission): void
    {
        $wildcards = array_unique(array_map(static fn ($p) => strstr($p, '.', true) . '.*', array_keys(self::PERMISSIONS)));
        if (! isset(self::PERMISSIONS[$permission]) && ! in_array($permission, $wildcards, true)) {
            throw new InvalidArgumentException("Unknown permission {$permission}. Known: " . implode(', ', array_keys(self::PERMISSIONS)) . ', ' . implode(', ', $wildcards));
        }
    }
}
