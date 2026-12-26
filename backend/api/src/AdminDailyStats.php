<?php

declare(strict_types=1);

/**
 * Admin › Daily challenges › Stats (owner, 2026-12-26): how each challenge did, to decide what to run next.
 *
 * - A challenge's day = its live window, from its drop (DailyClock, 02:00 UTC) to the next one.
 * - From the database (real accounts; without the team: AdminSignups::where's people out too): photos = approved Daily
 *   photos (no seed, demo or Hilads suggestion), players, cities, countries, likes (vote_count), comments
 *   (comment_count), comparison answers, removed by moderation, marked off-topic (Admin › Photos), first photos of new
 *   accounts (the player's first Daily photo ever, the account at most 7 days old), the push of the day (morning push
 *   rows sent, daily_push_log).
 * - From PostHog app events (AdminScreens' exclusions): active = players with an app event in the window; opened =
 *   saw the challenge (daily_challenge_viewed) or went further; photo screen = daily_proof_started or posted; posted =
 *   daily_proof_posted (not an edit); push opened = daily_notification_opened of the morning push, then posted; shares
 *   = share_completed of a photo or the day in the window (the event carries no photo, so per photo = per day ÷ photos).
 *   Each step counts a player once, the funnel steps nest.
 * - Participation = posted ÷ active (both from PostHog, the same people).
 * - Tags (daily_challenge_tags): the kind of ask and the setting, set by hand.
 */
final class AdminDailyStats
{
    public const ASKS     = ['outside' => 'Find outside', 'home' => 'At home', 'food' => 'Food & drink', 'people' => 'People'];
    public const SETTINGS = ['outdoor' => 'Outdoor', 'indoor' => 'Indoor', 'either' => 'Either'];
    /** The table's rates and amounts, each with its label (the sort keys). */
    public const COLUMNS = ['date' => 'Date', 'active' => 'Active', 'opened' => 'Opened', 'posted' => 'Posted', 'participation' => 'Participation',
                            'photos' => 'Photos', 'cities' => 'Cities', 'countries' => 'Countries', 'firsts' => 'First photos',
                            'likesPer' => 'Likes / photo', 'commentsPer' => 'Comments / photo', 'answerRate' => 'Answered',
                            'shares' => 'Shares', 'pushSent' => 'Push sent', 'pushOpened' => 'Push opened', 'pushPosted' => 'Opened, then posted',
                            'removed' => 'Removed', 'offTopic' => 'Off-topic'];

    private static array $has = [];

    /** Whether a migration has run (a column or table), cached for the request. */
    public static function has(string $table, ?string $column = null): bool
    {
        $k = $table . '.' . $column;
        if (!isset(self::$has[$k])) {
            try {
                $st = Database::pdo()->prepare($column === null
                    ? "SELECT 1 FROM information_schema.tables WHERE table_name = ?"
                    : "SELECT 1 FROM information_schema.columns WHERE table_name = ? AND column_name = ?");
                $st->execute($column === null ? [$table] : [$table, $column]);
                self::$has[$k] = $st->fetchColumn() !== false;
            } catch (\Throwable) {
                self::$has[$k] = false;
            }
        }
        return self::$has[$k];
    }

    /**
     * The chosen range: 7, 28 or 90 challenge days ending yesterday (today's is still live), or custom; and the range of
     * the same length just before it.
     */
    public static function period(string $key, string $from = '', string $to = '', ?string $today = null): array
    {
        $today ??= DailyClock::currentDate();
        $ok = fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        $yesterday = AdminSignups::shift($today, -1);
        if ($key === 'custom' && $ok($from) && $ok($to)) {
            if ($from > $to) [$from, $to] = [$to, $from];
            $to = min($to, $today);
        } else {
            $n = in_array($key, ['7', '28', '90'], true) ? (int) $key : 28;
            $key = (string) $n;
            $to = $yesterday;
            $from = AdminSignups::shift($to, -($n - 1));
        }
        $days = (int) round((strtotime("$to 12:00:00 UTC") - strtotime("$from 12:00:00 UTC")) / 86400) + 1;
        return ['key' => $key, 'from' => $from, 'to' => $to, 'days' => $days,
                'prevFrom' => AdminSignups::shift($from, -$days), 'prevTo' => AdminSignups::shift($from, -1)];
    }

