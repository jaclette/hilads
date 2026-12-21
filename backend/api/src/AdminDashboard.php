<?php

declare(strict_types=1);

/**
 * The back office dashboard's numbers (admin/dashboard.php). Every block is computed here,
 * cached briefly (the dashboard is opened often, the numbers move slowly), and fails soft:
 * a block that can't be computed returns ['error' => …] and the page says so in that tile.
 *
 * users.created_at is a unix timestamp (integer); the other tables use timestamptz.
 * Days: Daily numbers follow the challenge date (DailyClock); sign-ups and the "came back"
 * numbers follow the Saigon day (the ops timezone of the back office).
 * Test and fake accounts (is_fake, is_demo, is_review) and seeded / demo / suggestion photos are
 * left out everywhere.
 */
final class AdminDashboard
{
    private const TZ = 'Asia/Ho_Chi_Minh';
    public const REAL_PHOTO = "NOT p.is_seed AND NOT p.is_demo AND NOT p.is_suggestion AND p.moderation_status NOT IN ('rejected', 'removed')";
    public const REAL_USER  = "NOT coalesce(u.is_fake, false) AND NOT coalesce(u.is_demo, false) AND NOT coalesce(u.is_review, false)";

    /** Run a block, turning a failure into an error the page can show. */
    private static function safe(string $name, callable $f): array
    {
        try {
            return $f();
        } catch (\Throwable $e) {
            error_log("[admin-dashboard] {$name}: " . $e->getMessage());
            return ['error' => 'Could not load this right now.'];
        }
    }

    private static function pdo(): PDO
    {
        return Database::pdo();
    }

