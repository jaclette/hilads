<?php

declare(strict_types=1);

/**
 * Friends in the back office (owner, 2026-12-22): the Dashboard tile "New friendships today" and Community › Friends.
 *
 * - A friendship = a pair in user_friends (rows both ways, counted once), dated by when the pair was made: an
 *   accepted request, a mutual add, or an invite (Invites::befriend, no request).
 * - Real players only, the Retention tiles' rule: no test, internal, fake, demo or store-review accounts
 *   (AnalyticsService::internalIds: the contest testers and ANALYTICS_INTERNAL_USERNAMES included), no account that
 *   signed up as test_e2e, no @hilads. @jaclette is internal but counted apart ("with @jaclette"), never in the
 *   headline numbers.
 * - Days: Saigon days (UTC+7), as the other Dashboard tiles.
 * - New player: signed up in the 7 days before the friendship. new-new = both are new; older = at least one isn't.
 * - Screen: friend_requests.source, sent by the app from 2026-12-22 (OTA); 'unknown' before that and from older
 *   apps, 'invite' for an invite (no request).
 */
final class AdminFriends
{
    private const TZ = 'Asia/Ho_Chi_Minh';
    public const JACLETTE = 'jaclette';
    public const NEW_DAYS = 7;

    /** [excluded ids => true, @jaclette's id or null]. Cached for the request. */
    public static function people(): array
    {
        static $out = null;
        if ($out !== null) return $out;
        $pdo = Database::pdo();
        $ex = array_fill_keys(array_keys(AnalyticsService::internalIds()), true);
        try {
            foreach ($pdo->query("SELECT user_id FROM user_signups WHERE utm->>'utm_content' = 'test_e2e'")->fetchAll(PDO::FETCH_COLUMN) as $id) $ex[(string) $id] = true;
        } catch (\Throwable) { /* no sign-up records */ }
        $st = $pdo->prepare("SELECT id, lower(username) AS u FROM users WHERE lower(username) IN ('hilads', ?)");
        $st->execute([self::JACLETTE]);
        $jac = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['u'] === self::JACLETTE) $jac = (string) $r['id'];
            else $ex[(string) $r['id']] = true;
        }
        if ($jac !== null) unset($ex[$jac]);
        return $out = [$ex, $jac];
    }

    /** friend_requests.source exists (migrate.php, 2026-12-22). */
    private static function hasSource(): bool
    {
        static $has = null;
        if ($has !== null) return $has;
        $st = Database::pdo()->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'friend_requests' AND column_name = 'source'");
        return $has = (bool) $st->fetchColumn();
    }

    /** Saigon midnight of $date (Y-m-d) as a timestamptz literal. */
    public static function dayStart(string $date): string
    {
        return $date . ' 00:00:00+07:00';
    }

    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format('Y-m-d');
    }

    /**
     * The friendships made in [$ds, $de) (timestamptz literals), newest first, each classified:
     * kind real | jaclette (pairs with an excluded account are dropped), mix new_new | older, source, the two players.
     */
    public static function friendships(string $ds, string $de): array
    {
        [$ex, $jac] = self::people();
        $tz = self::TZ;
        $src = self::hasSource() ? 'r.source' : 'NULL::text';
        $st = Database::pdo()->prepare("
            WITH f AS (
                SELECT least(user_id, friend_id) AS a, greatest(user_id, friend_id) AS b, min(created_at) AS at
                FROM user_friends WHERE created_at >= ?::timestamptz AND created_at < ?::timestamptz GROUP BY 1, 2
            )
            SELECT f.a, f.b, EXTRACT(EPOCH FROM f.at)::bigint AS ts, (f.at AT TIME ZONE '{$tz}')::date::text AS day,
                   ua.username AS a_name, ub.username AS b_name, ua.created_at AS a_since, ub.created_at AS b_since,
                   ua.deleted_at IS NOT NULL OR ub.deleted_at IS NOT NULL AS gone,
                   coalesce(sa.country, ca.country) AS a_cc, coalesce(sb.country, cb.country) AS b_cc,
                   cha.name AS a_city, chb.name AS b_city, ua.current_city_id AS a_cid, ub.current_city_id AS b_cid,
                   (ua.invited_by_user_id = ub.id OR ub.invited_by_user_id = ua.id) AS invite,
                   (SELECT {$src} FROM friend_requests r
                     WHERE r.status = 'accepted' AND ((r.sender_id = f.a AND r.receiver_id = f.b) OR (r.sender_id = f.b AND r.receiver_id = f.a))
                     ORDER BY r.updated_at DESC LIMIT 1) AS source,
                   (SELECT 1 FROM friend_requests r
                     WHERE r.status = 'accepted' AND ((r.sender_id = f.a AND r.receiver_id = f.b) OR (r.sender_id = f.b AND r.receiver_id = f.a))
                     LIMIT 1) AS via_request,
                   (SELECT r.sender_id || '|' || EXTRACT(EPOCH FROM r.created_at)::bigint FROM friend_requests r
                     WHERE r.status = 'accepted' AND ((r.sender_id = f.a AND r.receiver_id = f.b) OR (r.sender_id = f.b AND r.receiver_id = f.a))
                     ORDER BY r.updated_at DESC LIMIT 1) AS asked,
                   ua.profile_photo_url AS a_photo, ub.profile_photo_url AS b_photo
            FROM f
            JOIN users ua ON ua.id = f.a JOIN users ub ON ub.id = f.b
            LEFT JOIN user_signups sa ON sa.user_id = f.a LEFT JOIN user_signups sb ON sb.user_id = f.b
            LEFT JOIN cities ca ON ca.channel_id = ua.current_city_id LEFT JOIN cities cb ON cb.channel_id = ub.current_city_id
            LEFT JOIN channels cha ON cha.id = ua.current_city_id LEFT JOIN channels chb ON chb.id = ub.current_city_id
            ORDER BY f.at DESC
        ");
        $st->execute([$ds, $de]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($ex[$r['a']]) || isset($ex[$r['b']]) || $r['gone']) continue;
            $ts = (int) $r['ts'];
            $isNew = fn ($since): bool => $since !== null && (int) $since >= $ts - self::NEW_DAYS * 86400;
            $kind = ($jac !== null && ($r['a'] === $jac || $r['b'] === $jac)) ? 'jaclette' : 'real';
            [$asker, $askedTs] = $r['asked'] ? explode('|', (string) $r['asked']) + [null, null] : [null, null];
            $out[] = [
                'ts' => $ts, 'day' => $r['day'], 'kind' => $kind,
                'asker' => $asker, 'askedTs' => $askedTs !== null ? (int) $askedTs : null,
                'mix3' => $isNew($r['a_since']) && $isNew($r['b_since']) ? 'new_new' : (($isNew($r['a_since']) || $isNew($r['b_since'])) ? 'new_old' : 'old_old'),
                'mix' => $isNew($r['a_since']) && $isNew($r['b_since']) ? 'new_new' : 'older',
                'source' => $r['via_request'] ? ($r['source'] ?: 'unknown') : ($r['invite'] ? 'invite' : 'other'),
                'sameCountry' => $r['a_cc'] !== null && $r['a_cc'] === $r['b_cc'],
                'sameCity' => $r['a_cid'] !== null && $r['a_cid'] === $r['b_cid'],
                'a' => ['id' => $r['a'], 'username' => $r['a_name'], 'country' => $r['a_cc'], 'city' => $r['a_city'], 'since' => (int) $r['a_since'], 'photo' => $r['a_photo']],
                'b' => ['id' => $r['b'], 'username' => $r['b_name'], 'country' => $r['b_cc'], 'city' => $r['b_city'], 'since' => (int) $r['b_since'], 'photo' => $r['b_photo']],
            ];
        }
        return $out;
    }

    /**
     * Requests sent in [$ds, $de) between two real players (@jaclette's apart), with their state now, and the ones
     * accepted in the range (by when they were accepted).
     */
    public static function requests(string $ds, string $de): array
    {
        [$ex, $jac] = self::people();
        $tz = self::TZ;
        $pdo = Database::pdo();
        $src = self::hasSource() ? 'r.source' : 'NULL';
        $st = $pdo->prepare("
            SELECT r.id, r.sender_id, r.receiver_id, r.status, {$src} AS source,
                   EXTRACT(EPOCH FROM r.created_at)::bigint AS ts, EXTRACT(EPOCH FROM r.updated_at)::bigint AS updated_ts,
                   us.username AS s_name, ur.username AS r_name, chs.name AS s_city, chr.name AS r_city,
                   us.profile_photo_url AS s_photo, ur.profile_photo_url AS r_photo, us.created_at AS s_since, ur.created_at AS r_since,
                   CASE WHEN ur.last_seen_at IS NULL THEN NULL ELSE EXTRACT(EPOCH FROM ur.last_seen_at::timestamptz)::bigint END AS r_seen_ts,
                   EXISTS (SELECT 1 FROM mobile_push_tokens t WHERE t.user_id = r.receiver_id) AS r_token,
                   EXISTS (SELECT 1 FROM notifications n WHERE n.user_id = r.receiver_id AND n.type = 'friend_request_received' AND n.data->>'requestId' = r.id::text) AS r_notified,
                   coalesce(ss.country, cs.country) AS s_cc, coalesce(sr.country, cr.country) AS r_cc,
                   (r.created_at AT TIME ZONE '{$tz}')::date::text AS sent_day,
                   CASE WHEN r.status = 'accepted' THEN (r.updated_at AT TIME ZONE '{$tz}')::date::text END AS acc_day,
                   r.created_at >= ?::timestamptz AND r.created_at < ?::timestamptz AS sent_in,
                   r.status = 'accepted' AND r.updated_at >= ?::timestamptz AND r.updated_at < ?::timestamptz AS acc_in
            FROM friend_requests r
            JOIN users us ON us.id = r.sender_id AND us.deleted_at IS NULL
            JOIN users ur ON ur.id = r.receiver_id AND ur.deleted_at IS NULL
            LEFT JOIN user_signups ss ON ss.user_id = r.sender_id LEFT JOIN user_signups sr ON sr.user_id = r.receiver_id
            LEFT JOIN cities cs ON cs.channel_id = us.current_city_id LEFT JOIN cities cr ON cr.channel_id = ur.current_city_id
            LEFT JOIN channels chs ON chs.id = us.current_city_id LEFT JOIN channels chr ON chr.id = ur.current_city_id
            WHERE (r.created_at >= ?::timestamptz AND r.created_at < ?::timestamptz)
               OR (r.status = 'accepted' AND r.updated_at >= ?::timestamptz AND r.updated_at < ?::timestamptz)
        ");
        $st->execute([$ds, $de, $ds, $de, $ds, $de, $ds, $de]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($ex[$r['sender_id']]) || isset($ex[$r['receiver_id']])) continue;
            $r['kind'] = ($jac !== null && ($r['sender_id'] === $jac || $r['receiver_id'] === $jac)) ? 'jaclette' : 'real';
            $r['sent_in'] = DailyProofRepository::bool($r['sent_in']);
            $r['acc_in'] = DailyProofRepository::bool($r['acc_in']);
            $r['source'] = $r['source'] ?: 'unknown';
            $r['ts'] = (int) $r['ts'];
            $r['a'] = ['id' => $r['sender_id'], 'username' => $r['s_name'], 'country' => $r['s_cc'], 'city' => $r['s_city'], 'photo' => $r['s_photo'], 'since' => (int) $r['s_since']];
            $r['b'] = ['id' => $r['receiver_id'], 'username' => $r['r_name'], 'country' => $r['r_cc'], 'city' => $r['r_city'], 'photo' => $r['r_photo'], 'since' => (int) $r['r_since']];
            $r['r_token'] = DailyProofRepository::bool($r['r_token']);
            $r['r_notified'] = DailyProofRepository::bool($r['r_notified']);
            $out[] = $r;
        }
        usort($out, fn ($x, $y) => $y['ts'] <=> $x['ts']);
        return $out;
    }

    /** Real players (not deleted) with at least one real friend now; @jaclette doesn't count as a friend. */
    public static function playersWithFriend(): int
    {
        [$ex, $jac] = self::people();
        $rows = Database::pdo()->query("
            SELECT f.user_id, f.friend_id FROM user_friends f
            JOIN users u ON u.id = f.user_id AND u.deleted_at IS NULL
            JOIN users v ON v.id = f.friend_id AND v.deleted_at IS NULL
        ")->fetchAll(PDO::FETCH_NUM);
        $who = [];
        foreach ($rows as [$u, $v]) {
            if (isset($ex[$u]) || isset($ex[$v]) || $u === $jac || $v === $jac) continue;
            $who[$u] = true;
        }
        return count($who);
    }

    /** The Dashboard tile: friendships today vs yesterday, requests sent and accepted today, players with a friend. */
    public static function dashboard(): array
    {
        try {
            return Cache::remember('admin_dash_friends', 120, function (): array {
                $today = self::today();
                $yest  = gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - 86400);
                $tomorrow = gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") + 86400);
                $f = self::friendships(self::dayStart($yest), self::dayStart($tomorrow));
                $count = fn (string $d): int => count(array_filter($f, fn ($x) => $x['kind'] === 'real' && $x['day'] === $d));
                $r = array_filter(self::requests(self::dayStart($today), self::dayStart($tomorrow)), fn ($x) => $x['kind'] === 'real');
                return [
                    'today' => $count($today), 'yesterday' => $count($yest),
                    'sent' => count(array_filter($r, fn ($x) => $x['sent_in'])),
                    'accepted' => count(array_filter($r, fn ($x) => $x['acc_in'])),
                    'withFriend' => self::playersWithFriend(),
                ];
            }) ?? ['error' => 'Could not load friendships.'];
        } catch (\Throwable $e) {
            error_log('[admin] friends tile: ' . $e->getMessage());
            return ['error' => 'Could not load friendships.'];
        }
    }

    /**
     * The sidebar badge (owner, 2026-12-22): friend requests sent plus friendships made (an accepted request, a
     * mutual add, an invite) since Friends was last opened. Requests touching a test or internal account never;
     * @jaclette's count (shown apart on the page).
     */
    public static function countSinceSeen(string $seen): int
    {
        $end = '9999-12-31 00:00:00+00';
        return count(self::friendships($seen, $end)) + count(array_filter(self::requests($seen, $end), fn ($r) => $r['sent_in']));
    }

    /** Screen keys as the app sends them, in words. Unknown keys show as they are. */
    public static function sourceLabel(string $s): string
    {
        static $l = [
            'unknown' => 'Not recorded (before 22 Dec or an older app)', 'invite' => 'Invite (friends at once)', 'other' => 'Other (no request)',
            'web' => 'Web profile', 'likes' => 'Likes list', 'hi' => 'Hi', 'link' => 'Link or notification',
            'tab_today' => 'Today', 'tab_world' => 'World', 'tab_map' => 'Map', 'tab_passport' => 'Passport', 'tab_index' => 'Today',
            'chats' => 'Hi', 'members' => 'People list', 'friends' => 'Friends list', 'friend_requests' => 'Friend requests',
            'notifications' => 'Notifications', 'daily_stories' => 'Photo stories', 'daily_photos' => 'Photos',
            'profile' => 'Another profile', 'dm' => 'Private messages', 'profile_visitors' => 'Profile visitors', 'hi_answer' => 'Hi answer', 'channel' => 'A chat',
        ];
        return $l[$s] ?? $s;
    }
}