    /** The drop of a challenge date, as a unix time (UTC). */
    public static function dropAt(string $date): int
    {
        [$h, $m] = DailyClock::dropTime();
        return strtotime(sprintf('%s %02d:%02d:00 UTC', $date, $h, $m));
    }

    // ── Database ────────────────────────────────────────────────────────────────────────────────────────────────

    /** [where, params] over users u: real accounts, the team out unless $withTeam. */
    private static function users(bool $withTeam): array
    {
        return $withTeam ? ['u.deleted_at IS NULL AND ' . AdminDashboard::REAL_USER, []] : AdminSignups::where();
    }

    private const REAL_PROOF = "NOT p.is_seed AND NOT p.is_demo AND NOT p.is_suggestion";

    /** One row per published challenge from $from to $to: its facts and its database numbers. */
    public static function dbDays(string $from, string $to, bool $withTeam): array
    {
        [$uw, $up] = self::users($withTeam);
        $off = self::has('daily_proofs', 'off_topic_at') ? "count(*) FILTER (WHERE p.moderation_status = 'approved' AND p.off_topic_at IS NOT NULL)" : '0';
        $tags = self::has('daily_challenge_tags');
        $sql = "
            SELECT c.id, c.challenge_date::text AS date, c.theme, c.special_id, c.proposed_by_user_id, c.compare_type,
                   c.text_i18n->>'en' AS text, pu.username AS proposer,
                   EXISTS (SELECT 1 FROM daily_proposals dp WHERE dp.created_challenge_id = c.id AND dp.kind = 'winner') AS by_winner,
                   " . ($tags ? 'tg.ask, tg.setting, tg.tagged_by' : 'NULL AS ask, NULL AS setting, NULL AS tagged_by') . ",
                   count(*) FILTER (WHERE p.moderation_status = 'approved') AS photos,
                   count(DISTINCT p.user_id) FILTER (WHERE p.moderation_status = 'approved') AS players,
                   count(DISTINCT p.city_id) FILTER (WHERE p.moderation_status = 'approved') AS cities,
                   count(DISTINCT cc.country) FILTER (WHERE p.moderation_status = 'approved') AS countries,
                   coalesce(sum(p.vote_count) FILTER (WHERE p.moderation_status = 'approved'), 0) AS likes,
                   coalesce(sum(p.comment_count) FILTER (WHERE p.moderation_status = 'approved'), 0) AS comments,
                   count(*) FILTER (WHERE p.moderation_status = 'approved' AND p.comment_count > 0) AS commented,
                   count(*) FILTER (WHERE p.moderation_status = 'approved'
                                      AND (p.answer_text IS NOT NULL OR p.answer_number IS NOT NULL OR p.answer_minutes IS NOT NULL)) AS answered,
                   count(*) FILTER (WHERE p.moderation_status = 'removed') AS removed,
                   {$off} AS off_topic,
                   count(*) FILTER (WHERE p.moderation_status = 'approved' AND p.ucreated >= extract(epoch FROM p.created_at) - 7 * 86400
                                      AND NOT EXISTS (SELECT 1 FROM daily_proofs q WHERE q.user_id = p.user_id AND q.created_at < p.created_at
                                                       AND NOT q.is_seed AND NOT q.is_demo AND NOT q.is_suggestion)) AS firsts
              FROM daily_challenges c
              LEFT JOIN users pu ON pu.id = c.proposed_by_user_id
              " . ($tags ? 'LEFT JOIN daily_challenge_tags tg ON tg.challenge_id = c.id' : '') . "
              LEFT JOIN (SELECT p.*, u.created_at AS ucreated FROM daily_proofs p JOIN users u ON u.id = p.user_id
                          WHERE " . self::REAL_PROOF . " AND {$uw}) p ON p.challenge_id = c.id
              LEFT JOIN cities cc ON cc.channel_id = p.city_id
             WHERE c.status = 'published' AND c.challenge_date BETWEEN :f AND :t
             GROUP BY c.id, pu.username" . ($tags ? ', tg.ask, tg.setting, tg.tagged_by' : '') . "
             ORDER BY c.challenge_date";
        $st = Database::pdo()->prepare($sql);
        $st->execute($up + [':f' => $from, ':t' => $to]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['date']] = $r;

        // The push of the day: morning pushes sent (a challenge's author gets its own instead).
        $st = Database::pdo()->prepare("
            SELECT l.challenge_date::text, count(*) FROM daily_push_log l
             WHERE l.type IN ('morning', 'proposal_day') AND l.status = 'sent' AND l.challenge_date BETWEEN :f AND :t
               AND (l.user_id IS NULL OR l.user_id IN (SELECT u.id FROM users u WHERE {$uw}))
             GROUP BY 1");
        $st->execute($up + [':f' => $from, ':t' => $to]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$d, $n]) if (isset($out[$d])) $out[$d]['push_sent'] = (int) $n;
        return $out;
    }

