<?php

declare(strict_types=1);

/**
 * "Hi": the one place for conversations and people (header icon → Hi screen, 2026-11-30).
 *
 * One source of truth for the header icon:
 *   number = conversations waiting for me: private chats with unread messages, plans I joined with
 *            unread messages, and the city / World chat when someone mentioned me or replied to me
 *            since my last visit;
 *   dot    = new messages in the city or World chat since my last visit (never adds to the number).
 * A muted conversation never counts. Opening a conversation clears its part (each chat's own
 * read position: conversation_participants / event_participants / channel_read_positions).
 *
 * Mutes are per identity ('u:<id>' or 'g:<guestId>') and per target: 'city_<n>', 'world',
 * 'event:<channelId>', 'dm:<conversationId>'. They also silence that chat's pushes.
 */
final class Hi
{
    public const TARGET = '/^(city_\d+|world|event:[A-Za-z0-9_\-]{1,64}|dm:[A-Za-z0-9_\-]{1,64})$/';
    private const PLAN_LIMIT = 20;

    // ── Mutes ─────────────────────────────────────────────────────────────────

    /** @return string[] the muted targets of this identity */
    public static function mutes(?string $identityKey): array
    {
        if ($identityKey === null) return [];
        $stmt = Database::pdo()->prepare('SELECT target FROM chat_mutes WHERE identity_key = ?');
        $stmt->execute([$identityKey]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function setMute(string $identityKey, string $target, bool $muted): void
    {
        if (!preg_match(self::TARGET, $target)) throw new InvalidArgumentException('bad target');
        $pdo = Database::pdo();
        if ($muted) {
            $pdo->prepare('INSERT INTO chat_mutes (identity_key, target) VALUES (?, ?) ON CONFLICT DO NOTHING')->execute([$identityKey, $target]);
        } else {
            $pdo->prepare('DELETE FROM chat_mutes WHERE identity_key = ? AND target = ?')->execute([$identityKey, $target]);
        }
        self::bumpCounts($identityKey);   // the icon follows at once
    }


    /** My muted chats with their names (notification settings): [{target, kind, name, country?}]. */
    public static function muteList(?string $identityKey, ?string $userId): array
    {
        $out = [];
        foreach (self::mutes($identityKey) as $t) {
            if ($t === 'world') { $out[] = ['target' => $t, 'kind' => 'world', 'name' => null]; continue; }
            if (preg_match('/^city_(\d+)$/', $t, $m)) {
                $c = CityRepository::findById((int) $m[1]);
                $out[] = ['target' => $t, 'kind' => 'city', 'name' => $c['name'] ?? null, 'country' => $c['country'] ?? null];
            } elseif (str_starts_with($t, 'event:')) {
                $st = Database::pdo()->prepare('SELECT title FROM channel_events WHERE channel_id = ?');
                $st->execute([substr($t, 6)]);
                $title = $st->fetchColumn();
                if ($title !== false) $out[] = ['target' => $t, 'kind' => 'plan', 'name' => (string) $title];
            } elseif (str_starts_with($t, 'dm:') && $userId !== null) {
                $st = Database::pdo()->prepare("SELECT coalesce(u.username, u.display_name) FROM conversation_participants cp
                                                JOIN users u ON u.id = cp.user_id AND u.deleted_at IS NULL
                                                WHERE cp.conversation_id = ? AND cp.user_id <> ?");
                $st->execute([substr($t, 3), $userId]);
                $name = $st->fetchColumn();
                if ($name !== false) $out[] = ['target' => $t, 'kind' => 'dm', 'name' => (string) $name];
            }
        }
        return $out;
    }

    /** Is this chat muted for that user (push fan-outs)? Users only: guests get no pushes. */
    public static function isMutedForUser(string $userId, string $target): bool
    {
        try {
            $stmt = Database::pdo()->prepare('SELECT 1 FROM chat_mutes WHERE identity_key = ? AND target = ?');
            $stmt->execute(['u:' . $userId, $target]);
            return (bool) $stmt->fetchColumn();
        } catch (\Throwable) {
            return false;   // never block a push on a missing table
        }
    }

    /** @param string[] $userIds @return string[] those who muted $target (drop them from a push fan-out) */
    public static function mutedUsers(array $userIds, string $target): array
    {
        if ($userIds === []) return [];
        try {
            $keys = array_map(static fn($u) => 'u:' . $u, $userIds);
            $ph   = implode(',', array_fill(0, count($keys), '?'));
            $stmt = Database::pdo()->prepare("SELECT substr(identity_key, 3) FROM chat_mutes WHERE target = ? AND identity_key IN ($ph)");
            $stmt->execute([$target, ...$keys]);
            return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (\Throwable) {
            return [];
        }
    }

    // ── Channels (city, World) ────────────────────────────────────────────────

    /**
     * New messages since my last visit in a city or the World chat, and how many of them mention me
     * or reply to me. $channel: 'city_<n>' or 'world'.
     * @return array{unread:int, mentions:int}
     */
    public static function channelState(string $identityKey, ?string $userId, ?string $guestId, string $channel): array
    {
        $mention = $userId !== null ? json_encode([['userId' => $userId]]) : json_encode([['guestId' => (string) $guestId]]);
        $stmt = Database::pdo()->prepare("
            SELECT count(*) AS unread,
                   count(*) FILTER (WHERE m.mentions @> :mj::jsonb
                        OR EXISTS (SELECT 1 FROM messages r WHERE r.id = m.reply_to_id
                                   AND ((:uid1::text IS NOT NULL AND r.user_id = :uid2) OR (:gid1::text IS NOT NULL AND r.guest_id = :gid2)))) AS mentions
            FROM messages m
            WHERE m.channel_id = :cid
              AND m.type IN ('text', 'image')
              AND m.deleted_at IS NULL
              AND m.created_at > COALESCE((SELECT last_read_at FROM channel_read_positions WHERE identity_key = :ik AND channel_id = :cid2),
                                          now() - interval '7 days')
              AND NOT ((:uid3::text IS NOT NULL AND m.user_id = :uid4) OR (:gid3::text IS NOT NULL AND m.guest_id = :gid4))
        ");
        $stmt->execute([':mj' => $mention, ':cid' => $channel, ':cid2' => $channel, ':ik' => $identityKey,
                        ':uid1' => $userId, ':uid2' => $userId, ':uid3' => $userId, ':uid4' => $userId,
                        ':gid1' => $guestId, ':gid2' => $guestId, ':gid3' => $guestId, ':gid4' => $guestId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['unread' => (int) ($r['unread'] ?? 0), 'mentions' => (int) ($r['mentions'] ?? 0)];
    }

    // ── Plans ─────────────────────────────────────────────────────────────────

    /**
     * The plans I joined that are still on (today or undated, not expired): latest message and how many
     * messages from others I haven't read.
     */
    public static function plans(?string $userId, ?string $guestId): array
    {
        if ($userId === null && $guestId === null) return [];
        $stmt = Database::pdo()->prepare("
            SELECT ch.id AS channel_id, ce.title, extract(epoch FROM ce.starts_at)::bigint AS starts_at, ce.location, ce.venue,
                   ce.city_id, ep.last_read_at,
                   lm.nickname AS last_nickname, lm.content AS last_content, lm.type AS last_type,
                   extract(epoch FROM lm.created_at)::bigint AS last_at,
                   (SELECT count(*) FROM messages m WHERE m.channel_id = ch.id AND m.type IN ('text', 'image') AND m.deleted_at IS NULL
                      AND m.created_at > COALESCE(ep.last_read_at, ep.joined_at)
                      AND NOT ((:uid1::text IS NOT NULL AND m.user_id = :uid2) OR (:gid1::text IS NOT NULL AND m.guest_id = :gid2))) AS unread
            FROM event_participants ep
            JOIN channels ch        ON ch.id = ep.channel_id AND ch.type = 'event' AND ch.status = 'active'
            JOIN channel_events ce  ON ce.channel_id = ch.id
            LEFT JOIN LATERAL (
                SELECT nickname, CASE WHEN type = 'image' THEN '' ELSE content END AS content, type, created_at
                FROM messages WHERE channel_id = ch.id AND type IN ('text', 'image') AND deleted_at IS NULL
                ORDER BY created_at DESC LIMIT 1
            ) lm ON true
            WHERE ((:uid3::text IS NOT NULL AND ep.user_id = :uid4) OR (:gid3::text IS NOT NULL AND ep.guest_id = :gid4))
              AND ce.expires_at > now()
              AND (ce.occurrence_date IS NULL OR ce.occurrence_date >= CURRENT_DATE)
            ORDER BY COALESCE(lm.created_at, ce.starts_at) DESC
            LIMIT " . self::PLAN_LIMIT);
        $stmt->execute([':uid1' => $userId, ':uid2' => $userId, ':uid3' => $userId, ':uid4' => $userId,
                        ':gid1' => $guestId, ':gid2' => $guestId, ':gid3' => $guestId, ':gid4' => $guestId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'channelId' => (string) $r['channel_id'], 'title' => (string) $r['title'],
                'startsAt'  => $r['starts_at'] !== null ? (int) $r['starts_at'] : null,
                'place'     => $r['venue'] ?: $r['location'],
                'last'      => $r['last_at'] !== null ? ['nickname' => $r['last_nickname'], 'content' => $r['last_content'],
                                                         'image' => $r['last_type'] === 'image', 'at' => (int) $r['last_at']] : null,
                'unread'    => (int) $r['unread'],
            ];
        }
        return $out;
    }

    /** Plans coming up in a city that I haven't joined (the "Plans near you" fallback). */
    public static function nearbyPlans(int $cityChannel, ?string $userId, ?string $guestId, int $limit = 3): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT ch.id AS channel_id, ce.title, extract(epoch FROM ce.starts_at)::bigint AS starts_at, ce.venue, ce.location,
                   (SELECT count(*) FROM event_participants p WHERE p.channel_id = ch.id) AS going
            FROM channel_events ce
            JOIN channels ch ON ch.id = ce.channel_id AND ch.type = 'event' AND ch.status = 'active'
            WHERE ce.city_id = :city AND ce.source_type = 'hilads' AND ce.expires_at > now()
              AND (ce.occurrence_date IS NULL OR ce.occurrence_date >= CURRENT_DATE)
              AND NOT EXISTS (SELECT 1 FROM event_participants ep WHERE ep.channel_id = ch.id
                              AND ((:uid1::text IS NOT NULL AND ep.user_id = :uid2) OR (:gid1::text IS NOT NULL AND ep.guest_id = :gid2)))
            ORDER BY ce.starts_at ASC
            LIMIT " . max(1, min(10, $limit)));
        $stmt->execute([':city' => 'city_' . $cityChannel, ':uid1' => $userId, ':uid2' => $userId, ':gid1' => $guestId, ':gid2' => $guestId]);
        return array_map(static fn(array $r): array => [
            'channelId' => (string) $r['channel_id'], 'title' => (string) $r['title'],
            'startsAt' => $r['starts_at'] !== null ? (int) $r['starts_at'] : null,
            'place' => $r['venue'] ?: $r['location'], 'going' => (int) $r['going'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ── Direct messages ───────────────────────────────────────────────────────

    /**
     * My private chats (blocked people and deleted accounts left out), each with its unread count and
     * whether the other person is here now.
     */
    public static function dms(string $userId): array
    {
        $rows = ConversationRepository::listDmsForUser($userId);
        if ($rows === []) return [];
        $blocked = function_exists('viewerBlockSet') ? viewerBlockSet($userId, null) : [];
        $ids  = array_column($rows, 'id');
        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $pdo  = Database::pdo();
        $stmt = $pdo->prepare("
            SELECT cm.conversation_id, count(*) AS n
            FROM conversation_messages cm
            JOIN conversation_participants cp ON cp.conversation_id = cm.conversation_id AND cp.user_id = ?
            WHERE cm.conversation_id IN ($ph) AND cm.sender_id <> ? AND (cp.last_read_at IS NULL OR cm.created_at > cp.last_read_at)
            GROUP BY cm.conversation_id");
        $stmt->execute([$userId, ...$ids, $userId]);
        $unread = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));

        $others = array_values(array_filter(array_column($rows, 'other_user_id')));
        $info = [];
        if ($others !== []) {
            $ph2  = implode(',', array_fill(0, count($others), '?'));
            $stmt = $pdo->prepare("SELECT u.id, u.username, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo,
                                          (u.deleted_at IS NOT NULL) AS deleted,
                                          EXISTS (SELECT 1 FROM presence p WHERE p.user_id = u.id AND p.last_seen_at > now() - interval '300 seconds') AS online
                                   FROM users u WHERE u.id IN ($ph2)");
            $stmt->execute($others);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) $info[$u['id']] = $u;
        }

        $out = [];
        foreach ($rows as $r) {
            $other = $r['other_user_id'];
            $u     = $info[$other] ?? null;
            // A deleted account (or a row whose user is gone) never shows: nothing to answer there.
            if ($u === null || $u['deleted'] === true || $u['deleted'] === 't') continue;
            if (self::blocked($blocked, $other)) continue;
            $out[] = [
                'conversationId' => (string) $r['id'], 'userId' => (string) $other,
                'name'      => $u['username'] ?: $r['other_display_name'], 'photoUrl' => $u['photo'],
                'online'    => $u['online'] === true || $u['online'] === 't',
                'last'      => $r['last_message'] !== null ? ['content' => (string) $r['last_message'], 'mine' => $r['last_sender_id'] === $userId,
                                                              'at' => strtotime((string) $r['last_message_at']) ?: null] : null,
                'unread'    => $unread[$r['id']] ?? 0,
            ];
        }
        return $out;
    }

    private static function blocked(array $set, string $userId): bool
    {
        return in_array($userId, $set['user_ids'] ?? [], true);
    }

    /** People who waved at me this week and I haven't waved back to (the "Wave back" rows). */
    public static function wavesIn(string $userId, int $limit = 5): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT w.from_user_id AS id, u.username, u.display_name, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo,
                   extract(epoch FROM max(w.created_at))::bigint AS at
            FROM waves w
            JOIN users u ON u.id = w.from_user_id AND u.deleted_at IS NULL
            WHERE w.to_user_id = ? AND w.created_at > now() - interval '7 days'
              AND NOT EXISTS (SELECT 1 FROM waves b WHERE b.from_user_id = w.to_user_id AND b.to_user_id = w.from_user_id AND b.created_at >= w.created_at)
            GROUP BY w.from_user_id, u.username, u.display_name, u.profile_thumb_photo_url, u.profile_photo_url
            ORDER BY at DESC LIMIT " . max(1, min(20, $limit)));
        $stmt->execute([$userId]);
        return array_map(static fn(array $r): array => ['userId' => (string) $r['id'], 'name' => $r['username'] ?: $r['display_name'],
                                                         'photoUrl' => $r['photo'], 'at' => (int) $r['at']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ── The icon and the screen ───────────────────────────────────────────────

    /**
     * The header icon's state. $cityChannel: the channel number of the city I'm in (null: World only).
     * @return array{count:int, dot:bool, dms:int, plans:int, city:?array, world:array, muted:string[]}
     */
    public static function counts(?string $userId, ?string $guestId, ?int $cityChannel): array
    {
        $ik = WorldRepository::identityKey($userId, $guestId);
        if ($ik === null) return self::computeCounts(null, $userId, $guestId, $cityChannel);
        // Kept COUNTS_TTL seconds per identity (+ the guest id: plans and mentions also match it, + the city).
        // Marking a chat read, a mute or hiding a conversation bumps the identity's generation: at once.
        $key = 'hi_counts_v1:' . $ik . ':' . self::countsGeneration($ik) . ':' . ($guestId ?? '-') . ':' . ($cityChannel ?? '-');
        return Cache::remember($key, self::COUNTS_TTL, static fn(): array => self::computeCounts($ik, $userId, $guestId, $cityChannel))
            ?? self::computeCounts($ik, $userId, $guestId, $cityChannel);
    }

    /** The header icon's cache (seconds): a new message shows within this delay at most. */
    public const COUNTS_TTL = 14;   // whole seconds (an entry lives until the end of its last second): 15 s at most

    /** A read, a mute, a hidden conversation: this identity's counts are recomputed on the next call. */
    public static function bumpCounts(?string $identityKey): void
    {
        if ($identityKey === null || $identityKey === '') return;
        Cache::set('hi_counts_gen_v1:' . $identityKey, ['g' => bin2hex(random_bytes(6))], 3600);
    }

    private static function countsGeneration(string $identityKey): string
    {
        return (string) (Cache::get('hi_counts_gen_v1:' . $identityKey)['g'] ?? 'g0');
    }

    /** The counts, read with counts-only queries (same rules as dms() and plans(), without their rows' content). */
    private static function computeCounts(?string $ik, ?string $userId, ?string $guestId, ?int $cityChannel): array
    {
        $muted = array_flip(self::mutes($ik));
        $dms   = $userId !== null ? self::dmUnread($userId) : [];
        $plans = self::planUnread($userId, $guestId);
        $city  = ($ik !== null && $cityChannel !== null) ? self::channelState($ik, $userId, $guestId, 'city_' . $cityChannel) : null;
        $world = $ik !== null ? self::channelState($ik, $userId, $guestId, 'world') : ['unread' => 0, 'mentions' => 0];
        return self::tally($dms, $plans, $city, $world, $cityChannel, $muted);
    }

    /**
     * dms() reduced to what the icon needs ({conversationId, unread}), in one query: the same 50 latest
     * conversations (a hidden one until a newer message), deleted accounts and blocked people left out.
     */
    private static function dmUnread(string $userId): array
    {
        $stmt = Database::pdo()->prepare("
            WITH conv AS (
                SELECT c.id, cp2.user_id AS other_user_id, cp.last_read_at
                FROM conversations c
                JOIN conversation_participants cp  ON cp.conversation_id = c.id AND cp.user_id = :u1
                JOIN conversation_participants cp2 ON cp2.conversation_id = c.id AND cp2.user_id != :u2
                LEFT JOIN LATERAL (SELECT max(created_at) AS at FROM conversation_messages WHERE conversation_id = c.id) lm ON true
                WHERE cp.hidden_at IS NULL OR cp.hidden_at < COALESCE(lm.at, c.updated_at)
                ORDER BY COALESCE(lm.at, c.updated_at) DESC
                LIMIT 50
            )
            SELECT conv.id, conv.other_user_id,
                   (SELECT count(*) FROM conversation_messages cm
                    WHERE cm.conversation_id = conv.id AND cm.sender_id <> :u3
                      AND (conv.last_read_at IS NULL OR cm.created_at > conv.last_read_at)) AS unread
            FROM conv JOIN users u ON u.id = conv.other_user_id AND u.deleted_at IS NULL
        ");
        $stmt->execute([':u1' => $userId, ':u2' => $userId, ':u3' => $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) return [];
        $blocked = function_exists('viewerBlockSet') ? viewerBlockSet($userId, null) : [];
        $out = [];
        foreach ($rows as $r) {
            if (self::blocked($blocked, (string) $r['other_user_id'])) continue;
            $out[] = ['conversationId' => (string) $r['id'], 'unread' => (int) $r['unread']];
        }
        return $out;
    }

    /** plans() reduced to {channelId, unread}: the same plans (the 20 with the latest activity), no message content. */
    private static function planUnread(?string $userId, ?string $guestId): array
    {
        if ($userId === null && $guestId === null) return [];
        $stmt = Database::pdo()->prepare("
            SELECT ch.id AS channel_id,
                   (SELECT count(*) FROM messages m WHERE m.channel_id = ch.id AND m.type IN ('text', 'image') AND m.deleted_at IS NULL
                      AND m.created_at > COALESCE(ep.last_read_at, ep.joined_at)
                      AND NOT ((:uid1::text IS NOT NULL AND m.user_id = :uid2) OR (:gid1::text IS NOT NULL AND m.guest_id = :gid2))) AS unread
            FROM event_participants ep
            JOIN channels ch        ON ch.id = ep.channel_id AND ch.type = 'event' AND ch.status = 'active'
            JOIN channel_events ce  ON ce.channel_id = ch.id
            LEFT JOIN LATERAL (
                SELECT max(created_at) AS created_at FROM messages
                WHERE channel_id = ch.id AND type IN ('text', 'image') AND deleted_at IS NULL
            ) lm ON true
            WHERE ((:uid3::text IS NOT NULL AND ep.user_id = :uid4) OR (:gid3::text IS NOT NULL AND ep.guest_id = :gid4))
              AND ce.expires_at > now()
              AND (ce.occurrence_date IS NULL OR ce.occurrence_date >= CURRENT_DATE)
            ORDER BY COALESCE(lm.created_at, ce.starts_at) DESC
            LIMIT " . self::PLAN_LIMIT);
        $stmt->execute([':uid1' => $userId, ':uid2' => $userId, ':uid3' => $userId, ':uid4' => $userId,
                        ':gid1' => $guestId, ':gid2' => $guestId, ':gid3' => $guestId, ':gid4' => $guestId]);
        return array_map(static fn(array $r): array => ['channelId' => (string) $r['channel_id'], 'unread' => (int) $r['unread']],
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Pure: the icon's number and dot from each part (unit-tested). */
    public static function tally(array $dms, array $plans, ?array $city, array $world, ?int $cityChannel, array $muted): array
    {
        $dmN = count(array_filter($dms, static fn($d) => $d['unread'] > 0 && !isset($muted['dm:' . $d['conversationId']])));
        $plN = count(array_filter($plans, static fn($p) => $p['unread'] > 0 && !isset($muted['event:' . $p['channelId']])));
        $cityOn  = $city !== null && !isset($muted['city_' . $cityChannel]);
        $worldOn = !isset($muted['world']);
        $chN = ($cityOn && $city['mentions'] > 0 ? 1 : 0) + ($worldOn && $world['mentions'] > 0 ? 1 : 0);
        return [
            'count' => $dmN + $plN + $chN,
            'dot'   => ($cityOn && $city['unread'] > 0) || ($worldOn && $world['unread'] > 0),
            'dms'   => $dmN, 'plans' => $plN,
            'city'  => $city !== null ? $city + ['muted' => !$cityOn] : null,
            'world' => $world + ['muted' => !$worldOn],
            'muted' => array_keys($muted),
        ];
    }

    /** Everything the Chats view shows, in one call. */
    public static function hub(?string $userId, ?string $guestId, ?int $cityChannel): array
    {
        $ik    = WorldRepository::identityKey($userId, $guestId);
        $muted = array_flip(self::mutes($ik));
        $dms   = $userId !== null ? self::dms($userId) : [];
        $plans = self::plans($userId, $guestId);
        $city  = ($ik !== null && $cityChannel !== null) ? self::channelState($ik, $userId, $guestId, 'city_' . $cityChannel) : null;
        $world = $ik !== null ? self::channelState($ik, $userId, $guestId, 'world') : ['unread' => 0, 'mentions' => 0];
        $tally = self::tally($dms, $plans, $city, $world, $cityChannel, $muted);

        $channels = [];
        if ($cityChannel !== null) {
            $c = CityRepository::findById($cityChannel) ?? [];
            $channels[] = ['id' => 'city_' . $cityChannel, 'kind' => 'city', 'channelId' => (string) $cityChannel,
                           'name' => $c['name'] ?? null, 'country' => $c['country'] ?? null,
                           'here' => PresenceRepository::getCount($cityChannel),
                           'line' => self::line($cityChannel, $c['name'] ?? null)] + $tally['city'];
        }
        $wa = WorldRepository::activity();
        $channels[] = ['id' => 'world', 'kind' => 'world', 'channelId' => 'world', 'name' => null, 'country' => null,
                       'here' => (int) ($wa['online'] ?? 0), 'line' => self::line('world', null)] + $tally['world'];

        $people = ['here' => 0, 'new' => 0, 'avatars' => []];
        try {
            $s = Members::summary($cityChannel !== null ? 'city_' . $cityChannel : null, $userId, $guestId);
            $here = array_values(array_filter($s['hereNow'] ?? [], static fn($m) => ($m['id'] ?? null) !== $userId));
            $world  = Members::worldHeaderLine();
            $people = ['here' => count($here), 'new' => count($s['justLanded'] ?? []),
                       'cityMembers' => $cityChannel !== null ? (int) ($s['counts']['members'] ?? 0) : null,
                       'worldMembers' => (int) ($world['members'] ?? 0),
                       'avatars' => array_map(static fn($m) => ['id' => $m['id'], 'name' => $m['displayName'] ?? null, 'photoUrl' => $m['photo'] ?? null],
                                              array_slice($here !== [] ? $here : ($s['justLanded'] ?? []), 0, 3)),
                       'suggest' => array_slice($here, 0, 3)];
        } catch (\Throwable $e) {
            error_log('[hi] people: ' . $e->getMessage());
        }

        return [
            'counts'   => ['count' => $tally['count'], 'dot' => $tally['dot']],
            'people'   => $people,
            'channels' => $channels,
            'plans'    => array_map(static fn($p) => $p + ['muted' => isset($muted['event:' . $p['channelId']])], $plans),
            'nearby'   => ($plans === [] && $cityChannel !== null) ? self::nearbyPlans($cityChannel, $userId, $guestId) : [],
            'dms'      => array_map(static fn($d) => $d + ['muted' => isset($muted['dm:' . $d['conversationId']])], $dms),
            'waves'    => $userId !== null ? self::wavesIn($userId) : [],
        ];
    }

    /** The card's line: the question of the day, else the latest message. */
    private static function line(int|string $channel, ?string $cityName): ?array
    {
        try {
            if (HiQuestions::enabled()) {
                $text = HiQuestions::textFor($channel === 'world' ? 'world' : 'city', DailyClock::currentDate());
                if ($text !== '') return ['kind' => 'question', 'text' => HiQuestions::render($text, $cityName)];
            }
        } catch (\Throwable) { /* the latest message instead */ }
        $key  = $channel === 'world' ? 'world' : 'city_' . (int) $channel;
        $stmt = Database::pdo()->prepare("SELECT nickname, content FROM messages WHERE channel_id = ? AND type = 'text' AND deleted_at IS NULL
                                          ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$key]);
        $m = $stmt->fetch(PDO::FETCH_ASSOC);
        return $m ? ['kind' => 'latest', 'nickname' => $m['nickname'], 'text' => $m['content']] : null;
    }
}
