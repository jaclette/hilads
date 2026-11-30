<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit M9: POST /uploads took files from anyone (free image hosting on our media domain). Local stack only
 * (E2E.php): the file sent is not an image, so a request that passes the identity check stops at validation and nothing
 * is stored.
 */
final class UploadIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        E2E::db('DELETE FROM rate_limit_buckets');
    }

    private function upload(array $headers): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, 'not an image');
        $ch = curl_init(E2E::base() . '/api/v1/uploads');
        $h = [];
        foreach ($headers as $k => $v) $h[] = "{$k}: {$v}";
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
            CURLOPT_POSTFIELDS => ['file' => new CURLFile($tmp, 'image/jpeg', 'x.jpg')]]);
        $body = json_decode((string) curl_exec($ch), true);
        $s = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        @unlink($tmp);
        return [$s, $body['code'] ?? null];
    }

    public function testAnonymousUploadsAreRefused(): void
    {
        $this->assertSame([403, 'identity_required'], $this->upload([]));
    }

    public function testAGuestKeyOrASessionIsEnough(): void
    {
        [, $g] = E2E::call('POST', '/api/v1/guest/session', ['nickname' => 'SecTest']);
        [$s, $code] = $this->upload(['X-Guest-Key' => $g['guestKey']]);
        $this->assertNotSame('identity_required', $code, 'a guest with its key gets past the check');
        $this->assertGreaterThanOrEqual(400, $s, '(then the non-image is refused: nothing stored)');
        [$token] = E2E::member();
        [, $code] = $this->upload(['Authorization' => 'Bearer ' . $token]);
        $this->assertNotSame('identity_required', $code);
    }

    /** The nightly cleanup (with the privacy go): an upload never posted goes, one in use stays. PHP code, local database. */
    public function testOrphansAreCleanedButNotUsedFiles(): void
    {
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (['R2Uploader', 'ImageProcessor', 'Uploads'] as $c) require_once __DIR__ . '/../../src/' . $c . '.php';
        $orphan = E2E::hex() . '.jpg';
        $used = E2E::hex() . '.jpg';
        E2E::db("INSERT INTO uploads (filename, created_at) VALUES ('{$orphan}', now() - interval '8 days'), ('{$used}', now() - interval '8 days')");
        [, $user] = E2E::member();
        E2E::db("UPDATE users SET profile_photo_url = 'https://media.test/{$used}' WHERE id = '{$user['id']}'");
        Uploads::purgeOrphans();
        $this->assertSame('0', E2E::db("SELECT count(*) FROM uploads WHERE filename = '{$orphan}'"), 'never posted: gone');
        $this->assertSame('1', E2E::db("SELECT count(*) FROM uploads WHERE filename = '{$used}'"), 'in use (an avatar): kept');
    }
}
