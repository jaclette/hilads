<?php

declare(strict_types=1);

/**
 * Admin › Growth › Screens, time in the app (owner, 2026-12-26). PostHog app events of real players (AdminScreens'
 * exclusions, the team in or out), read with HogQL and cached a few minutes; every figure is computed here from one
 * row per session, so the splits, the charts and the tiles agree.
 *
 * - A session = one stretch in the app (sessionsSql): from the app opened or brought back to the app sent to the
 *   background, or to 30 minutes without an event. Its length = its first to its last event; when the app never sent
 *   "backgrounded" (killed, crashed, phone locked on some phones) the time on the last screen is unknown, so every length
 *   is a low estimate. A session counts on
 *   the Saigon day it started.
 * - A player = a PostHog person (guests by device until they sign in). Account = the session's latest id is a real
 *   account; new account = in its first 7 days at the start of the session.
 * - Posted that day = an account with a Daily photo that Saigon day (accounts only, both sides).
 * - Local hour: the phone's time zone ($timezone), else Saigon.
 * - Active over 7 / 30 days: players with any app event (web: a web app screen) in the 7 / 30 Saigon days ending that day.
 * - First session of a new account: its first session once signed in (the first event under its account id).
 */
final class AdminScreenTime
{
    public const BUCKETS = ['under 10 s' => 10, '10–30 s' => 30, '30 s–2 min' => 120, '2–5 min' => 300, '5–15 min' => 900, 'over 15 min' => PHP_INT_MAX];
    /** Not the player's doing (daily_proof_backgrounded: sent as the app leaves the screen). "Application Opened / Backgrounded" stay: they mark a session's start and end. */
    private const SYSTEM = ['$identify', '$set', '$create_alias', '$groupidentify', '$feature_flag_called', '$exception', 'Application Installed',
                            'Application Updated', 'daily_proof_backgrounded'];

    private static function lit(string $s): string
    {
        return "'" . preg_replace('/[^A-Za-z0-9_\-\[\]\/.$ ]/', '', $s) . "'";
    }

    private static function ex(array $persons): string
    {
        // PostHog refuses '' against person_id (a UUID): the nil UUID stands for "nobody".
        return $persons ? implode(',', array_map(self::lit(...), $persons)) : "'00000000-0000-0000-0000-000000000000'";
    }

    private static function sys(): string
    {
        return implode(',', array_map(fn ($e) => "'" . str_replace("'", '', $e) . "'", self::SYSTEM));
    }

    /** App use: any app event, or a screen of the web app (not the web pages around it: /join, /challenge…). */
    private const APP = "(properties.\$lib = 'posthog-react-native' OR (properties.\$lib = 'web' AND event = '\$screen'))";

    private const PLAT = "multiIf(properties.\$lib = 'web', 'web', toString(properties.\$os) = 'Android', 'android', toString(properties.\$os) = 'iOS', 'ios', 'other')";

