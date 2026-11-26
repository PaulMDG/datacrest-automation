<?php

namespace Datacrest\Automation\Foundation\Google;

use Datacrest\Automation\Foundation\Ai\Http\HttpTransport;
use Datacrest\Automation\Foundation\Support\Clock;

/**
 * Signs in as the robot service account (the same key file the sites' course import already uses; read from its
 * configured path, never copied). Scopes are chosen by the caller: Sheets read-only for the monitor, Drive for uploads.
 */
final class ServiceAccountAuth implements GoogleAuth
{
    private ?string $token  = null;
    private int $tokenUntil = 0;

    /** @param list<string> $scopes */
    public function __construct(
        private readonly string $keyFile,
        private readonly array $scopes,
        private readonly HttpTransport $http,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    public function mode(): string
    {
        return 'service_account';
    }

    public function robotEmail(): string
    {
        return (string) $this->key()['client_email'];
    }

    public function reset(): void
    {
        $this->token = null;
    }

    public function accessToken(): string
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->token !== null && $now < $this->tokenUntil - 60) {
            return $this->token;
        }
        $key = $this->key();
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $jwt = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
            'iss' => $key['client_email'], 'scope' => implode(' ', $this->scopes),
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
        ]));
        if (! openssl_sign($jwt, $sig, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new GoogleException('Could not sign the Google sign-in request (the robot key looks damaged).');
        }
        $r    = $this->http->request('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt . '.' . $b64($sig)]), 20);
        $data = json_decode($r->body, true);
        if ($r->status !== 200 || empty($data['access_token'])) {
            $why = is_array($data) ? (string) ($data['error_description'] ?? $data['error'] ?? '') : '';
            throw new GoogleException('Robot sign-in failed' . ($why !== '' ? ': ' . mb_substr($why, 0, 160) : ' (HTTP ' . $r->status . ')'),
                $r->status, $r->status === 0 || $r->status >= 500);
        }
        $this->token      = (string) $data['access_token'];
        $this->tokenUntil = $now + (int) ($data['expires_in'] ?? 3600);

        return $this->token;
    }

    private function key(): array
    {
        $key = is_readable($this->keyFile) ? json_decode((string) file_get_contents($this->keyFile), true) : null;
        if (! is_array($key) || ($key['type'] ?? '') !== 'service_account' || empty($key['private_key']) || empty($key['client_email'])) {
            throw new GoogleException('The robot key file is missing or unreadable (check automation.googleKeyFile / the import key path).');
        }

        return $key;
    }
}
