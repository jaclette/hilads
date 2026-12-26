<?php

declare(strict_types=1);

/**
 * Community › Waves (owner, 2026-12-25): the one source for the Dashboard tile "Waves returned today", the Waves page
 * and the daily report (/admin/waves?format=report). Every figure comes from the database (waves, friend_requests,
 * user_friends, conversations, conversation_messages, profile_views, daily_votes, photo_comments, user_active_days);
 * none from app events.
 *
 * - Real players on both sides, as on Comments (AdminComments::real): not seeded, demo, a store review account or
 *   @hilads; "without the team" also leaves out @jaclette and the internal and tester lists.
 * - A wave: one row of `waves` (one per sender, receiver and UTC day). A first wave: not a wave back. It is returned
 *   when the receiver waves at the sender within 7 days after it (Waves::WINDOW_DAYS). Its return rate is counted on
 *   the first wave's day.
 * - A mutual pair: a first wave and its return; counted on the return's day (one per two players and day).
 * - Saigon days (UTC+7).
 */
final class AdminWaves
{
    public const TZ = 'Asia/Ho_Chi_Minh';
    public const WINDOW = 7 * 86400;
    public const FEW = 10;
    /** Where a wave was sent from (waves.source) => the page's label. */
    public const SOURCES = ['members' => 'Hi › People', 'welcome' => 'Newcomers (Welcome)', 'likes' => 'Likes list', 'profile' => 'A profile'];
    public const ELSEWHERE = 'Elsewhere (notification, push, Here now, a plan)';

    // ── Pure (tests/AdminWavesTest.php) ───────────────────────────────────────────────────────────────────────────

    public static function sourceLabel(?string $s): string
    {
        return self::SOURCES[(string) $s] ?? self::ELSEWHERE;
    }

    public static function rate(int $part, int $of): ?float
    {
        return $of > 0 ? $part / $of : null;
    }

    public static function median(array $xs): ?float
    {
        if (!$xs) return null;
        sort($xs);
        $n = count($xs);
        return $n % 2 ? (float) $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
    }

    /**
     * Mutual pairs from first waves with a return: one per two players and Saigon day of the return, the return
     * inside [$fromTs, $toTs). Rows: {f, t, b (wave back), ts, ret}. Returns [{a, b, at (the return), sent (the first
     * wave), day}], oldest first.
     */
    public static function mutuals(array $waves, int $fromTs, int $toTs): array
    {
        $tz = new DateTimeZone(self::TZ);
        $out = [];
        foreach ($waves as $w) {
            if ($w['b'] || $w['ret'] === null || $w['ret'] < $fromTs || $w['ret'] >= $toTs) continue;
            $day = (new DateTimeImmutable('@' . $w['ret']))->setTimezone($tz)->format('Y-m-d');
            $pair = $w['f'] < $w['t'] ? $w['f'] . '|' . $w['t'] : $w['t'] . '|' . $w['f'];
            $k = $pair . '|' . $day;
            if (isset($out[$k]) && $out[$k]['at'] <= $w['ret']) continue;
            $out[$k] = ['a' => $w['f'], 'b' => $w['t'], 'at' => (int) $w['ret'], 'sent' => (int) $w['ts'], 'day' => $day];
        }
        usort($out, fn ($x, $y) => $x['at'] <=> $y['at']);
        return array_values($out);
    }

    /** Per Saigon day of $days: sent, first, returned, rate, senders, receivers, medWait (s). Rows as mutuals(). */
    public static function byDay(array $waves, array $days): array
    {
        $out = [];
        foreach ($days as $d) $out[$d] = ['sent' => 0, 'first' => 0, 'returned' => 0, 'senders' => [], 'receivers' => [], 'waits' => []];
        foreach ($waves as $w) {
            $d = $w['d'];
            if (!isset($out[$d])) continue;
            $out[$d]['sent']++;
            $out[$d]['senders'][$w['f']] = true;
            $out[$d]['receivers'][$w['t']] = true;
            if ($w['b']) continue;
            $out[$d]['first']++;
            if ($w['ret'] !== null) { $out[$d]['returned']++; $out[$d]['waits'][] = $w['ret'] - $w['ts']; }
        }
        foreach ($out as &$x) {
            $x['senders'] = count($x['senders']);
            $x['receivers'] = count($x['receivers']);
            $x['rate'] = self::rate($x['returned'], $x['first']);
            $x['medWait'] = self::median($x['waits']);
            unset($x['waits']);
        }
        unset($x);
        return $out;
    }

    // ── Data ──────────────────────────────────────────────────────────────────────────────────────────────────────

