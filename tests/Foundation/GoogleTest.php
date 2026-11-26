<?php

namespace Datacrest\Automation\Tests\Foundation;

use CodeIgniter\Test\CIUnitTestCase;
use Datacrest\Automation\Foundation\Google\GoogleAuth;
use Datacrest\Automation\Foundation\Google\GoogleDrive;
use Datacrest\Automation\Foundation\Google\GoogleException;
use Datacrest\Automation\Foundation\Google\GoogleHttp;
use Datacrest\Automation\Foundation\Google\GoogleSheets;
use Datacrest\Automation\Foundation\Google\OAuthOwnerAuth;
use Datacrest\Automation\Foundation\Google\ServiceAccountAuth;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Tests\Support\FakeTransport;

/** Google sign-in and Drive/Sheets requests against a scripted transport (no network). */
final class GoogleTest extends CIUnitTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/dc-google-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    private function auth(): GoogleAuth
    {
        return new class () implements GoogleAuth {
            public int $resets = 0;

            public function mode(): string
            {
                return 'service_account';
            }

            public function accessToken(): string
            {
                return 'TOKEN' . $this->resets;
            }

            public function reset(): void
            {
                $this->resets++;
            }
        };
    }

    public function testServiceAccountSignsAJwtAndCachesTheToken(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        file_put_contents($this->dir . '/key.json', json_encode(['type' => 'service_account', 'client_email' => 'robot@x.iam.gserviceaccount.com', 'private_key' => $pem]));
        $t = (new FakeTransport())->push(200, ['access_token' => 'ya29.abc', 'expires_in' => 3600]);
        $a = new ServiceAccountAuth($this->dir . '/key.json', ['https://www.googleapis.com/auth/spreadsheets.readonly'], $t, Clock::frozenAt('2026-11-26 09:00:00'));

        $this->assertSame('ya29.abc', $a->accessToken());
        $this->assertSame('ya29.abc', $a->accessToken(), 'cached');
        $this->assertCount(1, $t->requests);
        parse_str((string) $t->requests[0]['body'], $form);
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
        [$h, $claims, $sig] = explode('.', $form['assertion']);
        $claims = json_decode(base64_decode(strtr($claims, '-_', '+/')), true);
        $this->assertSame('https://www.googleapis.com/auth/spreadsheets.readonly', $claims['scope']);
        $this->assertSame(1, openssl_verify("{$h}." . explode('.', $form['assertion'])[1], base64_decode(strtr($sig, '-_', '+/')), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256));
    }

    public function testServiceAccountErrorsNeverContainTheKey(): void
    {
        $this->expectException(GoogleException::class);
        $this->expectExceptionMessage('robot key file is missing');
        (new ServiceAccountAuth($this->dir . '/missing.json', [], new FakeTransport()))->accessToken();
    }

    public function testOwnerSignInUsesTheSavedRefreshTokenAndExplainsRevocation(): void
    {
        file_put_contents($this->dir . '/google-oauth-client.json', json_encode(['installed' => ['client_id' => 'cid', 'client_secret' => 'csecret']]));
        file_put_contents($this->dir . '/google-oauth-token.json', json_encode(['refresh_token' => 'rtok']));
        $t = (new FakeTransport())->push(200, ['access_token' => 'owner-at', 'expires_in' => 3599])->push(400, ['error' => 'invalid_grant']);
        $a = new OAuthOwnerAuth($this->dir, $t);
        $this->assertSame('owner-at', $a->accessToken());
        parse_str((string) $t->requests[0]['body'], $form);
        $this->assertSame(['refresh_token', 'rtok'], [$form['grant_type'], $form['refresh_token']]);

        $a->reset();
        try {
            $a->accessToken();
            $this->fail('revoked sign-in accepted');
        } catch (GoogleException $e) {
            $this->assertStringContainsString('revoked or expired', $e->getMessage());
            $this->assertStringNotContainsString('rtok', $e->getMessage());
            $this->assertStringNotContainsString('csecret', $e->getMessage());
        }
    }

    public function testUploadIsMultipartIntoTheFolderWithTagsAndSharedDriveSupport(): void
    {
        $t = (new FakeTransport())->push(200, ['id' => 'F1', 'name' => 'AC-SFA-1-x.docx', 'md5Checksum' => md5('DOCX'), 'size' => '4']);
        $d = new GoogleDrive(new GoogleHttp($this->auth(), $t));
        $f = $d->upload('FOLDER', 'AC-SFA-1-x.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'DOCX', ['datacrest_upload' => 'u.1']);

        $this->assertSame(['id' => 'F1', 'name' => 'AC-SFA-1-x.docx', 'md5Checksum' => md5('DOCX'), 'size' => 4], array_slice($f, 0, 4));
        $r = $t->requests[0];
        $this->assertSame('POST', $r['method']);
        $this->assertStringStartsWith('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&supportsAllDrives=true', $r['url']);
        $this->assertContains('Authorization: Bearer TOKEN0', $r['headers']);
        $this->assertMatchesRegularExpression('#^Content-Type: multipart/related; boundary=dc[0-9a-f]+$#', $r['headers'][1]);
        $this->assertStringContainsString('"parents":["FOLDER"]', $r['body']);
        $this->assertStringContainsString('"appProperties":{"datacrest_upload":"u.1"}', $r['body']);
        $this->assertStringContainsString("\r\n\r\nDOCX\r\n", $r['body']);
    }

    public function testExpiredTokenIsRenewedOnceThenErrorsAreClassified(): void
    {
        $auth = $this->auth();
        $t    = (new FakeTransport())->push(401, ['error' => ['message' => 'Invalid Credentials']])->push(200, ['files' => []]);
        $d    = new GoogleDrive(new GoogleHttp($auth, $t));
        $this->assertNull($d->findTagged("it's", 'k', "v'1"));
        $this->assertSame(1, $auth->resets);
        $this->assertContains('Authorization: Bearer TOKEN1', $t->requests[1]['headers']);
        parse_str((string) parse_url($t->requests[1]['url'], PHP_URL_QUERY), $q);
        $this->assertSame("'it\\'s' in parents and trashed = false and appProperties has { key='k' and value='v\\'1' }", $q['q'], 'quotes escaped');

        $t->push(503, ['error' => ['message' => 'Backend Error']])->push(403, ['error' => ['message' => 'Insufficient permissions', 'errors' => [['reason' => 'insufficientFilePermissions']]]]);
        foreach ([[true, '503'], [false, '403']] as [$retry, $code]) {
            try {
                $d->folder('X');
                $this->fail('no error');
            } catch (GoogleException $e) {
                $this->assertSame($retry, $e->retryable);
                $this->assertStringContainsString($code, $e->getMessage());
                $this->assertStringNotContainsString('TOKEN', $e->getMessage());
            }
        }
        $t->push(404, ['error' => ['message' => 'File not found']]);
        $this->assertNull($d->folder('gone'), 'not found = null, not an error');
    }

    public function testGoogleTokensAreRedactedFromStoredErrors(): void
    {
        $msg = \Datacrest\Automation\Foundation\Support\Util::safeError(new \RuntimeException(
            'failed with ya29.a0AfB_byC1234567890abcdef and refresh 1//0gAbCdEfGhIjKlMnOp and Bearer ya29.zzzzzzzzzzzz'));
        $this->assertStringNotContainsString('a0AfB', $msg);
        $this->assertStringNotContainsString('0gAbCd', $msg);
        $this->assertStringContainsString('ya29.***', $msg);
        $this->assertStringContainsString('1//***', $msg);
    }

    public function testSheetsReadsFormattedValues(): void
    {
        $t = (new FakeTransport())->push(200, ['values' => [['Hold', 'Status'], [false, 'Added']]]);
        $v = (new GoogleSheets(new GoogleHttp($this->auth(), $t)))->values('SHEET', 'Courses!A1:O');
        $this->assertSame([['Hold', 'Status'], ['', 'Added']], $v);
        $this->assertStringContainsString('/spreadsheets/SHEET/values/Courses%21A1%3AO', $t->requests[0]['url']);
        $this->assertSame('GET', $t->requests[0]['method']);
    }
}
