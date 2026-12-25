<?php

declare(strict_types=1);

/**
 * Photo comment stats (owner, 2026-12-25): the one source for the Dashboard tile "Players who commented today", the
 * Stats block of Moderation › Comments (photo comments) and the daily report line (/admin/comments?format=report).
 *
 * - Real players, as the Comments page counts them: not seeded, demo, a store review account or @hilads; deleted
 *   comments out (hidden ones stay: they were written).
 * - "Without the team": also without @jaclette and the internal and tester lists (AdminFriends::people: the internal
 *   accounts, contest testers, ANALYTICS_INTERNAL_USERNAMES, test_e2e sign-ups).
 * - A reply = a comment answering another comment (reply_to_comment_id) or naming someone (a mention); else a first
 *   comment. A comment "got a reply" when someone else answered it or named its author after it on the same photo.
 * - Photos: posted that day (seeds, demos and Hilads suggestions out), by a real player.
 * - Likers: daily_votes; players who opened a photo: daily_proof_views (recorded once per player and photo, the first time).
 * - Countries: the player's home country, else the country they were last seen in. Language: the account's app language.
 * - Saigon days (UTC+7).
 */
final class AdminComments
{
    public const TZ = 'Asia/Ho_Chi_Minh';

    // ── Who counts ────────────────────────────────────────────────────────────────────────────────────────────────

    /** The team: [user id => username] (@jaclette, the internal and tester lists, test_e2e sign-ups). */
    public static function team(): array
    {
        [$ex, $jac] = AdminFriends::people();
        if ($jac !== null) $ex[$jac] = true;
        $ids = array_map('strval', array_keys($ex));
        if (!$ids) return [];
        $st = Database::pdo()->prepare("SELECT id, username FROM users WHERE id = ANY(string_to_array(?, ','))
                                         AND NOT coalesce(is_fake, false) AND NOT coalesce(is_demo, false) AND NOT coalesce(is_review, false)
                                         AND username IS DISTINCT FROM 'hilads' ORDER BY lower(username)");
        $st->execute([implode(',', $ids)]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $u]) $out[(string) $id] = (string) ($u ?? '');
        return $out;
    }

    /** SQL: user alias $a is a real player (and, $noTeam, not in the team: the :team param, comma-joined ids). */
    public static function real(string $a, bool $noTeam): string
    {
        return "(NOT coalesce({$a}.is_fake, false) AND NOT coalesce({$a}.is_demo, false) AND NOT coalesce({$a}.is_review, false)"
             . " AND {$a}.username IS DISTINCT FROM 'hilads'" . ($noTeam ? " AND {$a}.id <> ALL(string_to_array(:team, ','))" : '') . ')';
    }

    private static function params(string $from, string $to, bool $noTeam): array
    {
        $p = [':ds' => $from . ' 00:00:00+07:00', ':de' => AdminSignups::shift($to, 1) . ' 00:00:00+07:00'];
        if ($noTeam) $p[':team'] = implode(',', array_keys(self::team()));
        return $p;
    }

    private static function day(string $col): string
    {
        return "({$col} AT TIME ZONE '" . self::TZ . "')::date::text";
    }

    /** Range used by the Stats block: the page's range when it spans days, else the 30 days ending on it. */
    public static function statsRange(string $from, string $to): array
    {
        return $from === $to ? [AdminSignups::shift($to, -29), $to] : [$from, $to];
    }

    // ── Pure (tests/AdminCommentsTest.php) ────────────────────────────────────────────────────────────────────────

    /** Share of comments by the 3 most active commenters, from [user => count]. null without comments. */
    public static function topShare(array $byUser, int $top = 3): ?float
    {
        $all = array_sum($byUser);
        if ($all === 0) return null;
        rsort($byUser);
        return array_sum(array_slice($byUser, 0, $top)) / $all;
    }

    /** Median of a list of numbers, null when empty. */
    public static function median(array $xs): ?float
    {
        if (!$xs) return null;
        sort($xs);
        $n = count($xs);
        return $n % 2 ? (float) $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
    }

    /** "+3 vs yesterday"-style pieces for the tile: [today, yesterday, avg7, change vs yesterday, change vs avg (ratio, null when 0)]. */
    public static function compare(int $today, int $yesterday, array $week): array
    {
        $avg = $week ? array_sum($week) / count($week) : 0.0;
        return ['today' => $today, 'yesterday' => $yesterday, 'avg7' => $avg, 'vsYesterday' => $today - $yesterday,
                'vsAvg' => $avg > 0 ? ($today - $avg) / $avg : null];
    }

