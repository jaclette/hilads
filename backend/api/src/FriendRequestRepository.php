<?php

declare(strict_types=1);

/**
 * Friend-request flow.
 *
 * A request lives in `friend_requests` until the receiver accepts/declines or
 * the sender cancels. Only `accepted` requests promote the pair into the
 * existing `user_friends` table (bilateral rows, kept outside this repo for
 * symmetry with the legacy unfriend endpoint).
 *
 * Listing endpoints JOIN `users` here so the clients render avatars + names
 * without a second round-trip per row.
 */
class FriendRequestRepository
{
    // ── Write ─────────────────────────────────────────────────────────────────

    /**
     * $source: the screen the request was sent from (2026-12-22, Admin › Friends), null from older apps. Saved only
     * once migrate.php has added the column: before that the request is created without it.
     */
    public static function create(string $senderId, string $receiverId, ?string $source = null): array
    {
        $id = bin2hex(random_bytes(16));
        if ($source !== null) {
            try {
                $stmt = Database::pdo()->prepare("
                    INSERT INTO friend_requests (id, sender_id, receiver_id, status, source)
                    VALUES (?, ?, ?, 'pending', ?)
                    RETURNING id, sender_id, receiver_id, status,
                              to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                              to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS updated_at
                ");
                $stmt->execute([$id, $senderId, $receiverId, $source]);
                return $stmt->fetch(\PDO::FETCH_ASSOC);
            } catch (\PDOException $e) {
                if (!str_contains($e->getMessage(), 'source')) throw $e;   // column not there yet: without it
            }
        }
        $stmt = Database::pdo()->prepare("
            INSERT INTO friend_requests (id, sender_id, receiver_id, status)
            VALUES (?, ?, ?, 'pending')
            RETURNING id, sender_id, receiver_id, status,
                      to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                      to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS updated_at
        ");
        $stmt->execute([$id, $senderId, $receiverId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /** The screen a request comes from, as the app sends it: a short lower-case key, else null. */
    public static function cleanSource(mixed $raw): ?string
    {
        if (!is_string($raw)) return null;
        $v = strtolower(trim($raw));
        return preg_match('/^[a-z][a-z0-9_]{0,39}$/', $v) ? $v : null;
    }

    public static function setStatus(string $id, string $status): void
    {
        Database::pdo()
            ->prepare("UPDATE friend_requests SET status = ?, updated_at = now() WHERE id = ?")
            ->execute([$status, $id]);
    }

    // ── Read ──────────────────────────────────────────────────────────────────

    public static function findById(string $id): ?array
    {
        $stmt = Database::pdo()->prepare("
            SELECT id, sender_id, receiver_id, status,
                   to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                   to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS updated_at
            FROM friend_requests WHERE id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * The single pending row between two users in either direction (or null).
     * Used by the send endpoint to detect both idempotent re-sends and the
     * mutual-add case (B already sent A a pending request → auto-accept).
     */
    public static function findPendingBetween(string $userA, string $userB): ?array
    {
        $stmt = Database::pdo()->prepare("
            SELECT id, sender_id, receiver_id, status,
                   to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                   to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS updated_at
            FROM friend_requests
            WHERE (
                    (sender_id = ? AND receiver_id = ? AND status IN ('pending', 'declined'))
                 OR (sender_id = ? AND receiver_id = ? AND status = 'pending')
              )
            ORDER BY (status = 'pending') DESC, created_at DESC
            LIMIT 1
        ");
        $stmt->execute([$userA, $userB, $userB, $userA]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        // A decline tells the sender nothing (2026-12-23): to $userA, their own declined request still reads as pending.
        if ($row !== null) $row['status'] = 'pending';
        return $row;
    }

    public static function listIncomingPending(string $userId, int $limit = 50, int $offset = 0): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT
                fr.id, fr.sender_id, fr.receiver_id, fr.status,
                to_char(fr.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                to_char(fr.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS updated_at,
                u.id                AS other_user_id,
                u.display_name      AS other_display_name,
                u.profile_photo_url AS other_photo_url,
                u.vibe              AS other_vibe
            FROM friend_requests fr
            JOIN users u ON u.id = fr.sender_id AND u.deleted_at IS NULL
            WHERE fr.receiver_id = :uid AND fr.status = 'pending' AND " . self::shownSql(':uid') . "
            ORDER BY fr.created_at DESC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':uid', $userId);
        $stmt->bindValue(':limit',  $limit,  \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function listOutgoingPending(string $userId, int $limit = 50, int $offset = 0): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT
                fr.id, fr.sender_id, fr.receiver_id, 'pending' AS status,
                to_char(fr.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                to_char(fr.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS updated_at,
                u.id                AS other_user_id,
                u.display_name      AS other_display_name,
                u.profile_photo_url AS other_photo_url,
                u.vibe              AS other_vibe
            FROM friend_requests fr
            JOIN users u ON u.id = fr.receiver_id AND u.deleted_at IS NULL
            WHERE fr.sender_id = :uid AND fr.status IN ('pending', 'declined') AND " . self::shownSql(':uid') . "
            ORDER BY fr.created_at DESC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':uid', $userId);
        $stmt->bindValue(':limit',  $limit,  \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function incomingPendingCount(string $userId): int
    {
        // The same people the list shows (2026-12-23): never a blocked, banned or deleted sender in the count.
        $stmt = Database::pdo()->prepare("
            SELECT COUNT(*) FROM friend_requests fr JOIN users u ON u.id = fr.sender_id
            WHERE fr.receiver_id = :uid AND fr.status = 'pending' AND " . self::shownSql(':uid'));
        $stmt->execute([':uid' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Are these two users already friends? Read from user_friends; either
     * direction is fine since the table is bilateral.
     */
    public static function areFriends(string $userA, string $userB): bool
    {
        $stmt = Database::pdo()
            ->prepare("SELECT 1 FROM user_friends WHERE user_id = ? AND friend_id = ?");
        $stmt->execute([$userA, $userB]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Promote an accepted request into the bilateral friendship table. Idempotent
     * (ON CONFLICT DO NOTHING) so the request endpoint can call this without a
     * pre-check.
     */
    public static function insertFriendship(string $userA, string $userB): void
    {
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO user_friends (user_id, friend_id) VALUES (?, ?) ON CONFLICT DO NOTHING")
            ->execute([$userA, $userB]);
        $pdo->prepare("INSERT INTO user_friends (user_id, friend_id) VALUES (?, ?) ON CONFLICT DO NOTHING")
            ->execute([$userB, $userA]);
    }

    // ── Friends screen (2026-12-23, docs/mockups/friend-requests.html) ───────

    /**
     * Who may show in my friends lists and counts (u = the other user, $me = a named parameter holding my id):
     * not deleted, not banned, no block either way. Named, so one parameter serves every mention.
     */
    public static function shownSql(string $me): string
    {
        return "u.deleted_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM bans b WHERE (b.user_id = u.id OR b.guest_id = u.guest_id) AND (b.expires_at IS NULL OR b.expires_at > now()))
            AND NOT EXISTS (SELECT 1 FROM blocks k WHERE (k.blocker_user_id = {$me} AND (k.blocked_user_id = u.id OR k.blocked_guest_id = u.guest_id))
                                                     OR (k.blocked_user_id = {$me} AND k.blocker_user_id = u.id))"
            // The other person is never a review, demo or test account (HiddenAccounts, 2026-12-26).
            . (class_exists('HiddenAccounts') ? HiddenAccounts::sqlNot('u.id', null) : '');
    }

    /**
     * Everything the Friends screen, the Hi requests card, the notifications strip and the Passport need, in one call:
     * {friends: [person + lastActiveAt], incoming: [request], outgoing: [request], counts: {friends, incoming, outgoing}}.
     * person = {id, username, displayName, photo, country, cityName}; request = {id, createdAt, user: person}.
     */
    public static function mine(string $userId): array
    {
        $pdo = Database::pdo();
        $cols = "u.id, u.username, u.display_name, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo,
                 coalesce(u.current_city_id, u.last_seen_city_id, u.home_city_id) AS city_id";
        $st = $pdo->prepare("
            SELECT {$cols}, extract(epoch FROM u.last_seen_at)::bigint AS last_active
            FROM user_friends f JOIN users u ON u.id = f.friend_id
            WHERE f.user_id = :uid AND " . self::shownSql(':uid') . "
            ORDER BY u.last_seen_at DESC NULLS LAST, u.id LIMIT 500");
        $st->execute([':uid' => $userId]);
        $friends = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $friends[] = self::person($r) + ['lastActiveAt' => $r['last_active'] !== null ? (int) $r['last_active'] : null];
        }
        $requests = function (string $mine, string $other, string $statuses) use ($pdo, $cols, $userId): array {
            $st = $pdo->prepare("
                SELECT fr.id AS request_id, extract(epoch FROM fr.created_at)::bigint AS created, {$cols}
                FROM friend_requests fr JOIN users u ON u.id = fr.{$other}
                WHERE fr.{$mine} = :uid AND fr.status IN ({$statuses}) AND " . self::shownSql(':uid') . "
                ORDER BY fr.created_at DESC LIMIT 200");
            $st->execute([':uid' => $userId]);
            return array_map(fn(array $r) => ['id' => (string) $r['request_id'], 'createdAt' => (int) $r['created'], 'user' => self::person($r)],
                             $st->fetchAll(\PDO::FETCH_ASSOC));
        };
        $incoming = $requests('receiver_id', 'sender_id', "'pending'");
        // A decline stays silent: to the sender it is still "sent".
        $outgoing = $requests('sender_id', 'receiver_id', "'pending', 'declined'");
        return ['friends' => $friends, 'incoming' => $incoming, 'outgoing' => $outgoing,
                'counts' => ['friends' => count($friends), 'incoming' => count($incoming), 'outgoing' => count($outgoing)]];
    }

    /** One row's person: the flag and the city of where they are now (else last seen, else home). */
    private static function person(array $r): array
    {
        $num  = preg_match('/^city_(\d+)$/', (string) ($r['city_id'] ?? ''), $m) ? (int) $m[1] : null;
        $name = $num !== null ? (CityRepository::findById($num)['name'] ?? null) : null;
        return [
            'id'          => (string) $r['id'],
            'username'    => $r['username'],
            'displayName' => $r['username'] ?: ($r['display_name'] ?? ''),
            'photo'       => $r['photo'],
            'country'     => $num !== null ? CityRepository::countryOf($num) : null,
            'cityName'    => $name !== null ? CityNames::short($name, DailyI18n::current()) : null,
        ];
    }
}
