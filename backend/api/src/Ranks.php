<?php

declare(strict_types=1);

require_once __DIR__ . '/Ordinal.php';

/**
 * The Ranks tab (V6): players (Most Local points), cities (the race: photos,
 * players, likes) and photos (most liked), for today, this week or all time
 * (photos also yesterday's official results), in a city or the World.
 * Movement is "since yesterday": the rank the same ranking gave without the
 * last day (week: without today's challenge; all time: without the last 24
 * hours). Rankings are cached a short while; "me" is computed per caller.
 * The older /leaderboard endpoints stay for older apps.
 */
final class Ranks
{
    public const CACHE_TTL = 45;

    /**
     * Fresh rankings (owner, 2026-12-21: a new photo took up to 45 s to show, the cache had no invalidation).
     * Every write that changes a ranking (a photo approved, removed or rejected, a like, points) calls bump():
     * the next read builds new rankings. $fresh (pull to refresh, ?fresh=1) skips the cache for this request.
     */
    public static bool $fresh = false;
    private static ?string $gen = null;

    public static function bump(): void
    {
        self::$gen = bin2hex(random_bytes(4));
        Cache::set('ranks_gen_v1', ['g' => self::$gen], 2 * 86400);
    }

    private static function gen(): string
    {
        return self::$gen ??= (string) (Cache::get('ranks_gen_v1')['g'] ?? '0');
    }

    /** Cache::remember on a generation-scoped key; recomputed (and stored) when $fresh. */
    private static function remember(string $key, callable $producer): array
    {
        $key .= '_' . self::gen();
        if (self::$fresh) {
            $v = $producer();
            Cache::set($key, $v, self::CACHE_TTL);
            return $v;
        }
        return Cache::remember($key, self::CACHE_TTL, $producer) ?? [];
    }
    public const PERIODS   = ['today', 'yesterday', 'week', 'season', 'alltime'];

    /** Challenge dates of a period: [from, to], or null for all time. */
    public static function dates(string $period, string $today): ?array
    {
        $d = new DateTimeImmutable($today, new DateTimeZone('UTC'));
        return match ($period) {
            'today'     => [$today, $today],
            'yesterday' => [$d->modify('-1 day')->format('Y-m-d'), $d->modify('-1 day')->format('Y-m-d')],
            'week'      => Spots::week($today),
            // Scoring v2: the season = the calendar month of the challenge dates.
            'season'    => [substr($today, 0, 7) . '-01', $today],
            default     => null,
        };
    }

    /** Ranks by a score, ties broken by the order given: [key => rank] (1-based), zero scores left out. */
    public static function rankBy(array $rows, string $key, string $scoreField): array
    {
        $out  = [];
        $rank = 0;
        foreach ($rows as $r) {
            if ((float) ($r[$scoreField] ?? 0) <= 0) continue;
            $out[(string) $r[$key]] = ++$rank;
        }
        return $out;
    }

    // ── Players ─────────────────────────────────────────────────────────────