    /** Approved photos per day and country: [date => [country => n]]. */
    public static function countries(string $from, string $to, bool $withTeam): array
    {
        [$uw, $up] = self::users($withTeam);
        $st = Database::pdo()->prepare("
            SELECT c.challenge_date::text, coalesce(nullif(cc.country, ''), '?'), count(*)
              FROM daily_proofs p JOIN users u ON u.id = p.user_id JOIN daily_challenges c ON c.id = p.challenge_id
              LEFT JOIN cities cc ON cc.channel_id = p.city_id
             WHERE c.status = 'published' AND c.challenge_date BETWEEN :f AND :t AND p.moderation_status = 'approved'
               AND " . self::REAL_PROOF . " AND {$uw}
             GROUP BY 1, 2");
        $st->execute($up + [':f' => $from, ':t' => $to]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$d, $cc, $n]) $out[$d][strtoupper((string) $cc)] = (int) $n;
        return $out;
    }

    // ── PostHog (HogQL, pure) ───────────────────────────────────────────────────────────────────────────────────

    private static function lit(string $s): string
    {
        return "'" . preg_replace('/[^A-Za-z0-9_\-:. ]/', '', $s) . "'";
    }

    private static function ex(array $persons): string
    {
        return $persons ? implode(',', array_map(self::lit(...), $persons)) : "'00000000-0000-0000-0000-000000000000'";
    }

