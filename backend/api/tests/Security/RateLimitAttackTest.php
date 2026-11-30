<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit H2: every enforceRateLimit limit allowed everything in production (APCu missing). Each test replays a
 * scripted burst and must now be stopped. Local stack only (E2E.php); the local limiter table is emptied around each
 * test (its keys are hashed, and the local API sees every request from one IP).
 */
final class RateLimitAttackTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        E2E::db('DELETE FROM rate_limit_buckets');
    }

    protected function tearDown(): void
    {
        if (E2E::base() !== null) {
            E2E::db('DELETE FROM rate_limit_buckets');
        }
    }

    /** The statuses of $n identical calls. */
    private function burst(int $n, string $method, string $path, callable $body): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            [$out[]] = E2E::call($method, $path, $body($i));
        }
        return $out;
    }

    public function testPasswordGuessingOnOneAccountIsStopped(): void
    {
        [, $victim] = E2E::member();
        $email = E2E::db("SELECT email FROM users WHERE id = '{$victim['id']}'");
        $statuses = $this->burst(11, 'POST', '/api/v1/auth/login', fn() => ['email' => $email, 'password' => 'guess-' . E2E::hex(3)]);
        $this->assertSame(429, end($statuses), 'the 11th guess on one account within the hour is refused');
        $this->assertNotContains(429, array_slice($statuses, 0, 10), 'the first ten were answered (wrong password)');
    }

    public function testLoginFloodFromOneIpIsStopped(): void
    {
        $statuses = $this->burst(13, 'POST', '/api/v1/auth/login', fn() => ['email' => 'nobody-' . E2E::hex(4) . '@example.test', 'password' => 'x']);
        $this->assertContains(429, $statuses);
    }

    public function testBulkSignupsAreStopped(): void
    {
        $statuses = $this->burst(11, 'POST', '/api/v1/auth/signup', fn() => ['email' => 'bulk-' . E2E::hex(5) . '@example.test',
            'password' => 'Bulk-test-' . E2E::hex(4), 'display_name' => 'Bulk', 'eula_accepted' => true]);
        $this->assertSame(429, end($statuses), 'no more than 10 accounts per IP in 10 minutes');
    }

    public function testPasswordResetFloodIsStopped(): void
    {
        $statuses = $this->burst(6, 'POST', '/api/v1/auth/forgot-password', fn() => ['email' => 'nobody-' . E2E::hex(4) . '@example.test']);
        $this->assertSame(429, end($statuses));
    }

    public function testInviteClickSprayIsStopped(): void
    {
        $statuses = $this->burst(31, 'POST', '/api/v1/invites/click', fn() => ['code' => 'NOPE' . random_int(1000, 9999)]);
        $this->assertSame(429, end($statuses));
    }

    public function testGuestCreationFloodIsStopped(): void
    {
        $statuses = $this->burst(16, 'POST', '/api/v1/guest/session', fn() => ['nickname' => 'Flood']);
        $this->assertSame(429, end($statuses));
    }
}