    /**
     * Every ranked player of the period: [{id, display_name, username, thumb, home_city_id, current_city_id,
     * city_name, city_country, points, prev_points, podiums, days}], best first. Ties: more podiums, then
     * more days played, then the first to reach the score (scoring v2). The season counts the v2 kinds
     * (config season_kinds: no votes); today / week the Daily kinds (counts_weekly); all time every kind.
     */
    public static function playerRows(string $period, ?string $cityId, string $today): array
    {
        $key = 'ranks_players_v2_' . md5("{$period}|{$cityId}|{$today}");
        return self::remember($key, static function () use ($period, $cityId, $today): array {
            $dates = self::dates($period, $today);
            $args  = [];
            $where = [];
            $join  = '';
            $prev  = "se.created_at < now() - interval '1 day'";
            if ($period === 'season') {
                $kinds  = Scoring::config()['season_kinds'];
                $join   = 'JOIN daily_challenges dc ON dc.id = se.daily_challenge_id';
                $where[] = 'se.kind IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')';
                array_push($args, ...$kinds);
                $where[] = 'dc.challenge_date BETWEEN ?::date AND ?::date';
                array_push($args, $dates[0], $dates[1]);
                $prev = 'dc.challenge_date < ?::date';
            } elseif ($dates !== null) {
                // Daily kinds only (as the weekly ranking), on the period's challenges.
                $join   = 'JOIN score_rules r ON r.kind = se.kind AND r.role = se.role AND r.counts_weekly
                           JOIN daily_challenges dc ON dc.id = se.daily_challenge_id';
                $where[] = 'dc.challenge_date BETWEEN ?::date AND ?::date';
                array_push($args, $dates[0], $dates[1]);
                $prev = $period === 'week' ? 'dc.challenge_date < ?::date' : 'false';
            }
            if ($cityId !== null) {
                $where[] = 'se.city_id = ?';
                $args[]  = $cityId;
            }
            $prevArgs = in_array($period, ['week', 'season'], true) ? [$today] : [];
            $stmt = Database::pdo()->prepare("
                WITH totals AS (
                    SELECT se.user_id, sum(se.points) AS points,
                           coalesce(sum(se.points) FILTER (WHERE {$prev}), 0) AS prev_points,
                           count(*) FILTER (WHERE se.kind IN ('daily_top1', 'daily_top2', 'daily_top3')) AS podiums,
                           count(DISTINCT se.daily_challenge_id) FILTER (WHERE se.kind = 'daily_proof') AS days,
                           max(se.created_at) AS reached
                    FROM score_events se {$join}
                    " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
                    GROUP BY se.user_id
                )
                SELECT u.id, u.display_name, u.username, u.profile_thumb_photo_url AS thumb, u.home_city_id, u.current_city_id,
                       ch.name AS city_name, c.country AS city_country, t.points, t.prev_points, t.podiums, t.days
                FROM totals t
                JOIN users u          ON u.id = t.user_id
                LEFT JOIN channels ch ON ch.id = u.current_city_id
                LEFT JOIN cities c    ON c.channel_id = u.current_city_id
                WHERE t.points > 0 AND u.deleted_at IS NULL AND NOT u.hidden_from_rankings AND NOT u.is_demo AND NOT u.is_review AND NOT (u.is_fake AND NOT coalesce(u.is_admin, false)) AND u.id NOT IN (SELECT s.user_id FROM user_signups s WHERE s.utm->>'utm_content' = 'test_e2e' AND s.user_id IS NOT NULL)
                ORDER BY t.points DESC, t.podiums DESC, t.days DESC, t.reached ASC, u.id ASC
                LIMIT 2000
            ");
            $stmt->execute(array_merge($prevArgs, $args));
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }) ?? [];
    }

