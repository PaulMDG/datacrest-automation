<?php

namespace Datacrest\Automation\Foundation\Support;

/** Small helpers shared by the foundation. */
final class Util
{
    private const SECRET_KEYS = '/(pass(word)?|secret|token|api[_-]?key|authorization|private[_-]?key|credential)/i';

    public static function uuid(): string
    {
        $b    = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function decode(?string $json): mixed
    {
        if ($json === null || $json === '') {
            return null;
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Masks values whose keys look secret and anything that looks like a key inside strings. */
    public static function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = (is_string($k) && preg_match(self::SECRET_KEYS, $k)) ? '***' : self::redact($v);
            }

            return $out;
        }
        if (is_string($value)) {
            return self::redactString($value);
        }

        return $value;
    }

    public static function redactString(string $s): string
    {
        return (string) preg_replace(
            ['/sk-[A-Za-z0-9_\-]{16,}/', '/AIza[0-9A-Za-z_\-]{30,}/', '/-----BEGIN [A-Z ]+-----.*?-----END [A-Z ]+-----/s', '/(Bearer\s+)[A-Za-z0-9._\-]+/i',
                '/ya29\.[A-Za-z0-9._\-]{10,}/', '/\b1\/\/[A-Za-z0-9._\-]{10,}/'],
            ['sk-***', 'AIza***', '[key removed]', '$1***', 'ya29.***', '1//***'],
            $s
        );
    }

    /** Short, single-line, redacted error text safe to store and show. */
    public static function safeError(\Throwable|string $e, int $max = 500): string
    {
        $msg = $e instanceof \Throwable ? (new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage() : $e;

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', self::redactString($msg))), 0, $max);
    }
}
