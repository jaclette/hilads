<?php

declare(strict_types=1);

/**
 * Fixed-window rate limiter backed by Postgres (rate_limit_buckets).
 *
 * One atomic upsert per call, shared by every instance; RateLimiter (enforceRateLimit) uses it too since the
 * security audit (H2: APCu isn't installed on Render, so that one allowed everything). It fails CLOSED: when it can't
 * count (a database error), the call is refused (security audit: a limiter that can be knocked out must not open the
 * gates). Old buckets are deleted by the nightly retention job (Retention::rules).
 */
final class DbRateLimiter
{
    public static function allow(string $key, int $limit, int $windowSeconds): bool
    {
        if ($limit < 1 || $windowSeconds < 1) {
            return true;
        }
        try {
            $stmt = Database::pdo()->prepare("
                INSERT INTO rate_limit_buckets (bucket_key, window_start, hits)
                VALUES (?, now(), 1)
                ON CONFLICT (bucket_key) DO UPDATE SET
                    hits = CASE
                        WHEN rate_limit_buckets.window_start <= now() - make_interval(secs => ?)
                            THEN 1
                        ELSE rate_limit_buckets.hits + 1
                    END,
                    window_start = CASE
                        WHEN rate_limit_buckets.window_start <= now() - make_interval(secs => ?)
                            THEN now()
                        ELSE rate_limit_buckets.window_start
                    END
                RETURNING hits
            ");
            $stmt->execute([hash('sha256', $key), $windowSeconds, $windowSeconds]);
            return (int) $stmt->fetchColumn() <= $limit;
        } catch (\Throwable $e) {
            error_log('[rate-limit] db limiter failed closed: ' . $e->getMessage());
            return false;
        }
    }
}