    /** The players ranking for the API: entries (top $limit) and me (rank, gap to the one above). */
    public static function players(string $period, ?string $cityId, ?string $viewerId, string $today, int $limit = 50, ?array $only = null): array
    {
        $rows  = self::playerRows($period, $cityId, $today);
        // The friends ranking (2026-12-23): the same rows and order, limited to me and my friends, ranked among us.
        // I'm always in it (0 points at the bottom when I have none yet).
        if ($only !== null) {
            $keep = array_fill_keys($only, true);
            $rows = array_values(array_filter($rows, static fn($r) => isset($keep[$r['id']])));
            if ($viewerId !== null && !in_array($viewerId, array_column($rows, 'id'), true)) {
                $st = Database::pdo()->prepare("
                    SELECT u.id, u.display_name, u.username, u.profile_thumb_photo_url AS thumb, u.home_city_id, u.current_city_id,
                           ch.name AS city_name, c.country AS city_country, 0 AS points, 0 AS prev_points, 0 AS podiums, 0 AS days
                    FROM users u LEFT JOIN channels ch ON ch.id = u.current_city_id LEFT JOIN cities c ON c.channel_id = u.current_city_id
                    WHERE u.id = ?");
                $st->execute([$viewerId]);
                if ($me = $st->fetch(PDO::FETCH_ASSOC)) $rows[] = $me;
            }
        }
        $ranks = self::rankBy($rows, 'id', 'points');
        // Friends: I'm in it even at 0 points, after everyone who has some.
        if ($only !== null && $viewerId !== null && !isset($ranks[$viewerId]) && in_array($viewerId, array_column($rows, 'id'), true)) {
            $ranks[$viewerId] = count($ranks) + 1;
        }
        $prevRows = $rows;
        usort($prevRows, static fn($a, $b) => [(int) $b['prev_points'], $a['id']] <=> [(int) $a['prev_points'], $b['id']]);
        $prev = $period === 'today' ? [] : self::rankBy($prevRows, 'id', 'prev_points');

        $entry = static fn(array $r): array => [
            'rank'     => $ranks[$r['id']],
            'prevRank' => $period === 'today' ? null : ($prev[$r['id']] ?? null),
            'points'   => (int) $r['points'],
            'user'     => [
                'id'          => $r['id'],
                'displayName' => $r['display_name'],
                'username'    => $r['username'],
                'photoUrl'    => R2Uploader::thumbProxy($r['thumb']),
                'isLocal'     => $r['home_city_id'] !== null && $r['home_city_id'] === $r['current_city_id'],
            ],
            'city'     => $r['current_city_id'] !== null
                ? ['id' => (int) substr((string) $r['current_city_id'], 5), 'name' => $r['city_name'], 'country' => $r['city_country']]
                : null,
        ];
        $entries = array_map($entry, array_slice($rows, 0, $limit));

        $me = null;
        if ($viewerId !== null && isset($ranks[$viewerId])) {
            $i  = $ranks[$viewerId] - 1;
            $me = $entry($rows[$i]);
            if ($i > 0) {
                $above = $rows[$i - 1];
                $me['gap']  = (int) $above['points'] - (int) $rows[$i]['points'] + 1;
                $me['next'] = ['displayName' => $above['display_name'], 'username' => $above['username']];
            }
        }
        return ['entries' => $entries, 'me' => $me, 'total' => count($rows)];
    }

    // ── Cities ──────────────────────────────────────────────────────────────

    /** The city race: [{city_id, name, country, photos, players, likes, prev_photos}], leader first. */
    public static function cityRows(string $period, string $today): array
    {
        $key = 'ranks_cities_v1_' . md5("{$period}|{$today}");
        return self::remember($key, static function () use ($period, $today): array {
            $dates = self::dates($period, $today);
            $args  = [];
            $where = '';
            $prev  = "p.created_at < now() - interval '1 day'";
            if ($dates !== null) {
                $where = 'AND dc.challenge_date BETWEEN ?::date AND ?::date';
                $args  = [$dates[0], $dates[1]];
                $prev  = in_array($period, ['week', 'season'], true) ? 'dc.challenge_date < ?::date' : 'false';
            }
            $prevArgs = in_array($period, ['week', 'season'], true) ? [$today] : [];
            $stmt = Database::pdo()->prepare("
                SELECT p.city_id, ch.name, c.country, count(*) AS photos, count(DISTINCT p.user_id) AS players,
                       coalesce(sum(p.vote_count), 0) AS likes, count(*) FILTER (WHERE {$prev}) AS prev_photos
                FROM daily_proofs p
                JOIN daily_challenges dc ON dc.id = p.challenge_id
                JOIN users u             ON u.id = p.user_id
                JOIN channels ch         ON ch.id = p.city_id
                LEFT JOIN cities c       ON c.channel_id = p.city_id
                WHERE p.moderation_status = 'approved' AND NOT p.is_demo AND NOT p.is_seed AND NOT p.is_suggestion AND NOT u.is_demo AND NOT u.is_review AND NOT (u.is_fake AND NOT coalesce(u.is_admin, false)) AND u.id NOT IN (SELECT s.user_id FROM user_signups s WHERE s.utm->>'utm_content' = 'test_e2e' AND s.user_id IS NOT NULL)
                  AND NOT u.hidden_from_rankings AND p.city_id IS NOT NULL {$where}
                GROUP BY p.city_id, ch.name, c.country
                ORDER BY photos DESC, likes DESC, players DESC, p.city_id
                LIMIT 200
            ");
            $stmt->execute(array_merge($prevArgs, $args));
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }) ?? [];
    }

    public static function cities(string $period, ?string $viewerCityId, string $today, int $limit = 50): array
    {
        $rows  = self::cityRows($period, $today);
        $ranks = self::rankBy($rows, 'city_id', 'photos');
        $prevRows = $rows;
        usort($prevRows, static fn($a, $b) => [(int) $b['prev_photos'], $a['city_id']] <=> [(int) $a['prev_photos'], $b['city_id']]);
        $prev = $period === 'today' ? [] : self::rankBy($prevRows, 'city_id', 'prev_photos');
        $entry = static fn(array $r): array => [
            'rank'     => $ranks[$r['city_id']],
            'prevRank' => $period === 'today' ? null : ($prev[$r['city_id']] ?? null),
            'city'     => ['id' => (int) substr((string) $r['city_id'], 5), 'name' => $r['name'], 'country' => $r['country']],
            'photos'   => (int) $r['photos'],
            'players'  => (int) $r['players'],
            'likes'    => (int) $r['likes'],
        ];
        $mine = null;
        if ($viewerCityId !== null && isset($ranks[$viewerCityId])) {
            $i    = $ranks[$viewerCityId] - 1;
            $mine = $entry($rows[$i]);
            if ($i > 0) {
                $mine['gap']  = (int) $rows[$i - 1]['photos'] - (int) $rows[$i]['photos'] + 1;
                $mine['next'] = ['name' => $rows[$i - 1]['name'], 'country' => $rows[$i - 1]['country']];
            }
        }
        return ['entries' => array_map($entry, array_slice($rows, 0, $limit)), 'mine' => $mine, 'total' => count($rows)];
    }

    // ── Photos ──────────────────────────────────────────────────────────────

    /**
     * The photos ranking of the period, best first: [{id, user_id, votes, comments, at}]. Ties
     * (many photos have the same likes) go to the earliest posted, the podium's rule
     * (DailyResults::rankProofs), so every photo has one rank and the order never flips.
     */
    public static function photoRows(string $period, ?string $cityId, string $today): array
    {
        $key = 'ranks_photos_v4_' . md5("{$period}|{$cityId}|{$today}");
        return self::remember($key, static function () use ($period, $cityId, $today): array {
            $dates = self::dates($period, $today);
            $args  = [];
            $where = '';
            // Week: the likes and comments added since today's challenge dropped, so the ranking
            // without them (yesterday's) gives each photo its movement.
            $since = '';
            $sinceArgs = [];
            if ($period === 'week') {
                $cut = DailyClock::window($today)[0]->format(DATE_ATOM);
                $since = ", (SELECT count(*) FROM daily_votes v WHERE v.proof_id = p.id AND v.created_at >= ?::timestamptz) AS new_votes,
                           (SELECT count(*) FROM photo_comments c WHERE c.photo_id = p.id AND c.created_at >= ?::timestamptz
                                AND c.deleted_at IS NULL AND c.hidden_at IS NULL) AS new_comments,
                           (p.created_at >= ?::timestamptz) AS is_new";
                $sinceArgs = [$cut, $cut, $cut];
            }
            if ($dates !== null) {
                $where .= ' AND dc.challenge_date BETWEEN ?::date AND ?::date';
                array_push($args, $dates[0], $dates[1]);
            }
            if ($cityId !== null) {
                $where .= ' AND p.city_id = ?';
                $args[] = $cityId;
            }
            $stmt = Database::pdo()->prepare("
                SELECT p.id, p.user_id, p.vote_count AS votes, p.comment_count AS comments, extract(epoch FROM p.created_at)::bigint AS at {$since}
                FROM daily_proofs p
                JOIN daily_challenges dc ON dc.id = p.challenge_id
                JOIN users u             ON u.id = p.user_id
                WHERE p.moderation_status = 'approved' AND NOT p.is_demo AND NOT p.is_seed AND NOT p.is_suggestion AND NOT u.is_demo AND NOT u.is_review AND NOT (u.is_fake AND NOT coalesce(u.is_admin, false)) AND u.id NOT IN (SELECT s.user_id FROM user_signups s WHERE s.utm->>'utm_content' = 'test_e2e' AND s.user_id IS NOT NULL)
                  AND NOT u.hidden_from_rankings " . ($period === 'today' ? '' : 'AND p.vote_count > 0') . " {$where}
                ORDER BY p.vote_count DESC, p.created_at ASC, p.id
                LIMIT 1000
            ");
            $stmt->execute(array_merge($sinceArgs, $args));
            $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // Today (2026-12-21): a new photo shows at once, after the liked ones (it waited for its first like, up to
            // hours). While nobody has a like yet, the ranking stays empty: the app shows "Be the first to vote".
            if ($period === 'today' && !array_filter($fetched, static fn(array $r): bool => (int) $r['votes'] > 0)) $fetched = [];
            return array_map(static fn(array $r): array => [
                'id' => (string) $r['id'], 'user_id' => $r['user_id'], 'votes' => (int) $r['votes'], 'comments' => (int) $r['comments'], 'at' => (int) $r['at'],
            ] + (array_key_exists('new_votes', $r) ? [
                // Yesterday's standing: the photo posted today wasn't there, else its likes and comments without today's.
                'prev_votes'    => self::bool($r['is_new']) ? 0 : max(0, (int) $r['votes'] - (int) $r['new_votes']),
                'prev_comments' => max(0, (int) $r['comments'] - (int) $r['new_comments']),
            ] : []), $fetched);
        });
    }

    /**
     * Today's photos nobody has liked yet (the ranking only holds liked ones), newest first: the World tab shows
     * them under "Be the first to vote" while the ranking is empty. Same filters as photoRows.
     */
    public static function unlikedToday(?string $cityId, string $today, int $limit = 30, ?array $userIds = null): array
    {
        $args = [$today];
        $where = '';
        if ($cityId !== null) { $where = ' AND p.city_id = ?'; $args[] = $cityId; }
        // Friends ranking: only these players' photos.
        if ($userIds !== null) {
            if ($userIds === []) return [];
            $where .= ' AND p.user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')';
            array_push($args, ...array_values(array_map('strval', $userIds)));
        }
        $args[] = $limit;
        $stmt = Database::pdo()->prepare("
            SELECT p.id FROM daily_proofs p
            JOIN daily_challenges dc ON dc.id = p.challenge_id
            JOIN users u             ON u.id = p.user_id
            WHERE p.moderation_status = 'approved' AND NOT p.is_demo AND NOT p.is_seed AND NOT p.is_suggestion AND NOT u.is_demo AND NOT u.is_review AND NOT (u.is_fake AND NOT coalesce(u.is_admin, false)) AND u.id NOT IN (SELECT s.user_id FROM user_signups s WHERE s.utm->>'utm_content' = 'test_e2e' AND s.user_id IS NOT NULL)
              AND NOT u.hidden_from_rankings AND p.vote_count = 0 AND dc.challenge_date = ?::date {$where}
            ORDER BY p.created_at DESC, p.id LIMIT ?
        ");
        $stmt->execute($args);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Each photo's rank in yesterday's standing (week): the same order (likes, earliest
     * posted) on the likes it had before today; [id => rank], a photo with no like
     * then left out (new). Empty when the rows carry no previous counts.
     */
    public static function photoPrevRanks(array $rows): array
    {
        $prev = array_values(array_filter($rows, static fn(array $r): bool => ($r['prev_votes'] ?? 0) > 0));
        usort($prev, static fn(array $a, array $b): int =>
            [$b['prev_votes'], $a['at'], $a['id']] <=> [$a['prev_votes'], $b['at'], $b['id']]);
        $out = [];
        foreach ($prev as $i => $r) $out[$r['id']] = $i + 1;
        return $out;
    }

    private static function bool(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 1 || $v === '1' || $v === 'true';
    }

    /**
     * The viewer's best photo of the period: {rank, proofId, votes, comments, gap} where gap is
     * the likes it needs to pass the photo just above (null at #1), or null without one.
     */
    public static function myBestPhoto(array $rows, string $viewerId): ?array
    {
        foreach ($rows as $i => $r) {
            if ($r['user_id'] !== $viewerId) continue;
            $gap = null;
            if ($i > 0) {
                $above = $rows[$i - 1];
                // Equal likes: mine passes when it was posted first.
                $winsTie = $r['at'] < $above['at'];
                $gap = max(1, $above['votes'] - $r['votes'] + ($winsTie ? 0 : 1));
            }
            return ['rank' => $i + 1, 'proofId' => $r['id'], 'votes' => $r['votes'], 'comments' => $r['comments'], 'gap' => $gap];
        }
        return null;
    }

    /** Yesterday's best photo of each city (official results): [cityId => proofId]. */
    public static function cityBestIds(string $date): array
    {
        $challenge = DailyChallengeRepository::findPublishedByDate($date);
        if ($challenge === null) return [];
        $stmt = Database::pdo()->prepare("
            SELECT r.scope, r.proof_id FROM daily_results r
            WHERE r.challenge_id = ? AND r.scope <> 'world' AND r.rank = 1
            ORDER BY r.vote_count DESC
            LIMIT 40
        ");
        $stmt->execute([$challenge['id']]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'proof_id', 'scope');
    }

    // ── Rank-up notifications (Game) ────────────────────────────────────────

    /**
     * After a challenge closed: players who climbed in their city's season
     * ranking thanks to it (and are in its top 10) get a "▲ You climbed to #3
     * in Saigon this season" row (scoring v2: the season's kinds, by challenge
     * date). One per player, date and city (dedupe key). Returns rows written.
     */
    public static function notifyRankUps(array $challenge): int
    {
        $date = (string) $challenge['challenge_date'];
        $from = substr($date, 0, 7) . '-01';
        $to   = $date;
        $kinds = Scoring::config()['season_kinds'];
        $in    = implode(',', array_fill(0, count($kinds), '?'));
        $n = 0;
        try {
            $stmt = Database::pdo()->prepare("SELECT DISTINCT city_id FROM score_events WHERE daily_challenge_id = ? AND city_id IS NOT NULL");
            $stmt->execute([$challenge['id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cityId) {
                $q = Database::pdo()->prepare("
                    SELECT se.user_id, sum(se.points) AS points,
                           coalesce(sum(se.points) FILTER (WHERE se.daily_challenge_id <> ?), 0) AS before
                    FROM score_events se
                    JOIN daily_challenges dc ON dc.id = se.daily_challenge_id
                    JOIN users u             ON u.id = se.user_id
                    WHERE se.kind IN ({$in}) AND dc.challenge_date BETWEEN ?::date AND ?::date AND se.city_id = ?
                      AND u.deleted_at IS NULL AND NOT u.hidden_from_rankings
                    GROUP BY se.user_id
                    ORDER BY points DESC, se.user_id
                ");
                $q->execute([$challenge['id'], ...$kinds, $from, $to, $cityId]);
                $rows   = $q->fetchAll(PDO::FETCH_ASSOC);
                $now    = self::rankBy($rows, 'user_id', 'points');
                $sorted = $rows;
                usort($sorted, static fn($a, $b) => [(int) $b['before'], $a['user_id']] <=> [(int) $a['before'], $b['user_id']]);
                $was    = self::rankBy($sorted, 'user_id', 'before');
                $name   = CityRepository::findById((int) substr((string) $cityId, 5))['name'] ?? null;
                foreach ($now as $userId => $rank) {
                    $before = $was[$userId] ?? null;
                    if ($rank > 10 || ($before !== null && $before <= $rank)) continue;
                    if (!NotificationRepository::enabledFor((string) $userId, 'daily_rank')) continue;
                    $data = ['date' => $date, 'scope' => (string) $cityId, 'cityId' => (string) $cityId, 'cityName' => $name,
                             'rank' => $rank, 'prevRank' => $before, 'period' => 'season'];
                    $body = '▲ You climbed to ' . Ordinal::format((int) $rank, 'en') . ' in ' . CityNames::short((string) $name) . ' this season';
                    $n += NotificationRepository::createUnchecked((string) $userId, 'daily_rank', 'Most Local', $body, $data, null, false) !== [] ? 1 : 0;
                }
            }
        } catch (\Throwable $e) {
            error_log('[ranks] rank-up notifications failed: ' . $e->getMessage());
        }
        return $n;
    }
}
