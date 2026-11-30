<?php

declare(strict_types=1);

/**
 * enforceRateLimit()'s limiter. Security audit 2026-11-30, H2: it used APCu, which Render's image doesn't have, so it
 * allowed everything (login, signup, password reset, invites, contest sign-up, chat...). It now counts in Postgres
 * (DbRateLimiter: one atomic upsert per call, shared by every server) and fails CLOSED: when the limiter can't count,
 * the call is refused.
 */
final class RateLimiter
{
    public static function allow(string $key, int $limit, int $windowSeconds): bool
    {
        return DbRateLimiter::allow($key, $limit, $windowSeconds);
    }
}
