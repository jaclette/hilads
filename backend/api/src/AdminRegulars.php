<?php

declare(strict_types=1);

/**
 * Community › Users › Most regular players (owner, 2026-12-26): who comes back the most, who is slipping away.
 * Every figure from the database, from the same rules as the pages that already show it:
 * - players: the accounts of Admin › Users (AdminSignups::where); "with the team" only adds the team back;
 * - an active day: the Dashboard's came-back rule (AdminDashboard::activitySql: an app open, recorded from Dec 21, or
 *   something done that day: a photo, a like, a comment, a chat or private message, a city arrival);
 * - photos, likes, comments, waves: as Growth counts them (photos not seeded, demo or suggestions; comments not
 *   deleted; waves to real players); friends: user_friends rows with a real player.
 * Saigon days (UTC+7). Cached 5 minutes per period (the page shows when it was computed).
 */
final class AdminRegulars
{
    public const TZ = 'Asia/Ho_Chi_Minh';
    public const CAMPAIGN_START = '2026-12-17';
    public const TOP = 30;
    private const CACHE_S = 300;

    // ── Pure (tests/AdminRegularsTest.php) ────────────────────────────────────────────────────────────────────────

    /** [current, longest] runs of consecutive days in $days ([day => true]); the current run may end yesterday. */
    public static function streaks(array $days, string $today): array
    {
        $ds = array_keys($days);
        sort($ds);
        $longest = 0; $run = 0; $prev = null;
        foreach ($ds as $d) {
            $run = ($prev !== null && AdminSignups::shift($prev, 1) === $d) ? $run + 1 : 1;
            $longest = max($longest, $run);
            $prev = $d;
        }
        $cur = 0;
        $d = isset($days[$today]) ? $today : AdminSignups::shift($today, -1);
        while (isset($days[$d])) { $cur++; $d = AdminSignups::shift($d, -1); }
        return [$cur, $longest];
    }

    /** The bucket of a count of active days out of 7 (0 = none). */
    public static function bucket(int $n): string
    {
        return match (true) { $n <= 0 => '', $n === 1 => '1 day', $n === 2 => '2 days', $n <= 4 => '3–4 days', $n <= 6 => '5–6 days', default => 'Every day' };
    }

    /**
     * Per day of $days, from [uid => [day => true]] and [uid => sign-up day]:
     * - buckets: the players active in the 7 days ending that day, by how many of those days;
     * - mix: the players active that day: new (signed up that day), returning (active in the 7 days before),
     *   reactivated (not active in the 7 days before).
     */
    public static function daily(array $active, array $signup, array $days): array
    {
        $names = ['1 day', '2 days', '3–4 days', '5–6 days', 'Every day'];
        $out = [];
        foreach ($days as $d) $out[$d] = ['buckets' => array_fill_keys($names, 0), 'new' => 0, 'returning' => 0, 'reactivated' => 0];
        foreach ($active as $uid => $set) {
            foreach ($days as $d) {
                $n = 0; $before = false;
                for ($i = 0; $i < 7; $i++) if (isset($set[AdminSignups::shift($d, -$i)])) $n++;
                if ($n > 0) $out[$d]['buckets'][self::bucket($n)]++;
                if (!isset($set[$d])) continue;
                for ($i = 1; $i <= 7 && !$before; $i++) if (isset($set[AdminSignups::shift($d, -$i)])) $before = true;
                if (($signup[$uid] ?? null) === $d) $out[$d]['new']++;
                elseif ($before) $out[$d]['returning']++;
                else $out[$d]['reactivated']++;
            }
        }
        return $out;
    }

    /** Per week (Monday => [lost, of]): players active the week before and not that week, of those active the week before. */
    public static function lost(array $active, array $weeks): array
    {
        $out = [];
        foreach ($weeks as $w) $out[$w] = [0, 0];
        foreach ($active as $set) {
            $in = [];
            foreach ($set as $d => $_) $in[AdminGrowth::weekOf((string) $d)] = true;
            foreach ($weeks as $w) {
                if (!isset($in[AdminSignups::shift($w, -7)])) continue;
                $out[$w][1]++;
                if (!isset($in[$w])) $out[$w][0]++;
            }
        }
        return $out;
    }

