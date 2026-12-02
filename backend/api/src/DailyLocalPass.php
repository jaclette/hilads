<?php

declare(strict_types=1);

/**
 * The Local Pass (SPEC 8.3): an approved proof in all 7 weekly themes in the same
 * city earns that city's pass, once (daily_local_passes, unique per user and
 * city), with points through score_events (kind local_pass, score_rules).
 * Locals and travelers alike. Never taken back: deleting or removing a proof
 * later leaves the pass and its points.
 *
 * A proof's theme is its challenge's theme (DailyThemes::effective). Proofs
 * without a city never count, nor special days (their own stamps: DailySpecials).
 */
final class DailyLocalPass
{
    // ── Pure helpers (unit-tested) ────────────────────────────────────────────

    /** Distinct theme keys from [theme, challenge_date] rows, in the weekly order. */
    public static function themesOf(array $rows): array
    {
        $done = [];
        foreach ($rows as $r) {
            $key = DailyThemes::effective($r['theme'] ?? null, $r['challenge_date'] ?? null);
            if ($key !== null) {
                $done[$key] = true;
            }
        }
        return array_values(array_filter(DailyThemes::keys(), static fn(string $k): bool => isset($done[$k])));
    }

    public static function isComplete(array $themes): bool
    {
        return count(array_intersect(DailyThemes::keys(), $themes)) === count(DailyThemes::THEMES);
    }

    // ── Award ────────────────────────────────────────────────────────────────

