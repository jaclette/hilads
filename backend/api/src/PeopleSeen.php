<?php

declare(strict_types=1);

/**
 * "New people" (owner, 2026-12-20): newcomers a player hasn't seen yet in the Just landed row, per scope ('world' or
 * 'city_<n>'). Unseen = visible accounts (Members::VISIBLE, not blocked, not internal for an outside viewer, never me)
 * created after the player last had that scope's Just landed row on screen. people_seen keeps that time per account
 * and scope (so it follows the account across devices); no row yet = the account's creation, or LAUNCH for an older
 * account (no flood of old sign-ups on the first day). Guests: nothing (no account to keep it on).
 */
final class PeopleSeen
{
    public const LAUNCH = '2026-12-20 12:00:00+00';
    /** Counts stop at CAP (the apps show "9+"). */
    public const CAP = 10;

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        $r = Cache::remember('schema_people_seen_v1', 300, static function (): array {
            try {
                $n = Database::pdo()->query("SELECT count(*) FROM information_schema.tables WHERE table_name = 'people_seen'")->fetchColumn();
                return ['ok' => (int) $n > 0];
            } catch (\Throwable) {
                return ['ok' => false];
            }
        });
        return $ok = (bool) ($r['ok'] ?? false);
    }

    public static function scopeKey(?int $cityChannel): string
    {
        return $cityChannel !== null ? 'city_' . $cityChannel : 'world';
    }

    /** When the player last saw each scope (ISO), defaults applied. @param string[] $scopes */
    public static function since(string $userId, array $scopes): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT s.scope, COALESCE(p.seen_at, greatest(to_timestamp(u.created_at), ?::timestamptz)) AS since
            FROM users u CROSS JOIN unnest(?::text[]) AS s(scope)
            LEFT JOIN people_seen p ON p.user_id = u.id::text AND p.scope = s.scope
            WHERE u.id = ?");
        $stmt->execute([self::LAUNCH, '{' . implode(',', $scopes) . '}', $userId]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Unseen newcomers in one scope (null = World), up to CAP. */
    public static function count(string $userId, ?string $guestId, ?string $cityId, string $since): int
    {
        [$where, $args] = Members::base($cityId, $userId, $guestId);
        $stmt = Database::pdo()->prepare("
            SELECT count(*) FROM (
                SELECT 1 FROM users u
                WHERE {$where} AND " . Members::internalFilter($userId) . " AND u.id <> ? AND u.created_at > extract(epoch FROM ?::timestamptz)
                LIMIT " . self::CAP . ") x");
        $stmt->execute([...$args, $userId, $since]);
        return (int) $stmt->fetchColumn();
    }

    /** The Hi icon's part: {city: ?int, world: int}; null when not an account or before the migration. */
    public static function counts(?string $userId, ?string $guestId, ?int $cityChannel): ?array
    {
        if ($userId === null || !self::ready()) return null;
        try {
            $scopes = ['world'];
            if ($cityChannel !== null) $scopes[] = 'city_' . $cityChannel;
            $since = self::since($userId, $scopes);
            if (!isset($since['world'])) return null;
            return [
                'city'  => $cityChannel !== null ? self::count($userId, $guestId, 'city_' . $cityChannel, $since['city_' . $cityChannel]) : null,
                'world' => self::count($userId, $guestId, null, $since['world']),
            ];
        } catch (\Throwable $e) {
            error_log('[people_seen] ' . $e->getMessage());
            return null;
        }
    }

    /** The scope's Just landed row has been on screen: everyone there until now is seen. */
    public static function markSeen(string $userId, string $scope): void
    {
        if (!self::ready()) return;
        Database::pdo()->prepare("
            INSERT INTO people_seen (user_id, scope, seen_at) VALUES (?, ?, now())
            ON CONFLICT (user_id, scope) DO UPDATE SET seen_at = now()")->execute([$userId, $scope]);
    }
}
