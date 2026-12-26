<?php

declare(strict_types=1);

/**
 * Daily Challenge results and streaks (SPEC 3.7, 3.8).
 *
 * Results are computed once a challenge closes (DailyDrop::closeChallenge):
 * - World top 3 by votes;
 * - every approved proof's rank within its city (scope = the city channel id);
 * - the best proof of each live city = its city rank 1.
 * Ties go to the first posted (rankProofs). Awards (top 3,
 * best of a city) need at least one vote; ranks within a city do not.
 * daily_results is rebuilt with delete + insert in one transaction, so a
 * rerun is idempotent (votes are frozen once the challenge closed).
 *
 * Streaks count consecutive published challenge dates with an approved proof;
 * a date with no published challenge neither counts nor breaks a streak.
 */
final class DailyResults
{
    public const MIN_VOTES_TO_WIN = 1;

    // ── Pure helpers (unit-tested) ────────────────────────────────────────────

    /**
     * Rows ordered best first, the one rule everywhere a photo is ranked (the
     * podium, the leaderboard, a city's or a country's best, the tour; the app
     * and the web's compareCountryProofs): the most votes, then the earliest
     * posted (the first to post keeps the spot until someone gets more votes),
     * then the id, so the order is stable. Rows need vote_count, created_at
     * (else approved_at), id.
     */
    public static function rankProofs(array $rows): array
    {
        $posted = static fn(array $r): int => (int) strtotime((string) ($r['created_at'] ?? $r['approved_at'] ?? ''));
        usort($rows, static function (array $a, array $b) use ($posted): int {
            return [(int) $b['vote_count'], $posted($a), (string) $a['id']]
               <=> [(int) $a['vote_count'], $posted($b), (string) $b['id']];
        });
        return $rows;
    }

    /**
     * What to store and award for a closed challenge's approved proofs.
     * Returns world (the day's top 10 since 2026-12-09, ranked rows: 1-3 the podium, 4-10 paid on big days),
     * cities (city => ranked rows) and cityBest (city => row; live cities only).
     */
    public static function plan(array $rows, array $liveCityIds): array
    {
        $ranked = self::rankProofs($rows);
        $world  = array_values(array_slice(
            array_filter($ranked, static fn(array $r): bool => (int) $r['vote_count'] >= self::MIN_VOTES_TO_WIN),
            0, 10,
        ));

        $cities = [];
        foreach ($ranked as $r) {
            if ($r['city_id'] !== null) {
                $cities[$r['city_id']][] = $r;
            }
        }
        $cityBest = [];
        foreach ($cities as $cityId => $list) {
            if (in_array($cityId, $liveCityIds, true) && (int) $list[0]['vote_count'] >= self::MIN_VOTES_TO_WIN) {
                $cityBest[$cityId] = $list[0];
            }
        }
        return ['world' => $world, 'cities' => $cities, 'cityBest' => $cityBest, 'photos' => count($rows)];
    }

    /**
     * Streaks from published dates (ascending) and the set of dates done.
     * The current streak is still alive while $activeDate (today's challenge)
     * is not done yet: it then counts up to the day before.
     * Returns [current, best].
     */
    public static function countStreaks(array $datesAsc, array $done, ?string $activeDate): array
    {
        $best = 0;
        $run  = 0;
        foreach ($datesAsc as $d) {
            $run  = isset($done[$d]) ? $run + 1 : 0;
            $best = max($best, $run);
        }

        $current = 0;
        $desc    = array_reverse($datesAsc);
        if ($desc !== [] && $desc[0] === $activeDate && !isset($done[$activeDate])) {
            array_shift($desc);
        }
        foreach ($desc as $d) {
            if (!isset($done[$d])) {
                break;
            }
            $current++;
        }
        return [$current, $best];
    }

    // ── Results ──────────────────────────────────────────────────────────────