    /**
     * Slipping away: active on at least 3 days of the week two weeks ago (days -20 to -14) and on none since (-13 to
     * today). [uid => [days in that week, last active day]].
     */
    public static function slipping(array $active, string $today): array
    {
        $out = [];
        foreach ($active as $uid => $set) {
            $n = 0; $since = false; $last = null;
            foreach ($set as $d => $_) {
                $d = (string) $d;
                if ($d >= AdminSignups::shift($today, -20) && $d <= AdminSignups::shift($today, -14)) $n++;
                if ($d >= AdminSignups::shift($today, -13)) $since = true;
                if ($last === null || $d > $last) $last = $d;
            }
            if ($n >= 3 && !$since) $out[(string) $uid] = [$n, $last];
        }
        return $out;
    }

    /** Number of days from $a to $b, both counted. */
    public static function span(string $a, string $b): int
    {
        return $b < $a ? 0 : (int) round((strtotime("{$b} 12:00 UTC") - strtotime("{$a} 12:00 UTC")) / 86400) + 1;
    }

    // ── Data ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public static function stats(string $from, string $to, bool $noTeam): array
    {
        $key = 'admin_regulars_v1_' . md5("{$from}|{$to}|" . ($noTeam ? 1 : 0));
        return Cache::remember($key, self::CACHE_S, fn () => self::compute($from, $to, $noTeam) + ['at' => time()]) ?? ['error' => 'Regular players: not available.'];
    }

    private static function compute(string $from, string $to, bool $noTeam): array
    {
        $pdo = Database::pdo();
        $tz = self::TZ;
        $today = AdminSignups::today();
        $team = $noTeam ? implode(',', array_keys(AdminComments::team())) : '';

        // The players (Admin › Users' accounts; with the team: the team back).
        [$w, $wp] = $noTeam ? AdminSignups::where() : ["u.deleted_at IS NULL AND " . AdminComments::real('u', false), []];
        $st = $pdo->prepare("SELECT u.id, u.username, u.display_name, u.created_at, u.last_seen_at, u.last_seen_platform,
                                    s.country, s.platform, s.utm::text AS utm
                               FROM users u LEFT JOIN user_signups s ON s.user_id = u.id WHERE {$w}");
        $st->execute($wp);
        $people = []; $signup = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (string) $r['id'];
            $people[$id] = $r;
            $signup[$id] = (new DateTimeImmutable('@' . (int) $r['created_at']))->setTimezone(new DateTimeZone($tz))->format('Y-m-d');
        }
        $ids = implode(',', array_keys($people));

        // The charts cover the period, 28 days at least; the history behind them: the week before, the slipping window.
        $cFrom = min($from, AdminSignups::shift($to, -27));
        $hFrom = min(AdminSignups::shift(AdminGrowth::weekOf($cFrom), -7), AdminSignups::shift($cFrom, -7), AdminSignups::shift($today, -20));
        $since = "'" . $hFrom . " 00:00:00+07:00'::timestamptz - interval '1 day'";
        $st = $pdo->prepare("SELECT a.id, a.d::text FROM (" . AdminDashboard::activitySql($since) . ") a
                              WHERE a.d >= ?::date AND a.d <= ?::date AND a.id = ANY(string_to_array(?, ','))");
        $st->execute([$hFrom, $today, $ids]);
        $active = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $d]) $active[(string) $id][$d] = true;

