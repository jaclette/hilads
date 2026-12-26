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
        // Shared answers counted once, where written, read once seen in either chat (HiUnread, 2026-12-25).
        $new = HiUnread::state($identityKey, $userId, $guestId, $channel);
        if ($new !== null) return $new;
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
     * How a recurring plan repeats (2026-12-02, the Hi rows' "Every day · 18:00"): {type: daily|weekly|every_n_days,
     * weekdays: [0=Sun..6=Sat] (weekly), intervalDays (every_n_days)}; null for a one-off plan (it keeps its date tile).
     */
    private static function repeat(array $r): ?array
    {
        $type = $r['recurrence_type'] ?? null;
        if (!in_array($type, ['daily', 'weekly', 'every_n_days'], true)) return null;
        $days = [];
        if ($type === 'weekly') {
            $raw = json_decode((string) ($r['series_weekdays'] ?? '[]'), true);
            $days = array_values(array_unique(array_filter(array_map('intval', is_array($raw) ? $raw : []), static fn (int $d): bool => $d >= 0 && $d <= 6)));
            sort($days);
            if (count($days) === 7) return ['type' => 'daily', 'weekdays' => [], 'intervalDays' => null];
        }
        return ['type' => $type, 'weekdays' => $days, 'intervalDays' => $type === 'every_n_days' ? max(1, (int) ($r['interval_days'] ?? 1)) : null];
    }

    /**
     * The plans I joined that are still on (today or undated, not expired): latest message and how many
     * messages from others I haven't read.
     */
    public static function plans(?string $userId, ?string $guestId): array
    {
        if ($userId === null && $guestId === null) return [];
        $stmt = Database::pdo()->prepare("
            SELECT ch.id AS channel_id, ce.title, extract(epoch FROM ce.starts_at)::bigint AS starts_at, ce.location, ce.venue,
                   ce.city_id, ep.last_read_at, ce.series_id, es.recurrence_type, es.weekdays AS series_weekdays, es.interval_days,
                   lm.nickname AS last_nickname, lm.content AS last_content, lm.type AS last_type,
                   extract(epoch FROM lm.created_at)::bigint AS last_at,
                   (SELECT count(*) FROM messages m WHERE m.channel_id = ch.id AND m.type IN ('text', 'image') AND m.deleted_at IS NULL
                      AND m.created_at > COALESCE(ep.last_read_at, ep.joined_at)
                      AND NOT ((:uid1::text IS NOT NULL AND m.user_id = :uid2) OR (:gid1::text IS NOT NULL AND m.guest_id = :gid2))) AS unread
            FROM event_participants ep
            JOIN channels ch        ON ch.id = ep.channel_id AND ch.type = 'event' AND ch.status = 'active'
            JOIN channel_events ce  ON ce.channel_id = ch.id
            LEFT JOIN event_series es ON es.id = ce.series_id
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
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $next = self::nextDates($rows);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'channelId' => (string) $r['channel_id'], 'title' => (string) $r['title'],
                'startsAt'  => $r['starts_at'] !== null ? (int) $r['starts_at'] : null,
                // The next time it happens (a recurring plan: its next occurrence; else its start). 2026-12-01.
                'nextAt'    => $next[(string) $r['channel_id']] ?? ($r['starts_at'] !== null ? (int) $r['starts_at'] : null),
                'recurring' => !empty($r['series_id']),
                'repeat'    => self::repeat($r),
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
                   es.recurrence_type, es.weekdays AS series_weekdays, es.interval_days,
                   (SELECT count(*) FROM event_participants p WHERE p.channel_id = ch.id) AS going
            FROM channel_events ce
            JOIN channels ch ON ch.id = ce.channel_id AND ch.type = 'event' AND ch.status = 'active'
            LEFT JOIN event_series es ON es.id = ce.series_id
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
            'repeat'   => self::repeat($r),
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

        // The sender's welcome chats (Welcome): a tag in the list, to find them.
        $welcome = class_exists('Welcome') ? Welcome::conversationsOf($userId, array_map('strval', $ids)) : [];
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
            ] + (isset($welcome[(string) $r['id']]) ? ['tag' => 'Welcome'] : []);
        }
        return $out;
    }

    /**
     * A recurring plan's next occurrence start (unix), by channel id: today's if it hasn't ended yet, else the next
     * matching day. Plans of one series share one canonical row (occurrences are synthesized on read).
     */
    private static function nextDates(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn($r) => $r['series_id'] ?? null, $rows))));
        if ($ids === []) return [];
        $out = [];
        try {
            $st = Database::pdo()->prepare("SELECT * FROM event_series WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $st->execute($ids);
            $series = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $series[(string) $s['id']] = $s;
            foreach ($rows as $r) {
                $s = $series[(string) ($r['series_id'] ?? '')] ?? null;
                if ($s === null) continue;
                $today = (new DateTime('now', new DateTimeZone($s['timezone'] ?: 'UTC')))->format('Y-m-d');
                $d = EventSeriesRepository::nextOccurrenceDate($s, $today, 60);
                if ($d !== null && EventSeriesRepository::computeOccurrenceTimes($s, $d)['ends_at'] < time()) {
                    $d = EventSeriesRepository::nextOccurrenceDate($s, (new DateTime($d))->modify('+1 day')->format('Y-m-d'), 60);
                }
                if ($d !== null) $out[(string) $r['channel_id']] = EventSeriesRepository::computeOccurrenceTimes($s, $d)['starts_at'];
            }
        } catch (\Throwable $e) {
            error_log('[hi] next dates: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Today's question in a channel for the Hi card (2026-12-01): the posted message (so the text matches the chat,
     * "Saigon" not "Ho Chi Minh City"), its answers count, the latest answer from someone else, and mine. Null when
     * the questions are off or not posted.
     */
    private static function question(string $dbKey, ?string $userId, ?string $guestId, array $blocked): ?array
    {
        if (!HiQuestions::enabled()) return null;   // switched off: the card shows the latest message
        $pdo = Database::pdo();
        $st  = $pdo->prepare("SELECT id, content, payload FROM messages WHERE channel_id = ? AND type = 'system' AND event = 'hi_question'
                                AND payload->>'date' = ? AND deleted_at IS NULL LIMIT 1");
        $st->execute([$dbKey, DailyClock::currentDate()]);
        $q = $st->fetch(PDO::FETCH_ASSOC);
        if (!$q) return null;
        $qp = is_array($q['payload']) ? $q['payload'] : (json_decode((string) $q['payload'], true) ?: []);
        $st = $pdo->prepare("
            SELECT m.user_id, m.guest_id, m.nickname, m.content, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo, u.username,
                   u.current_city_id, m.country
            FROM messages m LEFT JOIN users u ON u.id = m.user_id
            WHERE m.reply_to_id = ? AND m.deleted_at IS NULL AND m.type = 'text' AND (u.id IS NULL OR u.deleted_at IS NULL)
            ORDER BY m.created_at DESC LIMIT 50");
        $st->execute([$q['id']]);
        $answers = 0;
        $preview = null;
        $mine    = null;
        $rows    = [];   // the answers I may see, latest first
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $isMe = ($userId !== null && $a['user_id'] === $userId) || ($userId === null && $guestId !== null && $a['guest_id'] === $guestId);
            // Blocked people never show, accounts or guests (2026-12-02: guests too).
            if (!$isMe && $a['user_id'] !== null && self::blocked($blocked, (string) $a['user_id'])) continue;
            if (!$isMe && $a['user_id'] === null && $a['guest_id'] !== null && in_array($a['guest_id'], $blocked['guest_ids'] ?? [], true)) continue;
            $answers++;
            $a['me'] = $isMe;
            $rows[] = $a;
            if ($isMe) { $mine ??= ['text' => (string) $a['content']]; continue; }
            $preview ??= ['name' => $a['username'] ?: $a['nickname'], 'photoUrl' => $a['photo'], 'text' => (string) $a['content']];
        }
        [$sample, $cities] = self::sample($rows);
        return ['id' => (string) $q['id'], 'text' => (string) $q['content'], 'answers' => $answers, 'preview' => $preview, 'mine' => $mine,
                // The question in every app language (2026-12-20); {} for one written in Admin.
                // The new format (2026-12-24): its own translations and its type (the app opens the question screen).
                'textI18n' => (object) ($qp['questionI18n'] ?? HiQuestionsI18n::forText($qp, (string) $q['content'])),
                'kind' => $qp['kind'] ?? null,
                'sample' => $sample, 'cities' => $cities];
    }

    /**
     * The answered card's bubbles (2026-12-02): up to three real answers, mine among them, the others from different
     * cities first (World: "Same question. Different worlds."), each with its city (an account's current city, short
     * name) or, for a guest, the country of the message. Also how many cities answered. Nothing invented: no answer, no bubble.
     */
    private static function sample(array $rows): array
    {
        $cityOf = static function (array $a): array {
            static $cache = [];
            $id = $a['current_city_id'] ?? null;
            if ($id !== null && preg_match('/^city_(\d+)$/', (string) $id, $m)) {
                if (!array_key_exists($id, $cache)) {
                    $c = CityRepository::findById((int) $m[1]);
                    $cache[$id] = $c ? ['key' => (string) $id, 'name' => CityNames::short($c['name'] ?? null) ?? ($c['name'] ?? null), 'country' => $c['country'] ?? null] : null;
                }
                if ($cache[$id] !== null) return $cache[$id];
            }
            $cc = $a['country'] ?? null;
            return ['key' => $cc ? 'cc:' . $cc : 'u:' . ($a['user_id'] ?? $a['guest_id'] ?? ''), 'name' => null, 'country' => $cc];
        };
        $places = [];
        $mine = null;
        $others = [];
        foreach ($rows as $a) {
            $place = $cityOf($a);
            $places[$place['key']] = true;
            $item = ['name' => $a['me'] ? null : ($a['username'] ?: $a['nickname']), 'text' => (string) $a['content'], 'mine' => $a['me'],
                     'city' => $place['name'], 'country' => $place['country'], 'cityKey' => $place['key']];
            if ($a['me']) { $mine ??= $item; continue; }
            $others[] = $item;
        }
        // Others from different cities first (and not mine), then the rest, latest first.
        $picked = [];
        $seen = $mine !== null ? [$mine['cityKey'] => true] : [];
        foreach ($others as $o) { if (count($picked) < ($mine ? 2 : 3) && !isset($seen[$o['cityKey']])) { $picked[] = $o; $seen[$o['cityKey']] = true; } }
        foreach ($others as $o) { if (count($picked) < ($mine ? 2 : 3) && !in_array($o, $picked, true)) $picked[] = $o; }
        // Mine in the middle when there are two others (as the mockup), else after them.
        $out = $picked;
        if ($mine !== null) array_splice($out, min(1, count($out)), 0, [$mine]);
        $out = array_map(static function (array $x): array { unset($x['cityKey']); return $x; }, $out);
        return [$out, count($places)];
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
        // New people (2026-12-20): unseen newcomers in my city and the world (PeopleSeen; null for a guest).
        // Newcomers first (2026-12-20): how many the Chats row shows (accounts only: a guest can't welcome).
        $nc = $userId !== null ? self::newcomersOf(self::fresh($userId, $guestId, $cityChannel)['fresh'] ?? [], 0, $userId)['total'] : null;
        return self::tally($dms, $plans, $city, $world, $cityChannel, $muted) + ['newcomers' => $nc];
    }

    /** How many newcomers the Chats row shows before "+k See all". */
    public const NEWCOMERS_MAX = 8;

    /**
     * Newcomers first (owner, 2026-12-20, docs/mockups/hi-newcomers.html): the new players (fresh(): the last 7 days, the
     * People rules, no blocks, not me; my city first, then the newest) I have not welcomed, waved at or messaged.
     * {list: [{id, name, photoUrl, country, cityName, mine}] up to NEWCOMERS_MAX, total}. $freshTotal: beyond the 40 fresh()
     * checks, the rest counts as not contacted (0: count only those checked).
     */
    public static function newcomersOf(array $fresh, int $freshTotal, ?string $userId): array
    {
        $open = array_values(array_filter($fresh, static fn(array $f): bool => empty($f['welcomed']) && empty($f['contacted'])));
        $total = count($open) + max(0, $freshTotal - count($fresh));
        return [
            'list'  => array_map(static fn(array $f): array => array_intersect_key($f, array_flip(['id', 'name', 'photoUrl', 'country', 'cityName', 'mine'])),
                                 array_slice($open, 0, self::NEWCOMERS_MAX)),
            'total' => $userId !== null || $open !== [] ? $total : 0,
        ];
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

    /** Pure: the icon's number (the Hi screen's numbers added up) and dot from each part (unit-tested). */
    public static function tally(array $dms, array $plans, ?array $city, array $world, ?int $cityChannel, array $muted): array
    {
        $dmsOn   = array_values(array_filter($dms, static fn($d) => $d['unread'] > 0 && !isset($muted['dm:' . $d['conversationId']])));
        $plansOn = array_values(array_filter($plans, static fn($p) => $p['unread'] > 0 && !isset($muted['event:' . $p['channelId']])));
        $dmN = count($dmsOn);
        $plN = count($plansOn);
        $cityOn  = $city !== null && !isset($muted['city_' . $cityChannel]);
        $worldOn = !isset($muted['world']);
        return [
            // The sum of the numbers the Hi screen shows (owner, 2026-12-25; was one per conversation, so the icon and
            // the rows disagreed): each DM's and plan's unread, the mentions in my city and World.
            'count' => HiUnread::iconCount($dmsOn, $plansOn, $cityOn ? (int) $city['mentions'] : 0, $worldOn ? (int) $world['mentions'] : 0),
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

        $blocked  = ($userId !== null && function_exists('viewerBlockSet')) ? viewerBlockSet($userId, null) : [];
        $channels = [];
        if ($cityChannel !== null) {
            $c = CityRepository::findById($cityChannel) ?? [];
            // The question is posted with the city's short name ("Saigon"), as the chat does.
            HiQuestions::ensure($cityChannel, CityNames::short($c['name'] ?? null));
            $q = self::question('city_' . $cityChannel, $userId, $guestId, $blocked);
            $channels[] = ['id' => 'city_' . $cityChannel, 'kind' => 'city', 'channelId' => (string) $cityChannel,
                           'name' => $c['name'] ?? null, 'country' => $c['country'] ?? null, 'slug' => isset($c['name']) ? DailyRules::slug((string) $c['name']) : null,
                           'here' => PresenceRepository::getCount($cityChannel), 'question' => $q,
                           'line' => $q !== null ? ['kind' => 'question', 'text' => $q['text']] : self::line($cityChannel, CityNames::short($c['name'] ?? null))]
                          + self::groupRow('city_' . $cityChannel, $ik, $userId, $guestId) + ($tally['city'] ?? ['unread' => 0, 'mentions' => 0, 'muted' => false]);
        }
        $wa = WorldRepository::activity();
        HiQuestions::ensure('world', null);
        $q = self::question('world', $userId, $guestId, $blocked);
        $channels[] = ['id' => 'world', 'kind' => 'world', 'channelId' => 'world', 'name' => null, 'country' => null,
                       'here' => (int) ($wa['online'] ?? 0), 'question' => $q,
                       'line' => $q !== null ? ['kind' => 'question', 'text' => $q['text']] : self::line('world', null)]
                      + self::groupRow('world', $ik, $userId, $guestId) + $tally['world'];

        // New messages made visible (2026-12-26, docs/mockups/hi-new-messages.html): who wrote since my last visit on a
        // group row with something new, and the newest reply or mention to me for the card above the list.
        $alert = null;
        $found = [];
        if ($ik !== null) {
            foreach ($channels as &$ch) {
                if (!empty($ch['muted']) || (int) ($ch['unread'] ?? 0) === 0) continue;
                $ch['writers'] = HiUnread::writers($ik, $userId, $guestId, $ch['id']);
                if ((int) ($ch['mentions'] ?? 0) === 0) continue;
                $m = HiUnread::toMe($ik, $userId, $guestId, $ch['id']);
                if ($m === null) continue;
                $found[] = $m + ['scope' => $ch['kind']];
            }
            unset($ch);
            // One card, the newest; "and N more" counts the others in both chats.
            if ($found !== []) {
                usort($found, static fn($a, $b) => $b['at'] <=> $a['at']);
                $alert = $found[0] + ['more' => array_sum(array_column($found, 'count')) - 1];
                unset($alert['count']);
            }
        }

        $people = ['here' => 0, 'new' => 0, 'avatars' => []];
        try {
            $s = Members::summary($cityChannel !== null ? 'city_' . $cityChannel : null, $userId, $guestId, true);   // light: the hub reads no more
            $here = array_values(array_filter($s['hereNow'] ?? [], static fn($m) => ($m['id'] ?? null) !== $userId));
            $world  = Members::worldHeaderLine();
            $people = ['here' => count($here), 'new' => count($s['justLanded'] ?? []),
                       'cityMembers' => $cityChannel !== null ? (int) ($s['counts']['members'] ?? 0) : null,
                       'worldMembers' => (int) ($world['members'] ?? 0),
                       'avatars' => array_map(static fn($m) => ['id' => $m['id'], 'name' => $m['displayName'] ?? null, 'photoUrl' => $m['photo'] ?? null],
                                              array_slice($here !== [] ? $here : ($s['justLanded'] ?? []), 0, 3)),
                       'suggest' => array_slice($here, 0, 3),
                       // The bubbles row (2026-12-01): here now, then just landed, 10 at most (apps before 2026-12-07 read 'list').
                       // Since 2026-12-07 'fresh': the new players from every city (Admin's window, default 7 days), mine first,
                       // newest first, each with its country; the app puts the ones I welcomed or opened after the others.
                       'bubbles' => self::bubbles($here, $s['justLanded'] ?? [], $userId)
                                    + self::fresh($userId, $guestId, $cityChannel)];
            // Chats v2 (2026-12-19): the group rows' "{n} people" (the People tab's member counts, the same numbers).
            foreach ($channels as &$ch) {
                $ch['members'] = $ch['kind'] === 'world' ? $people['worldMembers'] : (int) ($people['cityMembers'] ?? 0);
            }
            unset($ch);
            $people['newcomers'] = self::newcomersOf($people['bubbles']['fresh'] ?? [], (int) ($people['bubbles']['freshTotal'] ?? 0), $userId);
            $people['row'] = self::row($dms, $here, $s['recent'] ?? [], $people['bubbles']['fresh'] ?? [], $userId, $guestId);
        } catch (\Throwable $e) {
            error_log('[hi] people: ' . $e->getMessage());
        }

        return [
            'counts'   => ['count' => $tally['count'], 'dot' => $tally['dot']],
            'people'   => $people,
            'channels' => $channels,
            'replyCard' => $alert,
            'plans'    => array_map(static fn($p) => $p + ['muted' => isset($muted['event:' . $p['channelId']])], $plans),
            'nearby'   => ($plans === [] && $cityChannel !== null) ? self::nearbyPlans($cityChannel, $userId, $guestId) : [],
            'dms'      => array_map(static fn($d) => $d + ['muted' => isset($muted['dm:' . $d['conversationId']])], $dms),
            'waves'    => $userId !== null ? self::wavesIn($userId) : [],
        ];
    }

    /** "Say hi to someone" (Chats v2, owner 2026-12-19): how many people the row shows. */
    public const ROW_MAX = 12;

    /**
     * The people row of Chats v2: [{id, name, photoUrl, country, dm}], ROW_MAX at most, no one twice, never me: the people I
     * have a private conversation with (latest first), then people online or who joined recently in my city, then the same
     * worldwide. Blocked (either way), deleted and banned accounts never show (dms() and the People lists already leave
     * them out; the DM partners are checked for bans here).
     */
    public static function row(array $dms, array $cityHere, array $cityRecent, array $fresh, ?string $userId, ?string $guestId): array
    {
        $out  = [];
        $seen = $userId !== null ? [$userId => true] : [];
        $add  = static function (string $id, ?string $name, ?string $photo, ?string $country, bool $dm) use (&$out, &$seen): void {
            if ($id === '' || isset($seen[$id]) || count($out) >= self::ROW_MAX) return;
            $seen[$id] = true;
            $out[] = ['id' => $id, 'name' => $name, 'photoUrl' => $photo, 'country' => $country, 'dm' => $dm];
        };

        // 1. My private conversations, latest first (dms() leaves deleted and blocked people out).
        if ($dms !== []) {
            usort($dms, static fn(array $a, array $b): int => ($b['last']['at'] ?? 0) <=> ($a['last']['at'] ?? 0));
            $ids = array_column($dms, 'userId');
            $st = Database::pdo()->prepare("SELECT u.id, u.current_city_id FROM users u WHERE u.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                  AND u.deleted_at IS NULL
                  AND NOT EXISTS (SELECT 1 FROM bans b WHERE b.guest_id = u.guest_id AND (b.expires_at IS NULL OR b.expires_at > now()))");
            $st->execute($ids);
            $ok = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($dms as $d) {
                if (!array_key_exists($d['userId'], $ok)) continue;
                $city = preg_match('/^city_(\d+)$/', (string) $ok[$d['userId']], $m) ? CityRepository::countryOf((int) $m[1]) : null;
                $add((string) $d['userId'], $d['name'], $d['photoUrl'], $city, true);
            }
        }
        // 2. My city: online now, then the ones who joined recently (the People rules: visible, not blocked, not banned).
        foreach ($cityHere as $m) $add((string) $m['id'], $m['displayName'] ?? null, $m['photo'] ?? null, $m['country'] ?? null, false);
        foreach ($cityRecent as $m) {
            if (!empty($m['fill']) || empty($m['isNew'])) continue;
            $add((string) $m['id'], $m['displayName'] ?? null, $m['photo'] ?? null, $m['country'] ?? null, false);
        }
        // 3. Worldwide: online now, then the new players from every city (Hi::fresh, already filtered for me).
        if (count($out) < self::ROW_MAX) {
            try {
                foreach (Members::onlineAnywhere($userId, $guestId, self::ROW_MAX) as $m) $add($m['id'], $m['name'], $m['photo'], $m['country'], false);
            } catch (\Throwable $e) {
                error_log('[hi] row world: ' . $e->getMessage());
            }
        }
        foreach ($fresh as $f) $add((string) $f['id'], $f['name'] ?? null, $f['photoUrl'] ?? null, $f['country'] ?? null, false);
        return $out;
    }

    /**
     * A group chat's row (Chats v2): the latest message ("name: text", whatever the question line says) and whether I
     * ever opened the chat (a read position), for "Tap to join the conversation".
     */
    private static function groupRow(string $key, ?string $ik, ?string $userId = null, ?string $guestId = null): array
    {
        try {
            // Never a blocked person's name or text (2026-12-26); latestAt: its time, for the row.
            [$bu, $bg] = HiUnread::blocks($userId, $guestId);
            $st = Database::pdo()->prepare("SELECT nickname, content, type, extract(epoch FROM created_at)::bigint AS at FROM messages
                                             WHERE channel_id = ? AND type IN ('text', 'image') AND deleted_at IS NULL
                                               AND (user_id IS NULL OR NOT (user_id = ANY(?::text[]))) AND (guest_id IS NULL OR NOT (guest_id = ANY(?::text[])))
                                            ORDER BY created_at DESC LIMIT 1");
            $st->execute([$key, $bu, $bg]);
            $m = $st->fetch(PDO::FETCH_ASSOC);
            $opened = false;
            if ($ik !== null) {
                $st = Database::pdo()->prepare("SELECT 1 FROM channel_read_positions WHERE identity_key = ? AND channel_id = ?");
                $st->execute([$ik, $key]);
                $opened = (bool) $st->fetchColumn();
            }
            return ['latest' => $m ? ['nickname' => $m['nickname'], 'text' => (string) $m['content'], 'image' => $m['type'] === 'image', 'at' => (int) $m['at']] : null,
                    'opened' => $opened];
        } catch (\Throwable) {
            return ['latest' => null, 'opened' => false];
        }
    }

    /** Here now first, then just landed, without me or duplicates; 'more' when People has others. */
    public static function bubbles(array $here, array $landed, ?string $userId): array
    {
        $out = [];
        $seen = [];
        foreach ([[$here, true], [$landed, false]] as [$list, $isHere]) {
            foreach ($list as $m) {
                $id = (string) ($m['id'] ?? '');
                if ($id === '' || $id === $userId || isset($seen[$id])) continue;
                $seen[$id] = true;
                $out[] = ['id' => $id, 'name' => $m['displayName'] ?? null, 'photoUrl' => $m['photo'] ?? null, 'here' => $isHere, 'new' => !$isHere,
                          'country' => $m['country'] ?? null];
            }
        }
        return ['list' => array_slice($out, 0, 10), 'more' => count($out) > 10];
    }

    /** How many new players the row shows before "+N new" (the app applies it after its own "opened" order). */
    public const FRESH_MAX = 8;
    private const FRESH_LIST = 40;

    /**
     * The new players from every city for the bubbles row (2026-12-07): {fresh: [{id, name, photoUrl, country, welcomed}],
     * freshTotal}. One shared list per minute (accounts created within Admin's "new" window, the People rules: visible,
     * not fake / demo / review, not banned), then per viewer: no blocks either way, not me, internal accounts only for an
     * internal viewer, my city first then the newest, the ones I already welcomed after the others.
     */
    public static function fresh(?string $userId, ?string $guestId, ?int $cityChannel): array
    {
        try {
            $hours = Members::newHours();
            $cached = Cache::remember('hi_fresh_v2_' . $hours, 60, static function () use ($hours): array {
                $pdo = Database::pdo();
                $where = Members::VISIBLE . " AND to_timestamp(u.created_at) > now() - interval '{$hours} hours'";
                $rows = $pdo->query("
                    SELECT u.id, u.guest_id, u.username, u.display_name, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo,
                           u.current_city_id, u.created_at, coalesce(u.hidden_from_rankings, false) AS internal
                    FROM users u WHERE {$where} ORDER BY u.created_at DESC, u.id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
                $total = count($rows) < 200 ? count($rows) : (int) $pdo->query("SELECT count(*) FROM users u WHERE {$where}")->fetchColumn();
                return ['rows' => $rows, 'total' => $total];
            });
            $all = $cached['rows'];
            $blocks   = BlockRepository::getBidirectional($userId, $guestId);
            $bUsers   = array_flip($blocks['user_ids'] ?? []);
            $bGuests  = array_flip($blocks['guest_ids'] ?? []);
            $internal = Members::viewerInternal($userId);
            $mine     = $cityChannel !== null ? 'city_' . $cityChannel : null;
            $rows = array_values(array_filter($all, static fn(array $r): bool =>
                (string) $r['id'] !== $userId && !isset($bUsers[(string) $r['id']])
                && ($r['guest_id'] === null || !isset($bGuests[(string) $r['guest_id']]))
                && ($internal || !DailyProofRepository::bool($r['internal']))));
            // My city first, then the newest (the cached list is already newest first; usort is stable).
            usort($rows, static fn(array $a, array $b): int => (int) ($b['current_city_id'] === $mine && $mine !== null) <=> (int) ($a['current_city_id'] === $mine && $mine !== null));
            // Beyond the 200 kept, the rest counts as-is ("+N new" stays right at any volume).
            $total = count($rows) + max(0, (int) $cached['total'] - count($all));
            $rows  = array_slice($rows, 0, self::FRESH_LIST);
            // The ones I already welcomed (a 'welcome' wave, any day): after the others, without their NEW badge.
            $welcomed = [];
            $contacted = [];   // Newcomers first (2026-12-20): any wave from me, or a private message from me.
            if ($userId !== null && $rows !== []) {
                $ids = array_column($rows, 'id');
                $in  = implode(',', array_fill(0, count($ids), '?'));
                $st = Database::pdo()->prepare("SELECT to_user_id, bool_or(source = 'welcome') FROM waves WHERE from_user_id = ?
                                                AND to_user_id IN ({$in}) GROUP BY to_user_id");
                $st->execute([$userId, ...$ids]);
                foreach ($st->fetchAll(PDO::FETCH_NUM) as [$to, $w]) {
                    $contacted[(string) $to] = true;
                    if (DailyProofRepository::bool($w)) $welcomed[(string) $to] = true;
                }
                $st = Database::pdo()->prepare("SELECT DISTINCT cp.user_id FROM conversation_participants cp
                                                JOIN conversation_messages cm ON cm.conversation_id = cp.conversation_id AND cm.sender_id = ?
                                                WHERE cp.user_id IN ({$in})");
                $st->execute([$userId, ...$ids]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $to) $contacted[(string) $to] = true;
            }
            $out = array_map(static fn(array $r): array => [
                'id' => (string) $r['id'], 'name' => $r['username'] ?: $r['display_name'], 'photoUrl' => $r['photo'],
                'country' => preg_match('/^city_(\d+)$/', (string) $r['current_city_id'], $m) ? CityRepository::countryOf((int) $m[1]) : null,
                'welcomed' => isset($welcomed[(string) $r['id']]),
                'contacted' => isset($contacted[(string) $r['id']]),
                'mine' => $mine !== null && $r['current_city_id'] === $mine,
                'cityName' => preg_match('/^city_(\d+)$/', (string) $r['current_city_id'], $m2) ? (CityRepository::findById((int) $m2[1])['name'] ?? null) : null,
            ], $rows);
            usort($out, static fn(array $a, array $b): int => (int) $a['welcomed'] <=> (int) $b['welcomed']);
            return ['fresh' => $out, 'freshTotal' => $total, 'freshMax' => self::FRESH_MAX];
        } catch (\Throwable $e) {
            error_log('[hi] fresh: ' . $e->getMessage());
            return ['fresh' => [], 'freshTotal' => 0, 'freshMax' => self::FRESH_MAX];
        }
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
