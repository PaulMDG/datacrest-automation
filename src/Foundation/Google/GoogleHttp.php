<?php

namespace Datacrest\Automation\Foundation\Google;

use Datacrest\Automation\Foundation\Ai\Http\HttpResponse;
use Datacrest\Automation\Foundation\Ai\Http\HttpTransport;

/** JSON calls with a bearer token: one silent re-sign-in after a 401, and errors without tokens in them. */
final class GoogleHttp
{
    public function __construct(private readonly GoogleAuth $auth, private readonly HttpTransport $http, private readonly int $timeout = 60)
    {
    }

    public function auth(): GoogleAuth
    {
        return $this->auth;
    }

    /** @return array<string, mixed> decoded JSON ([] for empty bodies) */
    public function call(string $method, string $url, ?string $body = null, string $contentType = 'application/json', bool $allow404 = false): ?array
    {
        for ($try = 1; ; $try++) {
            $headers = ['Authorization: Bearer ' . $this->auth->accessToken()];
            if ($body !== null) {
                $headers[] = 'Content-Type: ' . $contentType;
            }
            $r = $this->http->request($method, $url, $headers, $body, $this->timeout);
            if ($r->status === 401 && $try === 1) {
                $this->auth->reset();

                continue;
            }
            if ($allow404 && $r->status === 404) {
                return null;
            }
            if ($r->status === 0 || $r->status >= 300) {
                throw self::error($r);
            }

            $data = $r->body === '' ? [] : json_decode($r->body, true);

            return is_array($data) ? $data : [];
        }
    }

    public static function error(HttpResponse $r): GoogleException
    {
        if ($r->status === 0) {
            return new GoogleException('Google could not be reached (' . mb_substr((string) $r->transportError, 0, 80) . ').', 0, true);
        }
        $data   = json_decode($r->body, true);
        $msg    = is_array($data) ? (string) ($data['error']['message'] ?? $data['error'] ?? '') : '';
        $reason = is_array($data) ? (string) ($data['error']['errors'][0]['reason'] ?? '') : '';
        $retry  = $r->status === 429 || $r->status >= 500 || in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'backendError'], true);

        return new GoogleException('Google ' . $r->status . ($msg !== '' ? ': ' . mb_substr(strip_tags($msg), 0, 200) : ''), $r->status, $retry);
    }

    public static function q(string $v): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $v);
    }
}
