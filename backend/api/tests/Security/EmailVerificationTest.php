<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/** Security audit H3: the confirmation link works once, never expired, and new links are limited. Local stack only. */
final class EmailVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    /** A link for $userId whose raw token we know (what EmailVerification::send stores: its SHA-256). */
    private function link(string $userId, string $expires = "now() + interval '1 hour'"): string
    {
        $raw = E2E::hex(32);
        E2E::db("INSERT INTO email_verification_tokens (token_hash, user_id, expires_at) VALUES ('" . hash('sha256', $raw) . "', '{$userId}', {$expires})");
        return $raw;
    }

    public function testALinkConfirmsOnceAndOnlyItsAccount(): void
    {
        [$token, $user] = E2E::member();
        $this->assertSame('1', E2E::db("SELECT count(*) FROM email_verification_tokens WHERE user_id = '{$user['id']}'"), 'signup stores a link');
        [, $me] = E2E::call('GET', '/api/v1/auth/me', null, $token);
        $this->assertFalse($me['user']['email_verified'] ?? true);
        $raw = $this->link($user['id']);
        [$s] = E2E::call('POST', '/api/v1/auth/verify-email', ['token' => $raw]);
        $this->assertSame(200, $s);
        [, $me] = E2E::call('GET', '/api/v1/auth/me', null, $token);
        $this->assertTrue($me['user']['email_verified']);
        [$s] = E2E::call('POST', '/api/v1/auth/verify-email', ['token' => $raw]);
        $this->assertSame(410, $s, 'a used link does not work twice');
    }

    public function testAnExpiredOrMadeUpLinkIsRefused(): void
    {
        [, $user] = E2E::member();
        [$s] = E2E::call('POST', '/api/v1/auth/verify-email', ['token' => $this->link($user['id'], "now() - interval '1 minute'")]);
        $this->assertSame(410, $s);
        [$s] = E2E::call('POST', '/api/v1/auth/verify-email', ['token' => E2E::hex(32)]);
        $this->assertSame(410, $s);
        $this->assertSame('f', E2E::db("SELECT email_verified_at IS NOT NULL FROM users WHERE id = '{$user['id']}'"));
    }

    public function testNewLinksAreLimited(): void
    {
        [$token] = E2E::member();
        $statuses = [];
        for ($i = 0; $i < 4; $i++) {
            [$statuses[]] = E2E::call('POST', '/api/v1/auth/verify-email/send', [], $token);
        }
        $this->assertSame(429, end($statuses), 'at most 3 new links an hour');
        [$s] = E2E::call('POST', '/api/v1/auth/verify-email/send', []);
        $this->assertSame(401, $s, 'only for a signed-in account');
    }
}
