<?php

namespace Datacrest\Automation\Foundation\Events;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use InvalidArgumentException;

/**
 * Transactional outbox. Call record() inside the SAME database transaction as the state change it describes,
 * so an event exists if and only if the change was committed. Phase One has no consumers; rows are kept 90 days.
 */
class Outbox
{
    public const RETENTION_DAYS = 90;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
    ) {
    }

    /** @return string the new event_id (UUID v4) */
    public function record(string $eventType, array $payload, ?string $correlationId = null): string
    {
        if (! preg_match('/^[A-Z][A-Za-z]{2,63}$/', $eventType)) {
            throw new InvalidArgumentException('Event types are PascalCase names such as CoursePublished.');
        }
        $eventId = Util::uuid();
        $this->db->table('automation_event_outbox')->insert([
            'event_id'       => $eventId,
            'event_type'     => $eventType,
            'brand_code'     => $this->brandCode,
            'correlation_id' => $correlationId,
            'payload'        => Util::json(Util::redact($payload)),
            'occurred_at'    => $this->clock->sql(),
        ]);

        return $eventId;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 50, ?string $eventType = null): array
    {
        $b = $this->db->table('automation_event_outbox')->where('brand_code', $this->brandCode);
        if ($eventType !== null) {
            $b->where('event_type', $eventType);
        }

        return $b->orderBy('id', 'DESC')->limit(max(1, min($limit, 500)))->get()->getResultArray();
    }

    /** Removes this module's own outbox rows older than the retention period. Returns rows removed. */
    public function purgeOld(): int
    {
        $this->db->table('automation_event_outbox')
            ->where('brand_code', $this->brandCode)
            ->where('occurred_at <', $this->clock->sql(-self::RETENTION_DAYS * 86400))
            ->limit(5000)
            ->delete();

        return $this->db->affectedRows();
    }
}