    /**
     * Rows (kind, date, a, b, c, d, e): 'funnel' date, opened, photo screen, posted, push opened, push opened and posted;
     * 'active' date, players; 'shares' date, shares. $fromUtc / $toUtc: the first drop and the drop after the last day.
     */
    public static function funnelSql(string $from, string $to, string $fromUtc, string $toUtc, array $exPersons, int $dropOffset): string
    {
        $ex = self::ex($exPersons);
        $f = self::lit($from);
        $t = self::lit($to);
        $win = "toString(toDate(timestamp - INTERVAL {$dropOffset} SECOND))";
        return "
          SELECT kind, d, toInt(a), toInt(b), toInt(c), toInt(e1), toInt(e2) FROM (
            SELECT 'funnel' AS kind, d, countIf(v OR s OR p) AS a, countIf(s OR p) AS b, countIf(p) AS c, countIf(o) AS e1, countIf(o AND p) AS e2
              FROM (
                SELECT toString(properties.challenge_date) AS d, person_id AS pid,
                       max(event = 'daily_challenge_viewed') AS v, max(event = 'daily_proof_started') AS s,
                       max(event = 'daily_proof_posted' AND toString(properties.edit) <> 'true') AS p,
                       max(event = 'daily_notification_opened' AND toString(properties.type) IN ('morning', 'proposal_day')) AS o
                  FROM events
                 WHERE event IN ('daily_challenge_viewed', 'daily_proof_started', 'daily_proof_posted', 'daily_notification_opened')
                   AND timestamp >= toDateTime('{$fromUtc}') AND timestamp < toDateTime('{$toUtc}') + INTERVAL 1 DAY
                   AND toString(properties.challenge_date) >= {$f} AND toString(properties.challenge_date) <= {$t}
                   AND person_id NOT IN ({$ex})
                 GROUP BY d, pid)
             GROUP BY d
            UNION ALL
            SELECT 'active', {$win}, uniq(person_id), 0, 0, 0, 0 FROM events
             WHERE timestamp >= toDateTime('{$fromUtc}') AND timestamp < toDateTime('{$toUtc}')
               AND (properties.\$lib = 'posthog-react-native' OR (properties.\$lib = 'web' AND event = '\$screen'))
               AND event NOT IN ('\$identify', '\$set', '\$create_alias', '\$groupidentify', '\$feature_flag_called', '\$exception',
                                 'Application Installed', 'Application Updated', 'daily_proof_backgrounded')
               AND person_id NOT IN ({$ex})
             GROUP BY 2
            UNION ALL
            SELECT 'shares', {$win}, count(), 0, 0, 0, 0 FROM events
             WHERE event = 'share_completed' AND toString(properties.content_type) IN ('proof', 'today', 'represent')
               AND timestamp >= toDateTime('{$fromUtc}') AND timestamp < toDateTime('{$toUtc}') AND person_id NOT IN ({$ex})
             GROUP BY 2
          ) LIMIT 5000";
    }

    /** Each new photo (not an edit): challenge date, unix time, the phone's time zone. */
    public static function postedSql(string $from, string $to, string $fromUtc, string $toUtc, array $exPersons): string
    {
        $ex = self::ex($exPersons);
        return "
          SELECT toString(properties.challenge_date), toInt(toUnixTimestamp(timestamp)), toString(properties.\$timezone)
            FROM events
           WHERE event = 'daily_proof_posted' AND toString(properties.edit) <> 'true'
             AND timestamp >= toDateTime('{$fromUtc}') AND timestamp < toDateTime('{$toUtc}') + INTERVAL 1 DAY
             AND toString(properties.challenge_date) >= " . self::lit($from) . " AND toString(properties.challenge_date) <= " . self::lit($to) . "
             AND person_id NOT IN ({$ex})
           LIMIT 50000";
    }

    /** [date => funnel and active numbers] and the photo times, or null (PostHog not configured or failing). */
    public static function posthog(string $from, string $to, bool $withTeam): ?array
    {
        if (!AdminDashboard::posthogConfigured()) return null;
        try {
            $a = gmdate('Y-m-d H:i:s', self::dropAt($from));
            $b = gmdate('Y-m-d H:i:s', self::dropAt(AdminSignups::shift($to, 1)));
            [$h, $m] = DailyClock::dropTime();
            $ex = AdminScreens::excludedPersons($a, $withTeam);
            $t = $withTeam ? 't' : '';
            $res = AdminScreens::run("dailystats|{$from}|{$to}|{$t}", self::funnelSql($from, $to, $a, $b, $ex, $h * 3600 + $m * 60), 'admin daily stats');
            $out = ['days' => [], 'times' => []];
            foreach ($res['rows'] as [$kind, $d, $x1, $x2, $x3, $x4, $x5]) {
                $d = (string) $d;
                if ($kind === 'funnel') $out['days'][$d] = ($out['days'][$d] ?? []) + ['opened' => (int) $x1, 'started' => (int) $x2, 'posted' => (int) $x3, 'pushOpened' => (int) $x4, 'pushPosted' => (int) $x5];
                elseif ($kind === 'active') $out['days'][$d]['active'] = (int) $x1;
                elseif ($kind === 'shares') $out['days'][$d]['shares'] = (int) $x1;
            }
            $times = AdminScreens::run("dailytimes|{$from}|{$to}|{$t}", self::postedSql($from, $to, $a, $b, $ex), 'admin daily times');
            $out['times'] = $times['rows'];
            $out['at'] = $res['at'];
            return $out;
        } catch (\Throwable $e) {
            error_log('[daily-stats] posthog: ' . $e->getMessage());
            return ['error' => $e->getMessage(), 'days' => [], 'times' => []];
        }
    }

