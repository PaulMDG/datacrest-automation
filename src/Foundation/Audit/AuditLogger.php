<?php

namespace Datacrest\Automation\Foundation\Audit;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;

/** Append-only audit trail. Secret-looking values are masked before they are stored. */
class AuditLogger
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
    ) {
    }

    public function log(
        Actor $actor,
        string $action,
        ?string $entityType = null,
        string|int|null $entityId = null,
        mixed $before = null,
        mixed $after = null,
    ): int {
        $this->db->table('automation_audit_logs')->insert([
            'brand_code'  => $this->brandCode,
            'actor_type'  => $actor->type,
            'user_id'     => $actor->userId,
            'action'      => mb_substr($action, 0, 64),
            'entity_type' => $entityType,
            'entity_id'   => $entityId === null ? null : (string) $entityId,
            'before_json' => $before === null ? null : Util::json(Util::redact($before)),
            'after_json'  => $after === null ? null : Util::json(Util::redact($after)),
            'ip'          => $actor->ip,
            'created_at'  => $this->clock->sql(),
        ]);

        return (int) $this->db->insertID();
    }

    /** @return list<array<string, mixed>> newest first */
    public function recent(int $limit = 50, ?string $entityType = null, ?string $entityId = null): array
    {
        $b = $this->db->table('automation_audit_logs')->where('brand_code', $this->brandCode);
        if ($entityType !== null) {
            $b->where('entity_type', $entityType);
        }
        if ($entityId !== null) {
            $b->where('entity_id', $entityId);
        }

        return $b->orderBy('id', 'DESC')->limit(max(1, min($limit, 500)))->get()->getResultArray();
    }
}
