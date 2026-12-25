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

    /**
     * {unread, mentions, firstUnreadId} of $channel ('city_<n>' or 'world') for this identity, or null before the
     * migration. firstUnreadId: the oldest unread message (a reply's answer is what the chat draws; the app handles it).
     */
    public static function state(string $identityKey, ?string $userId, ?string $guestId, string $channel, string $fallback = "now() - interval '7 days'"): ?array
    {
        if (!self::ready()) return null;
        $world = $channel === 'world';
        // Where a row counts, and the two markers that can make it read.
        $place = $world
            ? "(m.channel_id = 'world' OR (m.world_thread IS NOT NULL AND m.written_in = 'world'))"
            : "m.channel_id = :cid AND (m.world_thread IS NULL OR m.written_in IS DISTINCT FROM 'world')";
        $own   = $world ? 'w.last_read_at' : 'c.last_read_at';
        $other = $world ? 'c.last_read_at' : 'w.last_read_at';
        $cityJoin = $world ? 'c.channel_id = m.channel_id' : 'c.channel_id = :cid2';
        $mention = $userId !== null ? json_encode([['userId' => $userId]]) : json_encode([['guestId' => (string) $guestId]]);
        $sql = "
            SELECT count(*) AS unread,
                   count(*) FILTER (WHERE m.mentions @> :mj::jsonb
                        OR EXISTS (SELECT 1 FROM messages r WHERE r.id = m.reply_to_id
                                   AND ((:uid1::text IS NOT NULL AND r.user_id = :uid2) OR (:gid1::text IS NOT NULL AND r.guest_id = :gid2)))) AS mentions,
                   (array_agg(m.id ORDER BY m.created_at ASC))[1] AS first_id
            FROM messages m
            LEFT JOIN channel_read_positions w ON w.identity_key = :ik1 AND w.channel_id = 'world'
            LEFT JOIN channel_read_positions c ON c.identity_key = :ik2 AND $cityJoin
            WHERE $place
              AND m.type IN ('text', 'image')
              AND m.deleted_at IS NULL
              AND m.created_at > COALESCE($own, $fallback)
              AND (m.world_thread IS NULL OR $other IS NULL OR m.created_at > $other)
              AND NOT ((:uid3::text IS NOT NULL AND m.user_id = :uid4) OR (:gid3::text IS NOT NULL AND m.guest_id = :gid4))";
        $p = [':mj' => $mention, ':ik1' => $identityKey, ':ik2' => $identityKey,
              ':uid1' => $userId, ':uid2' => $userId, ':uid3' => $userId, ':uid4' => $userId,
              ':gid1' => $guestId, ':gid2' => $guestId, ':gid3' => $guestId, ':gid4' => $guestId];
        if (!$world) { $p[':cid'] = $channel; $p[':cid2'] = $channel; }
        try {
            $st = Database::pdo()->prepare($sql);
            $st->execute($p);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[hi-unread] ' . $e->getMessage());
            return null;
        }
        return ['unread' => (int) ($r['unread'] ?? 0), 'mentions' => (int) ($r['mentions'] ?? 0), 'firstUnreadId' => $r['first_id'] ?? null];
    }
}
