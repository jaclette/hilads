<?php

declare(strict_types=1);

/**
 * Growth › Growth (owner, 2026-12-25): growth as curves. Every figure from the database, none from app events, and each
 * one from the same rules as its detailed page:
 * - accounts: Admin › Users (AdminSignups::where: not deleted, seeded, demo or review, not internal or test); "with the
 *   team" only adds the team's accounts back;
 * - photos, likes, comments, and the players who did them: Comments (AdminComments::real, photos not seeded, demo,
 *   suggestions; comments not deleted); waves: Waves; friendships: user_friends between real players;
 * - active players and returns: the Dashboard's came-back rule (AdminDashboard::activitySql: an app open from Dec 21,
 *   or something done).
 * Saigon days (UTC+7). Cached 5 minutes per range (the page shows when it was computed).
 * Ad marks: entered by hand (Admin can't see Meta), kept in app_settings growth_ad_marks.
 */
final class AdminGrowth
{
    public const TZ = 'Asia/Ho_Chi_Minh';
    public const CAMPAIGN_START = '2026-12-17';
    public const FEW = 10;
    private const MARKS_KEY = 'growth_ad_marks';
    private const CACHE_S = 300;

    // ── Pure (tests/AdminGrowthTest.php) ──────────────────────────────────────────────────────────────────────────

    /** The Monday of $day's week (Y-m-d). */
    public static function weekOf(string $day): string
    {
        $t = strtotime("{$day} 12:00:00 UTC");
        return gmdate('Y-m-d', $t - 86400 * ((int) gmdate('N', $t) - 1));
    }

    /**
     * From [uid => [day => true]]: per day of $days the distinct players, the distinct players of the 7 days ending that
     * day, and the players active on at least $min of those 7 days.
     */
    public static function rolling(array $byUser, array $days, int $min = 3): array
    {
        $out = [];
        foreach ($days as $d) $out[$d] = ['day' => 0, 'week' => 0, 'habit' => 0];
        foreach ($byUser as $set) {
            foreach ($days as $d) {
                $n = 0;
                for ($i = 0; $i < 7; $i++) if (isset($set[AdminSignups::shift($d, -$i)])) $n++;
                if (isset($set[$d])) $out[$d]['day']++;
                if ($n > 0) $out[$d]['week']++;
                if ($n >= $min) $out[$d]['habit']++;
            }
        }
        return $out;
    }

    /** Distinct players per week (Monday => n) from [uid => [day => true]], for the weeks of $days. */
    public static function perWeek(array $byUser, array $days): array
    {
        $out = [];
        foreach ($days as $d) $out[self::weekOf($d)] = 0;
        foreach ($byUser as $set) {
            $seen = [];
            foreach ($set as $d => $_) { $w = self::weekOf((string) $d); if (isset($out[$w]) && in_array($d, $days, true)) $seen[$w] = true; }
            foreach ($seen as $w => $_) $out[$w]++;
        }
        return $out;
    }

    /** The ad source of a sign-up, from user_signups.utm (null: none). */
    public static function adSource(?array $utm): string
    {
        $src = strtolower(trim((string) ($utm['utm_source'] ?? '')));
        $camp = trim((string) ($utm['utm_campaign'] ?? ''));
        if ($camp !== '') return ($src !== '' ? $src : 'ad') . ' · ' . $camp;
        if ($src === '' || $src === '(not set)') return 'Without source';
        if (in_array($src, ['share_sheet', 'copy_link'], true)) return 'Shared link';
        if (in_array($src, ['google-play', 'google'], true)) return 'Store / Google (no campaign)';
        return $src;
    }

    /** The change of $now against $prev, as a share (null when $prev is 0). */
    public static function change(float $now, float $prev): ?float
    {
        return $prev > 0 ? ($now - $prev) / $prev : null;
    }

    // ── Ad marks ──────────────────────────────────────────────────────────────────────────────────────────────────

    public static function adMarksAll(): array
    {
        $v = json_decode((string) (AppConfig::settings()[self::MARKS_KEY] ?? '[]'), true);
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }

