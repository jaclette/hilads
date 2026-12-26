<?php

declare(strict_types=1);

/**
 * Unread in the city chats and World (owner, 2026-12-25). Since 2026-12-20 an answer to the question of the day and
 * every reply under it is stored in its city chat and also shown in World (world_thread). The rules:
 * - a shared row counts as unread once, in the place where it was written (messages.written_in = 'world' for one typed
 *   in World, else its stored city chat);
 * - it is read in both places once seen in either (its time is at or before either read marker);
 * - everything else as before: text or image, not deleted, not mine, after my read marker of that chat.
 * The pure functions say the rules (tests/HiUnreadTest.php); state() runs them in SQL. Before the migration adds
 * written_in, state() returns null and the caller keeps its old query.
 */
final class HiUnread
{
    /** Where a row counts: 'world' or its city channel ('city_<n>'). */
    public static function placeOf(string $channelId, ?string $worldThread, ?string $writtenIn): string
    {
        return $worldThread !== null && $writtenIn === 'world' ? 'world' : $channelId;
    }

    /**
     * Is this row unread for me in $place? $markers: channel id => last read time (unix seconds, absent = never);
     * $fallback: the time before which a never-read chat counts nothing.
     */
    public static function isUnread(array $row, string $place, array $markers, int $fallback): bool
    {
        if (self::placeOf($row['channel_id'], $row['world_thread'] ?? null, $row['written_in'] ?? null) !== $place) return false;
        $t = (int) $row['created_at'];
        if ($t <= ($markers[$place] ?? $fallback)) return false;
        if (($row['world_thread'] ?? null) !== null) {
            // A shared row: seen in the other place too counts as read.
            $other = $place === 'world' ? $row['channel_id'] : 'world';
            if (isset($markers[$other]) && $t <= $markers[$other]) return false;
        }
        return true;
    }

    /** The Hi icon: the sum of the numbers the Hi screen shows (DM and plan unread, mentions in the city and World). */
    public static function iconCount(array $dms, array $plans, int $cityMentions, int $worldMentions): int
    {
        return array_sum(array_map(static fn($d) => (int) $d['unread'], $dms))
             + array_sum(array_map(static fn($p) => (int) $p['unread'], $plans))
             + $cityMentions + $worldMentions;
    }

    private static ?bool $ready = null;
    /** messages.written_in exists (after migrate.php). */
    public static function ready(): bool
    {
        if (self::$ready !== null) return self::$ready;
        try {
            $st = Database::pdo()->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'messages' AND column_name = 'written_in'");
            return self::$ready = (bool) $st->fetchColumn();
        } catch (\Throwable) {
            return self::$ready = false;
        }
    }

    /** Both sides of my blocks, as two Postgres arrays (the chats hide those people's messages, so they never count). */
    public static function blocks(?string $userId, ?string $guestId): array
    {
        static $memo = [];
        $k = ($userId ?? '') . '|' . ($guestId ?? '');
        if (isset($memo[$k])) return $memo[$k];
        $b = ['user_ids' => [], 'guest_ids' => []];
        try {
            if (class_exists('BlockRepository')) $b = BlockRepository::getBidirectional($userId, $guestId);
        } catch (\Throwable $e) {
            error_log('[hi-unread] blocks: ' . $e->getMessage());
        }
        $arr = static fn(array $ids) => '{' . implode(',', array_map(static fn($v) => '"' . str_replace(['\\', '"'], '', (string) $v) . '"', $ids)) . '}';
        return $memo[$k] = [$arr($b['user_ids'] ?? []), $arr($b['guest_ids'] ?? [])];
    }

