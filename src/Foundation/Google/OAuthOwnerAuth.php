<?php

namespace Datacrest\Automation\Foundation\Google;

use Datacrest\Automation\Foundation\Ai\Http\HttpTransport;
use Datacrest\Automation\Foundation\Support\Clock;

/**
 * Uploads as the account that owns the course folders, using the refresh token saved by bin/google-oauth-setup.php
 * (scope drive.file: the app only sees files and folders it created). Both files live outside every web root and
 * outside Git (default /etc/datacrest-automation). If the owner revokes access, every upload fails safely.
 */
final class OAuthOwnerAuth implements GoogleAuth
{
    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    private ?string $token  = null;
    private int $tokenUntil = 0;

    public function __construct(
        private readonly string $secretsDir,
        private readonly HttpTransport $http,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    public function mode(): string
    {
        return 'oauth_owner';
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
        $dir    = rtrim($this->secretsDir, '/');
        $client = $this->json("{$dir}/google-oauth-client.json")['installed'] ?? null;
        $saved  = $this->json("{$dir}/google-oauth-token.json");
        if (! is_array($client) || empty($client['client_id']) || empty($client['client_secret'])) {
            throw new GoogleException('The owner sign-in is not set up (OAuth client file missing). Run bin/google-oauth-setup.php.');
        }
        if (empty($saved['refresh_token'])) {
            throw new GoogleException('The owner sign-in is not set up (no saved sign-in). Run bin/google-oauth-setup.php start/finish.');
        }
        $r    = $this->http->request('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $saved['refresh_token'],
                'client_id' => $client['client_id'], 'client_secret' => $client['client_secret']]), 20);
        $data = json_decode($r->body, true);
        if ($r->status !== 200 || empty($data['access_token'])) {
            $err = is_array($data) ? (string) ($data['error'] ?? '') : '';
            $msg = $err === 'invalid_grant'
                ? 'The owner sign-in was revoked or expired. Run bin/google-oauth-setup.php start/finish again.'
                : 'Owner sign-in failed (HTTP ' . $r->status . ($err !== '' ? ', ' . mb_substr($err, 0, 60) : '') . ').';
            throw new GoogleException($msg, $r->status, $r->status === 0 || $r->status >= 500);
        }
        $this->token      = (string) $data['access_token'];
        $this->tokenUntil = $now + (int) ($data['expires_in'] ?? 3600);

        return $this->token;
    }

    private function json(string $file): ?array
    {
        $j = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($j) ? $j : null;
    }
}
