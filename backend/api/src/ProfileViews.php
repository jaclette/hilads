<?php

declare(strict_types=1);

/**
 * Profile visitors (owner, 2026-12-20, docs/mockups/profile-visitors.html). profile_views keeps one row per visitor
 * and profile, the latest visit (an account opening another account's profile, GET /users/{id}); kept DAYS days
 * (Retention). users.show_profile_views (default on): off and my visits are not recorded, my past ones are deleted,
 * and my own visitors list stays hidden (the "checked your profile" notification follows the same switch).
 */
final class ProfileViews
{
    public const DAYS = 30;
    public const WEEK_DAYS = 7;
    public const PAGE = 30;

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        $r = Cache::remember('schema_profile_views_v1', 300, static function (): array {
            try {
                $n = Database::pdo()->query("SELECT (SELECT count(*) FROM information_schema.tables WHERE table_name = 'profile_views')
                    + (SELECT count(*) FROM information_schema.columns WHERE table_name = 'users' AND column_name = 'show_profile_views')")->fetchColumn();
                return ['ok' => (int) $n === 2];
            } catch (\Throwable) {
                return ['ok' => false];
            }
        });
        return $ok = (bool) ($r['ok'] ?? false);
    }

    /** The switch, on unless turned off (also before the migration). */
    public static function shows(array $user): bool
    {
        return !isset($user['show_profile_views']) || DailyProofRepository::bool($user['show_profile_views']);
    }

    /** $viewer opened $targetId's profile. Never for myself, nor with the switch off. */
    public static function record(array $viewer, string $targetId): void
    {
        if (!self::ready() || $viewer['id'] === $targetId || !self::shows($viewer)) return;
        try {
            Database::pdo()->prepare("
                INSERT INTO profile_views (viewer_id, target_id, viewed_at) VALUES (?, ?, now())
                ON CONFLICT (viewer_id, target_id) DO UPDATE SET viewed_at = now()")->execute([$viewer['id'], $targetId]);
        } catch (\Throwable $e) {
            error_log('[profile_views] ' . $e->getMessage());
        }
    }

    /** The switch turned off: my visits leave everyone's lists. */
    public static function forgetViewer(string $viewerId): void
    {
        if (!self::ready()) return;
        Database::pdo()->prepare("DELETE FROM profile_views WHERE viewer_id = ?")->execute([$viewerId]);
    }

    /** Who may show in someone's list (the visitor's side): not deleted, not banned, the switch on, no block either way. */
    private static function visibleSql(): string
    {
        return "u.deleted_at IS NULL AND coalesce(u.show_profile_views, true)
            AND NOT EXISTS (SELECT 1 FROM bans b WHERE b.guest_id = u.guest_id AND (b.expires_at IS NULL OR b.expires_at > now()))";
    }

    private static function notBlocked(string $userId): array
    {
        $blocks = BlockRepository::getBidirectional($userId, null);
        // + the review, demo and test accounts (HiddenAccounts, 2026-12-26): never a visitor a player sees.
        $ids = HiddenAccounts::withHidden($blocks['user_ids'] ?? [], $userId);
        return $ids === [] ? ['', []] : [' AND u.id NOT IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
    }

    /** Distinct people who checked my profile in the last WEEK_DAYS days (0 with the switch off). */
    public static function weekCount(array $user): int
    {
        if (!self::ready() || !self::shows($user)) return 0;
        try {
            [$nb, $nbArgs] = self::notBlocked($user['id']);
            $stmt = Database::pdo()->prepare("
                SELECT count(*) FROM profile_views v JOIN users u ON u.id = v.viewer_id
                WHERE v.target_id = ? AND v.viewed_at > now() - interval '" . self::WEEK_DAYS . " days' AND " . self::visibleSql() . $nb);
            $stmt->execute([$user['id'], ...$nbArgs]);
            return (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            error_log('[profile_views] ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * My visitors of the last DAYS days, latest first, a page at a time:
     * {hidden, week, items: [{id, username, displayName, photo, isNew, country, cityName, viewedAt, wave, dm}], nextOffset}.
     * hidden: my switch is off (nothing listed).
     */
    public static function page(array $user, int $offset = 0, int $limit = self::PAGE): array
    {
        if (!self::ready()) return ['hidden' => false, 'week' => 0, 'items' => [], 'nextOffset' => null];
        if (!self::shows($user)) return ['hidden' => true, 'week' => 0, 'items' => [], 'nextOffset' => null];
        $limit  = max(1, min(50, $limit));
        $offset = max(0, $offset);
        [$nb, $nbArgs] = self::notBlocked($user['id']);
        $stmt = Database::pdo()->prepare("
            SELECT u.id, u.username, u.display_name, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo,
                   coalesce(u.current_city_id, u.last_seen_city_id, u.home_city_id) AS current_city_id, to_timestamp(u.created_at) AS created_at, extract(epoch FROM v.viewed_at)::bigint AS viewed_at
            FROM profile_views v JOIN users u ON u.id = v.viewer_id
            WHERE v.target_id = ? AND v.viewed_at > now() - interval '" . self::DAYS . " days' AND " . self::visibleSql() . $nb . "
            ORDER BY v.viewed_at DESC, u.id LIMIT " . ($limit + 1) . " OFFSET " . $offset);
        $stmt->execute([$user['id'], ...$nbArgs]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $ids  = array_map(static fn($r) => (string) $r['id'], $rows);
        $waves = $ids !== [] ? Waves::states($user['id'], $ids) : [];
        $dms = [];
        if ($ids !== []) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = Database::pdo()->prepare("SELECT DISTINCT cp2.user_id FROM conversation_participants cp
                JOIN conversation_participants cp2 ON cp2.conversation_id = cp.conversation_id AND cp2.user_id <> cp.user_id
                WHERE cp.user_id = ? AND cp2.user_id IN ({$in})");
            $st->execute([$user['id'], ...$ids]);
            $dms = array_flip(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)));
        }
        $items = [];
        foreach ($rows as $r) {
            $id = (string) $r['id'];
            $cityNum = preg_match('/^city_(\d+)$/', (string) $r['current_city_id'], $m) ? (int) $m[1] : null;
            $items[] = [
                'id' => $id, 'username' => $r['username'], 'displayName' => $r['username'] ?: $r['display_name'], 'photo' => $r['photo'],
                'isNew' => strtotime((string) $r['created_at']) > time() - 7 * 86400,
                'country' => $cityNum !== null ? CityRepository::countryOf($cityNum) : null,
                'cityName' => $cityNum !== null ? (CityRepository::findById($cityNum)['name'] ?? null) : null,
                'viewedAt' => (int) $r['viewed_at'],
                'wave' => $waves[$id] ?? 'none',
                'dm' => isset($dms[$id]),
            ];
        }
        return [
            'hidden' => false,
            'week' => $offset === 0 ? self::weekCount($user) : null,
            'items' => $items,
            'nextOffset' => $more ? $offset + $limit : null,
        ];
    }
}
