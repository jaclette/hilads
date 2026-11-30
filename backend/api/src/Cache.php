<?php

declare(strict_types=1);

/**
 * Tiny file-based response cache for crawler-facing GET endpoints.
 *
 * Why this exists: the PHP API has no caching layer, so every prerender/crawler
 * hit ran fresh Postgres queries. With 19 localized URL variants per page, a
 * single recrawl wave fans out into 19× identical queries → Supabase egress.
 * This collapses that fan-out: the first request computes + stores the result,
 * the rest of the wave is served from a temp file with zero DB egress.
 *
 * Scope: only consulted for SSR/crawler requests (the X-Hilads-SSR header the
 * prerender sends). Real app users never touch it, so the live experience stays
 * fresh. File-based - no DB egress, no extra infra; per Render instance is fine,
 * a short TTL on each still kills the bulk of repeat queries.
 */
final class Cache
{
    private static function path(string $key): string
    {
        return sys_get_temp_dir() . '/hilads_cache_' . md5($key);
    }

    /** The stored entry ['e' => expiry, 'v' => value] for $key, fresh or not, else null. */
    private static function read(string $key): ?array
    {
        $file = self::path($key);
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if ($raw === false) return null;
        $entry = @unserialize($raw);
        return is_array($entry) && is_array($entry['v'] ?? null) ? $entry : null;
    }

    /** Cached value for $key if still fresh, else null. */
    public static function get(string $key): ?array
    {
        $entry = self::read($key);
        return $entry !== null && (int) ($entry['e'] ?? 0) >= time() ? $entry['v'] : null;
    }

    /** Written to a temp file then renamed: a reader sees the old file or the new one, never half of one. */
    public static function set(string $key, array $value, int $ttl): void
    {
        $file = self::path($key);
        $tmp  = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, serialize(['e' => time() + $ttl, 'v' => $value])) === false) return;
        if (!@rename($tmp, $file)) @unlink($tmp);
    }

    public static function forget(string $key): void
    {
        @unlink(self::path($key));
    }

    /**
     * Return the cached value for $key, or run $producer, store, and return it.
     * Degrades gracefully to just running $producer on any cache I/O failure.
     * A null producer result is returned but not cached (e.g. not-found).
     */
    public static function remember(string $key, int $ttl, callable $producer): ?array
    {
        $hit = self::get($key);
        if ($hit !== null) return $hit;
        $value = $producer();
        if (is_array($value)) self::set($key, $value, $ttl);
        return $value;
    }

    /**
     * remember() for expensive values many requests want at once: when the entry expires, one request
     * rebuilds it (a non-blocking lock per key) while the others get the stale copy instead of all
     * rebuilding together. With no copy at all, they wait for that one rebuild. Null results are not cached.
     */
    public static function rememberShared(string $key, int $ttl, callable $producer): ?array
    {
        $entry = self::read($key);
        if ($entry !== null && (int) $entry['e'] >= time()) return $entry['v'];

        $lock = @fopen(self::path($key) . '.lock', 'c');
        if ($lock === false) return self::remember($key, $ttl, $producer);
        try {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                // Another request may have rebuilt it while we waited for the lock.
                $again = self::read($key);
                if ($again !== null && (int) $again['e'] >= time()) return $again['v'];
                $value = $producer();
                if (is_array($value)) self::set($key, $value, $ttl);
                return $value;
            }
            if ($entry !== null) return $entry['v'];          // someone is rebuilding: the stale copy
            flock($lock, LOCK_EX);                           // nothing to serve: wait for that rebuild
            $fresh = self::get($key);
            if ($fresh !== null) return $fresh;
            $value = $producer();
            if (is_array($value)) self::set($key, $value, $ttl);
            return $value;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
