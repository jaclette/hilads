<?php

declare(strict_types=1);

/**
 * Screens (owner, 2026-12-25): where players go in the app. Admin › Growth › Screens and its CSV.
 *
 * Source: PostHog app events (the app sends one `$screen` per route change, named by the route pattern, e.g.
 * "daily/[date]"; useScreenTracking). Read with HogQL, cached a few minutes.
 *
 * - Real players only, as Admin › Users (AdminSignups::where): a person is left out when any of its ids is a
 *   deleted, seeded, demo, store review, internal or test account, a contest tester, a test_e2e sign-up, @hilads or
 *   @jaclette (or one of their guest ids), or when PostHog marks it internal. Guests are counted by device (one
 *   PostHog person per install until it signs in).
 * - Who: "new" = an account in its first 24 hours, "returning" = an account after that, "guest" = no account at the
 *   time of the event (POE: the person's account_type when the event was sent).
 * - A visit = a screen shown in a session. A session that starts (app brought back after 30 min) without a route
 *   change opens a visit on the screen the player was on. The same screen twice in a row in a session (a reload,
 *   the Today double mount) is one visit. "index" (the start-up redirect) is not a screen.
 * - Time on a screen = until the next visit in the session, or the session's last event; capped at 30 minutes.
 * - Saigon days (UTC+7).
 */
final class AdminScreens
{
    public const TZ = 'Asia/Ho_Chi_Minh';
    private const CACHE_TTL = 300;
    private const CAP_SECS = 1800;
    /** Under 3% of active players: a quiet corner. */
    public const QUIET = 0.03;
    /** Under this many players a number says nothing. */
    public const FEW = 10;

    public const WHO = ['all' => 'All players', 'new' => 'New accounts, first day', 'returning' => 'Returning accounts', 'guest' => 'Guests'];
    public const PLATFORMS = ['all' => 'All', 'android' => 'Android', 'ios' => 'iPhone', 'web' => 'Web'];

    /** Route pattern => what the player sees. */
    public const LABELS = [
        'today' => 'Today (tab)', 'ranks' => 'World (tab)', 'map' => 'Map (tab)', 'passport' => 'Passport (tab)', 'trip' => 'Trip (tab)',
        'chats' => 'Hi (chats and people)', 'channel' => 'City / World chat', 'dm/[id]' => 'Private chat', 'chat' => 'Old Chat tab',
        'daily/[date]' => 'Challenge screen', 'daily/proof' => 'Photo screen (camera)', 'daily/photos' => 'Photos of a challenge',
        'daily/stories' => 'Photo stories', 'daily/countries' => 'Countries of a challenge', 'daily/archive' => 'All challenges',
        'daily/calendar' => 'Challenge calendar', 'daily/winner' => 'Winner writes a challenge', 'daily/proposals' => 'Proposed challenges',
        'daily/propose' => 'Propose a challenge', 'user/[id]' => 'Player profile', 'user/photos/[id]' => "A player's photos",
        'user/stamps/[id]' => "A player's stamps", 'notifications' => 'Notifications', 'settings' => 'Settings', 'settings/profile' => 'Edit profile',
        'settings/account' => 'Account settings', 'settings/cities' => 'My cities', 'settings/privacy' => 'Privacy', 'switch-city' => 'Change city',
        'avatar' => 'Profile photo', 'profile-visitors' => 'Profile visitors', 'sign-up' => 'Sign up', 'sign-in' => 'Sign in',
        'auth-gate' => 'Sign-in wall', 'whats-hilads' => "What's Hilads", 'invite' => 'Bring your crew', 'notification-settings' => 'Notification settings',
        'passport-stamp' => 'A stamp', 'friend-requests' => 'Friend requests', 'friends' => 'Friends', 'friend-today/[id]' => "A friend's today",
        'event/[id]' => 'A plan', 'spot/[id]' => 'A place', 'my-spots' => 'My places', 'my-photos' => 'My photos', 'photo-rules' => 'Photo rules',
        'how-it-works' => 'How it works', 'guest-welcome' => 'Guest welcome', 'blocked-users' => 'Blocked players', 'passport-levels' => 'Passport levels',
        'members/cities' => 'Members by city', 'forgot-password' => 'Forgot password', 'p/[id]' => 'Shared photo link', 'hi' => 'Hi (web)',
    ];