    /**
     * After a proof's approval: earn the pass of its city if this completes
     * the 7 themes. True when the pass was earned now.
     */
    public static function checkAfterApproval(?array $proof): bool
    {
        if ($proof === null || $proof['moderation_status'] !== 'approved' || $proof['city_id'] === null) {
            return false;
        }
        $pdo  = Database::pdo();
        $stmt = $pdo->prepare("SELECT 1 FROM daily_local_passes WHERE user_id = ? AND city_id = ?");
        $stmt->execute([$proof['user_id'], $proof['city_id']]);
        if ($stmt->fetchColumn() !== false) {
            return false;
        }
        if (!self::isComplete(self::themesIn($proof['user_id'], (string) $proof['city_id']))) {
            return false;
        }
        $stmt = $pdo->prepare("
            INSERT INTO daily_local_passes (user_id, city_id, daily_challenge_id) VALUES (?, ?, ?)
            ON CONFLICT DO NOTHING
            RETURNING user_id
        ");
        $stmt->execute([$proof['user_id'], $proof['city_id'], $proof['challenge_id']]);
        if ($stmt->fetchColumn() === false) {
            return false;
        }
        DailyViewerCache::bump((string) $proof['user_id']);
        DailyPoints::awardLocalPass($proof['user_id'], $proof['challenge_id'], (string) $proof['city_id']);
        return true;
    }

    // ── Reads ────────────────────────────────────────────────────────────────

    /** Theme keys of a user's approved proofs in a city ('city_N'). */
    public static function themesIn(string $userId, string $cityId): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT DISTINCT dc.theme, dc.challenge_date
            FROM daily_proofs p
            JOIN daily_challenges dc ON dc.id = p.challenge_id
            WHERE p.user_id = ? AND p.city_id = ? AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo
        ");
        $stmt->execute([$userId, $cityId]);
        return self::themesOf($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** My progress in one city: {city, done, total, themes, earned, earnedAt}. */
    public static function progressIn(string $userId, string $cityId): array
    {
        // Per user, city and challenge day (DailyViewerCache): a new photo, an approval, a pass earned bump it at once.
        // Cached with the stored theme keys; each request maps them to the keys its client knows (older apps differ).
        $p = DailyViewerCache::day('localpass', $userId, $cityId, static fn(): array => self::computeProgressIn($userId, $cityId));
        $p['themes'] = array_map([DailyThemes::class, 'client'], $p['themes']);
        return $p;
    }

    /** The progress with the stored theme keys (progressIn() maps them for the client). */
    private static function computeProgressIn(string $userId, string $cityId): array
    {
        $themes = self::themesIn($userId, $cityId);
        $stmt   = Database::pdo()->prepare("SELECT earned_at FROM daily_local_passes WHERE user_id = ? AND city_id = ?");
        $stmt->execute([$userId, $cityId]);
        $earnedAt = $stmt->fetchColumn();
        $n = (int) substr($cityId, 5);
        return [
            'city'     => ['id' => $n, 'name' => CityRepository::findById($n)['name'] ?? null, 'country' => CityRepository::countryOf($n)],
            'done'     => count($themes),
            'total'    => count(DailyThemes::THEMES),
            'themes'   => array_values($themes),
            'earned'   => $earnedAt !== false,
            'earnedAt' => $earnedAt !== false ? strtotime((string) $earnedAt) : null,
        ];
    }

    /**
     * A user's passes and per-city progress (profile): passes [{city,
     * earnedAt}], progress [{city, done, total, themes, earned, stamps}] for
     * every city with an approved proof, most advanced first; stamps:
     * {theme: {date, proofId}}, the first photo that earned each stamp.
     */
    public static function forUser(string $userId): array
    {
        $pdo  = Database::pdo();
        $stmt = $pdo->prepare("
            SELECT p.id, p.city_id, ch.name AS city_name, dc.theme, dc.challenge_date
            FROM daily_proofs p
            JOIN daily_challenges dc ON dc.id = p.challenge_id
            JOIN channels ch         ON ch.id = p.city_id
            WHERE p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo
        ");
        $stmt->execute([$userId]);
        $byCity = [];
        $names  = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byCity[$r['city_id']][] = $r;
            $names[$r['city_id']]    = $r['city_name'];
        }

        $stmt = $pdo->prepare("
            SELECT lp.city_id, ch.name AS city_name, lp.earned_at
            FROM daily_local_passes lp
            JOIN channels ch ON ch.id = lp.city_id
            WHERE lp.user_id = ?
            ORDER BY lp.earned_at
        ");
        $stmt->execute([$userId]);
        $passes = [];
        $earned = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $earned[$r['city_id']] = true;
            $passes[] = ['city' => self::city($r['city_id'], $r['city_name']), 'earnedAt' => strtotime((string) $r['earned_at'])];
        }

        $progress = [];
        foreach ($byCity as $cityId => $rows) {
            $themes = self::themesOf($rows);
            $stamps = [];
            foreach ($rows as $r) {
                $key = DailyThemes::effective($r['theme'] ?? null, $r['challenge_date'] ?? null);
                if ($key === null || !in_array($key, $themes, true)) {
                    continue;
                }
                $client = DailyThemes::client($key);
                if (!isset($stamps[$client]) || $r['challenge_date'] < $stamps[$client]['date']) {
                    $stamps[$client] = ['date' => $r['challenge_date'], 'proofId' => $r['id']];
                }
            }
            $progress[] = [
                'stamps' => (object) $stamps,
                'city'   => self::city($cityId, $names[$cityId]),
                'done'   => count($themes),
                'total'  => count(DailyThemes::THEMES),
                'themes' => array_map([DailyThemes::class, 'client'], $themes),
                'earned' => isset($earned[$cityId]),
                // Levelling stamps (2026-12-03): plays and level per theme, the Local Pass tier, the way to the next.
                'levels' => DailyStampLevels::page(DailyStampLevels::countRows($rows), isset($earned[$cityId])),
            ];
        }
        usort($progress, static fn(array $a, array $b): int => $b['done'] <=> $a['done']);
        // Special days: limited-edition stamps, apart from the 7 (never a Local Pass stamp).
        return ['passes' => $passes, 'progress' => $progress, 'specials' => DailySpecials::stampsFor($userId)];
    }

    /**
     * Which of $userIds hold the Local Pass of $cityId, as a set. Never throws
     * (chat badges must not fail because of it): empty on any error.
     */
    public static function holdersIn(array $userIds, string $cityId): array
    {
        if ($userIds === []) {
            return [];
        }
        try {
            $stmt = Database::pdo()->prepare("
                SELECT user_id FROM daily_local_passes
                WHERE city_id = ? AND user_id = ANY (string_to_array(?, ','))
            ");
            $stmt->execute([$cityId, implode(',', $userIds)]);
            return array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (\Throwable $e) {
            error_log('[daily] local pass holders failed: ' . $e->getMessage());
            return [];
        }
    }

    private static function city(string $cityId, ?string $name): array
    {
        return ['id' => (int) substr($cityId, 5), 'name' => $name, 'country' => CityRepository::countryOf($cityId)];
    }
}
