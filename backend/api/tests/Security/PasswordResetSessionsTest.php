<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/** Security audit M5: a password reset left every existing session (a stolen one included) signed in. Local stack only. */
final class PasswordResetSessionsTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    public function testAResetSignsEveryOtherDeviceOut(): void
    {
        [$stolen, $user] = E2E::member();
        $raw = E2E::hex(32);
        E2E::db("INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES ('{$user['id']}', '" . hash('sha256', $raw) . "', now() + interval '1 hour')");
        [$s, $j] = E2E::call('POST', '/api/v1/auth/reset-password', ['token' => $raw, 'password' => 'New-pass-' . E2E::hex(4), 'passwordConfirmation' => null]);
        if ($s >= 300) {   // older body shape: confirmation required
            $pw = 'New-pass-' . E2E::hex(4);
            E2E::db("UPDATE password_reset_tokens SET used_at = NULL WHERE user_id = '{$user['id']}'");
            [$s, $j] = E2E::call('POST', '/api/v1/auth/reset-password', ['token' => $raw, 'password' => $pw, 'passwordConfirmation' => $pw]);
        }
        $this->assertSame(200, $s, json_encode($j));
        [$s] = E2E::call('GET', '/api/v1/auth/me', null, $stolen);
        $this->assertSame(401, $s, 'the session from before the reset is gone');
        [$s] = E2E::call('GET', '/api/v1/auth/me', null, $j['token']);
        $this->assertSame(200, $s, 'the device that reset gets a fresh session');
        [$s] = E2E::call('POST', '/api/v1/auth/reset-password', ['token' => $raw, 'password' => 'Other-pass-1', 'passwordConfirmation' => 'Other-pass-1']);
        $this->assertGreaterThanOrEqual(400, $s, 'the link works once');
    }
}