    // ── Data ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Real comments in the range: rows {id, user_id, photo_id, author_id, d, ts, is_reply, reply_after (s, null = none)}. */
    private static function comments(string $from, string $to, bool $noTeam): array
    {
        $ru = self::real('u', $noTeam);
        $rr = self::real('ur', $noTeam);
        $st = Database::pdo()->prepare("
            SELECT c.id, c.user_id, c.photo_id, p.user_id AS author_id, " . self::day('c.created_at') . " AS d,
                   extract(epoch FROM c.created_at)::bigint AS ts,
                   (c.reply_to_comment_id IS NOT NULL OR EXISTS (SELECT 1 FROM photo_comment_mentions m WHERE m.comment_id = c.id)) AS is_reply,
                   (SELECT extract(epoch FROM min(r.created_at) - c.created_at)::bigint
                      FROM photo_comments r JOIN users ur ON ur.id = r.user_id
                     WHERE r.photo_id = c.photo_id AND r.deleted_at IS NULL AND r.created_at > c.created_at AND r.user_id <> c.user_id AND {$rr}
                       AND (r.reply_to_comment_id = c.id OR EXISTS (SELECT 1 FROM photo_comment_mentions m2 WHERE m2.comment_id = r.id AND m2.mentioned_user_id = c.user_id))) AS reply_after,
                   coalesce(u.home_country, u.last_seen_country) AS cc, coalesce(a.home_country, a.last_seen_country) AS acc,
                   nullif(u.locale, '') AS lang, nullif(a.locale, '') AS alang
              FROM photo_comments c JOIN users u ON u.id = c.user_id JOIN daily_proofs p ON p.id = c.photo_id LEFT JOIN users a ON a.id = p.user_id
             WHERE c.deleted_at IS NULL AND c.created_at >= :ds::timestamptz AND c.created_at < :de::timestamptz AND {$ru}
             ORDER BY c.created_at");
        $st->execute(self::params($from, $to, $noTeam));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** [day => distinct players] for a table of player actions (user column, time column). */
    public static function distinctByDay(string $table, string $userCol, string $timeCol, string $from, string $to, bool $noTeam): array
    {
        $st = Database::pdo()->prepare("SELECT " . self::day("t.{$timeCol}") . " AS d, count(DISTINCT t.{$userCol}) AS n
              FROM {$table} t JOIN users u ON u.id = t.{$userCol}
             WHERE t.{$timeCol} >= :ds::timestamptz AND t.{$timeCol} < :de::timestamptz AND " . self::real('u', $noTeam) . " GROUP BY 1");
        $st->execute(self::params($from, $to, $noTeam));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$d, $n]) $out[$d] = (int) $n;
        return $out;
    }

    /** [day => {photos, commented, byOthers}] for photos posted that day. */
    public static function photosByDay(string $from, string $to, bool $noTeam): array
    {
        $rc = self::real('uc', $noTeam);
        $st = Database::pdo()->prepare("
            SELECT " . self::day('p.created_at') . " AS d, count(*) AS photos,
                   count(*) FILTER (WHERE EXISTS (SELECT 1 FROM photo_comments c JOIN users uc ON uc.id = c.user_id WHERE c.photo_id = p.id AND c.deleted_at IS NULL AND {$rc})) AS commented,
                   count(*) FILTER (WHERE EXISTS (SELECT 1 FROM photo_comments c JOIN users uc ON uc.id = c.user_id WHERE c.photo_id = p.id AND c.deleted_at IS NULL AND c.user_id <> p.user_id AND {$rc})) AS by_others
              FROM daily_proofs p JOIN users u ON u.id = p.user_id
             WHERE p.created_at >= :ds::timestamptz AND p.created_at < :de::timestamptz
               AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false) AND NOT coalesce(p.is_suggestion, false) AND " . self::real('u', $noTeam) . "
             GROUP BY 1");
        $st->execute(self::params($from, $to, $noTeam));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['d']] = ['photos' => (int) $r['photos'], 'commented' => (int) $r['commented'], 'byOthers' => (int) $r['by_others']];
        return $out;
    }