    /** Marks for a chart: [{day, kind: ad, label}] from $from on. */
    public static function adMarks(string $from): array
    {
        $out = [];
        foreach (self::adMarksAll() as $m) if (($m['day'] ?? '') >= $from) $out[] = ['day' => (string) $m['day'], 'kind' => 'ad', 'label' => 'Ad change: ' . (string) ($m['note'] ?? ''),
                                                               'detail' => 'Added by ' . (string) ($m['by'] ?? '?'), 'href' => '/admin/growth#ad-marks'];
        return $out;
    }

    private static function saveMarks(array $marks, string $by): void
    {
        usort($marks, fn ($a, $b) => strcmp((string) $a['day'], (string) $b['day']));
        Database::pdo()->prepare("
            INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES (?, ?, now(), ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by
        ")->execute([self::MARKS_KEY, json_encode(array_values($marks), JSON_UNESCAPED_UNICODE), $by]);
        AppConfig::forgetSettings();
    }

    public static function addMark(string $day, string $note, string $by): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) throw new InvalidArgumentException('date');
        $note = trim(mb_substr($note, 0, 120));
        if ($note === '') throw new InvalidArgumentException('note');
        $marks = self::adMarksAll();
        $marks[] = ['id' => bin2hex(random_bytes(6)), 'day' => $day, 'note' => $note, 'by' => $by, 'at' => time()];
        self::saveMarks($marks, $by);
    }

    public static function deleteMark(string $id, string $by): void
    {
        self::saveMarks(array_values(array_filter(self::adMarksAll(), fn ($m) => ($m['id'] ?? '') !== $id)), $by);
    }

    // ── Data ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** [sql, params] for `users u`: accounts as Admin › Users counts them; with the team, the team added back. */
    private static function accountsWhere(bool $noTeam): array
    {
        if ($noTeam) return AdminSignups::where();
        return ["u.deleted_at IS NULL AND " . AdminComments::real('u', false), []];
    }