    /** The unread rows of $channel for me: [FROM ... WHERE ..., params]. Mine, removed and blocked people's never count. */
    private static function unreadSql(string $identityKey, ?string $userId, ?string $guestId, string $channel, string $fallback): array
    {
        $world = $channel === 'world';
        // Where a row counts, and the two markers that can make it read.
        $place = $world
            ? "(m.channel_id = 'world' OR (m.world_thread IS NOT NULL AND m.written_in = 'world'))"
            : "m.channel_id = :cid AND (m.world_thread IS NULL OR m.written_in IS DISTINCT FROM 'world')";
        $own   = $world ? 'w.last_read_at' : 'c.last_read_at';
        $other = $world ? 'c.last_read_at' : 'w.last_read_at';
        $cityJoin = $world ? 'c.channel_id = m.channel_id' : 'c.channel_id = :cid2';
        [$bu, $bg] = self::blocks($userId, $guestId);
        $sql = "
            FROM messages m
            LEFT JOIN channel_read_positions w ON w.identity_key = :ik1 AND w.channel_id = 'world'
            LEFT JOIN channel_read_positions c ON c.identity_key = :ik2 AND $cityJoin
            WHERE $place
              AND m.type IN ('text', 'image')
              AND m.deleted_at IS NULL
              AND m.created_at > COALESCE($own, $fallback)
              AND (m.world_thread IS NULL OR $other IS NULL OR m.created_at > $other)
              AND NOT ((:uid3::text IS NOT NULL AND m.user_id = :uid4) OR (:gid3::text IS NOT NULL AND m.guest_id = :gid4))
              AND (m.user_id IS NULL OR NOT (m.user_id = ANY(:bu::text[])))
              AND (m.guest_id IS NULL OR NOT (m.guest_id = ANY(:bg::text[])))" . (class_exists('HiddenAccounts') ? HiddenAccounts::sqlNot('m.user_id', $userId) : '');
        $p = [':ik1' => $identityKey, ':ik2' => $identityKey, ':uid3' => $userId, ':uid4' => $userId, ':gid3' => $guestId, ':gid4' => $guestId,
              ':bu' => $bu, ':bg' => $bg];
        if (!$world) { $p[':cid'] = $channel; $p[':cid2'] = $channel; }
        return [$sql, $p];
    }

