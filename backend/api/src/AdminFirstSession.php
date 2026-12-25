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
        return Cache::remember('admin_first_session_tile_v2', 120, function (): array {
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
                // 2026-12-25: the alert reads the last WINDOW accounts, not the calendar day; 3- and 7-day averages.
                'window'    => self::windowAlert($acc, time()),
                'avg3'      => self::pooled($by, $today, 3),
                'avg7'      => self::pooled($by, $today, 7),
            ];
        }) ?? ['error' => 'First session: not available.'];
    }

    /** The menu badge (an alert sign, admin/layout.php): 1 while the last accounts' alert is red and not acknowledged. */
    public static function badge(): int
    {
        try { $a = self::alertState(); return $a['on'] && !$a['acked'] ? 1 : 0; } catch (\Throwable) { return 0; }
    }

    /** Pooled rate over the $n days ending on $today (today: posted so far; earlier days: within 24 h). */
    private static function pooled(array $by, string $today, int $n): ?float
    {
        $part = $all = 0;
        for ($i = 0; $i < $n; $i++) {
            $d = AdminSignups::shift($today, -$i);
            $t = self::tally($by[$d] ?? []);
            $part += $i === 0 ? $t['posted'] : $t['within24h'];
            $all += $t['n'];
        }
        return self::rate($part, $all);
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
                $names = self::updateNames();
                $byDay = [];
                foreach ($json['results'] ?? [] as [$upd, $os, $first, $phones]) {
                    $byDay[self::saigonDay((string) $first)][] = ['id' => (string) $upd, 'os' => (string) $os, 'phones' => (int) $phones, 'info' => $names[strtolower((string) $upd)] ?? null];
                }
                foreach ($byDay as $d => $l) {
                    $msgs = array_values(array_unique(array_filter(array_map(fn ($u) => $u['info']['message'] ?? null, $l))));
                    $label = $msgs ? 'App update: ' . implode('; ', array_slice($msgs, 0, 2)) . (count($msgs) > 2 ? ' (+' . (count($msgs) - 2) . ')' : '')
                                   : count($l) . ' app update' . (count($l) === 1 ? '' : 's') . ' (' . implode(', ', array_slice(array_map(fn ($u) => $u['os'] . ' ' . substr($u['id'], 0, 8), $l), 0, 3)) . (count($l) > 3 ? ', …' : '') . ')';
                    $detail = implode("\n", array_map(fn ($u) => $u['os'] . ($u['info'] ? ' ' . $u['info']['runtime'] : '') . ' · ' . substr($u['id'], 0, 8) . ' · ' . $u['phones'] . ' phones'
                                                    . ($u['info'] && count($msgs) > 1 ? ' · ' . $u['info']['message'] : ''), $l));
                    $commit = null;
                    foreach ($l as $u) if (!empty($u['info']['commit'])) { $commit = $u['info']['commit']; break; }
                    $marks[] = ['day' => $d, 'kind' => 'app', 'label' => $label, 'detail' => $detail, 'href' => $commit ? self::REPO_COMMIT . $commit : null];
                }
            }
        }
        foreach (self::deploys($from) as $dep) {
            $marks[] = ['day' => $dep['day'], 'kind' => 'render', 'label' => 'Render deploy: ' . ($dep['message'] ?? substr($dep['commit'], 0, 9)),
                        'detail' => 'Commit ' . substr($dep['commit'], 0, 12), 'href' => self::REPO_COMMIT . $dep['commit']];
        }
        usort($marks, fn ($a, $b) => strcmp($a['day'], $b['day']));
        return $marks;
    }

    /** Where a commit opens (the mark details). */
    public const REPO_COMMIT = 'https://github.com/jaclette/hilads/commit/';

    /**
     * The app updates' names, from data/app-updates.jsonl (one line per platform update: id, message, runtime, commit;
     * scripts/publish-update.sh appends to it at each publish, so a new name shows after the next Render deploy).
     * [lower-case update id => {message, runtime, commit}].
     */
    public static function updateNames(): array
    {
        static $out = null;
        if ($out !== null) return $out;
        $out = [];
        $f = __DIR__ . '/../data/app-updates.jsonl';
        if (!is_file($f)) return $out;
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $r = json_decode($line, true);
            if (!is_array($r) || empty($r['update_id'])) continue;
            $out[strtolower((string) $r['update_id'])] = ['message' => (string) ($r['message'] ?? ''), 'runtime' => (string) ($r['runtime'] ?? ''), 'commit' => $r['commit'] ?? null];
        }
        return $out;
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
                $msg = trim(strtok((string) ($dp['commit']['message'] ?? ''), "\n") ?: '');
                $rows[] = ['commit' => $c, 'day' => self::saigonDay($at), 'message' => $msg !== '' ? mb_substr($msg, 0, 90) : null];
            }
        }
        $seen = [];
        $out = [];
        $msgs = [];
        foreach ($rows as $r) if (!empty($r['message'])) $msgs[$r['commit']] = $r['message'];
        foreach ($rows as $r) {
            if ($r['day'] < $from || isset($seen[$r['commit']])) continue;
            $seen[$r['commit']] = true;
            $out[] = $r + ['message' => $msgs[$r['commit']] ?? null];
        }
        return $out;
    }

    // ── 2026-12-25 (owner, three fixes): the alert on the last 20 accounts, the averages, since the last update ───

    /** How many of the latest accounts old enough to judge (3 h) the alert reads. */
    public const WINDOW = 20;

    /**
     * The alert on the latest accounts: the WINDOW newest accounts at least 3 h old (from the last 7 days), their
     * 3-hour rate against the other accounts of the 7 days. 'grey' under MIN_ACCOUNTS accounts in the window or
     * nothing to compare with, 'red' under half the reference, else 'ok'. $accounts: facts() rows, any order.
     */
    public static function windowAlert(array $accounts, int $now): array
    {
        $old = array_values(array_filter($accounts, fn ($a) => $a['old3h'] && $now - $a['created'] <= 7 * 86400));
        usort($old, fn ($a, $b) => $b['created'] <=> $a['created']);
        $win = array_slice($old, 0, self::WINDOW);
        $rest = array_slice($old, self::WINDOW);
        $wp = count(array_filter($win, fn ($a) => $a['within3h']));
        $rp = count(array_filter($rest, fn ($a) => $a['within3h']));
        $rate = self::rate($wp, count($win));
        $ref = self::rate($rp, count($rest));
        $state = count($win) < self::MIN_ACCOUNTS || $ref === null || count($rest) < self::MIN_ACCOUNTS ? 'grey' : ($rate < $ref / 2 ? 'red' : 'ok');
        return ['n' => count($win), 'posted' => $wp, 'rate' => $rate, 'refN' => count($rest), 'refPosted' => $rp, 'ref' => $ref, 'state' => $state,
                'since' => $win ? (int) end($win)['created'] : null];
    }

    /** "I've seen it" hides the badge until the figures change or the next Saigon day: this is what it remembers. */
    public static function alertSignature(array $w, string $day): string
    {
        return $day . '|' . $w['posted'] . '/' . $w['n'];
    }

    /** Pooled day-one rate over the $n days ending on each day: [day => rate|null]. $rows: funnel() rows, newest first. */
    public static function trailing(array $rows, int $n): array
    {
        $asc = array_reverse($rows);
        $out = [];
        $today = AdminSignups::today();
        foreach ($asc as $i => $r) {
            $part = $all = 0;
            for ($j = max(0, $i - $n + 1); $j <= $i; $j++) {
                $x = $asc[$j];
                $part += $x['day'] === $today ? $x['posted'] : $x['within24h'];
                $all += $x['created'];
            }
            $out[$r['day']] = self::rate($part, $all);
        }
        return $out;
    }

    /** The badge's state: red (and not acknowledged), for the menu. */
    public static function alertState(): array
    {
        $t = self::tile();
        $w = $t['window'] ?? null;
        if (!$w) return ['on' => false, 'acked' => false, 'window' => null];
        $sig = self::alertSignature($w, AdminSignups::today());
        $acked = (string) (AppConfig::settings()['firstsession_alert_ack'] ?? '') === $sig;
        return ['on' => $w['state'] === 'red', 'acked' => $acked, 'window' => $w, 'signature' => $sig];
    }

    public static function acknowledge(string $by): void
    {
        $s = self::alertState();
        if (!$s['window']) return;
        Database::pdo()->prepare("
            INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES ('firstsession_alert_ack', ?, now(), ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by
        ")->execute([$s['signature'], $by]);
        AppConfig::forgetSettings();
        if (function_exists('admin_badges_changed')) admin_badges_changed();
    }

    /**
     * The latest app update that phones ran (3 phones or more): {at (unix), label}, from PostHog, cached 10 minutes.
     * The page lets the owner pick another start; this is only the default.
     */
    public static function latestUpdate(): ?array
    {
        if (!AdminDashboard::posthogConfigured()) return null;
        $r = Cache::remember('admin_first_session_latest_update', 600, function (): array {
            [$code, $json] = AdminDashboard::posthogQuery("
                SELECT toString(properties.app_update_id) AS upd, min(timestamp) AS first, uniq(person_id) AS phones, any(toString(properties.\$os)) AS os
                  FROM events WHERE timestamp >= now() - INTERVAL 7 DAY AND event = 'Application Opened'
                   AND properties.\$lib = 'posthog-react-native' AND toString(properties.app_update_id) NOT IN ('', 'embedded')
                 GROUP BY upd HAVING phones >= 3 ORDER BY first DESC LIMIT 1", 'admin first session latest update', 30);
            $row = $json['results'][0] ?? null;
            if ($code !== 200 || !$row) return [];
            return ['at' => (new DateTimeImmutable((string) $row[1]))->getTimestamp(), 'label' => $row[3] . ' ' . substr((string) $row[0], 0, 8)];
        });
        return $r ?: null;
    }

    /** One funnel row for the accounts created at or after $since (unix time). */
    public static function since(array $accounts, array $events, int $since): array
    {
        $list = array_values(array_filter($accounts, fn ($a) => $a['created'] >= $since));
        $t = self::tally($list);
        $row = ['created' => $t['n'], 'posted' => $t['posted'], 'within3h' => $t['within3h'], 'within24h' => $t['within24h'],
                'old3h' => $t['old3h'], 'old3hPosted3h' => $t['old3hPosted3h'], 'byPlatform' => self::split3h($list)];
        foreach (array_keys(self::EVENT_STEPS) as $k) {
            $row[$k] = isset($events['error']) ? null : count(array_filter($list, fn ($a) => (int) ($events[$a['id']]['s_' . $k] ?? 0) === 1));
        }
        return $row;
    }

    private static function split3h(array $list): array
    {
        $out = [];
        foreach ($list as $a) {
            $p = $a['platform'];
            $out[$p] ??= ['n' => 0, 'posted' => 0, 'old3h' => 0, 'old3hPosted3h' => 0];
            $out[$p]['n']++;
            if ($a['posted']) $out[$p]['posted']++;
            if ($a['old3h']) { $out[$p]['old3h']++; if ($a['within3h']) $out[$p]['old3hPosted3h']++; }
        }
        ksort($out);
        return $out;
    }

    /** Today hour by hour with the event steps: [hour => {created, steps..., posted, within3h}]. */
    public static function hoursFunnel(array $accounts, array $events): array
    {
        $out = self::hours($accounts);
        foreach ($out as &$h) foreach (array_keys(self::EVENT_STEPS) as $k) $h[$k] = isset($events['error']) ? null : 0;
        unset($h);
        if (isset($events['error'])) return $out;
        $today = AdminSignups::today();
        $tz = new DateTimeZone(self::TZ);
        foreach ($accounts as $a) {
            if ($a['day'] !== $today) continue;
            $hr = (int) (new DateTimeImmutable('@' . $a['created']))->setTimezone($tz)->format('G');
            foreach (array_keys(self::EVENT_STEPS) as $k) if ((int) ($events[$a['id']]['s_' . $k] ?? 0) === 1) $out[$hr][$k]++;
        }
        return $out;
    }

    // ── Launch time (owner, 2026-12-25): tapping the icon to the first screen ─────────────────────────────────────

    /** Native launch at or over this (ms) = the update wait ran out (fallbackToCacheTimeout 10 s). */
    public const LAUNCH_CAP_MS = 9500;

    /**
     * Per Saigon day and platform, and per country over the last 7 days: launches, median and slowest 10% of the time
     * to the first screen (native launch, app_launch_ms, plus our boot: Application Opened to the first $screen),
     * launches stuck at the cap, launches with no screen, and launch_abandoned (sent from 2026-12-25's update on).
     * Real players (AdminScreens' exclusions). Cached 10 minutes.
     */
    public static function launches(int $days = 14): array
    {
        if (!AdminDashboard::posthogConfigured()) return ['error' => 'PostHog is not configured.'];
        return Cache::remember('admin_first_session_launches_' . $days, 600, function () use ($days): array {
            $fromDay = AdminSignups::shift(AdminSignups::today(), -($days - 1));
            $fromUtc = gmdate('Y-m-d H:i:s', AdminSignups::startOf($fromDay));
            $ex = implode(',', array_map(fn ($id) => "'" . preg_replace('/[^A-Za-z0-9-]/', '', $id) . "'", AdminScreens::excludedPersons($fromUtc))) ?: "''";
            $base = "WITH l AS (
                SELECT person_id AS pid, event AS e, timestamp AS ts, toString(properties.\$os) AS os, toString(properties.\$geoip_country_code) AS cc,
                       toFloat(properties.app_launch_ms) AS lm,
                       leadInFrame(event) OVER w AS ne, leadInFrame(timestamp) OVER w AS nts
                  FROM events
                 WHERE timestamp >= toDateTime('{$fromUtc}') AND properties.\$lib = 'posthog-react-native' AND person_id NOT IN ({$ex})
                   AND (event = 'Application Opened' OR (event = '\$screen' AND toString(properties.\$screen_name) NOT IN ('index', '')))
                WINDOW w AS (PARTITION BY person_id ORDER BY timestamp ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING))";
            $ok = "coalesce(ne, '') = '\$screen' AND coalesce(dateDiff('millisecond', ts, nts), 999999) <= 120000";
            $agg = "toInt(count()) AS launches,
                    toFloat(quantileIf(0.5)(lm + dateDiff('millisecond', ts, nts), {$ok} AND lm IS NOT NULL)) AS med,
                    toFloat(quantileIf(0.9)(lm + dateDiff('millisecond', ts, nts), {$ok} AND lm IS NOT NULL)) AS p90,
                    toInt(countIf(lm >= " . self::LAUNCH_CAP_MS . ")) AS capped,
                    toInt(countIf(NOT ({$ok}))) AS no_screen";
            $tz = self::TZ;
            $q1 = "{$base} SELECT toString(toDate(toTimeZone(ts, '{$tz}'))) AS d, os, {$agg} FROM l WHERE e = 'Application Opened' AND os IN ('Android', 'iOS') GROUP BY d, os ORDER BY d DESC, os LIMIT 200";
            $q2 = "{$base} SELECT if(cc = '', '?', cc) AS c, {$agg} FROM l WHERE e = 'Application Opened' AND ts >= now() - INTERVAL 7 DAY GROUP BY c ORDER BY launches DESC LIMIT 15";
            $q3 = "SELECT toString(toDate(toTimeZone(timestamp, '{$tz}'))) AS d, toString(properties.\$os) AS os, toInt(count()) AS n
                     FROM events WHERE event = 'launch_abandoned' AND timestamp >= toDateTime('{$fromUtc}') AND person_id NOT IN ({$ex})
                    GROUP BY d, os LIMIT 200";
            $out = ['days' => [], 'countries' => [], 'from' => $fromDay];
            foreach ([[$q1, 'days'], [$q2, 'countries'], [$q3, 'abandoned']] as [$q, $k]) {
                [$code, $json] = AdminDashboard::posthogQuery($q, 'admin first session launches', 60);
                if ($code !== 200 || !isset($json['results'])) return ['error' => 'PostHog answered ' . $code . ' (' . AdminDashboard::posthogDiagnostic() . ')'];
                $cols = $json['columns'] ?? [];
                foreach ($json['results'] as $row) {
                    $r = array_combine($cols, $row);
                    if ($k === 'days') $out['days'][$r['d']][$r['os']] = $r;
                    elseif ($k === 'countries') $out['countries'][] = $r;
                    else $out['abandoned'][$r['d']][$r['os']] = (int) $r['n'];
                }
            }
            return $out;
        }) ?? ['error' => 'Launch times: not available.'];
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
            'Averages: ' . $p($t['avg3']) . ' over 3 days, ' . $p($t['avg7']) . ' over 7 days.',
            'Posted within 3 hours, latest ' . self::WINDOW . ' accounts: ' . ($t['window']['state'] === 'grey' ? 'too few to judge (' . $t['window']['n'] . ' accounts at least 3 h old)'
                : $p($t['window']['rate']) . ' (' . $t['window']['posted'] . '/' . $t['window']['n'] . ') vs ' . $p($t['window']['ref']) . ' for the rest of 7 days' . ($t['window']['state'] === 'red' ? ' (ALERT: under half)' : '')) . '.',
        ];
    }
}