        // Photo days, all time (the streaks), and the period's photos.
        $st = $pdo->prepare("SELECT p.user_id, (p.created_at AT TIME ZONE '{$tz}')::date::text AS d, count(*) FROM daily_proofs p
                              WHERE p.user_id = ANY(string_to_array(?, ',')) AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false)
                                AND NOT coalesce(p.is_suggestion, false) GROUP BY 1, 2");
        $st->execute([$ids]);
        $photoDays = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $d]) $photoDays[(string) $id][$d] = true;

        // The period's likes, comments, waves (to real players), and the friends now (with a real player).
        $rt = AdminComments::real('ut', $noTeam);
        $p = [':ds' => $from . ' 00:00:00+07:00', ':de' => AdminSignups::shift($to, 1) . ' 00:00:00+07:00', ':ids' => $ids];
        if ($noTeam) $p[':team'] = $team;
        $st = $pdo->prepare("
            SELECT 'like' AS k, voter_user_id AS uid, count(*) FROM daily_votes
             WHERE created_at >= :ds::timestamptz AND created_at < :de::timestamptz AND voter_user_id = ANY(string_to_array(:ids, ',')) GROUP BY 1, 2
            UNION ALL
            SELECT 'comment', user_id, count(*) FROM photo_comments
             WHERE deleted_at IS NULL AND created_at >= :ds::timestamptz AND created_at < :de::timestamptz AND user_id = ANY(string_to_array(:ids, ',')) GROUP BY 1, 2
            UNION ALL
            SELECT 'wave', w.from_user_id, count(*) FROM waves w JOIN users ut ON ut.id = w.to_user_id
             WHERE w.created_at >= :ds::timestamptz AND w.created_at < :de::timestamptz AND w.from_user_id = ANY(string_to_array(:ids, ',')) AND {$rt} GROUP BY 1, 2
            UNION ALL
            SELECT 'friend', f.user_id, count(*) FROM user_friends f JOIN users ut ON ut.id = f.friend_id
             WHERE f.user_id = ANY(string_to_array(:ids, ',')) AND ut.deleted_at IS NULL AND {$rt} GROUP BY 1, 2");
        $st->execute($p);
        $counts = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$k, $id, $n]) $counts[(string) $id][$k] = (int) $n;

        // The rows.
        $rows = [];
        foreach ($people as $id => $r) {
            $act = 0; $photo = 0;
            foreach ($active[$id] ?? [] as $d => $_) if ($d >= $from && $d <= $to) $act++;
            foreach ($photoDays[$id] ?? [] as $d => $_) if ($d >= $from && $d <= $to) $photo++;
            if ($act === 0) continue;
            $possible = self::span(max($from, $signup[$id]), min($to, $today));
            [$cur, $long] = self::streaks($photoDays[$id] ?? [], $today);
            $utm = $r['utm'] ? json_decode((string) $r['utm'], true) : null;
            $rows[$id] = [
                'id' => $id, 'username' => (string) ($r['username'] ?? ''), 'name' => (string) ($r['display_name'] ?? ''),
                'active' => $act, 'possible' => $possible, 'share' => $possible > 0 ? $act / $possible : null,
                'photoDays' => $photo, 'streak' => $cur, 'longest' => $long,
                'likes' => $counts[$id]['like'] ?? 0, 'comments' => $counts[$id]['comment'] ?? 0, 'waves' => $counts[$id]['wave'] ?? 0, 'friends' => $counts[$id]['friend'] ?? 0,
                'signup' => $signup[$id], 'country' => (string) ($r['country'] ?? ''), 'platform' => (string) (($r['platform'] ?? '') ?: ($r['last_seen_platform'] ?? '')),
                'source' => AdminGrowth::adSource(is_array($utm) ? $utm : null), 'seen' => $r['last_seen_at'] ? strtotime((string) $r['last_seen_at']) : null,
            ];
        }
        uasort($rows, fn ($a, $b) => [$b['active'], $b['photoDays'], $b['likes'] + $b['comments']] <=> [$a['active'], $a['photoDays'], $a['likes'] + $a['comments']]);

        // Slipping away, with what each did last.
        $slip = [];
        foreach (self::slipping($active, $today) as $id => [$n, $last]) {
            $r = $people[$id];
            $utm = $r['utm'] ? json_decode((string) $r['utm'], true) : null;
            $slip[$id] = ['id' => $id, 'username' => (string) ($r['username'] ?? ''), 'name' => (string) ($r['display_name'] ?? ''),
                'daysThen' => $n, 'last' => $last, 'did' => 'Opened the app', 'signup' => $signup[$id], 'country' => (string) ($r['country'] ?? ''),
                'platform' => (string) (($r['platform'] ?? '') ?: ($r['last_seen_platform'] ?? '')), 'source' => AdminGrowth::adSource(is_array($utm) ? $utm : null),
                'photoDays' => count($photoDays[$id] ?? []), 'seen' => $r['last_seen_at'] ? strtotime((string) $r['last_seen_at']) : null];
        }
        if ($slip) {
            $st = $pdo->prepare("SELECT DISTINCT ON (uid) uid, what, (t AT TIME ZONE '{$tz}')::date::text FROM (
                    SELECT user_id AS uid, 'Posted a photo' AS what, created_at AS t FROM daily_proofs WHERE user_id = ANY(string_to_array(:s, ',')) AND NOT coalesce(is_seed, false) AND NOT coalesce(is_demo, false)
                    UNION ALL SELECT voter_user_id, 'Liked a photo', created_at FROM daily_votes WHERE voter_user_id = ANY(string_to_array(:s, ','))
                    UNION ALL SELECT user_id, 'Wrote a comment', created_at FROM photo_comments WHERE user_id = ANY(string_to_array(:s, ','))
                    UNION ALL SELECT from_user_id, 'Sent a wave', created_at FROM waves WHERE from_user_id = ANY(string_to_array(:s, ','))
                    UNION ALL SELECT user_id, 'Wrote in a city chat', created_at FROM messages WHERE user_id = ANY(string_to_array(:s, ',')) AND (type = 'text' OR type = 'image')
                    UNION ALL SELECT sender_id, 'Sent a private message', created_at FROM conversation_messages WHERE sender_id = ANY(string_to_array(:s, ','))
                ) x ORDER BY uid, t DESC");
            $st->execute([':s' => implode(',', array_keys($slip))]);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $what, $d]) {
                // Something done on the last active day; an earlier action means the last day was only an app open.
                if (isset($slip[$id]) && $d === $slip[$id]['last']) $slip[$id]['did'] = $what;
            }
            uasort($slip, fn ($a, $b) => [$b['daysThen'], $b['last']] <=> [$a['daysThen'], $a['last']]);
        }

        // The charts, for every player of the list's rules.
        $days = [];
        for ($d = $cFrom; $d <= $to; $d = AdminSignups::shift($d, 1)) $days[] = $d;
        $weeks = [];
        for ($wk = AdminGrowth::weekOf($cFrom); $wk <= $to; $wk = AdminSignups::shift($wk, 7)) $weeks[] = $wk;

        return [
            'from' => $from, 'to' => $to, 'today' => $today, 'players' => count($people), 'activeInPeriod' => count($rows),
            'rows' => $rows, 'slipping' => $slip, 'days' => $days, 'weeks' => $weeks,
            'daily' => self::daily($active, $signup, $days), 'lost' => self::lost($active, $weeks),
        ];
    }

    /** One player's active days and photo days (Saigon days) from $from: [active => [d => true], photo => [d => true]]. */
    public static function calendar(string $uid, string $from): array
    {
        $tz = self::TZ;
        $pdo = Database::pdo();
        $since = "'" . $from . " 00:00:00+07:00'::timestamptz - interval '1 day'";
        $st = $pdo->prepare("SELECT a.d::text FROM (" . AdminDashboard::activitySql($since) . ") a WHERE a.id = ? AND a.d >= ?::date");
        $st->execute([$uid, $from]);
        $active = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
        $st = $pdo->prepare("SELECT DISTINCT (created_at AT TIME ZONE '{$tz}')::date::text FROM daily_proofs
                              WHERE user_id = ? AND created_at >= ?::timestamptz AND NOT coalesce(is_seed, false) AND NOT coalesce(is_demo, false) AND NOT coalesce(is_suggestion, false)");
        $st->execute([$uid, $from . ' 00:00:00+07:00']);
        $photo = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
        return ['active' => $active, 'photo' => $photo];
    }
}