    /** Compute and store the results of a challenge. Returns the plan plus counts. */
    public static function compute(string $challengeId): array
    {
        $pdo  = Database::pdo();
        $stmt = $pdo->prepare("
            SELECT p.id, p.user_id, p.city_id, p.vote_count, p.local_vote_count, p.approved_at, p.created_at
            FROM daily_proofs p
            JOIN users u ON u.id = p.user_id
            WHERE p.challenge_id = ? AND p.moderation_status = 'approved' AND NOT p.is_demo AND NOT p.is_seed AND NOT u.is_demo AND NOT u.is_review AND NOT (u.is_fake AND NOT coalesce(u.is_admin, false)) AND u.id NOT IN (SELECT s.user_id FROM user_signups s WHERE s.utm->>'utm_content' = 'test_e2e' AND s.user_id IS NOT NULL) AND NOT p.is_suggestion
              -- Admin and store review accounts take no place and no points (scoring v2).
              AND NOT u.hidden_from_rankings AND NOT u.is_review
        ");
        $stmt->execute([$challengeId]);
        DailyRules::forgetLiveCities();
        $plan = self::plan($stmt->fetchAll(PDO::FETCH_ASSOC), DailyRules::liveCityIds());

        $rows = [];
        foreach ($plan['world'] as $i => $r) {
            $rows[] = ['world', $i + 1, $r];
        }
        foreach ($plan['cities'] as $cityId => $list) {
            foreach ($list as $i => $r) {
                $rows[] = [$cityId, $i + 1, $r];
            }
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM daily_results WHERE challenge_id = ?")->execute([$challengeId]);
            foreach (array_chunk($rows, 500) as $chunk) {
                $values = [];
                $args   = [];
                foreach ($chunk as [$scope, $rank, $r]) {
                    $values[] = '(?, ?, ?, ?, ?, ?)';
                    array_push($args, $challengeId, $scope, $rank, $r['id'], (int) $r['vote_count'], (int) $r['local_vote_count']);
                }
                $pdo->prepare("
                    INSERT INTO daily_results (challenge_id, scope, rank, proof_id, vote_count, local_vote_count)
                    VALUES " . implode(', ', $values))->execute($args);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return $plan + ['counts' => [
            'world'    => count($plan['world']),
            'cities'   => count($plan['cities']),
            'ranked'   => count($rows) - count($plan['world']),
            'cityBest' => count($plan['cityBest']),
        ]];
    }

    /** True once results were computed for the challenge. */
    public static function exist(string $challengeId): bool
    {
        $stmt = Database::pdo()->prepare("SELECT 1 FROM daily_results WHERE challenge_id = ? LIMIT 1");
        $stmt->execute([$challengeId]);
        return $stmt->fetchColumn() !== false;
    }

    /** World top 3 as proof rows (still approved), best first. */
    public static function worldTop3(string $challengeId): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT r.proof_id FROM daily_results r
            JOIN daily_proofs p ON p.id = r.proof_id AND p.moderation_status = 'approved'
            WHERE r.challenge_id = ? AND r.scope = 'world' AND r.rank <= 3
            ORDER BY r.rank
        ");
        $stmt->execute([$challengeId]);
        return array_values(array_filter(array_map(
            static fn(string $id): ?array => DailyProofRepository::findById($id),
            $stmt->fetchAll(PDO::FETCH_COLUMN),
        )));
    }

    /** Best proof of a live city (rank 1 with at least one vote, still approved), or null. */
    public static function cityBest(string $challengeId, ?string $cityId): ?array
    {
        if ($cityId === null || !DailyRules::isLive($cityId)) {
            return null;
        }
        $stmt = Database::pdo()->prepare("
            SELECT r.proof_id FROM daily_results r
            JOIN daily_proofs p ON p.id = r.proof_id AND p.moderation_status = 'approved'
            WHERE r.challenge_id = ? AND r.scope = ? AND r.rank = 1 AND r.vote_count >= ?
        ");
        $stmt->execute([$challengeId, $cityId, self::MIN_VOTES_TO_WIN]);
        $id = $stmt->fetchColumn();
        return $id !== false ? DailyProofRepository::findById($id) : null;
    }

    /**
     * Sheet payload once closed: {world: [proofs], cityBest: proof|null (the
     * requested city), cities: [best proof of each live city]}, or null before the results.
     */
    public static function forSheet(string $challengeId, ?string $cityId, ?string $viewerId, array $blockedUserIds): ?array
    {
        if (!self::exist($challengeId)) {
            return null;
        }
        $visible = static fn(array $r): bool => !in_array($r['user_id'], $blockedUserIds, true);
        $fmt     = static fn(array $r): array => DailyProofRepository::format($r, $viewerId);
        $world   = array_values(array_filter(DailyVotes::annotate(self::worldTop3($challengeId), $viewerId), $visible));
        $best    = self::cityBest($challengeId, $cityId);
        $best    = $best !== null && $visible($best) ? DailyVotes::annotate([$best], $viewerId)[0] : null;
        $cities = [];
        foreach (DailyRules::liveCityIds() as $liveId) {
            $b = $liveId === $cityId ? $best : self::cityBest($challengeId, $liveId);
            if ($b !== null && $visible($b)) {
                $cities[] = $fmt($liveId === $cityId ? $b : DailyVotes::annotate([$b], $viewerId)[0]);
            }
        }
        return [
            'world'    => array_map($fmt, $world),
            'cityBest' => $best !== null ? $fmt($best) : null,
            'cities'   => $cities,
        ];
    }

    /** Compact top 3 for the World daily_challenge card. */
    public static function cardTop3(string $challengeId): array
    {
        $out = [];
        foreach (self::worldTop3($challengeId) as $i => $r) {
            $p = DailyProofRepository::format($r);
            $out[] = [
                'rank'      => $i + 1,
                'proofId'   => $p['id'],
                'thumbUrl'  => $p['thumbUrl'],
                'user'      => $p['user'],
                'city'      => $p['city'],
                'isLocal'   => $p['isLocal'],
                'voteCount' => $p['voteCount'],
            ];
        }
        return $out;
    }

    // ── Streaks and profile stats ────────────────────────────────────────────

    /**
     * Published dates (ascending, up to $upTo) and the dates the user completed. Up to today: per user per
     * challenge day (DailyViewerCache; the key also says whether today's challenge is published yet), so
     * Today, the Passport and the victory screen share one read; a photo posted, approved, edited, removed
     * or deleted bumps it at once. With an explicit $upTo (points being awarded): always read.
     */
    private static function history(string $userId, ?string $upTo = null): array
    {
        if ($upTo === null) {
            $published = DailyChallengeRepository::findPublishedByDate(DailyClock::currentDate()) !== null ? 'p1' : 'p0';
            return DailyViewerCache::day('history', $userId, $published, static fn(): array => self::readHistory($userId, DailyClock::currentDate()));
        }
        return self::readHistory($userId, $upTo);
    }

    private static function readHistory(string $userId, string $upTo): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT dc.challenge_date::text AS d, (p.id IS NOT NULL) AS done
            FROM daily_challenges dc
            LEFT JOIN daily_proofs p
                   ON p.challenge_id = dc.id AND p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_demo
            WHERE dc.status = 'published' AND dc.challenge_date <= ?
            ORDER BY dc.challenge_date
        ");
        $stmt->execute([$userId, $upTo]);
        $dates = [];
        $done  = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $dates[] = $r['d'];
            if (DailyProofRepository::bool($r['done'])) {
                $done[$r['d']] = true;
            }
        }
        return [$dates, $done];
    }

