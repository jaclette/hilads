<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit M5: user_sessions.id held the session token itself, so a read of the database signed anyone in.
 * It now holds the token's SHA-256. Local stack only (E2E.php), after migrate.php hashed the older rows.
 */
final class SessionTokenHashTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        if (E2E::db("SELECT count(*) FROM app_settings WHERE key = 'session_tokens_hashed'") !== '1') {
            $this->markTestSkipped('run php migrate.php on the local stack first');
        }
        // The API keeps the marker a minute per server: drop its cached copy.
        shell_exec("docker exec hilads-api-1 sh -c 'rm -f /tmp/hilads_cache_" . md5('session_tokens_hashed_v1') . "' 2>/dev/null");
    }

    public function testTheDatabaseHoldsNoUsableToken(): void
    {
        [$token, $user] = E2E::member();
        $this->assertSame('0', E2E::db("SELECT count(*) FROM user_sessions WHERE id = '{$token}'"), 'the token is not stored');
        $stored = E2E::db("SELECT id FROM user_sessions WHERE user_id = '{$user['id']}'");
        $this->assertSame(hash('sha256', $token), $stored, 'its SHA-256 is');
        [$s] = E2E::call('GET', '/api/v1/auth/me', null, $token);
        $this->assertSame(200, $s, 'the token still signs in');
        [$s] = E2E::call('GET', '/api/v1/auth/me', null, $stored);
        $this->assertSame(401, $s, 'what a database copy shows signs nobody in');
    }

    public function testSignOutStillEndsTheSession(): void
    {
        [$token] = E2E::member();
        E2E::call('POST', '/api/v1/auth/logout', [], $token);
        [$s] = E2E::call('GET', '/api/v1/auth/me', null, $token);
        $this->assertSame(401, $s);
    }
}