    /** [day => true] per user for one kind of action (post, like, comment, wave), from $from to $to, and the rows per day. */
    private static function actions(string $from, string $to, bool $noTeam): array
    {
        $tz = self::TZ;
        $ru = AdminComments::real('u', $noTeam);
        $sql = "
            SELECT 'post' AS k, p.user_id AS uid, (p.created_at AT TIME ZONE '{$tz}')::date::text AS d, count(*) AS n, string_agg(DISTINCT p.city_id::text, ',') AS cities
              FROM daily_proofs p JOIN users u ON u.id = p.user_id
             WHERE p.created_at >= :ds::timestamptz AND p.created_at < :de::timestamptz
               AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false) AND NOT coalesce(p.is_suggestion, false) AND {$ru}
             GROUP BY 1, 2, 3
            UNION ALL
            SELECT 'like', t.voter_user_id, (t.created_at AT TIME ZONE '{$tz}')::date::text, count(*), NULL
              FROM daily_votes t JOIN users u ON u.id = t.voter_user_id
             WHERE t.created_at >= :ds::timestamptz AND t.created_at < :de::timestamptz AND {$ru} GROUP BY 1, 2, 3
            UNION ALL
            SELECT 'comment', c.user_id, (c.created_at AT TIME ZONE '{$tz}')::date::text, count(*), NULL
              FROM photo_comments c JOIN users u ON u.id = c.user_id
             WHERE c.deleted_at IS NULL AND c.created_at >= :ds::timestamptz AND c.created_at < :de::timestamptz AND {$ru} GROUP BY 1, 2, 3
            UNION ALL
            SELECT 'wave', w.from_user_id, (w.created_at AT TIME ZONE '{$tz}')::date::text, count(*), NULL
              FROM waves w JOIN users u ON u.id = w.from_user_id JOIN users ut ON ut.id = w.to_user_id
             WHERE w.created_at >= :ds::timestamptz AND w.created_at < :de::timestamptz AND {$ru} AND " . AdminComments::real('ut', $noTeam) . " GROUP BY 1, 2, 3";
        $p = [':ds' => $from . ' 00:00:00+07:00', ':de' => AdminSignups::shift($to, 1) . ' 00:00:00+07:00'];
        if ($noTeam) $p[':team'] = implode(',', array_keys(AdminComments::team()));
        $st = Database::pdo()->prepare($sql);
        $st->execute($p);
        $users = ['post' => [], 'like' => [], 'comment' => [], 'wave' => []];
        $rows = ['post' => [], 'like' => [], 'comment' => [], 'wave' => []];
        $cities = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = $r['k'];
            $users[$k][(string) $r['uid']][$r['d']] = true;
            $rows[$k][$r['d']] = ($rows[$k][$r['d']] ?? 0) + (int) $r['n'];
            if ($k === 'post' && $r['cities']) foreach (explode(',', (string) $r['cities']) as $c) if ($c !== '') $cities[$r['d']][$c] = true;
        }
        return ['users' => $users, 'rows' => $rows, 'cities' => $cities];
    }

    /** [uid => [day => true]] of the active players (the Dashboard's rule), from $from to $to, for the accounts in $ids. */
    private static function active(string $from, string $to, array $ids): array
    {
        if (!$ids) return [];
        $since = "'" . $from . " 00:00:00+07:00'::timestamptz - interval '1 day'";
        $st = Database::pdo()->prepare("SELECT a.id, a.d::text FROM (" . AdminDashboard::activitySql($since) . ") a
             WHERE a.d BETWEEN ?::date AND ?::date AND a.id = ANY(string_to_array(?, ','))");
        $st->execute([$from, $to, implode(',', $ids)]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $d]) $out[(string) $id][$d] = true;
        return $out;
    }

    /** The page for a range: per day, and the previous range of the same length for the tiles. */
    public static function stats(string $from, string $to, bool $noTeam): array
    {
        $key = 'admin_growth_v1_' . md5("{$from}|{$to}|" . ($noTeam ? 1 : 0));
        return Cache::remember($key, self::CACHE_S, fn () => self::compute($from, $to, $noTeam) + ['at' => time()]) ?? ['error' => 'Growth: not available.'];
    }

    private static function compute(string $from, string $to, bool $noTeam): array
    {
        $len = (int) round((strtotime("{$to} 12:00 UTC") - strtotime("{$from} 12:00 UTC")) / 86400) + 1;
        $pFrom = AdminSignups::shift($from, -$len);
        $pTo = AdminSignups::shift($from, -1);
        $qFrom = AdminSignups::shift($pFrom, -6);            // 7 days of history for the rolling figures
        $days = $all = [];
        for ($d = $qFrom; $d <= $to; $d = AdminSignups::shift($d, 1)) $all[] = $d;
        foreach ($all as $d) if ($d >= $from) $days[] = $d;
        $prevDays = array_values(array_filter($all, fn ($d) => $d >= $pFrom && $d <= $pTo));
        $pdo = Database::pdo();
        $tz = self::TZ;

        // Accounts (all of them up to $to, to count the total and the returns).
        [$w, $wp] = self::accountsWhere($noTeam);
        $st = $pdo->prepare("SELECT u.id, (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date::text AS d, s.utm
              FROM users u LEFT JOIN user_signups s ON s.user_id = u.id
             WHERE u.created_at < :gb AND {$w}");
        $st->execute($wp + [':gb' => AdminSignups::startOf(AdminSignups::shift($to, 1))]);
        $acc = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $acc[(string) $r['id']] = ['d' => (string) $r['d'], 'src' => self::adSource($r['utm'] ? json_decode((string) $r['utm'], true) : null)];
        $newBy = $srcBy = [];
        $before = 0;
        foreach ($acc as $a) {
            if ($a['d'] < $qFrom) { $before++; continue; }
            $newBy[$a['d']] = ($newBy[$a['d']] ?? 0) + 1;
            $srcBy[$a['src']][$a['d']] = ($srcBy[$a['src']][$a['d']] ?? 0) + 1;
        }
        $total = [];
        $run = $before;
        foreach ($all as $d) { $run += $newBy[$d] ?? 0; $total[$d] = $run; }

        $act = self::actions($qFrom, $to, $noTeam);
        $active = self::active($qFrom, AdminSignups::shift($to, 0), array_keys($acc));
        // The returns need the 7 days after a sign-up; the active days run to $to only (later days are not over).
        $roll = fn (array $byUser) => self::rolling($byUser, $all);
        $rAct = $roll($active);
        $rPost = $roll($act['users']['post']);
        $rLike = $roll($act['users']['like']);
        $rComm = $roll($act['users']['comment']);
        $rWave = $roll($act['users']['wave']);

        // Friendships between real players: pairs in total and players with a friend, at the end of each day.
        $ra = AdminComments::real('a', $noTeam);
        $rb = AdminComments::real('b', $noTeam);
        $st = $pdo->prepare("SELECT f.user_id, f.friend_id, (f.created_at AT TIME ZONE '{$tz}')::date::text AS d FROM user_friends f
              JOIN users a ON a.id = f.user_id JOIN users b ON b.id = f.friend_id
             WHERE f.user_id < f.friend_id AND a.deleted_at IS NULL AND b.deleted_at IS NULL AND f.created_at < :fb::timestamptz AND {$ra} AND {$rb} ORDER BY f.created_at");
        $st->execute([':fb' => AdminSignups::shift($to, 1) . ' 00:00:00+07:00'] + self::teamParam($noTeam));
        $pairsBy = [];
        $firstFriend = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pairsBy[$r['d']] = ($pairsBy[$r['d']] ?? 0) + 1;
            foreach ([$r['user_id'], $r['friend_id']] as $u) $firstFriend[(string) $u] ??= (string) $r['d'];
        }
        $pairs = $withFriend = [];
        foreach ($all as $d) {
            $pairs[$d] = array_sum(array_filter($pairsBy, fn ($k) => $k <= $d, ARRAY_FILTER_USE_KEY));
            $withFriend[$d] = count(array_filter($firstFriend, fn ($x) => $x <= $d));
        }
        $newPairs = [];
        foreach ($all as $d) $newPairs[$d] = $pairsBy[$d] ?? 0;

        // Countries and cities with a photo, per day.
        $places = [];
        foreach ($all as $d) {
            $cs = array_keys($act['cities'][$d] ?? []);
            $cc = [];
            foreach ($cs as $c) { $x = CityRepository::countryOf($c); if ($x) $cc[strtoupper($x)] = true; }
            $places[$d] = ['cities' => count($cs), 'countries' => count($cc)];
        }

        // Returns of each day's sign-ups: back the next Saigon day, back within 7 days (days 1 to 7).
        $today = AdminSignups::today();
        $ret = [];
        foreach ($days as $d) $ret[$d] = ['n' => 0, 'd1' => 0, 'd7' => 0, 'd1n' => 0, 'd7n' => 0];
        $later = self::active($from, AdminSignups::shift($to, 7) > $today ? $today : AdminSignups::shift($to, 7),
                              array_keys(array_filter($acc, fn ($a) => $a['d'] >= $from)));
        foreach ($acc as $id => $a) {
            if (!isset($ret[$a['d']])) continue;
            $ret[$a['d']]['n']++;
            $d1 = AdminSignups::shift($a['d'], 1);
            if ($d1 < $today) { $ret[$a['d']]['d1n']++; if (isset($later[$id][$d1])) $ret[$a['d']]['d1']++; }
            if (AdminSignups::shift($a['d'], 7) < $today) {
                $ret[$a['d']]['d7n']++;
                for ($i = 1; $i <= 7; $i++) if (isset($later[$id][AdminSignups::shift($a['d'], $i)])) { $ret[$a['d']]['d7']++; break; }
            }
        }

        $per = [];
        foreach ($all as $d) {
            $per[$d] = [
                'total' => $total[$d], 'new' => $newBy[$d] ?? 0, 'active' => $rAct[$d]['day'], 'activeWeek' => $rAct[$d]['week'],
                'posters' => $rPost[$d]['day'], 'habit' => $rPost[$d]['habit'],
                'photos' => $act['rows']['post'][$d] ?? 0, 'likes' => $act['rows']['like'][$d] ?? 0, 'comments' => $act['rows']['comment'][$d] ?? 0,
                'waves' => $act['rows']['wave'][$d] ?? 0, 'likers' => $rLike[$d]['day'], 'commenters' => $rComm[$d]['day'], 'wavers' => $rWave[$d]['day'],
                'pairs' => $pairs[$d], 'newPairs' => $newPairs[$d], 'withFriend' => $withFriend[$d],
                'cities' => $places[$d]['cities'], 'countries' => $places[$d]['countries'],
            ];
        }
        $pick = fn (array $ds) => array_intersect_key($per, array_flip($ds));
        $sumOf = fn (array $rows, string $k) => array_sum(array_column($rows, $k));
        $distinct = function (array $byUser, array $ds): int {
            $n = 0;
            foreach ($byUser as $set) foreach ($ds as $d) if (isset($set[$d])) { $n++; break; }
            return $n;
        };
        $tiles = [];
        foreach ([$days, $prevDays] as $i => $ds) {
            $rows = $pick($ds);
            $last = end($ds);
            $tiles[$i] = [
                'total' => $last ? $total[$last] : 0, 'new' => $sumOf($rows, 'new'), 'active' => $distinct($active, $ds),
                'posters' => $distinct($act['users']['post'], $ds), 'photos' => $sumOf($rows, 'photos'), 'likes' => $sumOf($rows, 'likes'),
                'comments' => $sumOf($rows, 'comments'), 'friendships' => $sumOf($rows, 'newPairs'),
            ];
        }

        // Weeks: sums for counts, distinct players for players, the last day's value for totals.
        $weeks = [];
        foreach ($days as $d) $weeks[self::weekOf($d)][] = $d;
        $wk = [];
        $wAct = self::perWeek($active, $days);
        $wPost = self::perWeek($act['users']['post'], $days);
        $wLike = self::perWeek($act['users']['like'], $days);
        $wComm = self::perWeek($act['users']['comment'], $days);
        $wWave = self::perWeek($act['users']['wave'], $days);
        foreach ($weeks as $w => $ds) {
            $rows = $pick($ds);
            $last = end($ds);
            $retW = ['n' => 0, 'd1' => 0, 'd7' => 0, 'd1n' => 0, 'd7n' => 0];
            foreach ($ds as $d) foreach ($retW as $k => $_) $retW[$k] += $ret[$d][$k];
            $citiesW = $countriesW = [];
            foreach ($ds as $d) foreach (array_keys($act['cities'][$d] ?? []) as $c) { $citiesW[$c] = true; $x = CityRepository::countryOf($c); if ($x) $countriesW[strtoupper($x)] = true; }
            $wk[$w] = [
                'total' => $total[$last], 'new' => $sumOf($rows, 'new'), 'active' => $wAct[$w], 'activeWeek' => $wAct[$w],
                'posters' => $wPost[$w], 'habit' => $per[$last]['habit'],
                'photos' => $sumOf($rows, 'photos'), 'likes' => $sumOf($rows, 'likes'), 'comments' => $sumOf($rows, 'comments'), 'waves' => $sumOf($rows, 'waves'),
                'likers' => $wLike[$w], 'commenters' => $wComm[$w], 'wavers' => $wWave[$w],
                'pairs' => $per[$last]['pairs'], 'newPairs' => $sumOf($rows, 'newPairs'), 'withFriend' => $per[$last]['withFriend'],
                'cities' => count($citiesW), 'countries' => count($countriesW), 'ret' => $retW, 'days' => count($ds),
            ];
            foreach ($srcBy as $s => $by) $wk[$w]['src'][$s] = array_sum(array_intersect_key($by, array_flip($ds)));
        }
        $srcTotals = [];
        foreach ($srcBy as $s => $by) $srcTotals[$s] = array_sum(array_intersect_key($by, array_flip($days)));
        arsort($srcTotals);

        return [
            'from' => $from, 'to' => $to, 'days' => $pick($days), 'all' => $per, 'weeks' => $wk, 'returns' => $ret,
            'sources' => array_map(fn ($s) => $srcBy[$s] ?? [], array_combine(array_keys($srcTotals), array_keys($srcTotals))), 'sourceTotals' => $srcTotals,
            'tiles' => ['now' => $tiles[0], 'prev' => $tiles[1]], 'prevFrom' => $pFrom, 'prevTo' => $pTo,
        ];
    }

    private static function teamParam(bool $noTeam): array
    {
        return $noTeam ? [':team' => implode(',', array_keys(AdminComments::team()))] : [];
    }
}
