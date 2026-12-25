<?php

declare(strict_types=1);

/**
 * First session (owner, 2026-12-25): do new players post on day one? The one source for the Dashboard tile
 * "New players who post on day one", Admin › Growth › First session and the daily report.
 *
 * - Accounts: AdminSignups (real players only: not deleted, seeded, demo, store review, internal, a contest tester,
 *   a test_e2e sign-up, @hilads or @jaclette), by Saigon day (UTC+7).
 * - Posted: the account's first photo on a Daily challenge (daily_proofs.created_at; seeds, demos and Hilads
 *   suggestions left out; any moderation state, as posting is the player's act). "Day one" = within 24 hours.
 * - The steps between (saw the welcome, opened the challenge screen, opened the camera, took the photo) and the entry
 *   point, last screen and time spent come from PostHog (events, the page marks them); a step's column is a dash on
 *   days before its event existed.
 */
final class AdminFirstSession
{
    private const TZ = 'Asia/Ho_Chi_Minh';
    /** Under this many accounts a rate is "too few to judge". */
    public const MIN_ACCOUNTS = 10;

    /** The steps measured by events: key => [label, HogQL condition, first day the event exists]. */
    public const EVENT_STEPS = [
        'welcome'   => ['Saw the welcome', "e.event IN ('welcome_shown', 'celebration_shown')", '2026-12-17'],
        'challenge' => ['Opened the challenge screen', "e.event = '\$screen' AND e.properties.\$screen_name = 'daily/[date]'", '2026-11-17'],
        'camera'    => ['Opened the camera', "e.event = 'daily_proof_camera_opened'", '2026-12-21'],
        'photo'     => ['Took the photo', "e.event = 'daily_proof_photo_taken'", '2026-12-21'],
    ];

    // ── Pure rules (tests/AdminFirstSessionTest.php) ───────────────────────────────────────────────────────────────

    /** null when there are no accounts. */
    public static function rate(int $part, int $of): ?float
    {
        return $of > 0 ? $part / $of : null;
    }

    /**
     * The tile's state: 'grey' (under MIN_ACCOUNTS accounts at least 3 hours old today), 'red' (today's 3-hour rate
     * under half the 7-day 3-hour rate) or 'ok'.
     */
    public static function alert(int $todayEligible, int $todayPosted3h, ?float $week3h): string
    {
        if ($todayEligible < self::MIN_ACCOUNTS) return 'grey';
        if ($week3h === null) return 'ok';
        return self::rate($todayPosted3h, $todayEligible) < $week3h / 2 ? 'red' : 'ok';
    }

    /** One account's day-one facts, from its creation and first photo (unix times; null = no photo). */
    public static function facts(int $created, ?int $firstPost, int $now): array
    {
        $after = $firstPost !== null ? $firstPost - $created : null;
        return [
            'posted'    => $firstPost !== null && $firstPost <= $now,
            'within3h'  => $after !== null && $after <= 3 * 3600,
            'within24h' => $after !== null && $after <= 86400,
            'old3h'     => $now - $created >= 3 * 3600,
            'old24h'    => $now - $created >= 86400,
        ];
    }

    /** Totals over accounts (each with facts()): n, posted, within3h, within24h, old3h, old3hPosted3h, old24h, old24hPosted24h. */
    public static function tally(array $accounts): array
    {
        $t = ['n' => 0, 'posted' => 0, 'within3h' => 0, 'within24h' => 0, 'old3h' => 0, 'old3hPosted3h' => 0, 'old24h' => 0, 'old24hPosted24h' => 0];
        foreach ($accounts as $a) {
            $t['n']++;
            if ($a['posted']) $t['posted']++;
            if ($a['within3h']) $t['within3h']++;
            if ($a['within24h']) $t['within24h']++;
            if ($a['old3h']) { $t['old3h']++; if ($a['within3h']) $t['old3hPosted3h']++; }
            if ($a['old24h']) { $t['old24h']++; if ($a['within24h']) $t['old24hPosted24h']++; }
        }
        return $t;
    }