    /** Length of the streak that ends on $date (0 when $date is not done). */
    public static function streakEndingAt(string $userId, string $date): int
    {
        [$dates, $done] = self::history($userId, $date);
        return self::countStreaks($dates, $done, null)[0];
    }

    /** [current, best] streak of a user. */
    public static function streaks(string $userId): array
    {
        [$dates, $done] = self::history($userId);
        return self::countStreaks($dates, $done, DailyClock::currentDate());
    }

    /** How many challenges I played (approved photos, demo left out): the All challenges collection. Cached history. */
    public static function playedCount(string $userId): int
    {
        return count(self::history($userId)[1]);
    }

    /** Current streak only (cheap enough for the today header). */
    public static function currentStreak(string $userId): int
    {
        [$dates, $done] = self::history($userId);   // per user per day (see history())
        return self::countStreaks($dates, $done, DailyClock::currentDate())[0];
    }

    /**
     * Profile stats: currentStreak, bestStreak, completed, bestProofs (up to
     * 6), localPasses and localPassProgress (V2-03).
     */
    public static function userStats(string $userId, ?string $viewerId, ?array $userRow = null): array
    {
        [$dates, $done] = self::history($userId);
        [$current, $best] = self::countStreaks($dates, $done, DailyClock::currentDate());

        $stmt = Database::pdo()->prepare("
            SELECT p.id
            FROM daily_proofs p
            LEFT JOIN daily_results wr ON wr.challenge_id = p.challenge_id AND wr.scope = 'world' AND wr.proof_id = p.id
            LEFT JOIN daily_results cr ON cr.challenge_id = p.challenge_id AND cr.scope = p.city_id AND cr.proof_id = p.id
            WHERE p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo
            ORDER BY wr.rank NULLS LAST,
                     (cr.rank = 1 AND p.vote_count >= ?) DESC NULLS LAST,
                     p.vote_count DESC, p.approved_at DESC
            LIMIT 6
        ");
        $stmt->execute([$userId, self::MIN_VOTES_TO_WIN]);
        // One read for the (up to 6) best photos, in their order (was one findById per photo).
        $ids  = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $byId = DailyProofRepository::rowsByIds($ids);
        $rows = array_values(array_filter(array_map(static fn(string $id): ?array => $byId[$id] ?? null, $ids)));

        $passes = DailyLocalPass::forUser($userId);
        return [
            'currentStreak' => $current,
            'bestStreak'    => $best,
            'completed'     => count($done),
            'bestProofs'    => array_map(
                static fn(array $r): array => DailyProofRepository::format($r, $viewerId),
                DailyVotes::annotate($rows, $viewerId),
            ),
            'localPasses'       => $passes['passes'],
            'localPassProgress' => $passes['progress'],
            'specialStamps'     => $passes['specials'],
            // Represent your city (SPEC 9.16): "Pioneer of Saigon", one per city, permanent.
            'pioneerOf'         => DailyPresence::citiesOf($userId),
            // COPY.md 7: "Compared with N countries".
            'comparedCountries' => self::comparedCountries($userId),
            // V3 polish 6: the passport's identity and the cities I've been compared with.
            ...self::passportFacts($userId, $userRow),
            'comparedCities'    => self::comparedCities($userId),
            // The Passport card's "Early player · joined before {season}" (Contest::earlyPlayer, no points).
            'earlyPlayer'       => class_exists('Contest') ? Contest::earlyPlayer($userId) : null,
            // "Guessed it · {season}" (2026-12-10): my guess was the teaser's revealed answer.
            'guessedIt'         => class_exists('ContestTeaser') ? ContestTeaser::guessedIt($userId) : null,
        ];
    }

    /**
     * The passport's identity line and stats: photos (approved, mine), likes
     * received on them, cities played, home city and member since (epoch).
     */
    public static function passportFacts(string $userId, ?array $userRow = null): array
    {
        try {
            $pdo  = Database::pdo();
            $stmt = $pdo->prepare("
                SELECT count(*) AS photos, coalesce(sum(p.vote_count), 0) AS likes, count(DISTINCT p.city_id) AS cities
                FROM daily_proofs p
                WHERE p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo AND NOT p.is_suggestion
            ");
            $stmt->execute([$userId]);
            $n = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            // The users row when the caller has it (the Passport: the session's), its home city from the
            // cached city list; else (or a city not in the list) one read, as before.
            $hc   = $userRow !== null && ($userRow['id'] ?? null) === $userId ? ($userRow['home_city_id'] ?? null) : false;
            $city = is_string($hc) && preg_match('/^city_(\d+)$/', $hc, $mm) ? CityRepository::findById((int) $mm[1]) : null;
            if ($hc === null || $city !== null) {
                $u = ['created_at' => $userRow['created_at'] ?? null, 'home_city_id' => $hc,
                      'home_name' => $city['name'] ?? null, 'home_country' => $city['country'] ?? null];
            } else {
                $stmt = $pdo->prepare("
                    SELECT u.created_at, u.home_city_id, ch.name AS home_name, cc.country AS home_country
                    FROM users u
                    LEFT JOIN channels ch ON ch.id = u.home_city_id
                    LEFT JOIN cities cc   ON cc.channel_id = u.home_city_id
                    WHERE u.id = ?
                ");
                $stmt->execute([$userId]);
                $u = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            }
            $home = !empty($u['home_city_id']) && preg_match('/^city_(\d+)$/', (string) $u['home_city_id'], $m)
                ? ['id' => (int) $m[1], 'name' => $u['home_name'], 'country' => $u['home_country']] : null;
            return [
                'photos'        => (int) ($n['photos'] ?? 0),
                'likesReceived' => (int) ($n['likes'] ?? 0),
                'citiesPlayed'  => (int) ($n['cities'] ?? 0),
                'homeCity'      => $home,
                'memberSince'   => isset($u['created_at']) ? (int) $u['created_at'] : null,
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The cities (not mine) whose players answered the same challenges as my
     * approved photos, all time: [{id, name, country}], 12 at most, the most
     * shared first. Hilads suggestions never count.
     */
    public static function comparedCities(string $userId): array
    {
        try {
            $stmt = Database::pdo()->prepare("
                WITH mine AS (
                    SELECT DISTINCT p.challenge_id, p.city_id
                    FROM daily_proofs p
                    WHERE p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo
                )
                SELECT o.city_id, ch.name, cc.country, count(DISTINCT o.challenge_id) AS shared
                FROM daily_proofs o
                JOIN (SELECT DISTINCT challenge_id FROM mine) m ON m.challenge_id = o.challenge_id
                JOIN users u    ON u.id = o.user_id AND NOT u.is_demo AND NOT u.is_review AND NOT (u.is_fake AND NOT coalesce(u.is_admin, false)) AND u.id NOT IN (SELECT s.user_id FROM user_signups s WHERE s.utm->>'utm_content' = 'test_e2e' AND s.user_id IS NOT NULL)
                JOIN channels ch ON ch.id = o.city_id
                JOIN cities cc  ON cc.channel_id = o.city_id
                WHERE o.user_id <> ? AND o.moderation_status = 'approved' AND NOT o.is_seed AND NOT o.is_demo AND NOT o.is_suggestion
                  AND o.city_id NOT IN (SELECT city_id FROM mine)
                GROUP BY o.city_id, ch.name, cc.country
                ORDER BY shared DESC, ch.name
                LIMIT 30
            ");
            $stmt->execute([$userId, $userId]);
            // duels (V6, "Your rivals"): the challenges shared with that city.
            return array_map(static fn(array $r): array => [
                'id' => (int) substr((string) $r['city_id'], 5), 'name' => $r['name'], 'country' => $r['country'], 'duels' => (int) $r['shared'],
            ], $stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * A face-off (V6): every challenge the user and $cityId both played, newest
     * first, with the user's best photo and that city's best photo (most liked,
     * then the earliest approved), and who won it (more likes; equal = tie).
     * Returns [{challenge_id, challenge_date, theme, text_i18n, mine_id, mine_votes, theirs_id, theirs_votes}].
     */
    public static function faceoff(string $userId, string $cityId, int $limit = 60): array
    {
        $stmt = Database::pdo()->prepare("
            WITH mine AS (
                SELECT DISTINCT ON (p.challenge_id) p.challenge_id, p.id, p.vote_count
                FROM daily_proofs p
                WHERE p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo
                ORDER BY p.challenge_id, p.vote_count DESC, p.approved_at
            ),
            theirs AS (
                SELECT DISTINCT ON (o.challenge_id) o.challenge_id, o.id, o.vote_count
                FROM daily_proofs o
                JOIN users u ON u.id = o.user_id AND NOT u.is_demo AND NOT u.is_review AND NOT (u.is_fake AND NOT coalesce(u.is_admin, false)) AND u.id NOT IN (SELECT s.user_id FROM user_signups s WHERE s.utm->>'utm_content' = 'test_e2e' AND s.user_id IS NOT NULL)
                WHERE o.city_id = ? AND o.user_id <> ? AND o.moderation_status = 'approved'
                  AND NOT o.is_seed AND NOT o.is_demo AND NOT o.is_suggestion
                  AND o.challenge_id IN (SELECT challenge_id FROM mine)
                ORDER BY o.challenge_id, o.vote_count DESC, o.approved_at
            )
            SELECT dc.id AS challenge_id, dc.challenge_date, dc.theme, dc.text_i18n,
                   m.id AS mine_id, m.vote_count AS mine_votes, t.id AS theirs_id, t.vote_count AS theirs_votes
            FROM mine m
            JOIN theirs t           ON t.challenge_id = m.challenge_id
            JOIN daily_challenges dc ON dc.id = m.challenge_id
            ORDER BY dc.challenge_date DESC
            LIMIT " . (int) $limit . "
        ");
        $stmt->execute([$userId, $cityId, $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Whether $cityId has an approved player photo on $date's challenge. */
    public static function cityPlayed(string $cityId, string $date): bool
    {
        $stmt = Database::pdo()->prepare("
            SELECT 1 FROM daily_proofs p JOIN daily_challenges dc ON dc.id = p.challenge_id
            WHERE dc.challenge_date = ?::date AND p.city_id = ? AND p.moderation_status = 'approved'
              AND NOT p.is_seed AND NOT p.is_demo AND NOT p.is_suggestion
            LIMIT 1
        ");
        $stmt->execute([$date, $cityId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * The countries (other than the ones the user answered from) whose real
     * answers share a challenge with one of the user's approved answers, all time.
     */
    public static function comparedCountries(string $userId): int
    {
        try {
            $stmt = Database::pdo()->prepare("
                WITH mine AS (
                    SELECT p.challenge_id, cc.country
                    FROM daily_proofs p LEFT JOIN cities cc ON cc.channel_id = p.city_id
                    WHERE p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo
                )
                SELECT count(DISTINCT cc.country)
                FROM daily_proofs o
                JOIN mine m          ON m.challenge_id = o.challenge_id
                JOIN users u         ON u.id = o.user_id AND NOT u.is_demo AND NOT u.is_review AND NOT (u.is_fake AND NOT coalesce(u.is_admin, false)) AND u.id NOT IN (SELECT s.user_id FROM user_signups s WHERE s.utm->>'utm_content' = 'test_e2e' AND s.user_id IS NOT NULL)
                JOIN cities cc       ON cc.channel_id = o.city_id
                WHERE o.user_id <> ? AND o.moderation_status = 'approved' AND NOT o.is_seed AND NOT o.is_demo
                  AND cc.country NOT IN (SELECT country FROM mine WHERE country IS NOT NULL)
            ");
            $stmt->execute([$userId, $userId]);
            return (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