    /**
     * Routes in the app (apps/mobile/app, 2026-12-25) never named in the ranking above: those an old concept left,
     * still reachable by a link or a push. Redirects send no visit of their own (they land on their target).
     */
    public const ROUTES = [
        'challenge/[id]', 'challenges', 'city/[slug]', 'contest', 'contest-join', 'contest-prize', 'contest-ranking', 'd/[id]',
        'daily/compared', 'daily/places', 'daily/twist', 'duels/[id]', 'e/[id]', 'event/[id]/edit', 'event/create', 'event/limit-reached',
        'events', 'here', 'hi-question', 'leaderboard', 'me', 'members', 'messages', 'notifications-history', 'pp/[username]', 'rivals/[city]',
        's/[id]', 't/[id]', 'topic/[id]', 'topic/create', 'user/guest',
    ];
    /** Of ROUTES, those that only redirect (no visit of their own). */
    public const REDIRECTS = ['challenges' => 'today', 'me' => 'passport', 'leaderboard' => 'ranks', 'messages' => 'chats', 'notifications-history' => 'notifications'];

    /** Seen by players but not a route, so no `$screen`: missing from the ranking (their own events, where they have one). */
    public const NO_EVENT = [
        'Welcome after sign-up (full screen, over any tab)' => 'welcome_shown',
        'Sign-up sheet (Trip, guest welcome, Hi)' => 'signup_sheet_shown',
        'How it works (sheet, before the first camera)' => 'how_it_works_shown',
        "What's Hilads (sheet)" => 'whats_hilads_shown',
        'Points won (victory pop-up)' => 'score_win_shown',
        'Photo comments (sheet)' => 'photo_comment_inline',
        'Share sheet (photo, passport)' => 'share_opened',
        'A place on the map (sheet)' => 'spot_opened',
        'Notifications ask on Today' => 'push_ask_shown',
        'Web pages outside the app (/join, /challenge…, /pp)' => '$pageview (web)',
    ];

    /** Events that are not a player's action. */
    private const SYSTEM = ['$screen', '$identify', '$set', '$create_alias', '$groupidentify', '$feature_flag_called', '$exception',
        'Application Opened', 'Application Backgrounded', 'Application Became Active', 'Application Installed', 'Application Updated', '$pageview', '$pageleave'];

    // ── Periods (pure) ────────────────────────────────────────────────────────────────────────────────────────────

    /** [from, to] (Saigon days, inclusive) for a period key, or the custom range; and the previous period of the same length. */
    public static function period(string $key, string $from = '', string $to = '', ?string $today = null): array
    {
        $today ??= AdminSignups::today();
        $ok = fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        [$f, $t] = match ($key) {
            'today'     => [$today, $today],
            'yesterday' => [AdminSignups::shift($today, -1), AdminSignups::shift($today, -1)],
            'custom'    => $ok($from) && $ok($to) ? [min($from, $to), min(max($from, $to), $today)] : [AdminSignups::shift($today, -6), $today],
            default     => [AdminSignups::shift($today, -6), $today],
        };
        $len = (int) round((strtotime("{$t} 12:00:00 UTC") - strtotime("{$f} 12:00:00 UTC")) / 86400) + 1;
        return ['from' => $f, 'to' => $t, 'days' => $len, 'prevFrom' => AdminSignups::shift($f, -$len), 'prevTo' => AdminSignups::shift($f, -1)];
    }

    /** UTC bounds of Saigon days [$from 00:00, $to + 1 day 00:00) as 'Y-m-d H:i:s'. */
    public static function utcBounds(string $from, string $to): array
    {
        return [gmdate('Y-m-d H:i:s', AdminSignups::startOf($from)), gmdate('Y-m-d H:i:s', AdminSignups::startOf(AdminSignups::shift($to, 1)))];
    }

    public static function label(string $screen): string
    {
        return self::LABELS[$screen] ?? $screen;
    }

    // ── HogQL (pure: tests/AdminScreensTest.php) ─────────────────────────────────────────────────────────────────

    private static function lit(string $s): string
    {
        return "'" . preg_replace('/[^A-Za-z0-9_\-\[\]\/.$ ]/', '', $s) . "'";
    }

