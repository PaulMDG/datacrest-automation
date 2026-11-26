<?php

namespace Datacrest\Automation\Foundation\Support;

/** Who performed an action (for audit rows and permission checks). */
final class Actor
{
    private function __construct(
        public readonly string $type,      // user | cli | system
        public readonly ?int $userId = null,
        public readonly ?string $ip = null,
    ) {
    }

    public static function user(int $userId, ?string $ip = null): self
    {
        return new self('user', $userId, $ip);
    }

    public static function cli(): self
    {
        return new self('cli');
    }

    public static function system(): self
    {
        return new self('system');
    }
}