    private static function bounds(string $from, string $to): array
    {
        return [AdminSignups::startOf($from), AdminSignups::startOf(AdminSignups::shift($to, 1))];
    }

    private static function params(bool $noTeam): array
    {
        return $noTeam ? [':team' => implode(',', array_keys(AdminComments::team()))] : [];
    }

    /** Waves between real players created from $fromTs - 7 days (for the returns) to $toTs, with each first wave's return. */
    public static function waves(int $fromTs, int $toTs, bool $noTeam): array
    {
        $tz = self::TZ;
        $st = Database::pdo()->prepare("
            SELECT w.id, w.from_user_id AS f, w.to_user_id AS t, w.is_back AS b, coalesce(w.source, 'members') AS src,
                   extract(epoch FROM w.created_at)::bigint AS ts, (w.created_at AT TIME ZONE '{$tz}')::date::text AS d,
                   (SELECT extract(epoch FROM min(r.created_at))::bigint FROM waves r
                     WHERE r.from_user_id = w.to_user_id AND r.to_user_id = w.from_user_id
                       AND r.created_at > w.created_at AND r.created_at <= w.created_at + interval '7 days') AS ret,
                   upper(coalesce(nullif(uf.home_country, ''), uf.last_seen_country, '')) AS fcc,
                   upper(coalesce(nullif(ut.home_country, ''), ut.last_seen_country, '')) AS tcc
              FROM waves w JOIN users uf ON uf.id = w.from_user_id JOIN users ut ON ut.id = w.to_user_id
             WHERE w.created_at >= to_timestamp(:wa) AND w.created_at < to_timestamp(:wb)
               AND " . AdminComments::real('uf', $noTeam) . " AND " . AdminComments::real('ut', $noTeam) . "
             ORDER BY w.created_at");
        $st->execute([':wa' => $fromTs - self::WINDOW, ':wb' => $toTs] + self::params($noTeam));
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'f' => (string) $r['f'], 't' => (string) $r['t'], 'b' => DailyProofRepository::bool($r['b']),
                                     'src' => (string) $r['src'], 'ts' => (int) $r['ts'], 'd' => (string) $r['d'],
                                     'ret' => $r['ret'] !== null ? (int) $r['ret'] : null, 'fcc' => (string) $r['fcc'], 'tcc' => (string) $r['tcc']],
                         $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** [day => n] of friend requests sent and friendships created between real players. */
    private static function friendsByDay(int $fromTs, int $toTs, bool $noTeam): array
    {
        $tz = self::TZ;
        $pdo = Database::pdo();
        $out = ['requests' => [], 'friends' => []];
        $st = $pdo->prepare("SELECT (r.created_at AT TIME ZONE '{$tz}')::date::text, count(*) FROM friend_requests r
              JOIN users a ON a.id = r.sender_id JOIN users b ON b.id = r.receiver_id
             WHERE r.created_at >= to_timestamp(:fa) AND r.created_at < to_timestamp(:fb) AND " . AdminComments::real('a', $noTeam) . " AND " . AdminComments::real('b', $noTeam) . " GROUP BY 1");
        $st->execute([':fa' => $fromTs, ':fb' => $toTs] + self::params($noTeam));
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$d, $n]) $out['requests'][$d] = (int) $n;
        $st = $pdo->prepare("SELECT (f.created_at AT TIME ZONE '{$tz}')::date::text, count(*) FROM user_friends f
              JOIN users a ON a.id = f.user_id JOIN users b ON b.id = f.friend_id
             WHERE f.user_id < f.friend_id AND f.created_at >= to_timestamp(:fa) AND f.created_at < to_timestamp(:fb)
               AND " . AdminComments::real('a', $noTeam) . " AND " . AdminComments::real('b', $noTeam) . " GROUP BY 1");
        $st->execute([':fa' => $fromTs, ':fb' => $toTs] + self::params($noTeam));
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$d, $n]) $out['friends'][$d] = (int) $n;
        return $out;
    }

    /**
     * What each mutual pair did within 24 hours of the return (either player): {pairs, profile, chat, message, request,
     * friends, photo}. profile_views keeps only each visitor's latest visit, so a visit followed by a later one counts
     * only if the later one is inside the 24 hours too. Also each pair's friendship (for the list): [k => bool].
     */
    public static function funnel(array $mutuals): array
    {
        $keys = ['profile', 'chat', 'message', 'request', 'friends', 'photo'];
        $out = ['pairs' => count($mutuals)] + array_fill_keys($keys, 0);
        $isFriend = [];
        foreach (array_chunk($mutuals, 200) as $chunk) {
            $vals = [];
            $p = [];
            foreach ($chunk as $i => $m) { $vals[] = "(?, ?, to_timestamp(?), ?)"; array_push($p, $m['a'], $m['b'], $m['at'], $i); }
            $st = Database::pdo()->prepare("
                WITH m(a, b, t, i) AS (VALUES " . implode(',', $vals) . ")
                SELECT m.i,
                  EXISTS (SELECT 1 FROM profile_views v WHERE ((v.viewer_id = m.a AND v.target_id = m.b) OR (v.viewer_id = m.b AND v.target_id = m.a))
                          AND v.viewed_at >= m.t AND v.viewed_at < m.t + interval '1 day') AS profile,
                  EXISTS (SELECT 1 FROM conversation_participants p1 JOIN conversation_participants p2 ON p2.conversation_id = p1.conversation_id AND p2.user_id = m.b
                            JOIN conversations c ON c.id = p1.conversation_id
                           WHERE p1.user_id = m.a AND ((c.created_at BETWEEN m.t AND m.t + interval '1 day' AND c.source IS DISTINCT FROM 'welcome')
                              OR EXISTS (SELECT 1 FROM conversation_messages x WHERE x.conversation_id = c.id AND x.created_at BETWEEN m.t AND m.t + interval '1 day'
                                                                               AND x.payload->>'kind' IS DISTINCT FROM 'welcome'))) AS chat,
                  EXISTS (SELECT 1 FROM conversation_participants p1 JOIN conversation_participants p2 ON p2.conversation_id = p1.conversation_id AND p2.user_id = m.b
                            JOIN conversation_messages x ON x.conversation_id = p1.conversation_id
                           WHERE p1.user_id = m.a AND x.sender_id IN (m.a, m.b) AND x.deleted_at IS NULL AND x.created_at BETWEEN m.t AND m.t + interval '1 day'
                             AND x.payload->>'kind' IS DISTINCT FROM 'welcome') AS message,
                  EXISTS (SELECT 1 FROM friend_requests r WHERE ((r.sender_id = m.a AND r.receiver_id = m.b) OR (r.sender_id = m.b AND r.receiver_id = m.a))
                          AND r.created_at BETWEEN m.t AND m.t + interval '1 day') AS request,
                  EXISTS (SELECT 1 FROM user_friends f WHERE f.user_id = m.a AND f.friend_id = m.b AND f.created_at BETWEEN m.t AND m.t + interval '1 day') AS friends,
                  (EXISTS (SELECT 1 FROM daily_votes v JOIN daily_proofs pr ON pr.id = v.proof_id
                           WHERE ((v.voter_user_id = m.a AND pr.user_id = m.b) OR (v.voter_user_id = m.b AND pr.user_id = m.a)) AND v.created_at BETWEEN m.t AND m.t + interval '1 day')
                   OR EXISTS (SELECT 1 FROM photo_comments c JOIN daily_proofs pr ON pr.id = c.photo_id
                           WHERE ((c.user_id = m.a AND pr.user_id = m.b) OR (c.user_id = m.b AND pr.user_id = m.a)) AND c.deleted_at IS NULL AND c.created_at BETWEEN m.t AND m.t + interval '1 day')) AS photo,
                  EXISTS (SELECT 1 FROM user_friends f WHERE f.user_id = m.a AND f.friend_id = m.b) AS friends_now
                FROM m");
            $st->execute($p);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                foreach ($keys as $k) if (DailyProofRepository::bool($r[$k])) $out[$k]++;
                $m = $chunk[(int) $r['i']];
                $isFriend[$m['a'] . '|' . $m['b'] . '|' . $m['day']] = DailyProofRepository::bool($r['friends_now']);
            }
        }
        return ['funnel' => $out, 'friendsNow' => $isFriend];
    }

    /** New accounts of the range: who sent or received a wave within 24 h (the other player real too, as the page counts players), and who was active the next Saigon day. */
    private static function newPlayers(string $from, string $to, bool $noTeam): array
    {
        [$a, $b] = self::bounds($from, $to);
        $tz = self::TZ;
        $st = Database::pdo()->prepare("
            SELECT u.id, u.created_at,
                   EXISTS (SELECT 1 FROM waves w JOIN users o ON o.id = CASE WHEN w.from_user_id = u.id THEN w.to_user_id ELSE w.from_user_id END
                            WHERE (w.from_user_id = u.id OR w.to_user_id = u.id) AND w.created_at < to_timestamp(u.created_at + 86400) AND " . AdminComments::real('o', $noTeam) . ") AS waved,
                   (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date + 1 AS next_day,
                   EXISTS (SELECT 1 FROM user_active_days d WHERE d.user_id = u.id AND d.day = (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date + 1) AS back
              FROM users u
             WHERE u.deleted_at IS NULL AND u.created_at >= :na AND u.created_at < :nb AND " . AdminComments::real('u', $noTeam));
        $st->execute([':na' => $a, ':nb' => $b] + self::params($noTeam));
        $today = AdminSignups::today();
        $o = ['accounts' => 0, 'waved' => 0, 'judged' => ['waved' => 0, 'wavedBack' => 0, 'not' => 0, 'notBack' => 0]];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $w = DailyProofRepository::bool($r['waved']);
            $o['accounts']++;
            if ($w) $o['waved']++;
            // The next day must be over, and active days are recorded from 2026-12-21 on.
            if ((string) $r['next_day'] >= $today || (string) $r['next_day'] < '2026-12-21') continue;
            $back = DailyProofRepository::bool($r['back']);
            if ($w) { $o['judged']['waved']++; if ($back) $o['judged']['wavedBack']++; }
            else { $o['judged']['not']++; if ($back) $o['judged']['notBack']++; }
        }
        return $o;
    }

    /** Players, for the tables and the list: [id => {username, cc, city}]. */
    private static function people(array $ids): array
    {
        if (!$ids) return [];
        $st = Database::pdo()->prepare("SELECT u.id, u.username, upper(coalesce(nullif(u.home_country, ''), u.last_seen_country, '')) AS cc, ch.name AS city
              FROM users u LEFT JOIN channels ch ON ch.id = u.current_city_id WHERE u.id = ANY(string_to_array(?, ','))");
        $st->execute([implode(',', array_unique($ids))]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string) $r['id']] = $r;
        return $out;
    }

    /** The page for a range (Saigon days). */
    public static function stats(string $from, string $to, bool $noTeam): array
    {
        [$a, $b] = self::bounds($from, $to);
        $all = self::waves($a, $b, $noTeam);
        $in = array_values(array_filter($all, fn ($w) => $w['ts'] >= $a));
        $days = [];
        for ($d = $from; $d <= $to; $d = AdminSignups::shift($d, 1)) $days[] = $d;
        $byDay = self::byDay($in, $days);
        $mut = self::mutuals($all, $a, $b);
        foreach ($byDay as $d => &$x) $x['mutual'] = count(array_filter($mut, fn ($m) => $m['day'] === $d));
        unset($x);
        $fr = self::friendsByDay($a, $b, $noTeam);
        foreach ($byDay as $d => &$x) { $x['requests'] = $fr['requests'][$d] ?? 0; $x['friends'] = $fr['friends'][$d] ?? 0; }
        unset($x);
        $f = self::funnel($mut);

        $now = time();
        $first = array_values(array_filter($in, fn ($w) => !$w['b']));
        $src = $cty = $sent = $recv = $retBy = $backBy = [];
        foreach ($in as $w) {
            $l = self::sourceLabel($w['src']);
            $src[$l] ??= ['waves' => 0, 'first' => 0, 'returned' => 0];
            $src[$l]['waves']++;
            $sent[$w['f']] = ($sent[$w['f']] ?? 0) + 1;
            $recv[$w['t']] = ($recv[$w['t']] ?? 0) + 1;
            if ($w['b']) { $backBy[$w['f']] = ($backBy[$w['f']] ?? 0) + 1; continue; }
            $src[$l]['first']++;
            $k = ($w['fcc'] ?: '?') . ' → ' . ($w['tcc'] ?: '?');
            $cty[$k] ??= ['first' => 0, 'returned' => 0];
            $cty[$k]['first']++;
            if ($w['ret'] !== null) { $src[$l]['returned']++; $cty[$k]['returned']++; $retBy[$w['f']] = ($retBy[$w['f']] ?? 0) + 1; }
        }
        uasort($src, fn ($x, $y) => $y['waves'] <=> $x['waves']);
        uasort($cty, fn ($x, $y) => $y['first'] <=> $x['first']);
        arsort($sent);
        arsort($recv);
        $topS = array_slice(array_keys($sent), 0, 10);
        $topR = array_slice(array_keys($recv), 0, 10);
        $today = AdminSignups::today();
        $todayPairs = array_values(array_filter($mut, fn ($m) => $m['day'] === $today && !($f['friendsNow'][$m['a'] . '|' . $m['b'] . '|' . $m['day']] ?? false)));
        // The page's list (owner, 2026-12-26): the waves of the range, newest first (500 at most).
        $latest = array_slice(array_reverse($in), 0, 500);
        $who = self::people(array_merge($topS, $topR, array_column($todayPairs, 'a'), array_column($todayPairs, 'b'), array_column($latest, 'f'), array_column($latest, 't')));
        $old1 = array_filter($first, fn ($w) => $now - $w['ts'] >= 86400);
        $old7 = array_filter($first, fn ($w) => $now - $w['ts'] >= 7 * 86400);
        $tot = ['sent' => count($in), 'first' => count($first), 'returned' => count(array_filter($first, fn ($w) => $w['ret'] !== null)),
                'senders' => count(array_unique(array_column($in, 'f'))), 'receivers' => count(array_unique(array_column($in, 't'))),
                'mutual' => count($mut), 'requests' => array_sum($fr['requests']), 'friends' => array_sum($fr['friends']),
                'medWait' => self::median(array_map(fn ($w) => $w['ret'] - $w['ts'], array_filter($first, fn ($w) => $w['ret'] !== null)))];
        $tot['rate'] = self::rate($tot['returned'], $tot['first']);
        return [
            'from' => $from, 'to' => $to, 'days' => $byDay, 'total' => $tot, 'funnel' => $f['funnel'],
            'sources' => $src, 'countries' => array_slice($cty, 0, 10, true),
            'topSenders' => array_map(fn ($id) => ['id' => $id, 'sent' => $sent[$id], 'received' => $recv[$id] ?? 0, 'returned' => $retBy[$id] ?? 0], $topS),
            'topReceivers' => array_map(fn ($id) => ['id' => $id, 'received' => $recv[$id], 'sent' => $sent[$id] ?? 0, 'back' => $backBy[$id] ?? 0], $topR),
            'unanswered' => [
                'd1' => ['old' => count($old1), 'open' => count(array_filter($old1, fn ($w) => $w['ret'] === null || $w['ret'] - $w['ts'] > 86400))],
                'd7' => ['old' => count($old7), 'open' => count(array_filter($old7, fn ($w) => $w['ret'] === null))],
            ],
            'newPlayers' => self::newPlayers($from, $to, $noTeam),
            'todayPairs' => $todayPairs, 'people' => $who, 'latest' => $latest,
        ];
    }

    /** One side of the tile: mutual pairs today vs yesterday and the 7 days before, the return rate, waves sent, pairs now friends. */
    private static function tileFor(bool $noTeam): array
    {
        $today = AdminSignups::today();
        $from = AdminSignups::shift($today, -7);
        [$a, $b] = self::bounds($from, $today);
        $all = self::waves($a, $b, $noTeam);
        $in = array_values(array_filter($all, fn ($w) => $w['ts'] >= $a));
        $days = [];
        for ($d = $from; $d <= $today; $d = AdminSignups::shift($d, 1)) $days[] = $d;
        $by = self::byDay($in, $days);
        $mut = self::mutuals($all, $a, $b);
        $per = array_map(fn ($d) => count(array_filter($mut, fn ($m) => $m['day'] === $d)), $days);
        $f = self::funnel(array_values(array_filter($mut, fn ($m) => $m['day'] === $today)));
        return ['today' => $per[7], 'yesterday' => $per[6], 'avg7' => array_sum(array_slice($per, 0, 7)) / 7, 'sent' => $by[$today]['sent'],
                'rate' => $by[$today]['rate'], 'first' => $by[$today]['first'], 'returned' => $by[$today]['returned'],
                'friends' => count(array_filter($f['friendsNow']))];
    }

    /** The Dashboard tile (cached 2 minutes): without the team (the page's default) and with it. */
    public static function tile(): array
    {
        return Cache::remember('admin_waves_tile_v1', 120, fn (): array => ['noTeam' => self::tileFor(true), 'all' => self::tileFor(false), 'at' => time()])
            ?? ['error' => 'Waves: not available.'];
    }

    public static function reportLines(): array
    {
        $t = self::tile();
        if (isset($t['error'])) return [$t['error']];
        $p = fn (?float $r) => $r === null ? '–' : round($r * 100) . '%';
        $x = $t['noTeam'];
        return [sprintf('Waves returned today (without the team): %d mutual pair%s (yesterday %d, 7-day average %.1f); %d waves sent, today\'s first waves returned so far %s; %d of today\'s pairs are friends. With the team: %d pairs, %d waves sent.',
            $x['today'], $x['today'] === 1 ? '' : 's', $x['yesterday'], $x['avg7'], $x['sent'], $p($x['rate']), $x['friends'], $t['all']['today'], $t['all']['sent'])];
    }
}