    // ── HogQL (pure) ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One row per session started in [$fromUtc, $toUtc): pid, sid (pid:n), did (latest id), t0, t1 (unix), screens, plat,
     * country, tz, lastScreen, seen (the screens shown, once each). A session = one stretch in the app: it starts with the player's first event, after "Application
     * Backgrounded", or after 30 minutes without an event, and ends at its last event (the backgrounded one included).
     * PostHog's own $session_id is not used: it lives on through short trips out of the app (one id over 5 hours of
     * comings and goings, 2026-12-26), so its first-to-last time counts the time away.
     */
    public static function sessionsSql(string $fromUtc, string $toUtc, array $exPersons): string
    {
        $ex = self::ex($exPersons);
        $plat = self::PLAT;
        return "
          SELECT pid, concat(toString(pid), ':', toString(n)) AS sid, argMax(did, ts) AS did, toInt(toUnixTimestamp(min(ts))) AS t0,
                 toInt(toUnixTimestamp(max(ts))) AS t1, toInt(countIf(ev = '\$screen')) AS screens, argMax(plat, ts) AS plat,
                 argMax(cc, ts) AS cc, argMax(tz, ts) AS tz, argMaxIf(sn, ts, ev = '\$screen') AS lastScreen,
                 groupUniqArrayIf(sn, ev = '\$screen') AS seen
            FROM (
              SELECT pid, did, ts, ev, plat, cc, tz, sn,
                     sum(st) OVER (PARTITION BY pid ORDER BY ts ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS n
                FROM (
                  SELECT pid, did, ts, ev, plat, cc, tz, sn,
                         if(pev = '' OR pev = 'Application Backgrounded' OR dateDiff('second', pts, ts) > 1800, 1, 0) AS st
                    FROM (
                      SELECT person_id AS pid, distinct_id AS did, timestamp AS ts, event AS ev, {$plat} AS plat,
                             toString(properties.\$geoip_country_code) AS cc, toString(properties.\$timezone) AS tz,
                             toString(properties.\$screen_name) AS sn, lagInFrame(event, 1, '') OVER w AS pev, lagInFrame(timestamp, 1) OVER w AS pts
                        FROM events
                       WHERE timestamp >= toDateTime('{$fromUtc}') - INTERVAL 2 HOUR AND timestamp < toDateTime('{$toUtc}') + INTERVAL 3 HOUR
                         AND properties.\$lib IN ('posthog-react-native', 'web') AND event NOT IN (" . self::sys() . ")
                         AND person_id NOT IN ({$ex})
                      WINDOW w AS (PARTITION BY person_id ORDER BY timestamp ROWS BETWEEN 1 PRECEDING AND CURRENT ROW)
                    )
                )
            )
           GROUP BY pid, n
          HAVING (plat <> 'web' OR screens > 0) AND t0 >= toUnixTimestamp(toDateTime('{$fromUtc}')) AND t0 < toUnixTimestamp(toDateTime('{$toUtc}'))
           LIMIT 100000";
    }

    /** Per Saigon day of [$from, $to]: players active that day, over the 7 and the 30 days ending that day. */
    public static function activeSql(string $from, string $to, string $fromUtc30, string $toUtc, array $exPersons): string
    {
        $ex = self::ex($exPersons);
        $tz = AdminScreens::TZ;
        $f = self::lit($from);
        $t = self::lit($to);
        return "
          SELECT toString(addDays(day, k)) AS dd, toInt(uniqIf(pid, k = 0)) AS d1, toInt(uniqIf(pid, k < 7)) AS d7, toInt(uniq(pid)) AS d30
            FROM (
              SELECT DISTINCT person_id AS pid, toDate(toTimeZone(timestamp, '{$tz}')) AS day
                FROM events
               WHERE timestamp >= toDateTime('{$fromUtc30}') AND timestamp < toDateTime('{$toUtc}') AND " . self::APP . "
                 AND event NOT IN (" . self::sys() . ") AND person_id NOT IN ({$ex})
            )
           ARRAY JOIN range(30) AS k
           WHERE toString(addDays(day, k)) >= {$f} AND toString(addDays(day, k)) <= {$t}
           GROUP BY dd ORDER BY dd LIMIT 1000";
    }

    /** The Saigon days these players were active from $fromUtc on: pid, day. */
    public static function daysSql(string $fromUtc, string $nowUtc, array $pids): string
    {
        $in = self::ex(array_values($pids));
        $tz = AdminScreens::TZ;
        return "
          SELECT toString(person_id) AS pid, toString(toDate(toTimeZone(timestamp, '{$tz}'))) AS day
            FROM events
           WHERE person_id IN ({$in}) AND timestamp >= toDateTime('{$fromUtc}') AND timestamp < toDateTime('{$nowUtc}') AND " . self::APP . "
             AND event NOT IN (" . self::sys() . ")
           GROUP BY pid, day LIMIT 50000";
    }

    // ── Figures (pure: tests/AdminScreenTimeTest.php) ────────────────────────────────────────────────────────────

    /** The value at quantile $q of sorted numbers (nearest rank), null when empty. */
    public static function q(array $sorted, float $q): ?float
    {
        $n = count($sorted);
        if ($n === 0) return null;
        return (float) $sorted[max(0, min($n - 1, (int) ceil($q * $n) - 1))];
    }

    /** avg / median / p90 / max of numbers, nulls when empty. */
    public static function dist(array $xs): array
    {
        sort($xs);
        $n = count($xs);
        return ['n' => $n, 'avg' => $n ? array_sum($xs) / $n : null, 'med' => self::q($xs, 0.5), 'p90' => self::q($xs, 0.9), 'max' => $n ? (float) end($xs) : null];
    }

    public static function day(int $unix): string
    {
        return (new DateTimeImmutable('@' . $unix))->setTimezone(new DateTimeZone(AdminScreens::TZ))->format('Y-m-d');
    }

    /**
     * Everything the block shows, from the session rows. $accounts: [user id => unix created] (real accounts);
     * $posted: ['user id|Y-m-d' => true]. Returns tiles per segment, the spread, per-day series, the local hours.
     */
    public static function compute(array $rows, array $accounts, array $posted, string $from, string $to): array
    {
        $sessions = [];
        $tzs = [];
        foreach ($rows as $row) {
            [$pid, $sid, $did, $t0, $t1, $screens, $plat, $cc, $tz] = $row;
            $t0 = (int) $t0;
            $d = self::day($t0);
            $did = (string) $did;
            $acct = isset($accounts[$did]);
            $h = null;
            try {
                $zone = $tzs[$tz] ??= ($tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true) ? new DateTimeZone($tz) : new DateTimeZone(AdminScreens::TZ));
                $h = (int) (new DateTimeImmutable('@' . $t0))->setTimezone($zone)->format('G');
            } catch (\Throwable) {}
            $sessions[] = ['pid' => (string) $pid, 'd' => $d, 'len' => max(0, (int) $t1 - $t0), 'screens' => (int) $screens, 'plat' => (string) $plat,
                           'cc' => strtoupper((string) $cc), 'acct' => $acct, 'new' => $acct && $t0 < $accounts[$did] + 7 * 86400,
                           'posted' => $acct && isset($posted[$did . '|' . $d]), 'h' => $h];
        }
        $countries = [];
        foreach ($sessions as $s) if ($s['cc'] !== '') $countries[$s['cc']][$s['pid']] = true;
        uasort($countries, fn ($a, $b) => count($b) <=> count($a));
        $top = array_slice(array_keys($countries), 0, 10);

        $segs = [
            'all' => ['All players', fn ($s) => true],
            'acct' => ['Accounts', fn ($s) => $s['acct']],
            'guest' => ['Guests', fn ($s) => !$s['acct']],
            'new' => ['New accounts (first 7 days)', fn ($s) => $s['new']],
            'old' => ['Older accounts', fn ($s) => $s['acct'] && !$s['new']],
            'android' => ['Android', fn ($s) => $s['plat'] === 'android'],
            'ios' => ['iPhone', fn ($s) => $s['plat'] === 'ios'],
            'posted' => ['Accounts who posted that day', fn ($s) => $s['posted']],
            'notposted' => ["Accounts who didn't post that day", fn ($s) => $s['acct'] && !$s['posted']],
        ];
        foreach ($top as $cc) $segs['cc_' . $cc] = [$cc, fn ($s) => $s['cc'] === $cc];
        $out = ['segments' => [], 'countries' => $top];
        foreach ($segs as $k => [$label, $keep]) {
            $mine = array_values(array_filter($sessions, $keep));
            $out['segments'][$k] = ['label' => $label] + self::segment($mine);
        }

        // The spread of session lengths, all players and per side.
        foreach (['all' => fn ($s) => true, 'acct' => fn ($s) => $s['acct'], 'guest' => fn ($s) => !$s['acct']] as $k => $keep) {
            $b = array_fill_keys(array_keys(self::BUCKETS), 0);
            $n = 0;
            foreach ($sessions as $s) {
                if (!$keep($s)) continue;
                $n++;
                foreach (self::BUCKETS as $label => $max) if ($s['len'] < $max) { $b[$label]++; break; }
            }
            $out['spread'][$k] = ['n' => $n, 'shares' => array_map(fn ($x) => $n ? $x / $n : 0, $b)];
        }

        // Per day.
        $days = [];
        for ($d = $from; $d <= $to; $d = AdminSignups::shift($d, 1)) $days[] = $d;
        $byDay = array_fill_keys($days, []);
        foreach ($sessions as $s) if (isset($byDay[$s['d']])) $byDay[$s['d']][] = $s;
        $series = ['medLen' => [], 'avgLen' => [], 'medPlayer' => [], 'avgPlayer' => [], 'perPlayer' => [], 'total' => [], 'players' => []];
        foreach ($byDay as $d => $ss) {
            $seg = self::segment($ss);
            $series['medLen'][$d] = $seg['session']['med'] ?? 0;
            $series['avgLen'][$d] = $seg['session']['avg'] ?? 0;
            $series['medPlayer'][$d] = $seg['playerDay']['med'] ?? 0;
            $series['avgPlayer'][$d] = $seg['playerDay']['avg'] ?? 0;
            $series['perPlayer'][$d] = $seg['perPlayerDay'];
            $series['total'][$d] = $seg['total'];
            $series['players'][$d] = $seg['players'];
        }
        $out['days'] = $days;
        $out['series'] = $series;
        $hours = array_fill(0, 24, 0);
        foreach ($sessions as $s) if ($s['h'] !== null) $hours[$s['h']]++;
        $out['hours'] = $hours;
        $out['n'] = count($sessions);
        return $out;
    }

    /** One group of sessions: per session, per player and day, sessions per player and day, players, total time. */
    private static function segment(array $sessions): array
    {
        $pd = [];
        $players = [];
        foreach ($sessions as $s) {
            $k = $s['pid'] . '|' . $s['d'];
            $pd[$k] = ($pd[$k] ?? 0) + $s['len'];
            $players[$s['pid']] = true;
        }
        $n = count($sessions);
        return ['sessions' => $n, 'players' => count($players), 'playerDays' => count($pd),
                'session' => self::dist(array_column($sessions, 'len')), 'playerDay' => self::dist(array_values($pd)),
                'perPlayerDay' => $pd ? $n / count($pd) : 0, 'total' => array_sum(array_column($sessions, 'len'))];
    }

    /**
     * New accounts' first session (their first session whose latest id is the account: the one they signed up in, or
     * the first after) and whether they came back the next Saigon day / within 7 days, by the screens seen in it.
     * $rows: sessionsSql rows; $new: [account id => true]; $active: [pid => [day => true]]; $today: Saigon today.
     */
    public static function computeFirst(array $rows, array $new, array $active, string $today): array
    {
        $first = [];
        foreach ($rows as $r) {
            $did = (string) $r[2];
            if (!isset($new[$did])) continue;
            if (!isset($first[$did]) || (int) $r[3] < (int) $first[$did][3]) $first[$did] = $r;
        }
        $lens = $counts = $ends = $byScreen = [];
        $next = ['n' => 0, 'back' => 0];
        $week = ['n' => 0, 'back' => 0];
        foreach ($first as $r) {
            $pid = (string) $r[0];
            $lens[] = max(0, (int) $r[4] - (int) $r[3]);
            $counts[] = (int) $r[5];
            $end = (string) ($r[9] ?? '') ?: '(no screen change)';
            $ends[$end] = ($ends[$end] ?? 0) + 1;
            $d0 = self::day((int) $r[3]);
            $d1 = AdminSignups::shift($d0, 1);
            $hasNext = $d1 < $today;                              // the whole next day is over
            $hasWeek = AdminSignups::shift($d0, 7) < $today;
            $back1 = isset($active[$pid][$d1]);
            $back7 = false;
            for ($i = 1; $i <= 7; $i++) if (isset($active[$pid][AdminSignups::shift($d0, $i)])) { $back7 = true; break; }
            if ($hasNext) { $next['n']++; $next['back'] += (int) $back1; }
            if ($hasWeek) { $week['n']++; $week['back'] += (int) $back7; }
            $seen = is_array($r[10] ?? null) ? $r[10] : [];
            foreach (array_unique(array_filter(array_map('strval', $seen), fn ($x) => $x !== '' && $x !== 'index')) as $sc) {
                $byScreen[$sc] ??= ['n' => 0, 'n1' => 0, 'b1' => 0, 'n7' => 0, 'b7' => 0];
                $byScreen[$sc]['n']++;
                if ($hasNext) { $byScreen[$sc]['n1']++; $byScreen[$sc]['b1'] += (int) $back1; }
                if ($hasWeek) { $byScreen[$sc]['n7']++; $byScreen[$sc]['b7'] += (int) $back7; }
            }
        }
        arsort($ends);
        uasort($byScreen, fn ($a, $b) => $b['n'] <=> $a['n']);
        return ['n' => count($first), 'len' => self::dist($lens), 'screens' => self::dist($counts), 'ends' => $ends,
                'next' => $next, 'week' => $week, 'byScreen' => $byScreen, 'pids' => array_values(array_unique(array_map(fn ($r) => (string) $r[0], $first)))];
    }

    // ── Data ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Real accounts: [id => unix created], the team in or out. */
    private static function accounts(bool $withTeam): array
    {
        [$where, $params] = $withTeam ? ['u.deleted_at IS NULL AND ' . AdminDashboard::REAL_USER, []] : AdminSignups::where();
        $st = Database::pdo()->prepare("SELECT u.id, u.created_at FROM users u WHERE {$where}");
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $c]) $out[(string) $id] = (int) $c;
        return $out;
    }

    /** ['user id|Saigon day' => true] for the accounts with a Daily photo that day. */
    private static function posted(string $from, string $to): array
    {
        [$a, $b] = AdminScreens::utcBounds($from, $to);
        $tz = AdminScreens::TZ;
        $st = Database::pdo()->prepare("SELECT DISTINCT user_id, (created_at AT TIME ZONE '{$tz}')::date::text FROM daily_proofs
                                         WHERE created_at >= ?::timestamptz AND created_at < ?::timestamptz AND NOT is_suggestion AND NOT is_demo AND NOT is_seed");
        $st->execute([$a . '+00', $b . '+00']);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$u, $d]) $out[$u . '|' . $d] = true;
        return $out;
    }

    /** The whole block for a range: compute() + active over 1 / 7 / 30 days + 'at'. */
    public static function overview(string $from, string $to, bool $withTeam): array
    {
        [$a, $b] = AdminScreens::utcBounds($from, $to);
        $t = $withTeam ? 't' : '';
        $ex = AdminScreens::excludedPersons($a, $withTeam);
        $res = AdminScreens::run("time|{$from}|{$to}|{$t}", self::sessionsSql($a, $b, $ex), 'admin screens time');
        $out = self::compute($res['rows'], self::accounts($withTeam), self::posted($from, $to), $from, $to);
        [$a30] = AdminScreens::utcBounds(AdminSignups::shift($from, -29), $to);
        $act = AdminScreens::run("active|{$from}|{$to}|{$t}", self::activeSql($from, $to, $a30, $b, AdminScreens::excludedPersons($a30, $withTeam)), 'admin screens active');
        $out['active'] = [];
        foreach ($act['rows'] as [$d, $d1, $d7, $d30]) $out['active'][(string) $d] = ['d1' => (int) $d1, 'd7' => (int) $d7, 'd30' => (int) $d30];
        $out['truncated'] = count($res['rows']) >= 100000;
        return $out + ['at' => $res['at']];
    }

    /** New accounts of the range: their first session and coming back (computeFirst). */
    public static function firstSessions(string $from, string $to, bool $withTeam): array
    {
        [$a, $b] = AdminScreens::utcBounds($from, $to);
        $t = $withTeam ? 't' : '';
        $lo = AdminSignups::startOf($from);
        $hi = AdminSignups::startOf(AdminSignups::shift($to, 1));
        $new = array_fill_keys(array_keys(array_filter(self::accounts($withTeam), fn ($c) => $c >= $lo && $c < $hi)), true);
        $rows = AdminScreens::run("time|{$from}|{$to}|{$t}", self::sessionsSql($a, $b, AdminScreens::excludedPersons($a, $withTeam)), 'admin screens time')['rows'];
        $out = self::computeFirst($rows, $new, [], AdminSignups::today());
        if ($out['pids'] === []) return $out;
        $now = gmdate('Y-m-d H:i:s', time());
        $d = AdminScreens::run("firstd|{$from}|{$to}|{$t}", self::daysSql($a, $now, $out['pids']), 'admin screens first days');
        $active = [];
        foreach ($d['rows'] as [$pid, $day]) $active[(string) $pid][(string) $day] = true;
        return self::computeFirst($rows, $new, $active, AdminSignups::today());
    }
}
