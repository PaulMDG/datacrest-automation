<?php

/**
 * One-time Google sign-in for AUTO_COURSE uploads (run as root on the server, PHP 8.2+).
 *
 *   php8.5 bin/google-oauth-setup.php start          prints a Google sign-in link
 *   php8.5 bin/google-oauth-setup.php finish '<URL>' paste the address your browser ended on after "Allow"
 *   php8.5 bin/google-oauth-setup.php check          proves the saved sign-in still works (read-only)
 *
 * Scope is drive.file only: the app can see and change only files/folders it created itself.
 * Files (outside every web root and outside Git):
 *   /etc/datacrest-automation/google-oauth-client.json   OAuth client (type "Desktop app") downloaded from Google Cloud
 *   /etc/datacrest-automation/google-oauth-token.json    saved sign-in (refresh token), written by "finish"
 * Override the folder with DATACREST_SECRETS_DIR (used by tests).
 */

const SCOPE    = 'https://www.googleapis.com/auth/drive.file';
const REDIRECT = 'http://127.0.0.1:8765';

$dir         = rtrim(getenv('DATACREST_SECRETS_DIR') ?: '/etc/datacrest-automation', '/');
$clientFile  = "{$dir}/google-oauth-client.json";
$tokenFile   = "{$dir}/google-oauth-token.json";
$pendingFile = "{$dir}/.google-oauth-pending.json";

function fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, "ERROR: {$msg}\n");
    exit($code);
}

function b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function writeSecret(string $file, array $data): void
{
    $tmp = $file . '.tmp';
    if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
        fail("Could not write {$tmp}");
    }
    chmod($tmp, 0640);
    @chgrp($tmp, 'www-data'); // the sites' PHP user must be able to read it
    rename($tmp, $file);
}

function loadClient(string $file): array
{
    if (! is_readable($file)) {
        fail("OAuth client file not found: {$file}\nDownload it from Google Cloud (Clients → Desktop app → Download JSON) and copy it there.");
    }
    $j = json_decode((string) file_get_contents($file), true);
    $c = $j['installed'] ?? null;
    if (! is_array($c) || empty($c['client_id']) || empty($c['client_secret'])) {
        fail("{$file} is not a \"Desktop app\" OAuth client file (expected an \"installed\" section). A service-account key will not work here.");
    }

    return $c;
}

function post(string $url, array $fields): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_POSTFIELDS => http_build_query($fields)]);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $r    = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    if ($code >= 400 || $raw === false) {
        fail('Google refused: ' . ($r['error_description'] ?? $r['error'] ?? "HTTP {$code}"));
    }

    return $r;
}

function getJson(string $url, string $token): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]]);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $r    = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    if ($code >= 400 || $raw === false) {
        fail('Google Drive check failed: ' . ($r['error']['message'] ?? "HTTP {$code}"));
    }

    return $r;
}

$cmd = $argv[1] ?? '';

if ($cmd === 'start') {
    $c        = loadClient($clientFile);
    $verifier = b64url(random_bytes(48));
    $state    = b64url(random_bytes(24));
    writeSecret($pendingFile, ['state' => $state, 'verifier' => $verifier, 'created' => time()]);

    $url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id'             => $c['client_id'],
        'redirect_uri'          => REDIRECT,
        'response_type'         => 'code',
        'scope'                 => SCOPE,
        'access_type'           => 'offline',
        'prompt'                => 'consent',
        'state'                 => $state,
        'code_challenge'        => b64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ]);

    echo "1. Open this link in a browser where you are signed in as the account that OWNS the course folders:\n\n{$url}\n\n";
    echo "2. Choose that account and press Allow.\n";
    echo "3. The browser then shows \"This site can't be reached\" at an address starting with " . REDIRECT . "/?state=…\n";
    echo "   That is expected. Copy the WHOLE address from the address bar and run (within 10 minutes):\n\n";
    echo "   php8.5 " . __FILE__ . " finish '<paste the address here>'\n";
    exit(0);
}

if ($cmd === 'finish') {
    $pasted = trim($argv[2] ?? '');
    if ($pasted === '') {
        fail('Paste the address your browser ended on, in single quotes, after "finish".');
    }
    $pending = is_readable($pendingFile) ? json_decode((string) file_get_contents($pendingFile), true) : null;
    if (! is_array($pending) || time() - (int) ($pending['created'] ?? 0) > 600) {
        fail('No sign-in in progress, or it is older than 10 minutes. Run "start" again.');
    }
    parse_str((string) parse_url($pasted, PHP_URL_QUERY), $q);
    if (! empty($q['error'])) {
        fail('Google returned: ' . $q['error'] . ' (was Allow pressed?)');
    }
    if (empty($q['code']) || ! hash_equals((string) $pending['state'], (string) ($q['state'] ?? ''))) {
        fail('That address does not belong to the sign-in that was just started. Run "start" again and use the newest link.');
    }

    $c = loadClient($clientFile);
    $t = post('https://oauth2.googleapis.com/token', [
        'grant_type'    => 'authorization_code',
        'code'          => $q['code'],
        'redirect_uri'  => REDIRECT,
        'client_id'     => $c['client_id'],
        'client_secret' => $c['client_secret'],
        'code_verifier' => $pending['verifier'],
    ]);
    @unlink($pendingFile);
    if (empty($t['refresh_token'])) {
        fail('Google did not return a long-lived sign-in. Remove the app at https://myaccount.google.com/permissions and run "start" again.');
    }
    if (! str_contains((string) ($t['scope'] ?? ''), SCOPE)) {
        fail('The Drive permission was not granted (tick the Drive box on the consent screen). Run "start" again.');
    }

    $about = getJson('https://www.googleapis.com/drive/v3/about?fields=user(emailAddress,displayName)', $t['access_token']);
    writeSecret($tokenFile, [
        'refresh_token' => $t['refresh_token'],
        'scope'         => $t['scope'],
        'account'       => $about['user']['emailAddress'] ?? '',
        'saved_at_utc'  => gmdate('Y-m-d H:i:s'),
    ]);
    echo 'Saved. Uploads will be made as ' . ($about['user']['emailAddress'] ?? 'the signed-in account') . " (scope drive.file only).\n";
    exit(0);
}

if ($cmd === 'check') {
    $c = loadClient($clientFile);
    $s = is_readable($tokenFile) ? json_decode((string) file_get_contents($tokenFile), true) : null;
    if (empty($s['refresh_token'])) {
        fail("No saved sign-in ({$tokenFile}). Run \"start\".");
    }
    $t = post('https://oauth2.googleapis.com/token', [
        'grant_type' => 'refresh_token', 'refresh_token' => $s['refresh_token'],
        'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
    ]);
    $about = getJson('https://www.googleapis.com/drive/v3/about?fields=user(emailAddress)', $t['access_token']);
    echo 'OK: signed in as ' . ($about['user']['emailAddress'] ?? '?') . ' since ' . ($s['saved_at_utc'] ?? '?') . " UTC; scope drive.file.\n";
    exit(0);
}

fwrite(STDERR, "Usage: php8.5 bin/google-oauth-setup.php start | finish '<address>' | check\n");
exit(2);
