<?php

declare(strict_types=1);

/**
 * Who may call /internal/* (security audit 2026-11-30, M3). The secret travels in a header, never in the URL (a URL ends
 * up in access logs, the scheduler's dashboard, error reports). /internal/promo, /internal/worlds and /internal/teaser have their own token
 * (X-Promo-Token, promoGuard) and are not concerned. The others: X-Internal-Key = MIGRATION_KEY. The scheduler's two
 * routes (run-cron, daily-tick): X-Cron-Token = CRON_TOKEN, a separate secret, or, only while CRON_TOKEN is not set
 * (the switch-over), the old ?key=MIGRATION_KEY. /internal/cleanup is off: its deletion rules were never decided.
 */
final class InternalGate
{
    public const CRON_ROUTES = ['/internal/run-cron', '/internal/daily-tick'];

    public static function concerns(string $uri): bool
    {
        return str_starts_with($uri, '/internal/') && !preg_match('#^/internal/(promo|worlds|teaser)/#', $uri);
    }

    /** null: let it through; else [HTTP status, message]. Pure. */
    public static function decide(string $uri, array $server, array $get, string $internalKey, string $cronToken): ?array
    {
        if ($uri === '/internal/cleanup') return [410, 'Gone'];
        if ($internalKey === '' && $cronToken === '') return [404, 'Not found'];
        if ($internalKey !== '' && hash_equals($internalKey, (string) ($server['HTTP_X_INTERNAL_KEY'] ?? ''))) return null;
        if (in_array($uri, self::CRON_ROUTES, true)) {
            $ok = $cronToken !== ''
                ? hash_equals($cronToken, (string) ($server['HTTP_X_CRON_TOKEN'] ?? ''))
                : ($internalKey !== '' && hash_equals($internalKey, (string) ($get['key'] ?? '')));
            if ($ok) return null;
        }
        return [403, 'Forbidden'];
    }
}