    /**
     * The Stats block for a range: per day (a–e) and the range's totals and tables.
     * {days: [d => {...}], total: {...}, top: [...], pairs: [...], langs: [...], newPlayers: {...}}
     */
    public static function stats(string $from, string $to, bool $noTeam): array
    {
        $rows = self::comments($from, $to, $noTeam);
        $likers = self::distinctByDay('daily_votes', 'voter_user_id', 'created_at', $from, $to, $noTeam);
        $openers = self::distinctByDay('daily_proof_views', 'user_id', 'viewed_at', $from, $to, $noTeam);
        $photos = self::photosByDay($from, $to, $noTeam);

        $days = [];
        for ($d = $from; $d <= $to; $d = AdminSignups::shift($d, 1)) {
            $days[$d] = ['comments' => 0, 'first' => 0, 'replies' => 0, 'commenters' => 0, 'likers' => $likers[$d] ?? 0, 'openers' => $openers[$d] ?? 0,
                         'photos' => $photos[$d]['photos'] ?? 0, 'commented' => $photos[$d]['commented'] ?? 0, 'byOthers' => $photos[$d]['byOthers'] ?? 0,
                         'gotReply' => 0, 'medReply' => null, 'top3' => null];
        }
        $byDayUser = $byDayWait = [];
        foreach ($rows as $r) {
            $d = $r['d'];
            if (!isset($days[$d])) continue;
            $days[$d]['comments']++;
            $days[$d][self::bool($r['is_reply']) ? 'replies' : 'first']++;
            $byDayUser[$d][$r['user_id']] = ($byDayUser[$d][$r['user_id']] ?? 0) + 1;
            if ($r['reply_after'] !== null) { $days[$d]['gotReply']++; $byDayWait[$d][] = (int) $r['reply_after']; }
        }
        foreach ($days as $d => &$x) {
            $x['commenters'] = count($byDayUser[$d] ?? []);
            $x['top3'] = self::topShare($byDayUser[$d] ?? []);
            $u = $byDayUser[$d] ?? [];
            rsort($u);
            $x['top3n'] = array_sum(array_slice($u, 0, 3));   // the comments behind top3 (the chart's hover box)
            $x['medReply'] = self::median($byDayWait[$d] ?? []);
        }
        unset($x);

        // The range.
        $byUser = $photosOf = $repliesTo = [];
        $waits = [];
        $got = 0;
        foreach ($rows as $r) {
            $u = $r['user_id'];
            $byUser[$u] = ($byUser[$u] ?? 0) + 1;
            $photosOf[$u][$r['photo_id']] = true;
            if ($r['reply_after'] !== null) { $got++; $waits[] = (int) $r['reply_after']; }
        }
        // Replies received: comments in the range by someone else answering one of the player's comments or naming them.
        $rr = self::real('u', $noTeam);
        $st = Database::pdo()->prepare("
            SELECT t.uid, count(*) FROM (
              SELECT DISTINCT r.id, o.user_id AS uid FROM photo_comments r JOIN users u ON u.id = r.user_id JOIN photo_comments o ON o.id = r.reply_to_comment_id
               WHERE r.deleted_at IS NULL AND r.created_at >= :ds::timestamptz AND r.created_at < :de::timestamptz AND o.user_id <> r.user_id AND {$rr}
              UNION
              SELECT DISTINCT r.id, m.mentioned_user_id FROM photo_comments r JOIN users u ON u.id = r.user_id JOIN photo_comment_mentions m ON m.comment_id = r.id
               WHERE r.deleted_at IS NULL AND r.created_at >= :ds::timestamptz AND r.created_at < :de::timestamptz AND m.mentioned_user_id <> r.user_id AND {$rr}
            ) t GROUP BY t.uid");
        $st->execute(self::params($from, $to, $noTeam));
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$uid, $c]) $repliesTo[(string) $uid] = (int) $c;

        arsort($byUser);
        $topIds = array_slice(array_keys($byUser), 0, 15);
        $names = self::usernames(array_map('strval', $topIds));
        $top = array_map(fn ($u) => ['id' => (string) $u, 'username' => $names[(string) $u] ?? '?', 'comments' => $byUser[$u],
                                     'photos' => count($photosOf[$u]), 'replies' => $repliesTo[(string) $u] ?? 0], $topIds);

        $pairs = $langs = [];
        foreach ($rows as $r) {
            if ($r['author_id'] !== null && $r['author_id'] !== $r['user_id']) {
                $k = strtoupper((string) ($r['cc'] ?: '?')) . ' → ' . strtoupper((string) ($r['acc'] ?: '?'));
                $pairs[$k] = ($pairs[$k] ?? 0) + 1;
            }
            $l = strtolower((string) ($r['lang'] ?: '?'));
            $langs[$l] ??= ['comments' => 0, 'known' => 0, 'other' => 0];
            $langs[$l]['comments']++;
            if ($r['lang'] && $r['alang'] && $r['author_id'] !== $r['user_id']) {
                $langs[$l]['known']++;
                if (strtolower($r['lang']) !== strtolower($r['alang'])) $langs[$l]['other']++;
            }
        }
        arsort($pairs);
        uasort($langs, fn ($a, $b) => $b['comments'] <=> $a['comments']);