    // ── Figures (pure: tests/AdminDailyStatsTest.php) ──────────────────────────────────────────────────────────

    private static function div(?float $a, ?float $b): ?float
    {
        return $a === null || $b === null || $b <= 0 ? null : $a / $b;
    }

    /** Who set a challenge: ['special' | 'winner' | 'player' | 'hilads', label]. */
    public static function setBy(array $c): array
    {
        if (!empty($c['special_id'])) return ['special', 'Special day'];
        $by = DailyProofRepository::bool($c['by_winner'] ?? false);
        if (!empty($c['proposed_by_user_id'])) return [$by ? 'winner' : 'player', ($by ? 'Winner' : 'Player') . ' @' . ($c['proposer'] ?? '?')];
        return ['hilads', 'Hilads'];
    }

    /** One row per challenge, the database and PostHog numbers merged, rates computed. */
    public static function rows(array $db, ?array $ph): array
    {
        $out = [];
        foreach ($db as $d => $c) {
            $p = $ph['days'][$d] ?? [];
            $photos = (int) $c['photos'];
            [$who, $whoLabel] = self::setBy($c);
            $hasQ = ($c['compare_type'] ?? null) !== null;
            $r = [
                'id' => (string) $c['id'], 'date' => $d, 'weekday' => gmdate('D', strtotime("$d 12:00:00 UTC")), 'theme' => (string) ($c['theme'] ?? ''),
                'special' => $c['special_id'] ?? null, 'text' => (string) $c['text'], 'who' => $who, 'whoLabel' => $whoLabel,
                'ask' => $c['ask'] ?? null, 'setting' => $c['setting'] ?? null, 'taggedBy' => $c['tagged_by'] ?? null, 'hasQuestion' => $hasQ,
                'photos' => $photos, 'players' => (int) $c['players'], 'cities' => (int) $c['cities'], 'countries' => (int) $c['countries'],
                'likes' => (int) $c['likes'], 'comments' => (int) $c['comments'], 'commented' => (int) $c['commented'],
                'answered' => (int) $c['answered'], 'removed' => (int) $c['removed'], 'offTopic' => (int) $c['off_topic'], 'firsts' => (int) $c['firsts'],
                'pushSent' => (int) ($c['push_sent'] ?? 0),
                'active' => isset($p['active']) ? (int) $p['active'] : null, 'opened' => isset($p['opened']) ? (int) $p['opened'] : null,
                'started' => isset($p['started']) ? (int) $p['started'] : null, 'posted' => isset($p['posted']) ? (int) $p['posted'] : null,
                'pushOpened' => isset($p['pushOpened']) ? (int) $p['pushOpened'] : null, 'pushPosted' => isset($p['pushPosted']) ? (int) $p['pushPosted'] : null,
                'shares' => isset($p['shares']) ? (int) $p['shares'] : ($ph === null || isset($ph['error']) ? null : 0),
            ];
            $r['participation'] = self::div($r['posted'], $r['active']);
            $r['openRate']      = self::div($r['opened'], $r['active']);
            $r['startRate']     = self::div($r['started'], $r['opened']);
            $r['postRate']      = self::div($r['posted'], $r['started']);
            $r['likesPer']      = self::div($r['likes'], $photos);
            $r['commentsPer']   = self::div($r['comments'], $photos);
            $r['commentedRate'] = self::div($r['commented'], $photos);
            $r['answerRate']    = $hasQ ? self::div($r['answered'], $photos) : null;
            $r['sharesPer']     = self::div($r['shares'], $photos);
            $r['offTopicRate']  = self::div($r['offTopic'], $photos);
            $out[] = $r;
        }
        return $out;
    }

