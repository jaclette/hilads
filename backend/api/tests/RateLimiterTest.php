<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/DbRateLimiter.php';
require_once __DIR__ . '/../src/RateLimiter.php';

/**
 * Security audit H2: enforceRateLimit's limiter allowed everything without APCu (Render has none). It now counts in
 * Postgres and fails CLOSED. Counting for real: tests/Security/RateLimitAttackTest.php (local stack).
 */
final class RateLimiterTest extends TestCase
{
    protected function tearDown(): void
    {
        Database::reset();
    }

    public function testFailsClosedWhenTheLimiterCannotCount(): void
    {
        // A database without the buckets table: the upsert throws.
        Database::setInstance(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $this->assertFalse(DbRateLimiter::allow('auth_login|1.2.3.4', 12, 600));
        $this->assertFalse(RateLimiter::allow('auth_login|1.2.3.4', 12, 600), 'enforceRateLimit refuses too, never allows by default');
    }

    public function testNoLongerAllowsEverythingWithoutApcu(): void
    {
        $this->assertFalse(function_exists('apcu_fetch') && ini_get('apc.enabled'), 'this test runs like Render: without APCu');
        Database::setInstance(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $this->assertFalse(RateLimiter::allow('x', 1, 60), 'the old limiter returned true here');
    }
}
