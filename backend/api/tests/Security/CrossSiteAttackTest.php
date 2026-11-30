<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit H6: a page on another site made a logged-in member's browser write to the API (the session cookie was
 * SameSite=None and a text/plain body needs no preflight): binding the attacker's push endpoint to the victim (their
 * DM previews), forcing a friendship, logging them in or out. Local stack only (E2E.php): the browser is played by
 * sending the cookie and the Origin / Sec-Fetch-Site headers it would send.
 */
final class CrossSiteAttackTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    /** A raw request as a browser makes it: cookie, Origin, Content-Type text/plain (a "simple" request: no preflight). */
    private function browser(string $method, string $path, string $body, string $token, array $headers): int
    {
        $ch = curl_init(E2E::base() . $path);
        $h = ['Content-Type: text/plain', 'Cookie: hilads_token=' . $token];
        foreach ($headers as $k => $v) $h[] = "{$k}: {$v}";
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => $body]);
        curl_exec($ch);
        $s = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $s;
    }

    public function testAnotherSiteCannotBindItsPushEndpointToTheVictim(): void
    {
        [$token, $victim] = E2E::member();
        $endpoint = 'https://push.example/attacker-' . E2E::hex(4);
        $body = json_encode(['endpoint' => $endpoint, 'keys' => ['p256dh' => 'x', 'auth' => 'y']]);
        $this->assertSame(403, $this->browser('POST', '/api/v1/push/subscribe', $body, $token, ['Origin' => 'https://evil.example', 'Sec-Fetch-Site' => 'cross-site']));
        $this->assertSame('0', E2E::db("SELECT count(*) FROM push_subscriptions WHERE endpoint = '{$endpoint}'"));
        $this->assertSame(403, $this->browser('POST', '/api/v1/push/subscribe', $body, $token, ['Sec-Fetch-Site' => 'cross-site']),
            'no Origin but a cross-site browser request: refused too');
    }

    public function testAnotherSiteCannotForceAFriendship(): void
    {
        [$token] = E2E::member();
        [, $attacker] = E2E::member();
        $this->assertSame(403, $this->browser('POST', '/api/v1/users/' . $attacker['id'] . '/friends', '{}', $token, ['Origin' => 'https://evil.example']));
    }

    public function testOurOwnSiteAndTheAppsStillWrite(): void
    {
        [$token, $user] = E2E::member();
        // Our own site: the stack's first allowed origin (production: https://hilads.live; local: the Vite dev server).
        $ours = explode(',', trim((string) shell_exec('docker exec hilads-api-1 printenv CORS_ORIGINS 2>/dev/null')) ?: 'https://hilads.live')[0];
        $s = $this->browser('PUT', '/api/v1/profile', json_encode(['bio' => 'hi']), $token, ['Origin' => $ours, 'Sec-Fetch-Site' => 'same-site']);
        $this->assertNotSame(403, $s, 'our own site still writes');
        [$s] = E2E::call('PUT', '/api/v1/profile', ['bio' => 'hi'], $token);   // the apps: no Origin, Bearer token
        $this->assertNotSame(403, $s);
        $this->assertNotSame(403, $this->browser('GET', '/api/v1/auth/me', '', $token, ['Origin' => 'https://evil.example']), 'reads are not concerned');
    }

    public function testTheSessionCookieIsLax(): void
    {
        [, $user] = E2E::member();
        $email = E2E::db("SELECT email FROM users WHERE id = '{$user['id']}'");
        E2E::db("UPDATE users SET password_hash = '" . password_hash('Sec-test-pass-1', PASSWORD_BCRYPT) . "' WHERE id = '{$user['id']}'");
        $ch = curl_init(E2E::base() . '/api/v1/auth/login');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['email' => $email, 'password' => 'Sec-test-pass-1'])]);
        $raw = (string) curl_exec($ch);
        curl_close($ch);
        $this->assertMatchesRegularExpression('/^Set-Cookie: hilads_token=[^\r\n]*SameSite=Lax/mi', $raw);
    }
}