    /**
     * The range's totals and rates (the tiles): sums over the days, rates as sums ÷ sums (so a big day weighs more),
     * photos per day as an average.
     */
    public static function totals(array $rows): array
    {
        $sum = fn (string $k) => array_sum(array_map(fn ($r) => (float) ($r[$k] ?? 0), $rows));
        $known = fn (string $k) => array_filter($rows, fn ($r) => $r[$k] !== null);
        $sumKnown = fn (string $k, array $rs) => array_sum(array_map(fn ($r) => (float) ($r[$k] ?? 0), $rs));
        $n = count($rows);
        $ph = $known('active');
        $q = array_filter($rows, fn ($r) => $r['hasQuestion']);
        $sh = $known('shares');
        return [
            'days' => $n, 'photos' => $sum('photos'), 'photosPerDay' => $n ? $sum('photos') / $n : null,
            'players' => $sum('players'), 'playersPerDay' => $n ? $sum('players') / $n : null,
            'citiesPerDay' => $n ? $sum('cities') / $n : null, 'countriesPerDay' => $n ? $sum('countries') / $n : null,
            'participation' => $ph ? self::div($sumKnown('posted', $ph), $sumKnown('active', $ph)) : null,
            'openRate' => $ph ? self::div($sumKnown('opened', $ph), $sumKnown('active', $ph)) : null,
            'startRate' => $ph ? self::div($sumKnown('started', $ph), $sumKnown('opened', $ph)) : null,
            'postRate' => $ph ? self::div($sumKnown('posted', $ph), $sumKnown('started', $ph)) : null,
            'firsts' => $sum('firsts'),
            'likesPer' => self::div($sum('likes'), $sum('photos')), 'commentsPer' => self::div($sum('comments'), $sum('photos')),
            'commentedRate' => self::div($sum('commented'), $sum('photos')),
            'answerRate' => $q ? self::div($sumKnown('answered', $q), $sumKnown('photos', $q)) : null,
            'sharesPer' => $sh ? self::div($sumKnown('shares', $sh), $sumKnown('photos', $sh)) : null,
            'pushSent' => $sum('pushSent'), 'pushOpenRate' => $ph ? self::div($sumKnown('pushOpened', $ph), $sumKnown('pushSent', $ph)) : null,
            'removed' => $sum('removed'), 'offTopic' => $sum('offTopic'),
        ];
    }

    /** Rows grouped by $key (a row field or a callable), each group's totals() and its number of days, most days first. */
    public static function groups(array $rows, string|callable $key): array
    {
        $by = [];
        foreach ($rows as $r) {
            $k = is_callable($key) ? $key($r) : ($r[$key] ?? null);
            $by[$k === null || $k === '' ? '(none)' : (string) $k][] = $r;
        }
        $out = [];
        foreach ($by as $k => $rs) $out[$k] = self::totals($rs);
        uasort($out, fn ($a, $b) => $b['days'] <=> $a['days']);
        return $out;
    }