    /** Players who posted on at least $min of the 7 days ending on each day: [day => n], from [user => [days posted]]. */
    public static function regulars(array $daysByUser, array $days, int $min = 3): array
    {
        $out = [];
        foreach ($days as $d) {
            $from = AdminSignups::shift($d, -6);
            $n = 0;
            foreach ($daysByUser as $list) {
                $c = 0;
                foreach ($list as $x) if ($x >= $from && $x <= $d) $c++;
                if ($c >= $min) $n++;
            }
            $out[$d] = $n;
        }
        return $out;
    }

    // ── Data ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Real accounts created from $from to $to (Saigon days), each with its day, platform, language, ad source, first photo and facts(). */
    public static function accounts(string $from, string $to, ?int $now = null): array
    {
        $now ??= time();
        [$where, $params] = AdminSignups::where();
        $st = Database::pdo()->prepare("
            SELECT u.id, u.username, u.created_at,
                   coalesce(s.platform, u.last_seen_platform, '') AS platform,
                   coalesce(nullif(s.locale, ''), u.locale, '') AS lang,
                   coalesce(nullif(s.utm->>'utm_source', ''), CASE WHEN s.invite_code IS NOT NULL THEN 'invite' END, 'none') AS ad,
                   (SELECT extract(epoch from min(p.created_at))::bigint FROM daily_proofs p
                     WHERE p.user_id = u.id AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false) AND NOT coalesce(p.is_suggestion, false)) AS first_post
              FROM users u LEFT JOIN LATERAL (SELECT * FROM user_signups x WHERE x.user_id = u.id ORDER BY x.signed_up_at LIMIT 1) s ON true
             WHERE {$where} AND u.created_at >= :fs_from AND u.created_at < :fs_to
             ORDER BY u.created_at");
        $st->execute($params + [':fs_from' => AdminSignups::startOf($from), ':fs_to' => AdminSignups::startOf(AdminSignups::shift($to, 1))]);
        $tz = new DateTimeZone(self::TZ);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $created = (int) $r['created_at'];
            $first = $r['first_post'] !== null ? (int) $r['first_post'] : null;
            $out[(string) $r['id']] = [
                'id' => (string) $r['id'], 'username' => $r['username'], 'created' => $created, 'firstPost' => $first,
                'day' => (new DateTimeImmutable('@' . $created))->setTimezone($tz)->format('Y-m-d'),
                'platform' => strtolower((string) $r['platform']) ?: 'unknown', 'lang' => strtolower((string) $r['lang']) ?: 'unknown',
                'ad' => (string) $r['ad'],
            ] + self::facts($created, $first, $now);
        }
        return $out;
    }

    /** The tile: {week, today, yesterday, today3h: {eligible, posted, rate}, week3h, state}. Cached 2 minutes. */
    public static function tile(): array
    {
        return Cache::remember('admin_first_session_tile', 120, function (): array {
            $today = AdminSignups::today();
            $acc = self::accounts(AdminSignups::shift($today, -7), $today);
            $by = [];
            foreach ($acc as $a) $by[$a['day']][] = $a;
            $week = self::tally(array_merge(...array_map(fn ($d) => $by[$d] ?? [], array_map(fn ($i) => AdminSignups::shift($today, -$i), range(1, 7)))));
            $t = self::tally($by[$today] ?? []);
            $y = self::tally($by[AdminSignups::shift($today, -1)] ?? []);
            $week3h = self::rate($week['old3hPosted3h'], $week['old3h']);
            return [
                'week'      => ['n' => $week['old24h'], 'posted' => $week['old24hPosted24h'], 'rate' => self::rate($week['old24hPosted24h'], $week['old24h'])],
                'today'     => ['n' => $t['n'], 'posted' => $t['posted'], 'rate' => self::rate($t['posted'], $t['n'])],
                'yesterday' => ['n' => $y['n'], 'posted' => $y['within24h'], 'rate' => self::rate($y['within24h'], $y['n']), 'open' => $y['old24h'] < $y['n']],
                'today3h'   => ['eligible' => $t['old3h'], 'posted' => $t['old3hPosted3h'], 'rate' => self::rate($t['old3hPosted3h'], $t['old3h'])],
                'week3h'    => $week3h,
                'state'     => self::alert($t['old3h'], $t['old3hPosted3h'], $week3h),
            ];
        }) ?? ['error' => 'First session: not available.'];
    }

    /** The menu badge: 1 while the tile is red. */
    public static function badge(): int
    {
        try { return (self::tile()['state'] ?? '') === 'red' ? 1 : 0; } catch (\Throwable) { return 0; }
    }

    /**
     * PostHog, per account: which event steps happened in its first 24 hours, the entry point (auth_signup's screen),
     * the last screen and the time spent on its sign-up day. [user id => {...}], or ['error' => ...].
     */
    public static function events(array $accounts): array
    {
        if (!$accounts) return [];
        if (!AdminDashboard::posthogConfigured()) return ['error' => 'PostHog is not configured (POSTHOG_PERSONAL_API_KEY, POSTHOG_PROJECT_ID).'];
        $ids = implode(',', array_map(fn ($id) => "'" . preg_replace('/[^A-Za-z0-9_-]/', '', $id) . "'", array_keys($accounts)));
        $from = gmdate('Y-m-d H:i:s', min(array_column($accounts, 'created')) - 3600);
        $steps = '';
        foreach (self::EVENT_STEPS as $k => [, $cond]) $steps .= "maxIf(1, ({$cond}) AND e.timestamp <= m.created + INTERVAL 1 DAY) AS s_{$k}, ";
        $created = implode(' ', array_map(fn ($a) => "WHEN '" . preg_replace('/[^A-Za-z0-9_-]/', '', $a['id']) . "' THEN toDateTime(" . (int) $a['created'] . ")", $accounts));
        $hogql = "
            SELECT m.uid AS uid, {$steps}
                   argMinIf(toString(e.properties.\$screen_name), e.timestamp, e.event = 'auth_signup') AS entry,
                   argMaxIf(toString(e.properties.\$screen_name), e.timestamp, e.event = '\$screen') AS last_screen,
                   dateDiff('second', minIf(e.timestamp, e.timestamp >= m.created), maxIf(e.timestamp, e.timestamp <= m.created + INTERVAL 1 DAY)) AS secs
              FROM events e
              JOIN (SELECT distinct_id AS uid, person_id AS pid, CASE distinct_id {$created} ELSE now() END AS created
                      FROM person_distinct_ids WHERE distinct_id IN ({$ids})) AS m ON m.pid = e.person_id
             WHERE e.timestamp >= toDateTime('{$from}') AND e.properties.\$lib = 'posthog-react-native'
             GROUP BY uid LIMIT 5000";
        [$code, $json] = AdminDashboard::posthogQuery($hogql, 'admin first session', 40);
        if ($code !== 200 || !isset($json['results'])) return ['error' => 'PostHog answered ' . $code . ' (' . AdminDashboard::posthogDiagnostic() . ')'];
        $cols = $json['columns'] ?? [];
        $out = [];
        foreach ($json['results'] as $row) {
            $r = array_combine($cols, $row);
            $out[(string) $r['uid']] = $r;
        }
        return $out;
    }

    /** One line per sign-up day ($days, newest first) with the step counts; event steps null on days before the event. */
    public static function funnel(array $accounts, array $events, int $days): array
    {
        $today = AdminSignups::today();
        $by = [];
        foreach ($accounts as $a) $by[$a['day']][] = $a;
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = AdminSignups::shift($today, -$i);
            $list = $by[$d] ?? [];
            $t = self::tally($list);
            $row = ['day' => $d, 'created' => $t['n'], 'posted' => $t['posted'], 'within3h' => $t['within3h'], 'within24h' => $t['within24h'],
                    'open24h' => $t['old24h'] < $t['n']];
            foreach (self::EVENT_STEPS as $k => [, , $since]) {
                $row[$k] = ($d < $since || isset($events['error'])) ? null
                    : count(array_filter($list, fn ($a) => (int) ($events[$a['id']]['s_' . $k] ?? 0) === 1));
            }
            $out[] = $row;
        }
        return $out;
    }

    /** The 7-day rate (posted within 24 h, accounts at least 24 h old) split by one field: [value => {n, posted, rate}]. */
    public static function split(array $accounts, callable $key): array
    {
        $out = [];
        foreach ($accounts as $a) {
            if (!$a['old24h']) continue;
            $k = (string) $key($a);
            $out[$k] ??= ['n' => 0, 'posted' => 0];
            $out[$k]['n']++;
            if ($a['within24h']) $out[$k]['posted']++;
        }
        foreach ($out as &$v) $v['rate'] = self::rate($v['posted'], $v['n']);
        unset($v);
        uasort($out, fn ($x, $y) => $y['n'] <=> $x['n']);
        return $out;
    }

    /** Today hour by hour (Saigon): [hour => {created, posted (by now), within3h}]. */
    public static function hours(array $accounts): array
    {
        $today = AdminSignups::today();
        $tz = new DateTimeZone(self::TZ);
        $out = array_fill(0, 24, ['created' => 0, 'posted' => 0, 'within3h' => 0]);
        foreach ($accounts as $a) {
            if ($a['day'] !== $today) continue;
            $h = (int) (new DateTimeImmutable('@' . $a['created']))->setTimezone($tz)->format('G');
            $out[$h]['created']++;
            if ($a['posted']) $out[$h]['posted']++;
            if ($a['within3h']) $out[$h]['within3h']++;
        }
        return $out;
    }

    /** Players (real, as the accounts) who posted on at least 3 of the 7 days ending on each of the last $days days. */
    public static function regularsByDay(int $days): array
    {
        $today = AdminSignups::today();
        $from = AdminSignups::shift($today, -($days + 6));
        [$where, $params] = AdminSignups::where();
        $st = Database::pdo()->prepare("
            SELECT p.user_id, string_agg(DISTINCT c.challenge_date::text, ',') AS days
              FROM daily_proofs p JOIN daily_challenges c ON c.id = p.challenge_id JOIN users u ON u.id = p.user_id
             WHERE c.challenge_date BETWEEN :rg_from::date AND :rg_to::date AND {$where}
               AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false) AND NOT coalesce(p.is_suggestion, false)
             GROUP BY p.user_id");
        $st->execute($params + [':rg_from' => $from, ':rg_to' => $today]);
        $byUser = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byUser[$r['user_id']] = explode(',', (string) $r['days']);
        $list = [];
        for ($i = $days - 1; $i >= 0; $i--) $list[] = AdminSignups::shift($today, -$i);
        return self::regulars($byUser, $list);
    }

    /** The contest counter with the running season's rules, had it started on 2026-12-17 (ContestCounter::projection). */
    public static function contest(): array
    {
        $season = class_exists('Contest') ? Contest::visibleFor(null) : null;
        if (!$season) return ['error' => 'No running season.'];
        $p = ContestCounter::projection($season, '2026-12-17');
        return ['season' => $season['name'] ?? ('Season ' . $season['id']), 'counted' => $p['counted'], 'short' => $p['short'],
                'threshold' => $p['threshold'], 'goal' => $p['goal'], 'excluded' => array_sum($p['excluded'])];
    }

    /**
     * Marks for the 30-day chart: app updates (each update id's first day in PostHog, phones that ran it) and Render
     * deploys (recorded by the API from RENDER_GIT_COMMIT, or Render's API when RENDER_API_KEY and RENDER_SERVICE_ID are set).
     */
    public static function marks(string $from): array
    {
        $marks = [];
        if (AdminDashboard::posthogConfigured()) {
            [$code, $json] = AdminDashboard::posthogQuery("
                SELECT toString(properties.app_update_id) AS upd, toString(properties.\$os) AS os, min(timestamp) AS first, uniq(person_id) AS phones
                  FROM events WHERE timestamp >= toDateTime('{$from} 00:00:00') - INTERVAL 1 DAY AND event = 'Application Opened'
                   AND properties.\$lib = 'posthog-react-native' AND properties.app_update_id IS NOT NULL AND toString(properties.app_update_id) <> 'embedded'
                 GROUP BY upd, os HAVING phones >= 3 AND first >= toDateTime('{$from} 00:00:00') ORDER BY first LIMIT 300", 'admin first session marks', 30);
            if ($code === 200) {
                $byDay = [];
                foreach ($json['results'] ?? [] as [$upd, $os, $first, $phones]) {
                    $d = self::saigonDay((string) $first);
                    $byDay[$d][] = $os . ' ' . substr((string) $upd, 0, 8);
                }
                foreach ($byDay as $d => $l) $marks[] = ['day' => $d, 'kind' => 'app', 'label' => count($l) . ' app update' . (count($l) === 1 ? '' : 's') . ' (' . implode(', ', array_slice($l, 0, 3)) . (count($l) > 3 ? ', …' : '') . ')'];
            }
        }
        foreach (self::deploys($from) as $dep) $marks[] = ['day' => $dep['day'], 'kind' => 'render', 'label' => 'Render deploy ' . substr($dep['commit'], 0, 9)];
        usort($marks, fn ($a, $b) => strcmp($a['day'], $b['day']));
        return $marks;
    }

    /** Render deploys since $from: [{day, commit}]. Records the running one first. */
    public static function deploys(string $from): array
    {
        $pdo = Database::pdo();
        $commit = (string) getenv('RENDER_GIT_COMMIT');
        try {
            if ($commit !== '') $pdo->prepare("INSERT INTO render_deploys (git_commit) VALUES (?) ON CONFLICT DO NOTHING")->execute([$commit]);
            $st = $pdo->prepare("SELECT git_commit, first_seen FROM render_deploys WHERE first_seen >= ?::date - interval '1 day' ORDER BY first_seen");
            $st->execute([$from]);
            $rows = array_map(fn ($r) => ['commit' => $r['git_commit'], 'day' => self::saigonDay((string) $r['first_seen'])], $st->fetchAll(PDO::FETCH_ASSOC));
        } catch (\Throwable) {
            $rows = [];   // before migrate
        }
        $key = (string) getenv('RENDER_API_KEY');
        $svc = (string) getenv('RENDER_SERVICE_ID');
        if ($key !== '' && $svc !== '') {
            $ch = curl_init('https://api.render.com/v1/services/' . rawurlencode($svc) . '/deploys?limit=60');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json']]);
            $raw = curl_exec($ch);
            curl_close($ch);
            foreach ((array) json_decode((string) $raw, true) as $item) {
                $dp = $item['deploy'] ?? $item;
                if (($dp['status'] ?? '') !== 'live' && ($dp['status'] ?? '') !== 'deactivated') continue;
                $at = (string) ($dp['finishedAt'] ?? $dp['createdAt'] ?? '');
                $c = (string) ($dp['commit']['id'] ?? '');
                if ($at === '' || $c === '') continue;
                $rows[] = ['commit' => $c, 'day' => self::saigonDay($at)];
            }
        }
        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            if ($r['day'] < $from || isset($seen[$r['commit']])) continue;
            $seen[$r['commit']] = true;
            $out[] = $r;
        }
        return $out;
    }

    private static function saigonDay(string $ts): string
    {
        return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone(self::TZ))->format('Y-m-d');
    }

    /** The daily report's lines (the same numbers as the tile). */
    public static function reportLines(): array
    {
        $t = self::tile();
        if (isset($t['error'])) return [$t['error']];
        $p = fn (?float $r) => $r === null ? '–' : round($r * 100) . '%';
        return [
            'New players who post on day one: ' . $p($t['week']['rate']) . ' over 7 days (' . $t['week']['posted'] . '/' . $t['week']['n'] . '), '
                . $p($t['today']['rate']) . ' today so far (' . $t['today']['posted'] . '/' . $t['today']['n'] . '), '
                . $p($t['yesterday']['rate']) . ' yesterday (' . $t['yesterday']['posted'] . '/' . $t['yesterday']['n'] . ($t['yesterday']['open'] ? ', some still within 24 h' : '') . ').',
            'Posted within 3 hours: ' . ($t['state'] === 'grey' ? 'too few to judge (' . $t['today3h']['eligible'] . ' accounts at least 3 h old today)'
                : $p($t['today3h']['rate']) . ' today (' . $t['today3h']['posted'] . '/' . $t['today3h']['eligible'] . ') vs ' . $p($t['week3h']) . ' over 7 days' . ($t['state'] === 'red' ? ' (RED: under half)' : '')) . '.',
        ];
    }
}
