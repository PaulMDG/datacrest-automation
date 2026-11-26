<?php

namespace Datacrest\Automation\Foundation\Support;

use DateTimeImmutable;
use DateTimeZone;

/** Source of "now" in UTC (replaceable in tests). Every stored timestamp is UTC. */
class Clock
{
    private ?DateTimeImmutable $frozen = null;

    public static function frozenAt(string $utc): self
    {
        $c = new self();
        $c->frozen = new DateTimeImmutable($utc, new DateTimeZone('UTC'));

        return $c;
    }

    public function now(): DateTimeImmutable
    {
        return $this->frozen ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** 'Y-m-d H:i:s' in UTC, optionally shifted by $seconds. */
    public function sql(int $seconds = 0): string
    {
        $t = $this->now();
        if ($seconds !== 0) {
            $t = $t->modify(($seconds > 0 ? '+' : '') . $seconds . ' seconds');
        }

        return $t->format('Y-m-d H:i:s');
    }

    /** Test helper: move a frozen clock forward. */
    public function advance(int $seconds): void
    {
        $this->frozen = $this->now()->modify('+' . $seconds . ' seconds');
    }
}