    /**
     * The visits of real players from $fromUtc to $toUtc: one row per visit with pid, sid, s (screen), ts, d (Saigon
     * day), who (new|returning|guest), plat (android|ios|web|other), dur (seconds), ps (screen before, '' first),
     * ns / ns2 (the next two, '' none), nth (1 = first of the session), last (1 = the session ended there).
     *
     * $exPersons: PostHog person ids to leave out. $created: [user id => unix created] for accounts that can be new.
     */
    public static function visitsSql(string $fromUtc, string $toUtc, array $exPersons, array $created): string
    {
        $ex = $exPersons ? implode(',', array_map(self::lit(...), $exPersons)) : "''";
        $ids = implode(',', array_map(fn ($id) => self::lit((string) $id), array_keys($created)));
        $cr = implode(',', array_map('intval', array_values($created)));
        $crExpr = $created ? "transform(did, [{$ids}], [{$cr}], 0)" : '0';
        $sys = implode(',', array_map(fn ($e) => "'" . str_replace("'", '', $e) . "'", array_diff(self::SYSTEM, ['$screen'])));
        $cap = self::CAP_SECS;
        $tz = self::TZ;
        return "
          SELECT pid, sid, s, ts, toString(toDate(toTimeZone(ts, '{$tz}'))) AS d, who, plat,
                 least(greatest(dateDiff('second', ts, if(ns <> '', nts, send)), 0), {$cap}) AS dur,
                 ps, ns, ns2, nth, if(ns = '', 1, 0) AS last
            FROM (
              SELECT pid, sid, s, ts, send, who, plat,
                     lagInFrame(s, 1, '') OVER w AS ps, leadInFrame(s, 1, '') OVER w AS ns, leadInFrame(s, 2, '') OVER w AS ns2,
                     leadInFrame(ts, 1) OVER w AS nts, row_number() OVER w AS nth
                FROM (
                  SELECT pid, sid, s, ts, send, who, plat, lagInFrame(s, 1, '') OVER (PARTITION BY pid, sid ORDER BY ts ROWS BETWEEN 1 PRECEDING AND CURRENT ROW) AS p0
                    FROM (
                      SELECT pid, sid, ifNull(sn, cur) AS s, ts, send, plat,
                             multiIf(at = 'registered' OR cr > 0, if(cr > 0 AND toUnixTimestamp(ts) < cr + 86400, 'new', 'returning'), 'guest') AS who
                        FROM (
                          SELECT pid, sid, sn, ts, did, at, plat, {$crExpr} AS cr,
                                 last_value(sn) OVER (PARTITION BY pid ORDER BY ts ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS cur,
                                 row_number() OVER (PARTITION BY pid, sid ORDER BY ts) AS rn,
                                 max(ts) OVER (PARTITION BY pid, sid) AS send
                            FROM (
                              SELECT person_id AS pid, toString(properties.\$session_id) AS sid, timestamp AS ts, distinct_id AS did,
                                     if(event = '\$screen', nullIf(toString(properties.\$screen_name), ''), NULL) AS sn,
                                     toString(person.properties.account_type) AS at,
                                     multiIf(properties.\$lib = 'web', 'web', toString(properties.\$os) = 'Android', 'android', toString(properties.\$os) = 'iOS', 'ios', 'other') AS plat
                                FROM events
                               WHERE timestamp >= toDateTime('{$fromUtc}') - INTERVAL 1 DAY AND timestamp < toDateTime('{$toUtc}')
                                 AND properties.\$lib IN ('posthog-react-native', 'web')
                                 AND event NOT IN ({$sys})
                                 AND person_id NOT IN ({$ex})
                            )
                        )
                       WHERE ts >= toDateTime('{$fromUtc}') AND (sn IS NOT NULL OR (rn = 1 AND cur IS NOT NULL))
                    )
                   WHERE s <> 'index' AND s <> ''
                )
               WHERE p0 <> s
              WINDOW w AS (PARTITION BY pid, sid ORDER BY ts ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)
            )";
    }

    /** WHERE on the visits for a who / platform filter. */
    public static function filterSql(string $who, string $plat): string
    {
        $w = [];
        if (isset(self::WHO[$who]) && $who !== 'all') $w[] = "who = '{$who}'";
        if (isset(self::PLATFORMS[$plat]) && $plat !== 'all') $w[] = "plat = '{$plat}'";
        return $w ? 'WHERE ' . implode(' AND ', $w) : '';
    }

    /**
     * One query for the whole page: rank / active / first / last / path rows (kind, a, b, c, players, visits, med, sessions,
     * bounces, tot, avg, p90, short, med1). tot = seconds in all, short = visits under 2 s, med1 = the median without the
     * visits under 1 second. LIMIT: HogQL cuts a query without one at 100 rows (2026-12-26: 55 screens + 60 first / last
     * + 10 paths lost rows, Today among them).
     */
    public static function pageSql(string $visits, string $who, string $plat): string
    {
        $f = self::filterSql($who, $plat);
        $and = $f ? "{$f} AND" : 'WHERE';
        return "
          WITH v AS ({$visits})
          SELECT * FROM (
            SELECT 'rank' AS kind, s AS a, '' AS b, '' AS c, toInt(uniq(pid)) AS players, toInt(count()) AS visits,
                   toFloat(quantile(0.5)(dur)) AS med, toInt(uniq(pid, sid)) AS sessions, toInt(countIf(dur < 3 AND last = 1)) AS bounces,
                   toInt(sum(dur)) AS tot, toFloat(avg(dur)) AS av, toFloat(quantile(0.9)(dur)) AS p90, toInt(countIf(dur < 2)) AS short,
                   toFloat(ifNull(quantileIf(0.5)(dur, dur >= 1), 0)) AS med1
              FROM v {$f} GROUP BY s
            UNION ALL
            SELECT 'active' AS kind, '' AS a, '' AS b, '' AS c, toInt(uniq(pid)) AS players, toInt(count()) AS visits,
                   toFloat(quantile(0.5)(dur)) AS med, toInt(uniq(pid, sid)) AS sessions, toInt(0) AS bounces,
                   toInt(sum(dur)) AS tot, toFloat(avg(dur)) AS av, toFloat(quantile(0.9)(dur)) AS p90, toInt(countIf(dur < 2)) AS short,
                   toFloat(ifNull(quantileIf(0.5)(dur, dur >= 1), 0)) AS med1 FROM v {$f}
            UNION ALL
            SELECT 'first' AS kind, s AS a, '' AS b, '' AS c, toInt(uniq(pid)) AS players, toInt(count()) AS visits,
                   toFloat(0) AS med, toInt(count()) AS sessions, toInt(0) AS bounces, toInt(0) AS tot, toFloat(0) AS av, toFloat(0) AS p90, toInt(0) AS short, toFloat(0) AS med1 FROM v {$and} nth = 1 GROUP BY s
            UNION ALL
            SELECT 'last' AS kind, s AS a, '' AS b, '' AS c, toInt(uniq(pid)) AS players, toInt(count()) AS visits,
                   toFloat(0) AS med, toInt(count()) AS sessions, toInt(0) AS bounces, toInt(0) AS tot, toFloat(0) AS av, toFloat(0) AS p90, toInt(0) AS short, toFloat(0) AS med1 FROM v {$and} last = 1 GROUP BY s
            UNION ALL
            SELECT * FROM (SELECT 'path' AS kind, s AS a, ns AS b, ns2 AS c, toInt(uniq(pid)) AS players, toInt(count()) AS visits,
                   toFloat(0) AS med, toInt(count()) AS sessions, toInt(0) AS bounces, toInt(0) AS tot, toFloat(0) AS av, toFloat(0) AS p90, toInt(0) AS short, toFloat(0) AS med1 FROM v {$and} ns2 <> '' GROUP BY s, ns, ns2 ORDER BY visits DESC LIMIT 10)
          ) LIMIT 10000";
    }

    /**
     * Every screen at once: the screens before ('from', '' = the start of a session) and after ('to', '' = left the app),
     * and the players per day ('day'). Rows (kind, s, k, n): n = visits, players for 'day'.
     */
    public static function flowSql(string $visits, string $who, string $plat): string
    {
        $f = self::filterSql($who, $plat);
        return "
          WITH v AS ({$visits})
          SELECT * FROM (
            SELECT 'from' AS kind, s, ps AS k, toInt(count()) AS n FROM v {$f} GROUP BY s, ps
            UNION ALL
            SELECT 'to' AS kind, s, ns AS k, toInt(count()) AS n FROM v {$f} GROUP BY s, ns
            UNION ALL
            SELECT 'day' AS kind, s, d AS k, toInt(uniq(pid)) AS n FROM v {$f} GROUP BY s, d
          ) LIMIT 50000";
    }

    /** One screen: where players came from / went next, per day. Rows (kind, a, players, visits). */
    public static function screenSql(string $visits, string $screen, string $who, string $plat): string
    {
        $f = self::filterSql($who, $plat);
        $w = ($f ? "{$f} AND" : 'WHERE') . ' s = ' . self::lit($screen);
        return "
          WITH v AS ({$visits})
          SELECT * FROM (
            SELECT 'from' AS kind, if(ps = '', '(start of session)', ps) AS a, toInt(uniq(pid)) AS players, toInt(count()) AS visits FROM v {$w} GROUP BY a
            UNION ALL
            SELECT 'next' AS kind, if(ns = '', '(left the app)', ns) AS a, toInt(uniq(pid)) AS players, toInt(count()) AS visits FROM v {$w} GROUP BY a
            UNION ALL
            SELECT 'day' AS kind, d AS a, toInt(uniq(pid)) AS players, toInt(count()) AS visits FROM v {$w} GROUP BY d
          ) LIMIT 10000";
    }

    /**
     * What players do on a screen: the events sent while it was the screen on show, by event name (players, count).
     * $screen '' = every screen (event, screen, players, count).
     */
    public static function actionsSql(string $fromUtc, string $toUtc, array $exPersons, string $screen, string $plat, string $who, array $created): string
    {
        $ex = $exPersons ? implode(',', array_map(self::lit(...), $exPersons)) : "''";
        $sys = implode(',', array_map(fn ($e) => "'" . str_replace("'", '', $e) . "'", self::SYSTEM));
        $ids = implode(',', array_map(fn ($id) => self::lit((string) $id), array_keys($created)));
        $cr = implode(',', array_map('intval', array_values($created)));
        $crExpr = $created ? "transform(did, [{$ids}], [{$cr}], 0)" : '0';
        $w = ["ts >= toDateTime('{$fromUtc}')", 'NOT is_s', "cur IS NOT NULL", "cur <> 'index'"];
        if ($screen !== '') $w[] = 'cur = ' . self::lit($screen);
        if (isset(self::PLATFORMS[$plat]) && $plat !== 'all') $w[] = "plat = '{$plat}'";
        if (isset(self::WHO[$who]) && $who !== 'all') $w[] = "who = '{$who}'";
        $where = implode(' AND ', $w);
        return "
          SELECT ev, " . ($screen === '' ? 'cur' : "''") . " AS scr, uniq(pid) AS players, count() AS n
            FROM (
              SELECT pid, ev, ts, is_s, plat, last_value(sn) OVER (PARTITION BY pid ORDER BY ts ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS cur,
                     multiIf(at = 'registered' OR cr > 0, if(cr > 0 AND toUnixTimestamp(ts) < cr + 86400, 'new', 'returning'), 'guest') AS who
                FROM (
                  SELECT person_id AS pid, event AS ev, timestamp AS ts, event = '\$screen' AS is_s, distinct_id AS did,
                         if(event = '\$screen', nullIf(toString(properties.\$screen_name), ''), NULL) AS sn,
                         toString(person.properties.account_type) AS at, {$crExpr} AS cr,
                         multiIf(properties.\$lib = 'web', 'web', toString(properties.\$os) = 'Android', 'android', toString(properties.\$os) = 'iOS', 'ios', 'other') AS plat
                    FROM events
                   WHERE timestamp >= toDateTime('{$fromUtc}') - INTERVAL 1 DAY AND timestamp < toDateTime('{$toUtc}')
                     AND properties.\$lib IN ('posthog-react-native', 'web')
                     AND (event = '\$screen' OR event NOT IN ({$sys}))
                     AND person_id NOT IN ({$ex})
                )
            )
           WHERE {$where}
           GROUP BY ev, scr ORDER BY players DESC LIMIT 400";
    }

    // ── Shaping (pure) ────────────────────────────────────────────────────────────────────────────────────────────

    /** Page rows => ['active' => {...}, 'rank' => [...sorted], 'first' => [...], 'last' => [...], 'paths' => [...]]. */
    public static function shape(array $rows): array
    {
        $out = ['active' => ['players' => 0, 'visits' => 0, 'sessions' => 0], 'rank' => [], 'first' => [], 'last' => [], 'paths' => []];
        foreach ($rows as $row) {
            [$kind, $a, $b, $c, $players, $visits, $med, $sessions, $bounces] = $row;
            $r = ['screen' => (string) $a, 'players' => (int) $players, 'visits' => (int) $visits, 'med' => $med === null ? null : (float) $med,
                  'sessions' => (int) $sessions, 'bounces' => (int) $bounces, 'tot' => (int) ($row[9] ?? 0), 'avg' => (float) ($row[10] ?? 0),
                  'p90' => (float) ($row[11] ?? 0), 'short' => (int) ($row[12] ?? 0), 'med1' => (float) ($row[13] ?? 0)];
            match ($kind) {
                'active' => $out['active'] = $r,
                'rank'   => $out['rank'][$r['screen']] = $r,
                'first'  => $out['first'][] = $r,
                'last'   => $out['last'][] = $r,
                'path'   => $out['paths'][] = ['path' => [(string) $a, (string) $b, (string) $c], 'players' => (int) $players, 'n' => (int) $visits],
                default  => null,
            };
        }
        $act = max(1, $out['active']['players']);
        $ses = max(1, $out['active']['sessions']);
        $tot = max(1, array_sum(array_column($out['rank'], 'tot')));
        foreach ($out['rank'] as &$r) {
            $r['share'] = $r['players'] / $act;
            $r['timeShare'] = $r['tot'] / $tot;
            $r['bounce'] = $r['visits'] ? $r['short'] / $r['visits'] : 0;
            $r['perPlayer'] = $r['players'] ? $r['visits'] / $r['players'] : 0;
            $r['exitRate'] = 0.0;
        }
        unset($r);
        foreach ($out['last'] as &$r) {
            $r['ofSessions'] = $r['sessions'] / $ses;
            if (isset($out['rank'][$r['screen']])) $out['rank'][$r['screen']]['exitRate'] = $r['visits'] / max(1, $out['rank'][$r['screen']]['visits']);
        }
        unset($r);
        foreach ($out['first'] as &$r) $r['ofSessions'] = $r['sessions'] / $ses;
        unset($r);
        $byPlayers = fn ($a, $b) => [$b['players'], $b['visits']] <=> [$a['players'], $a['visits']];
        uasort($out['rank'], $byPlayers);
        usort($out['first'], fn ($a, $b) => $b['sessions'] <=> $a['sessions']);
        usort($out['last'], fn ($a, $b) => $b['sessions'] <=> $a['sessions']);
        usort($out['paths'], fn ($a, $b) => $b['n'] <=> $a['n']);
        $out['rank'] = array_values($out['rank']);
        return $out;
    }

    /** Sorts ranking rows by a column (players, visits, perPlayer, med, share, change), highest first, or by screen name. */
    public static function sortRows(array $rows, string $col, string $dir = 'desc'): array
    {
        $col = in_array($col, ['screen', 'players', 'visits', 'perPlayer', 'med', 'avg', 'p90', 'share', 'timeShare', 'bounce', 'change'], true) ? $col : 'players';
        usort($rows, function ($a, $b) use ($col) {
            $x = $a[$col] ?? null;
            $y = $b[$col] ?? null;
            if ($col === 'screen') return strcmp(self::label((string) $x), self::label((string) $y));
            return [$y ?? -INF, $b['players']] <=> [$x ?? -INF, $a['players']];
        });
        if ($col === 'screen' ? $dir === 'desc' : $dir === 'asc') $rows = array_reverse($rows);
        return $rows;
    }

    /** Adds 'prev' (players last period) and 'change' (in %, null when none before) to ranking rows. */
    public static function compare(array $rank, array $prevRank): array
    {
        $p = [];
        foreach ($prevRank as $r) $p[$r['screen']] = $r['players'];
        foreach ($rank as &$r) {
            $r['prev'] = $p[$r['screen']] ?? 0;
            $r['change'] = $r['prev'] > 0 ? ($r['players'] - $r['prev']) / $r['prev'] : null;
        }
        return $rank;
    }

    /**
     * Shown-but-not-tapped pairs among a screen's events: each *_shown / *_viewed / *_seen event with the players who
     * then did another event of the same name stem (tapped, opened, …). [{shown, players, acted, actedBy, rate}].
     */
    public static function shownPairs(array $events): array
    {
        $out = [];
        foreach ($events as $name => $e) {
            if (!preg_match('/^(.*)_(shown|viewed|seen)$/', $name, $m)) continue;
            $stem = $m[1];
            $best = null;
            foreach ($events as $n2 => $e2) {
                if ($n2 === $name || !str_starts_with($n2, $stem . '_') || preg_match('/_(shown|viewed|seen)$/', $n2)) continue;
                if ($best === null || $e2['players'] > $best[1]) $best = [$n2, $e2['players']];
            }
            $out[] = ['shown' => $name, 'players' => $e['players'], 'acted' => $best[0] ?? null, 'actedBy' => $best[1] ?? 0,
                      'rate' => $e['players'] ? ($best[1] ?? 0) / $e['players'] : 0];
        }
        usort($out, fn ($a, $b) => $b['players'] <=> $a['players']);
        return $out;
    }

    // ── Data ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Database ids (user ids and their guest ids) of the accounts Admin leaves out. $withTeam: the team stays in (only
     * deleted, seeded, demo and store review accounts out), as Admin › Messages' "With the team".
     */
    public static function excludedIds(bool $withTeam = false): array
    {
        [$where, $params] = $withTeam ? ['u.deleted_at IS NULL AND ' . AdminDashboard::REAL_USER, []] : AdminSignups::where();
        $ids = [];
        foreach (["SELECT u.id, u.guest_id FROM users u WHERE NOT ({$where})",
                  "SELECT l.user_id, l.guest_id FROM user_guest_links l JOIN users u ON u.id = l.user_id WHERE NOT ({$where})"] as $sql) {
            $st = Database::pdo()->prepare($sql);
            $st->execute($params);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $g]) {
                $ids[(string) $id] = true;
                if ($g) $ids[(string) $g] = true;
            }
        }
        return array_keys($ids);
    }

    /** Real accounts created from a day before $from to $to: [id => unix created] (who can be "new"). */
    public static function created(string $from, string $to): array
    {
        [$where, $params] = AdminSignups::where();
        $st = Database::pdo()->prepare("SELECT u.id, u.created_at FROM users u WHERE {$where} AND u.created_at >= :sc_f AND u.created_at < :sc_t");
        $st->execute($params + [':sc_f' => AdminSignups::startOf(AdminSignups::shift($from, -1)), ':sc_t' => AdminSignups::startOf(AdminSignups::shift($to, 1))]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $c]) $out[(string) $id] = (int) $c;
        return $out;
    }

    /** PostHog person ids to leave out (any of their ids excluded, or marked internal), active since $fromUtc. Cached. */
    public static function excludedPersons(string $fromUtc, bool $withTeam = false): array
    {
        $key = 'admin_screens_ex_' . substr($fromUtc, 0, 10) . ($withTeam ? '_t' : '');
        return Cache::remember($key, 600, function () use ($fromUtc, $withTeam): array {
            $ids = implode(',', array_map(self::lit(...), self::excludedIds($withTeam))) ?: "''";
            $internal = $withTeam ? '' : " OR toString(person.properties.\$internal_or_test_user) = 'true'";
            [$code, $json] = AdminDashboard::posthogQuery("
                SELECT DISTINCT person_id FROM events
                 WHERE timestamp >= toDateTime('{$fromUtc}') - INTERVAL 1 DAY
                   AND (distinct_id IN ({$ids}){$internal}) LIMIT 50000", 'admin screens exclusions', 30);
            if ($code !== 200 || !isset($json['results'])) throw new RuntimeException('PostHog answered ' . $code . ' (' . AdminDashboard::posthogDiagnostic() . ')');
            return ['ids' => array_map(fn ($r) => (string) $r[0], $json['results'])];
        })['ids'] ?? [];
    }

    /** Runs a HogQL query (cached CACHE_TTL): ['rows' => [...], 'at' => unix time of the read]. */
    public static function run(string $key, string $hogql, string $name): array
    {
        $res = Cache::remember('admin_screens_' . md5($key), self::CACHE_TTL, function () use ($hogql, $name): array {
            [$code, $json, $raw] = AdminDashboard::posthogQuery($hogql, $name, 60);
            if ($code !== 200 || !isset($json['results'])) {
                error_log('[screens] ' . $code . ' ' . substr((string) $raw, 0, 300));
                return ['error' => 'PostHog answered ' . $code . ($code ? '' : ' (no answer in 60 s)') . ' (' . AdminDashboard::posthogDiagnostic() . ')'];
            }
            return ['rows' => $json['results'], 'at' => time()];
        });
        if (!$res || isset($res['error'])) {
            Cache::forget('admin_screens_' . md5($key));
            throw new RuntimeException($res['error'] ?? 'PostHog did not answer.');
        }
        return $res;
    }

    /** The page's numbers for a range and filters: shape() + 'at'. */
    public static function overview(string $from, string $to, string $who, string $plat, bool $withTeam = false): array
    {
        [$a, $b] = self::utcBounds($from, $to);
        $visits = self::visitsSql($a, $b, self::excludedPersons($a, $withTeam), self::created($from, $to));
        $t = $withTeam ? 't' : '';
        $res = self::run("page2|{$from}|{$to}|{$who}|{$plat}|{$t}", self::pageSql($visits, $who, $plat), 'admin screens');
        return self::shape($res['rows']) + ['at' => $res['at']];
    }

    /**
     * Every screen's top 3 screens before and after (by visits, with their share), and its players per day:
     * [screen => ['from' => [[screen, share]...], 'to' => [...], 'days' => [day => players]]]. '' = start / left the app.
     */
    public static function flow(string $from, string $to, string $who, string $plat, bool $withTeam = false): array
    {
        [$a, $b] = self::utcBounds($from, $to);
        $visits = self::visitsSql($a, $b, self::excludedPersons($a, $withTeam), self::created($from, $to));
        $t = $withTeam ? 't' : '';
        $res = self::run("flow|{$from}|{$to}|{$who}|{$plat}|{$t}", self::flowSql($visits, $who, $plat), 'admin screens flow');
        return self::shapeFlow($res['rows']);
    }

    /** flowSql rows => flow() (pure). */
    public static function shapeFlow(array $rows): array
    {
        $raw = [];
        foreach ($rows as [$kind, $s, $k, $n]) $raw[(string) $s][(string) $kind][(string) $k] = (int) $n;
        $out = [];
        foreach ($raw as $s => $x) {
            $one = ['from' => [], 'to' => [], 'days' => $x['day'] ?? []];
            foreach (['from', 'to'] as $kind) {
                $m = $x[$kind] ?? [];
                arsort($m);
                $sum = max(1, array_sum($m));
                foreach (array_slice($m, 0, 3, true) as $k => $n) $one[$kind][] = [(string) $k, $n / $sum];
            }
            ksort($one['days']);
            $out[$s] = $one;
        }
        return $out;
    }

    /** One screen: from / next / per day, and its events with the shown-but-not-tapped pairs. */
    public static function screen(string $screen, string $from, string $to, string $who, string $plat, bool $withTeam = false): array
    {
        [$a, $b] = self::utcBounds($from, $to);
        $ex = self::excludedPersons($a, $withTeam);
        $created = self::created($from, $to);
        $res = self::run("screen|{$screen}|{$from}|{$to}|{$who}|{$plat}|" . ($withTeam ? 't' : ''), self::screenSql(self::visitsSql($a, $b, $ex, $created), $screen, $who, $plat), 'admin screen');
        $out = ['from' => [], 'next' => [], 'days' => [], 'events' => [], 'at' => $res['at']];
        foreach ($res['rows'] as [$kind, $k, $players, $visits]) {
            if ($kind === 'day') $out['days'][(string) $k] = ['players' => (int) $players, 'visits' => (int) $visits];
            else $out[$kind][] = ['screen' => (string) $k, 'players' => (int) $players, 'visits' => (int) $visits];
        }
        foreach (['from', 'next'] as $k) usort($out[$k], fn ($x, $y) => $y['visits'] <=> $x['visits']);
        ksort($out['days']);
        $ev = self::run("actions|{$screen}|{$from}|{$to}|{$who}|{$plat}|" . ($withTeam ? 't' : ''), self::actionsSql($a, $b, $ex, $screen, $plat, $who, $created), 'admin screen actions');
        foreach ($ev['rows'] as [$name, , $players, $n]) $out['events'][(string) $name] = ['players' => (int) $players, 'n' => (int) $n];
        $out['pairs'] = self::shownPairs($out['events']);
        return $out;
    }
}