    /** A row that mentions me or replies to one of my messages (SQL condition + its params). */
    private static function toMeSql(?string $userId, ?string $guestId): array
    {
        $mention = $userId !== null ? json_encode([['userId' => $userId]]) : json_encode([['guestId' => (string) $guestId]]);
        return ["(m.mentions @> :mj::jsonb
                  OR EXISTS (SELECT 1 FROM messages r WHERE r.id = m.reply_to_id
                             AND ((:uid1::text IS NOT NULL AND r.user_id = :uid2) OR (:gid1::text IS NOT NULL AND r.guest_id = :gid2))))",
                [':mj' => $mention, ':uid1' => $userId, ':uid2' => $userId, ':gid1' => $guestId, ':gid2' => $guestId]];
    }

    /**
     * {unread, mentions, firstUnreadId} of $channel ('city_<n>' or 'world') for this identity, or null before the
     * migration. firstUnreadId: the oldest unread message (a reply's answer is what the chat draws; the app handles it).
     */
    public static function state(string $identityKey, ?string $userId, ?string $guestId, string $channel, string $fallback = "now() - interval '7 days'"): ?array
    {
        if (!self::ready()) return null;
        [$from, $p] = self::unreadSql($identityKey, $userId, $guestId, $channel, $fallback);
        [$toMe, $p2] = self::toMeSql($userId, $guestId);
        try {
            $st = Database::pdo()->prepare("SELECT count(*) AS unread, count(*) FILTER (WHERE $toMe) AS mentions,
                                                   (array_agg(m.id ORDER BY m.created_at ASC))[1] AS first_id $from");
            $st->execute($p + $p2);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[hi-unread] ' . $e->getMessage());
            return null;
        }
        return ['unread' => (int) ($r['unread'] ?? 0), 'mentions' => (int) ($r['mentions'] ?? 0), 'firstUnreadId' => $r['first_id'] ?? null];
    }

    /**
     * Who wrote since my last visit (2026-12-26, docs/mockups/hi-new-messages.html): the three latest people
     * [{id, name, photoUrl}] and how many people in all. Same rows as state(); null before the migration.
     */
    public static function writers(string $identityKey, ?string $userId, ?string $guestId, string $channel, string $fallback = "now() - interval '7 days'"): ?array
    {
        if (!self::ready()) return null;
        [$from, $p] = self::unreadSql($identityKey, $userId, $guestId, $channel, $fallback);
        try {
            $st = Database::pdo()->prepare("
                SELECT a.who, a.user_id, a.nick, u.profile_photo_url AS photo, count(*) OVER () AS total
                  FROM (SELECT coalesce(m.user_id, 'g:' || m.guest_id) AS who, max(m.user_id) AS user_id,
                               (array_agg(m.nickname ORDER BY m.created_at DESC))[1] AS nick, max(m.created_at) AS at
                        $from GROUP BY 1) a
                  LEFT JOIN users u ON u.id = a.user_id
                 ORDER BY a.at DESC LIMIT 3");
            $st->execute($p);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('[hi-unread] writers: ' . $e->getMessage());
            return null;
        }
        return ['list' => array_map(static fn($r) => ['id' => (string) ($r['user_id'] ?? $r['who']), 'name' => (string) ($r['nick'] ?? ''),
                                                       'photoUrl' => $r['photo'] ?? null], $rows),
                'total' => (int) ($rows[0]['total'] ?? 0)];
    }

    /**
     * The newest unread message that replies to me or mentions me in $channel, and how many there are:
     * {id, kind: reply|mention, at, from {id, name, photoUrl, country}, text, image, count}, or null.
     */
    public static function toMe(string $identityKey, ?string $userId, ?string $guestId, string $channel, string $fallback = "now() - interval '7 days'"): ?array
    {
        if (!self::ready()) return null;
        [$from, $p] = self::unreadSql($identityKey, $userId, $guestId, $channel, $fallback);
        [$toMe, $p2] = self::toMeSql($userId, $guestId);
        try {
            $st = Database::pdo()->prepare("
                SELECT m.id, m.user_id, m.nickname, m.content, m.type, m.country, extract(epoch FROM m.created_at)::bigint AS at,
                       EXISTS (SELECT 1 FROM messages r WHERE r.id = m.reply_to_id
                               AND ((:uid5::text IS NOT NULL AND r.user_id = :uid6) OR (:gid5::text IS NOT NULL AND r.guest_id = :gid6))) AS reply,
                       count(*) OVER () AS total
                $from AND $toMe
                ORDER BY m.created_at DESC LIMIT 1");
            $st->execute($p + $p2 + [':uid5' => $userId, ':uid6' => $userId, ':gid5' => $guestId, ':gid6' => $guestId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) return null;
            $photo = null;
            if ($r['user_id'] !== null) {
                $u = Database::pdo()->prepare("SELECT profile_photo_url FROM users WHERE id = ?");
                $u->execute([$r['user_id']]);
                $photo = $u->fetchColumn() ?: null;
            }
        } catch (\Throwable $e) {
            error_log('[hi-unread] toMe: ' . $e->getMessage());
            return null;
        }
        return ['id' => (string) $r['id'], 'kind' => ($r['reply'] === true || $r['reply'] === 't') ? 'reply' : 'mention', 'at' => (int) $r['at'],
                'from' => ['id' => $r['user_id'] !== null ? (string) $r['user_id'] : null, 'name' => (string) ($r['nickname'] ?? ''), 'photoUrl' => $photo,
                           'country' => $r['country'] ?? null],
                'text' => $r['type'] === 'image' ? '' : (string) ($r['content'] ?? ''), 'image' => $r['type'] === 'image', 'count' => (int) $r['total']];
    }
}