        $n = count($rows);
        return [
            'from' => $from, 'to' => $to, 'days' => $days,
            'total' => ['comments' => $n, 'first' => array_sum(array_column($days, 'first')), 'replies' => array_sum(array_column($days, 'replies')),
                        'commenters' => count($byUser), 'likers' => self::distinct('daily_votes', 'voter_user_id', 'created_at', $from, $to, $noTeam),
                        'openers' => self::distinct('daily_proof_views', 'user_id', 'viewed_at', $from, $to, $noTeam),
                        'photos' => array_sum(array_column($days, 'photos')), 'commented' => array_sum(array_column($days, 'commented')),
                        'byOthers' => array_sum(array_column($days, 'byOthers')), 'gotReply' => $got, 'medReply' => self::median($waits),
                        'top3' => self::topShare($byUser)],
            'top' => $top, 'pairs' => array_slice($pairs, 0, 10, true), 'langs' => $langs,
            'newPlayers' => self::newPlayers($from, $to, $noTeam),
        ];
    }

    private static function distinct(string $table, string $userCol, string $timeCol, string $from, string $to, bool $noTeam): int
    {
        $st = Database::pdo()->prepare("SELECT count(DISTINCT t.{$userCol}) FROM {$table} t JOIN users u ON u.id = t.{$userCol}
             WHERE t.{$timeCol} >= :ds::timestamptz AND t.{$timeCol} < :de::timestamptz AND " . self::real('u', $noTeam));
        $st->execute(self::params($from, $to, $noTeam));
        return (int) $st->fetchColumn();
    }

    /** Accounts created in the range: of those at least 24 h / 7 days old, how many wrote a comment within 24 h / 7 days. */
    private static function newPlayers(string $from, string $to, bool $noTeam): array
    {
        $now = time();
        $st = Database::pdo()->prepare("
            SELECT u.created_at,
                   (SELECT extract(epoch FROM min(c.created_at))::bigint FROM photo_comments c WHERE c.user_id = u.id AND c.deleted_at IS NULL) AS first_c
              FROM users u
             WHERE u.deleted_at IS NULL AND u.created_at >= :fa AND u.created_at < :fb AND " . self::real('u', $noTeam));
        $p = [':fa' => AdminSignups::startOf($from), ':fb' => AdminSignups::startOf(AdminSignups::shift($to, 1))];
        if ($noTeam) $p[':team'] = implode(',', array_keys(self::team()));
        $st->execute($p);
        $o = ['accounts' => 0, 'old1' => 0, 'day1' => 0, 'old7' => 0, 'day7' => 0];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$c, $f]) {
            $c = (int) $c;
            $after = $f !== null ? (int) $f - $c : null;
            $o['accounts']++;
            if ($now - $c >= 86400) { $o['old1']++; if ($after !== null && $after <= 86400) $o['day1']++; }
            if ($now - $c >= 7 * 86400) { $o['old7']++; if ($after !== null && $after <= 7 * 86400) $o['day7']++; }
        }
        return $o;
    }

    private static function usernames(array $ids): array
    {
        if (!$ids) return [];
        $st = Database::pdo()->prepare("SELECT id, username FROM users WHERE id = ANY(string_to_array(?, ','))");
        $st->execute([implode(',', $ids)]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $u]) $out[(string) $id] = (string) ($u ?? '');
        return $out;
    }

    private static function bool(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 1 || $v === '1';
    }

    // ── The tile and the report ───────────────────────────────────────────────────────────────────────────────────

    /** The Dashboard tile, cached 2 minutes: players who commented today vs yesterday and the 7 days before, with and without the team. */
    public static function tile(): array
    {
        return Cache::remember('admin_comments_tile_v1', 120, function (): array {
            $today = AdminSignups::today();
            $from = AdminSignups::shift($today, -7);
            $out = [];
            foreach (['all' => false, 'noTeam' => true] as $k => $noTeam) {
                $s = self::stats($from, $today, $noTeam);
                $c = array_column($s['days'], 'commenters');
                $out[$k] = self::compare($c[7], $c[6], array_slice($c, 0, 7)) + [
                    'comments' => $s['days'][$today]['comments'], 'photos' => $s['days'][$today]['photos'], 'commented' => $s['days'][$today]['commented'],
                ];
            }
            return $out;
        }) ?? ['error' => 'Comments: not available.'];
    }

    /** The daily report's lines (same numbers as the tile). */
    public static function reportLines(): array
    {
        $t = self::tile();
        if (isset($t['error'])) return [$t['error']];
        $a = $t['all'];
        $b = $t['noTeam'];
        $pc = fn (int $p, int $w) => $w ? round(100 * $p / $w) . '%' : '–';
        return [
            sprintf('Players who commented today: %d (yesterday %d, 7-day average %.1f); without the team: %d.', $a['today'], $a['yesterday'], $a['avg7'], $b['today']),
            sprintf('Comments today: %d; today\'s photos with a comment: %s (%d of %d).', $a['comments'], $pc($a['commented'], $a['photos']), $a['commented'], $a['photos']),
        ];
    }
}