    private static function shift(string $date, int $days): string
    {
        return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    // ── Today vs yesterday ───────────────────────────────────────────────────

    /** Photos, players and cities on today's and yesterday's challenges, plus sign-ups. */
    public static function kpis(): array
    {
        return self::safe('kpis', fn () => Cache::remember('admin_dash_kpis', 60, function (): array {
            $today = DailyClock::currentDate();
            $yest  = self::shift($today, -1);
            $st = self::pdo()->prepare("
                SELECT dc.challenge_date::text AS d, count(p.id) AS photos, count(DISTINCT p.user_id) AS players,
                       count(DISTINCT p.city_id) AS cities
                FROM daily_challenges dc
                LEFT JOIN daily_proofs p ON p.challenge_id = dc.id AND " . self::REAL_PHOTO . "
                WHERE dc.challenge_date IN (?, ?) AND NOT dc.is_reserve
                GROUP BY dc.challenge_date
            ");
            $st->execute([$today, $yest]);
            $by = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $by[$r['d']] = $r;
            $sign = self::pdo()->prepare("
                SELECT count(*) FILTER (WHERE (to_timestamp(u.created_at) AT TIME ZONE '" . self::TZ . "')::date = (now() AT TIME ZONE '" . self::TZ . "')::date) AS today,
                       count(*) FILTER (WHERE (to_timestamp(u.created_at) AT TIME ZONE '" . self::TZ . "')::date = (now() AT TIME ZONE '" . self::TZ . "')::date - 1) AS yesterday,
                       count(*) FILTER (WHERE u.created_at > extract(epoch FROM now() - interval '7 days')) AS week
                FROM users u
                WHERE u.created_at > extract(epoch FROM now() - interval '8 days') AND " . self::REAL_USER . "
            ");
            $sign->execute();
            $s = $sign->fetch(PDO::FETCH_ASSOC);
            $pick = fn (string $d, string $k): int => (int) ($by[$d][$k] ?? 0);
            return [
                'date' => $today,
                'photos'  => ['today' => $pick($today, 'photos'),  'yesterday' => $pick($yest, 'photos')],
                'players' => ['today' => $pick($today, 'players'), 'yesterday' => $pick($yest, 'players')],
                'cities'  => ['today' => $pick($today, 'cities'),  'yesterday' => $pick($yest, 'cities')],
                'signups' => ['today' => (int) $s['today'], 'yesterday' => (int) $s['yesterday'], 'week' => (int) $s['week']],
            ];
        }) ?? []);
    }

    // ── Arrivals: people who opened Hilads in a city (the Arrivals page's data) ──

    /** An author / visitor who is a real person: a guest, or an account that isn't test, seed, review or the house
     *  @hilads account. Staff (is_admin) count: their messages as players are real activity. */
    public const REAL_PERSON = "(m.user_id IS NULL OR EXISTS (SELECT 1 FROM users u WHERE u.id = m.user_id AND NOT coalesce(u.is_fake, false)
        AND NOT coalesce(u.is_demo, false) AND NOT coalesce(u.is_review, false) AND u.username IS DISTINCT FROM 'hilads'))";

    /** An arrival that counts: not flagged as suspect (an IP lookup from another connection, MessageRepository::addJoinEvent). */
    public const REAL_ARRIVAL = "(m.payload IS NULL OR m.payload->>'flag' IS NULL)";

    /** The city's Hilads name ("Saigon", not "Ho Chi Minh City"), as the apps show it. */
    private static function cityName(?string $name): string
    {
        return class_exists('CityNames') ? CityNames::short($name) : (string) $name;
    }

    /** Saigon midnight, $daysAgo days ago, as a timestamptz literal for SQL. */
    private static function dayStart(int $daysAgo = 0): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone(self::TZ)))->modify("-{$daysAgo} days")->format('Y-m-d H:i:sP');
    }

    /**
     * Arrivals (the Arrivals page's rows: a city chat's "join" line, written when someone opens Hilads
     * in a city), counted as different people (an account, else a guest) per Saigon day; test, review and
     * staff accounts left out. Today / yesterday with the members / guests split, 7 days, the top 5 cities
     * today, the cities whose first arrival ever is this week, and the funnel arrivals → sign-ups → played.
     */
    public static function arrivals(): array
    {
        return self::safe('arrivals', fn () => Cache::remember('admin_dash_arrivals', 120, function (): array {
            $pdo = self::pdo();
            $from = self::dayStart(7);
            $st = $pdo->prepare("
                SELECT (m.created_at AT TIME ZONE '" . self::TZ . "')::date::text AS d,
                       count(DISTINCT " . GuestLinks::personSql() . ") AS people,
                       count(DISTINCT m.user_id) AS members,
                       count(DISTINCT m.guest_id) FILTER (WHERE m.user_id IS NULL) AS guests,
                       -- Connected from another country than the city's (browsing from abroad, travelling, a VPN).
                       count(DISTINCT " . GuestLinks::personSql() . ") FILTER (
                           WHERE m.country IS NOT NULL AND ci.country IS NOT NULL AND upper(m.country) <> upper(ci.country)) AS remote
                FROM messages m LEFT JOIN cities ci ON ci.channel_id = m.channel_id
                WHERE m.type = 'system' AND m.event = 'join' AND m.created_at >= ?::timestamptz AND " . self::REAL_PERSON . " AND " . self::REAL_ARRIVAL . "
                GROUP BY 1
            ");
            $st->execute([$from]);
            $by = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $by[$r['d']] = $r;
            $days = [];
            for ($i = 6; $i >= 0; $i--) {
                $d = (new DateTimeImmutable('today', new DateTimeZone(self::TZ)))->modify("-{$i} days")->format('Y-m-d');
                $days[] = ['date' => $d, 'people' => (int) ($by[$d]['people'] ?? 0)];
            }
            $today = (new DateTimeImmutable('today', new DateTimeZone(self::TZ)))->format('Y-m-d');
            $yest  = (new DateTimeImmutable('yesterday', new DateTimeZone(self::TZ)))->format('Y-m-d');

            $top = $pdo->prepare("
                SELECT m.channel_id AS id, ch.name, ci.country, count(DISTINCT " . GuestLinks::personSql() . ") AS people
                FROM messages m JOIN channels ch ON ch.id = m.channel_id LEFT JOIN cities ci ON ci.channel_id = ch.id
                WHERE m.type = 'system' AND m.event = 'join' AND m.created_at >= ?::timestamptz AND ch.type = 'city' AND " . self::REAL_PERSON . " AND " . self::REAL_ARRIVAL . "
                GROUP BY 1, 2, 3 ORDER BY people DESC, ch.name LIMIT 5
            ");
            $top->execute([self::dayStart(0)]);
            // Cities whose very first arrival is in the last 7 days.
            $new = $pdo->prepare("
                SELECT count(*) FROM (
                    SELECT m.channel_id FROM messages m JOIN channels ch ON ch.id = m.channel_id AND ch.type = 'city'
                    WHERE m.type = 'system' AND m.event = 'join' AND " . self::REAL_ARRIVAL . "
                    GROUP BY m.channel_id HAVING min(m.created_at) >= ?::timestamptz
                ) x
            ");
            $new->execute([$from]);

            // The funnel, as a cohort: the people who arrived in the period → those of them with an account created
            // in the period (a guest's account found by its guest id) → those of them who posted a real photo on a
            // challenge of the period.
            $funnel = function (int $daysAgo) use ($pdo): array {
                $start = self::dayStart($daysAgo);
                $date  = (new DateTimeImmutable('today', new DateTimeZone(self::TZ)))->modify("-{$daysAgo} days")->format('Y-m-d');
                $st = $pdo->prepare("
                    WITH a AS (
                        SELECT DISTINCT m.user_id, m.guest_id FROM messages m
                        WHERE m.type = 'system' AND m.event = 'join' AND m.created_at >= ?::timestamptz AND " . self::REAL_PERSON . " AND " . self::REAL_ARRIVAL . "
                    ), people AS (
                        -- One person per account: a guest who signed up (GuestLinks, else the guest id stored at
                        -- sign-up) is the same person as the account's own later arrivals, never two.
                        SELECT coalesce(" . GuestLinks::accountSql('a.user_id', 'a.guest_id') . ", u.id, 'g:' || a.guest_id) AS pid,
                               coalesce(" . GuestLinks::accountSql('a.user_id', 'a.guest_id') . ", u.id) AS uid
                        FROM a LEFT JOIN users u ON a.user_id IS NULL AND u.guest_id = a.guest_id
                    )
                    SELECT count(DISTINCT p.pid) AS arrivals,
                           count(DISTINCT p.uid) FILTER (WHERE EXISTS (SELECT 1 FROM users u WHERE u.id = p.uid AND u.created_at >= extract(epoch FROM ?::timestamptz))) AS signups,
                           count(DISTINCT p.uid) FILTER (WHERE EXISTS (SELECT 1 FROM daily_proofs dp JOIN daily_challenges dc ON dc.id = dp.challenge_id
                                                                       WHERE dp.user_id = p.uid AND dc.challenge_date >= ?::date
                                                                         AND NOT dp.is_seed AND NOT dp.is_demo AND NOT dp.is_suggestion
                                                                         AND dp.moderation_status NOT IN ('rejected', 'removed'))) AS played
                    FROM people p
                ");
                $st->execute([$start, $start, $date]);
                $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
                return ['arrivals' => (int) ($r['arrivals'] ?? 0), 'signups' => (int) ($r['signups'] ?? 0), 'played' => (int) ($r['played'] ?? 0)];
            };
            return [
                'today' => ['people' => (int) ($by[$today]['people'] ?? 0), 'members' => (int) ($by[$today]['members'] ?? 0), 'guests' => (int) ($by[$today]['guests'] ?? 0),
                            'remote' => (int) ($by[$today]['remote'] ?? 0)],
                'yesterday' => (int) ($by[$yest]['people'] ?? 0),
                'days' => $days,
                'top' => array_map(fn ($r) => ['id' => $r['id'], 'name' => self::cityName($r['name']), 'country' => $r['country'], 'people' => (int) $r['people']], $top->fetchAll(PDO::FETCH_ASSOC)),
                'newCities' => (int) $new->fetchColumn(),
                'funnel' => ['today' => $funnel(0), 'week' => $funnel(6)],
            ];
        }) ?? []);
    }

    // ── Conversations: messages written by real people ──────────────────────

    /**
     * Messages written by real people per Saigon day: city chats, the World chat, plan chats, private
     * messages (counts only: never their text or who writes to whom) and photo comments. System lines and
     * the question of the day are not messages; test, review and staff accounts are left out.
     */
    public static function conversations(): array
    {
        return self::safe('conversations', fn () => Cache::remember('admin_dash_conversations', 120, function (): array {
            $pdo = self::pdo();
            $tz = self::TZ;
            $from = self::dayStart(7);
            $realU = "(%s IS NULL OR EXISTS (SELECT 1 FROM users u WHERE u.id = %s AND NOT coalesce(u.is_fake, false) AND NOT coalesce(u.is_demo, false)
                      AND NOT coalesce(u.is_review, false) AND u.username IS DISTINCT FROM 'hilads'))";
            // Chats: city / world / event channels.
            $st = $pdo->prepare("
                SELECT (m.created_at AT TIME ZONE '{$tz}')::date::text AS d, ch.type AS kind, count(*) AS n,
                       array_agg(DISTINCT coalesce(m.user_id, 'g:' || m.guest_id)) AS who
                FROM messages m JOIN channels ch ON ch.id = m.channel_id
                WHERE m.type IN ('text', 'image') AND m.deleted_at IS NULL AND m.created_at >= ?::timestamptz AND " . self::REAL_PERSON . "
                GROUP BY 1, 2
            ");
            $st->execute([$from]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $dm = $pdo->prepare("SELECT (cm.created_at AT TIME ZONE '{$tz}')::date::text AS d, count(*) AS n, array_agg(DISTINCT cm.sender_id) AS who
                                 FROM conversation_messages cm
                                 WHERE cm.deleted_at IS NULL AND cm.created_at >= ?::timestamptz AND " . sprintf($realU, 'cm.sender_id', 'cm.sender_id') . "
                                 GROUP BY 1");
            $dm->execute([$from]);
            $pc = $pdo->prepare("SELECT (c.created_at AT TIME ZONE '{$tz}')::date::text AS d, count(*) AS n, array_agg(DISTINCT c.user_id) AS who
                                 FROM photo_comments c
                                 WHERE c.deleted_at IS NULL AND c.hidden_at IS NULL AND c.created_at >= ?::timestamptz AND " . sprintf($realU, 'c.user_id', 'c.user_id') . "
                                 GROUP BY 1");
            $pc->execute([$from]);
            $parse = fn (?string $arr): array => $arr ? array_filter(str_getcsv(trim($arr, '{}'))) : [];
            $kinds = ['city' => 'city', 'world' => 'world', 'event' => 'plans'];
            $acc = [];   // date => [kind => n, who => set]
            foreach ($rows as $r) {
                $k = $kinds[$r['kind']] ?? 'plans';
                $acc[$r['d']][$k] = ($acc[$r['d']][$k] ?? 0) + (int) $r['n'];
                foreach ($parse($r['who']) as $w) $acc[$r['d']]['who'][$w] = true;
            }
            foreach ([['private', $dm], ['comments', $pc]] as [$k, $q]) {
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $acc[$r['d']][$k] = (int) $r['n'];
                    foreach ($parse($r['who']) as $w) $acc[$r['d']]['who'][$w] = true;
                }
            }
            $sum = fn (?array $a): int => array_sum(array_intersect_key($a ?? [], array_flip(['city', 'world', 'plans', 'private', 'comments'])));
            $today = (new DateTimeImmutable('today', new DateTimeZone($tz)))->format('Y-m-d');
            $yest  = (new DateTimeImmutable('yesterday', new DateTimeZone($tz)))->format('Y-m-d');
            $days = [];
            for ($i = 6; $i >= 0; $i--) {
                $d = (new DateTimeImmutable('today', new DateTimeZone($tz)))->modify("-{$i} days")->format('Y-m-d');
                $days[] = ['date' => $d, 'messages' => $sum($acc[$d] ?? null)];
            }
            $t = $acc[$today] ?? [];

            $top = $pdo->prepare("
                SELECT ch.id, ch.name, ci.country, count(*) AS n
                FROM messages m JOIN channels ch ON ch.id = m.channel_id AND ch.type = 'city' LEFT JOIN cities ci ON ci.channel_id = ch.id
                WHERE m.type IN ('text', 'image') AND m.deleted_at IS NULL AND m.created_at >= ?::timestamptz AND " . self::REAL_PERSON . "
                GROUP BY 1, 2, 3 ORDER BY n DESC, ch.name LIMIT 5
            ");
            $top->execute([self::dayStart(0)]);

            // The question of the day: today's question lines, and the messages replying to them.
            $q = $pdo->prepare("
                SELECT count(*) AS asked,
                       count(*) FILTER (WHERE EXISTS (SELECT 1 FROM messages a WHERE a.reply_to_id = qm.id AND a.type = 'text' AND a.deleted_at IS NULL)) AS answered,
                       (SELECT count(*) FROM messages m WHERE m.reply_to_id IN (SELECT id FROM messages WHERE type = 'system' AND event = 'hi_question' AND created_at >= ?::timestamptz)
                          AND m.type = 'text' AND m.deleted_at IS NULL AND " . self::REAL_PERSON . ") AS answers
                FROM messages qm WHERE qm.type = 'system' AND qm.event = 'hi_question' AND qm.created_at >= ?::timestamptz
            ");
            $q->execute([self::dayStart(0), self::dayStart(0)]);
            $qa = $q->fetch(PDO::FETCH_ASSOC) ?: [];

            // Of today's public chat messages (city chats + World), the share that got a reply or a reaction.
            $eng = $pdo->prepare("
                SELECT count(*) AS n,
                       count(*) FILTER (WHERE EXISTS (SELECT 1 FROM messages r WHERE r.reply_to_id = m.id AND r.deleted_at IS NULL)
                                           OR EXISTS (SELECT 1 FROM message_reactions x WHERE x.message_id = m.id)) AS engaged
                FROM messages m JOIN channels ch ON ch.id = m.channel_id AND ch.type IN ('city', 'world')
                WHERE m.type IN ('text', 'image') AND m.deleted_at IS NULL AND m.created_at >= ?::timestamptz AND " . self::REAL_PERSON . "
            ");
            $eng->execute([self::dayStart(0)]);
            $e = $eng->fetch(PDO::FETCH_ASSOC) ?: [];
            return [
                'today' => $sum($t), 'yesterday' => $sum($acc[$yest] ?? null), 'writers' => count($t['who'] ?? []),
                'split' => ['city' => (int) ($t['city'] ?? 0), 'world' => (int) ($t['world'] ?? 0), 'plans' => (int) ($t['plans'] ?? 0),
                            'private' => (int) ($t['private'] ?? 0), 'comments' => (int) ($t['comments'] ?? 0)],
                // The same split over the 7 days (today included), so a quiet day reads as one.
                'split7' => array_combine(['city', 'world', 'plans', 'private', 'comments'], array_map(
                    fn (string $k): int => array_sum(array_map(fn (array $d): int => (int) ($d[$k] ?? 0), $acc)), ['city', 'world', 'plans', 'private', 'comments'])),
                'days' => $days,
                'top' => array_map(fn ($r) => ['id' => $r['id'], 'name' => self::cityName($r['name']), 'country' => $r['country'], 'messages' => (int) $r['n']], $top->fetchAll(PDO::FETCH_ASSOC)),
                'question' => ['asked' => (int) ($qa['asked'] ?? 0), 'answered' => (int) ($qa['answered'] ?? 0), 'answers' => (int) ($qa['answers'] ?? 0)],
                'engaged' => ['messages' => (int) ($e['n'] ?? 0), 'engaged' => (int) ($e['engaged'] ?? 0)],
            ];
        }) ?? []);
    }

    /** Photos per challenge day, the last $days days (today last). */
    public static function photosByDay(int $days = 14): array
    {
        return self::safe('photosByDay', fn () => Cache::remember("admin_dash_photos_{$days}", 120, function () use ($days): array {
            $today = DailyClock::currentDate();
            $from  = self::shift($today, -($days - 1));
            $st = self::pdo()->prepare("
                SELECT dc.challenge_date::text AS d, count(p.id) AS n
                FROM daily_challenges dc
                LEFT JOIN daily_proofs p ON p.challenge_id = dc.id AND " . self::REAL_PHOTO . "
                WHERE dc.challenge_date BETWEEN ? AND ? AND NOT dc.is_reserve
                GROUP BY dc.challenge_date
            ");
            $st->execute([$from, $today]);
            $by = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            $out = [];
            for ($i = $days - 1; $i >= 0; $i--) {
                $d = self::shift($today, -$i);
                $out[] = ['date' => $d, 'photos' => (int) ($by[$d] ?? 0)];
            }
            return ['days' => $out];
        }) ?? []);
    }

    // ── "New since my last visit" (the sidebar badges of Messages and Comments, 2026-12-21) ───────────────

    /** City and World chat messages (text and photos) from real people since $seen, deleted ones out. */
    public static function messagesSince(string $seen): int
    {
        $st = self::pdo()->prepare("SELECT count(*) FROM messages m JOIN channels ch ON ch.id = m.channel_id AND ch.type IN ('city', 'world')
                                    WHERE m.type IN ('text', 'image') AND m.deleted_at IS NULL AND m.created_at > ?::timestamptz AND " . self::REAL_PERSON);
        $st->execute([$seen]);
        return (int) $st->fetchColumn();
    }

    /** Photo comments and Hi answers from real people since $seen, deleted ones out. */
    public static function commentsSince(string $seen): int
    {
        $st = self::pdo()->prepare("SELECT
            (SELECT count(*) FROM photo_comments c JOIN users u ON u.id = c.user_id
              WHERE c.deleted_at IS NULL AND c.created_at > ?::timestamptz AND " . self::REAL_USER . " AND u.username IS DISTINCT FROM 'hilads')
          + (SELECT count(*) FROM messages m JOIN messages qm ON qm.id = m.reply_to_id AND qm.type = 'system' AND qm.event = 'hi_question'
              WHERE m.type = 'text' AND m.deleted_at IS NULL AND m.created_at > ?::timestamptz AND " . self::REAL_PERSON . ")");
        $st->execute([$seen, $seen]);
        return (int) $st->fetchColumn();
    }

    // ── Retention (our own data) ─────────────────────────────────────────────

    /**
     * D1 / D7 retention of real accounts (2026-12-21; was PostHog, whose "people first seen" were mostly anonymous
     * web visitors: 9,349 in 16 days, 146 of them accounts). Accounts only (guests have none), not deleted, and not
     * test, internal, fake, demo or store-review accounts (AnalyticsService::internalIds, the @hilads account).
     * Sign-up day d0 and "came back" in Saigon days. Came back = used Hilads that day: an app open
     * (user_active_days, recorded from 2026-12-21), or, for earlier days, something done (city arrival, photo, like,
     * comment, chat or private message). D1: back on d0 + 1, for the sign-ups of the last 7 complete days. D7: back
     * on day 7 or later (an app open, the last seen time, or something done), for the sign-ups 8 to 21 days ago.
     */
    public static function cameBack(): array
    {
        return self::safe('cameBack', fn () => Cache::remember('admin_dash_retention_v2', 600, function (): array {
            $tz = self::TZ;
            $internal = array_keys(class_exists('AnalyticsService') ? AnalyticsService::internalIds() : []);
            $st = self::pdo()->prepare("
                WITH today AS (SELECT (now() AT TIME ZONE '{$tz}')::date AS d),
                cohort AS (
                    SELECT u.id, (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date AS d0,
                           (u.last_seen_at AT TIME ZONE '{$tz}')::date AS last_d
                    FROM users u, today
                    WHERE u.created_at > extract(epoch FROM now() - interval '23 days') AND u.deleted_at IS NULL AND " . self::REAL_USER . "
                      AND u.username IS DISTINCT FROM 'hilads' AND NOT (u.id = ANY (?::text[]))
                      AND (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date BETWEEN today.d - 21 AND today.d - 2
                ),
                act AS (
                    SELECT user_id AS id, day AS d FROM user_active_days WHERE day > (now() - interval '23 days')::date
                    UNION SELECT user_id, (created_at AT TIME ZONE '{$tz}')::date FROM messages
                        WHERE created_at > now() - interval '23 days' AND user_id IS NOT NULL AND (type = 'text' OR type = 'image' OR (type = 'system' AND event = 'join'))
                    UNION SELECT user_id, (created_at AT TIME ZONE '{$tz}')::date FROM daily_proofs
                        WHERE created_at > now() - interval '23 days' AND user_id IS NOT NULL AND NOT is_seed AND NOT is_demo
                    UNION SELECT voter_user_id, (created_at AT TIME ZONE '{$tz}')::date FROM daily_votes
                        WHERE created_at > now() - interval '23 days' AND voter_user_id IS NOT NULL
                    UNION SELECT user_id, (created_at AT TIME ZONE '{$tz}')::date FROM photo_comments
                        WHERE created_at > now() - interval '23 days'
                    UNION SELECT sender_id, (created_at AT TIME ZONE '{$tz}')::date FROM conversation_messages
                        WHERE created_at > now() - interval '23 days' AND sender_id IS NOT NULL
                )
                SELECT
                    count(*) FILTER (WHERE c.d0 BETWEEN t.d - 8 AND t.d - 2) AS d1_base,
                    count(*) FILTER (WHERE c.d0 BETWEEN t.d - 8 AND t.d - 2
                                       AND EXISTS (SELECT 1 FROM act a WHERE a.id = c.id AND a.d = c.d0 + 1)) AS d1_back,
                    count(*) FILTER (WHERE c.d0 BETWEEN t.d - 21 AND t.d - 8) AS d7_base,
                    count(*) FILTER (WHERE c.d0 BETWEEN t.d - 21 AND t.d - 8
                                       AND (c.last_d >= c.d0 + 7 OR EXISTS (SELECT 1 FROM act a WHERE a.id = c.id AND a.d >= c.d0 + 7))) AS d7_back
                FROM cohort c, today t
            ");
            $st->execute(['{' . implode(',', $internal) . '}']);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            $pct = fn (int $back, int $base): ?int => $base > 0 ? (int) round(100 * $back / $base) : null;
            return [
                'source' => 'own',
                'd1' => $pct((int) $r['d1_back'], (int) $r['d1_base']), 'd1Base' => (int) $r['d1_base'], 'd1Back' => (int) $r['d1_back'],
                'd7' => $pct((int) $r['d7_back'], (int) $r['d7_base']), 'd7Base' => (int) $r['d7_base'], 'd7Back' => (int) $r['d7_back'],
            ];
        }) ?? []);
    }

    // ── Retention (PostHog, when configured) ─────────────────────────────────

    public static function posthogConfigured(): bool
    {
        return self::posthogKey() !== '' && self::posthogProjectId() !== '';
    }

    /** An env value without surrounding spaces, newlines or quotes (pasted values often carry them). */
    private static function cleanEnv(string $name): string
    {
        return trim(trim((string) (getenv($name) ?: '')), "\"'` \t\r\n");
    }

    /** The personal API key (Query: Read) for PostHog's query API. */
    public static function posthogKey(): string
    {
        return self::cleanEnv('POSTHOG_PERSONAL_API_KEY');
    }

    public static function posthogProjectId(): string
    {
        return self::cleanEnv('POSTHOG_PROJECT_ID');
    }

    /**
     * PostHog app host for the query API. POSTHOG_API_HOST, else POSTHOG_HOST (an ingestion host
     * like https://eu.i.posthog.com becomes https://eu.posthog.com), else https://eu.posthog.com.
     * The project lives on the EU cloud: us.posthog.com / app.posthog.com reject its keys, so they
     * fall back to the EU host.
     */
    public static function posthogApiHost(): string
    {
        $h = self::cleanEnv('POSTHOG_API_HOST') ?: self::cleanEnv('POSTHOG_HOST');
        $h = rtrim(preg_replace('#^(https?://[a-z]+)\.i\.posthog\.com#i', '$1.posthog.com', $h), '/');
        if ($h === '' || preg_match('#^https?://(us|us\.i|app)\.posthog\.com$#i', $h)) return 'https://eu.posthog.com';
        return $h;
    }

    /** POST a HogQL query; returns [code, json|null, raw]. */
    public static function posthogQuery(string $hogql, string $name, int $timeout = 20): array
    {
        $ch = curl_init(self::posthogApiHost() . '/api/projects/' . rawurlencode(self::posthogProjectId()) . '/query/');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::posthogKey(), 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['query' => ['kind' => 'HogQLQuery', 'query' => $hogql], 'name' => $name]),
        ]);
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = json_decode($raw, true);
        return [$code, is_array($json) ? $json : null, $raw];
    }

    /** What the running service reads, safe to show: host, project, key prefix (4 chars) and length. */
    public static function posthogDiagnostic(): string
    {
        $k = self::posthogKey();
        return 'host ' . self::posthogApiHost() . ', project ' . self::posthogProjectId()
            . ', key ' . ($k === '' ? 'missing' : substr($k, 0, 4) . '… (' . strlen($k) . ' chars)');
    }

    /**
     * D1 / D7 retention from PostHog: people first seen on a day who came back (any event) the next
     * day / 7 days later, averaged over the same cohort days as cameBack(). Needs a personal API key
     * with only the "Query: Read" scope (POSTHOG_PERSONAL_API_KEY), POSTHOG_PROJECT_ID and
     * POSTHOG_API_HOST (see posthogApiHost(), EU by default).
     * Null when not configured; ['error' => …] when PostHog didn't answer.
     */
    public static function retention(): ?array
    {
        if (!self::posthogConfigured()) return null;
        $cached = Cache::get('admin_dash_retention');
        if ($cached !== null) return $cached;
        $hogql = "
            SELECT
                uniqExactIf(pid, d0 >= today() - 8 AND d0 <= today() - 2) AS d1_base,
                uniqExactIf(pid, d0 >= today() - 8 AND d0 <= today() - 2 AND d = d0 + 1) AS d1_back,
                uniqExactIf(pid, d0 >= today() - 14 AND d0 <= today() - 8) AS d7_base,
                uniqExactIf(pid, d0 >= today() - 14 AND d0 <= today() - 8 AND d = d0 + 7) AS d7_back
            FROM (
                SELECT person_id AS pid, toDate(person.created_at) AS d0, toDate(timestamp) AS d
                FROM events
                WHERE timestamp >= now() - INTERVAL 16 DAY
                  AND person.created_at >= now() - INTERVAL 16 DAY
            )";
        try {
            [$code, $json, $raw] = self::posthogQuery($hogql, 'admin dashboard retention', 12);
            if ($code !== 200 || !isset($json['results'][0])) {
                throw new \RuntimeException('PostHog answered ' . $code . ' ' . mb_substr((string) ($json['detail'] ?? $raw), 0, 160) . ' (' . self::posthogDiagnostic() . ')');
            }
            $res = ['json' => $json];
            [$d1Base, $d1Back, $d7Base, $d7Back] = array_map('intval', $res['json']['results'][0]);
            $pct = fn (int $back, int $base): ?int => $base > 0 ? (int) round(100 * $back / $base) : null;
            $out = ['source' => 'posthog', 'd1' => $pct($d1Back, $d1Base), 'd1Base' => $d1Base, 'd7' => $pct($d7Back, $d7Base), 'd7Base' => $d7Base];
            Cache::set('admin_dash_retention', $out, 3600);
            return $out;
        } catch (\Throwable $e) {
            error_log('[admin-dashboard] posthog: ' . $e->getMessage());
            $out = ['error' => 'PostHog: ' . $e->getMessage()];
            Cache::set('admin_dash_retention', $out, 300);
            return $out;
        }
    }

    // ── Needs attention ──────────────────────────────────────────────────────

    public static function attention(): array
    {
        return self::safe('attention', function (): array {
            $pdo = self::pdo();
            $oldest = $pdo->query("SELECT min(created_at) FROM photo_watch WHERE seen_at IS NULL")->fetchColumn();
            $reports = (int) $pdo->query("SELECT count(*) FROM user_reports WHERE status = 'open'")->fetchColumn();
            $commentReports = 0;
            try {
                $commentReports = (int) $pdo->query("SELECT count(DISTINCT r.comment_id) FROM photo_comment_reports r JOIN photo_comments c ON c.id = r.comment_id
                                                     WHERE r.status = 'open' AND c.deleted_at IS NULL AND c.hidden_at IS NULL")->fetchColumn();
            } catch (\Throwable) { /* older schema */ }
            $messageReports = 0;
            try {
                $messageReports = (int) $pdo->query("SELECT count(DISTINCT r.message_id) FROM message_reports r JOIN messages m ON m.id = r.message_id AND m.type = 'text'
                                                     WHERE r.status = 'open'")->fetchColumn();
            } catch (\Throwable) { /* older schema */ }
            return [
                'messageReports' => $messageReports,
                'photos'    => PhotoWatch::unseenCount(),
                'photosOldest' => $oldest ?: null,
                'reports'   => $reports,
                'commentReports' => $commentReports,
                'proposals' => DailyProposals::pendingCount(),
                'cities'    => CityAdmin::newAutoCount(),
            ];
        });
    }

    // ── Today's challenge and the week ahead ─────────────────────────────────

    /** What a day needs to be ready: published/scheduled, 19 languages, a cover, a question. */
    private static function readiness(?array $c): array
    {
        if ($c === null) return ['exists' => false, 'langs' => 0, 'cover' => null, 'question' => false];
        $tr = DailyI18n::translated(json_decode((string) $c['text_i18n'], true) ?: []);
        $cover = null;
        if (!empty($c['cover_url'])) {
            $cover = 'own';
        } elseif (!empty($c['special_id']) && (DailySpecials::payload($c['special_id'], 'en')['coverUrl'] ?? null)) {
            $cover = 'special day';
        } elseif ((DailyThemes::covers()[$c['theme'] ?? ''] ?? null) !== null) {
            $cover = 'theme';
        }
        return [
            'exists'   => true,
            'langs'    => min(19, count($tr) + 1),     // English + the translated ones
            'cover'    => $cover,
            'question' => ($c['compare_type'] ?? null) !== null,
        ];
    }

    public static function today(): array
    {
        return self::safe('today', function (): array {
            $today = DailyClock::currentDate();
            $day = DailyAdminService::calendar($today, $today)[0];
            $c = $day['challenge'];
            $st = self::pdo()->prepare("SELECT status, error, finished_at FROM daily_drop_runs WHERE challenge_date = ? ORDER BY started_at DESC LIMIT 1");
            $st->execute([$today]);
            $run = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            $st = self::pdo()->prepare("
                SELECT count(*) AS total, count(*) FILTER (WHERE status = 'sent') AS sent,
                       count(*) FILTER (WHERE status IN ('queued', 'sending')) AS waiting
                FROM daily_push_log WHERE challenge_date = ? AND type = 'morning'
            ");
            $st->execute([$today]);
            $push = $st->fetch(PDO::FETCH_ASSOC);
            return [
                'date' => $today,
                'state' => $day['state'],
                'id' => $c['id'] ?? null,
                'text' => $c ? self::text($c) : null,
                'theme' => $c['theme'] ?? null, 'specialId' => $c['special_id'] ?? null,
                'publishedAt' => $c['published_at'] ?? null,
                'run' => $run,
                'push' => ['total' => (int) $push['total'], 'sent' => (int) $push['sent'], 'waiting' => (int) $push['waiting']],
            ] + self::readiness($c);
        });
    }

    /** The next $n drops (tomorrow first): what each has, and whether it is a gap. */
    public static function week(int $n = 7): array
    {
        return self::safe('week', function () use ($n): array {
            $today = DailyClock::currentDate();
            $days = DailyAdminService::calendar(self::shift($today, 1), self::shift($today, $n));
            $out = [];
            foreach ($days as $day) {
                $c = $day['challenge'];
                $ready = self::readiness($c);
                $out[] = [
                    'date' => $day['date'],
                    'state' => $day['state'],
                    'id' => $c['id'] ?? null,
                    'text' => $c ? self::text($c) : null,
                    'theme' => $c['theme'] ?? null, 'specialId' => $c['special_id'] ?? null,
                    'gap' => !in_array($day['state'], ['scheduled', 'published', 'reserve_used'], true),
                ] + $ready;
            }
            $reserve = (int) self::pdo()->query("SELECT count(*) FROM daily_challenges WHERE is_reserve AND challenge_date IS NULL AND status = 'scheduled'")->fetchColumn();
            return ['days' => $out, 'reserve' => $reserve];
        });
    }

    private static function text(array $c): string
    {
        $t = json_decode((string) $c['text_i18n'], true) ?: [];
        return (string) ($t['en'] ?? (is_array($t) ? reset($t) : '') ?: '');
    }

    // ── Season top 5 ─────────────────────────────────────────────────────────

    /** The running Launch Season's top 5 when there is one, else this month's season. */
    public static function seasonTop(int $n = 5): array
    {
        return self::safe('seasonTop', function () use ($n): array {
            $season = Contest::visibleFor(null);
            if ($season !== null && in_array(Contest::phase($season), ['season', 'final', 'over'], true)) {
                $phase = Contest::racePart(Contest::phase($season));   // the final ranking from the final week on, 'over' included
                $st = Contest::standings($season);
                $rows = [];
                foreach (array_slice($st[$phase] ?? [], 0, $n) as $id) {
                    $r = Contest::rowPayload($st['rows'][$id], $phase);
                    $rows[] = ['rank' => $r['rank'], 'name' => $r['displayName'], 'username' => $r['username'], 'points' => $r['points'], 'userId' => $r['userId']];
                }
                return ['title' => $season['name'] . ($phase === 'final' ? ' · final week' : ''), 'link' => '/admin/launch-season?id=' . $season['id'], 'rows' => $rows];
            }
            $today = DailyClock::currentDate();
            $res = Ranks::players('season', null, null, $today, $n);
            $rows = array_map(fn ($e) => ['rank' => $e['rank'], 'name' => $e['user']['displayName'], 'username' => $e['user']['username'],
                                          'points' => $e['points'], 'userId' => $e['user']['id']], $res['entries']);
            return ['title' => 'Season ' . date('F', strtotime($today)), 'link' => '/admin/scoring', 'rows' => $rows];
        });
    }

    // ── Recent errors (Sentry, when configured) ──────────────────────────────

    public static function sentryConfigured(): bool
    {
        return (getenv('SENTRY_API_TOKEN') ?: '') !== '' && (getenv('SENTRY_ORG') ?: '') !== '';
    }

    /**
     * Unresolved Sentry issues seen in the last 24 h, most recent first. Needs a token with only
     * the event:read scope (SENTRY_API_TOKEN), SENTRY_ORG (slug), optional SENTRY_PROJECT_ID
     * (numeric; all projects when empty) and SENTRY_API_HOST (default https://sentry.io; EU: https://de.sentry.io).
     */
    public static function errors(int $n = 5): ?array
    {
        if (!self::sentryConfigured()) return null;
        $cached = Cache::get('admin_dash_errors');
        if ($cached !== null) return $cached;
        try {
            $host = rtrim((string) (getenv('SENTRY_API_HOST') ?: 'https://sentry.io'), '/');
            $q = ['statsPeriod' => '24h', 'query' => 'is:unresolved', 'sort' => 'date', 'limit' => $n];
            if (($p = (string) (getenv('SENTRY_PROJECT_ID') ?: '')) !== '') $q['project'] = $p;
            $res = self::http('GET', $host . '/api/0/organizations/' . rawurlencode((string) getenv('SENTRY_ORG')) . '/issues/?' . http_build_query($q),
                ['Authorization: Bearer ' . getenv('SENTRY_API_TOKEN')], null, 8);
            if ($res['code'] !== 200 || !is_array($res['json'])) {
                throw new \RuntimeException('Sentry answered ' . $res['code']);
            }
            $issues = array_map(fn ($i) => [
                'title' => (string) ($i['title'] ?? ''), 'culprit' => (string) ($i['culprit'] ?? ''),
                'count' => (int) ($i['count'] ?? 0), 'users' => (int) ($i['userCount'] ?? 0),
                'lastSeen' => (string) ($i['lastSeen'] ?? ''), 'link' => (string) ($i['permalink'] ?? ''),
                'project' => (string) ($i['project']['slug'] ?? ''), 'level' => (string) ($i['level'] ?? 'error'),
            ], array_slice($res['json'], 0, $n));
            $out = ['issues' => $issues];
            Cache::set('admin_dash_errors', $out, 300);
            return $out;
        } catch (\Throwable $e) {
            error_log('[admin-dashboard] sentry: ' . $e->getMessage());
            $out = ['error' => $e->getMessage()];
            Cache::set('admin_dash_errors', $out, 120);
            return $out;
        }
    }

    /** A small HTTP call (curl): ['code', 'json', 'raw']. */
    private static function http(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) throw new \RuntimeException($err ?: 'no answer');
        return ['code' => $code, 'json' => json_decode((string) $raw, true), 'raw' => (string) $raw];
    }
}
