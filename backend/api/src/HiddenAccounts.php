<?php

declare(strict_types=1);

/**
 * Accounts no real player may ever see (owner, 2026-12-26, after "hilads_review checked your profile"): the store
 * review account (users.is_review), demo and seeded accounts (is_demo, is_fake, except an admin such as @hilads, the
 * official account) and the automated test accounts (sign-ups tagged utm_content = test_e2e).
 *
 * They still use a normal app: their own actions are kept and shown to themselves. Nobody else gets a notification or
 * a push from them, or sees them in a list (members, newcomers, suggestions, rankings, likers), a comment, a like count
 * or a chat line. Contest testers and @jaclette are real people: not hidden.
 */
final class HiddenAccounts
{
    private static ?array $ids = null;

    /** [user id => true]. Cached two minutes (a new review or test account shows up within that). */
    public static function ids(): array
    {
        if (self::$ids !== null) return self::$ids;
        $load = static function (): array {
            $st = Database::pdo()->query("
                SELECT id FROM users WHERE is_review OR is_demo OR (is_fake AND NOT coalesce(is_admin, false))
                UNION SELECT user_id FROM user_signups WHERE utm->>'utm_content' = 'test_e2e' AND user_id IS NOT NULL");
            return ['ids' => array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN))];
        };
        try {
            $v = class_exists('Cache') ? Cache::remember('hidden_accounts_v1', 120, $load) : $load();
        } catch (\Throwable $e) {
            error_log('[hidden-accounts] ' . $e->getMessage());
            $v = null;
        }
        return self::$ids = array_fill_keys($v['ids'] ?? [], true);
    }

    public static function is(?string $userId): bool
    {
        return $userId !== null && $userId !== '' && isset(self::ids()[$userId]);
    }

    /** May $viewer see something by $author? A hidden account sees its own things and other hidden accounts'. */
    public static function visibleTo(?string $author, ?string $viewer): bool
    {
        if (!self::is($author)) return true;
        return $viewer !== null && ($viewer === $author || self::is($viewer));
    }

    /** The person behind a notification (the keys our notifications use), or null. */
    public static function actorOf(array $data): ?string
    {
        foreach (['actorId', 'senderUserId', 'voterId', 'viewerId', 'friendId', 'accepterUserId', 'arriverId', 'fromUserId'] as $k) {
            if (isset($data[$k]) && is_string($data[$k]) && $data[$k] !== '') return $data[$k];
        }
        return null;
    }

    /** The ids as a Postgres array literal, for "NOT (x = ANY(?::text[]))". */
    public static function pgArray(): string
    {
        return '{' . implode(',', array_map(static fn($v) => '"' . preg_replace('/[^A-Za-z0-9_-]/', '', $v) . '"', array_keys(self::ids()))) . '}';
    }

    /**
     * SQL that keeps a hidden account's rows away from $viewer: " AND NOT (col = ANY('{...}'))", or '' when nothing is
     * hidden or the viewer is a hidden account (it sees a normal app). Ids are hex: the literal is safe.
     */
    public static function sqlNot(string $col, ?string $viewer): string
    {
        if (self::is($viewer) || !self::ids()) return '';
        return " AND NOT coalesce($col = ANY('" . self::pgArray() . "'::text[]), false)";
    }

    /** A block list (user ids) plus the hidden accounts, unless the viewer is one of them. */
    public static function withHidden(array $blockedUserIds, ?string $viewer): array
    {
        if (self::is($viewer)) return $blockedUserIds;
        return array_values(array_unique([...$blockedUserIds, ...array_map('strval', array_keys(self::ids()))]));
    }

    /** For tests. */
    public static function setForTest(?array $ids): void
    {
        self::$ids = $ids === null ? null : array_fill_keys($ids, true);
    }
}