    /** Photos per hour since the drop (0-23) and per local hour (0-23). $times: rows (date, unix, tz). */
    public static function hours(array $times): array
    {
        $since = array_fill(0, 24, 0);
        $local = array_fill(0, 24, 0);
        $zones = [];
        $valid = array_flip(DateTimeZone::listIdentifiers());
        foreach ($times as [$d, $t, $tz]) {
            $t = (int) $t;
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d)) {
                $h = intdiv(max(0, $t - self::dropAt((string) $d)), 3600);
                $since[min(23, $h)]++;
            }
            $zone = $zones[$tz] ??= new DateTimeZone(isset($valid[(string) $tz]) ? (string) $tz : AdminScreens::TZ);
            $local[(int) (new DateTimeImmutable('@' . $t))->setTimezone($zone)->format('G')]++;
        }
        return ['since' => $since, 'local' => $local];
    }

    /** Normalised English text, to find a challenge that ran before. */
    public static function key(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text)));
    }

    // ── One day ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** A challenge's photos (approved and removed), with their city, player and comparison answer, most liked first. */
    public static function dayPhotos(string $challengeId, bool $withTeam): array
    {
        [$uw, $up] = self::users($withTeam);
        $off = self::has('daily_proofs', 'off_topic_at') ? 'p.off_topic_at IS NOT NULL' : 'false';
        $st = Database::pdo()->prepare("
            SELECT p.id, p.photo_url, p.caption, p.vote_count, p.comment_count, p.moderation_status, {$off} AS off_topic,
                   p.answer_text, p.answer_number, p.answer_minutes, u.username, coalesce(ch.name, p.city_id) AS city, cc.country
              FROM daily_proofs p JOIN users u ON u.id = p.user_id LEFT JOIN channels ch ON ch.id = p.city_id
              LEFT JOIN cities cc ON cc.channel_id = p.city_id
             WHERE p.challenge_id = :c AND " . self::REAL_PROOF . " AND {$uw}
             ORDER BY (p.moderation_status = 'approved') DESC, p.vote_count DESC, p.created_at");
        $st->execute($up + [':c' => $challengeId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A photo's comparison answer as text (time as HH:MM), or null. */
    public static function answer(array $p): ?string
    {
        if (($p['answer_text'] ?? null) !== null && $p['answer_text'] !== '') return (string) $p['answer_text'];
        if (($p['answer_number'] ?? null) !== null) return rtrim(rtrim(number_format((float) $p['answer_number'], 2, '.', ''), '0'), '.');
        if (($p['answer_minutes'] ?? null) !== null) return sprintf('%02d:%02d', intdiv((int) $p['answer_minutes'], 60) % 24, (int) $p['answer_minutes'] % 60);
        return null;
    }

    /** Set a challenge's tags (both, or both empty to clear). */
    public static function setTags(string $challengeId, string $ask, string $setting, string $by): void
    {
        if (!self::has('daily_challenge_tags')) throw new InvalidArgumentException('Run migrate.php first: tags need the daily_challenge_tags table.');
        if ($ask === '' && $setting === '') {
            Database::pdo()->prepare('DELETE FROM daily_challenge_tags WHERE challenge_id = ?')->execute([$challengeId]);
            return;
        }
        if (!isset(self::ASKS[$ask]) || !isset(self::SETTINGS[$setting])) throw new InvalidArgumentException('Choose a kind of ask and a setting.');
        Database::pdo()->prepare("INSERT INTO daily_challenge_tags (challenge_id, ask, setting, tagged_by, updated_at) VALUES (?, ?, ?, ?, now())
                                  ON CONFLICT (challenge_id) DO UPDATE SET ask = EXCLUDED.ask, setting = EXCLUDED.setting, tagged_by = EXCLUDED.tagged_by, updated_at = now()")
            ->execute([$challengeId, $ask, $setting, $by]);
    }

    /** Past challenges' results by id, for Calendar and Reserve: [id => [photos, participation]] (cached a few minutes). */
    public static function results(string $from, string $to): array
    {
        return Cache::remember('admin_daily_results_' . $from . '_' . $to, 300, function () use ($from, $to): array {
            $rows = self::rows(self::dbDays($from, $to, false), self::posthog($from, $to, false));
            $out = [];
            foreach ($rows as $r) $out[$r['id']] = ['date' => $r['date'], 'photos' => $r['photos'], 'participation' => $r['participation']];
            return $out;
        }) ?? [];
    }
}
