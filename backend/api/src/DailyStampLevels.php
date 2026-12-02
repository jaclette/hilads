<?php

declare(strict_types=1);

/**
 * Levelling stamps and a levelled Local Pass (2026-12-03, docs/mockups/hilads_stamp_levels_mockup.html). Status
 * only: no points, no ranking, no Launch Season (nothing in scoring reads it).
 *
 * A stamp's level, per theme and city, comes from how many times I played that theme there: the approved photos
 * (not seed, demo or a Hilads suggestion), the whole history, each photo's theme read as today (old and renamed
 * keys, DailyThemes::effective). Special days stay one-off stamps, no level. Read-only: nothing is written.
 *
 * The Local Pass tier in a city is the level of my weakest of the 7 stamps there (Stamped = the pass as it is
 * today … Icon = all 7 at level 5). A pass already earned (daily_local_passes, never taken back) is at least
 * Stamped even if a photo behind it was removed since.
 */
final class DailyStampLevels
{
    /** Plays needed for levels 1..5. */
    public const LEVELS = [1, 3, 7, 15, 30];

    /** Tier keys 1..5 (owner 2026-12-03: names that don't clash with the Local mode or the ambassador's Legend). */
    public const TIERS = [1 => 'stamped', 2 => 'regular', 3 => 'insider', 4 => 'expert', 5 => 'icon'];

    public static function level(int $plays): int
    {
        $l = 0;
        foreach (self::LEVELS as $i => $need) {
            if ($plays >= $need) $l = $i + 1;
        }
        return $l;
    }

    /** Plays per current theme key from proof rows {theme, challenge_date} (special days left out). */
    public static function countRows(array $rows): array
    {
        $n = array_fill_keys(DailyThemes::keys(), 0);
        foreach ($rows as $r) {
            $key = DailyThemes::effective($r['theme'] ?? null, $r['challenge_date'] ?? null);
            if ($key !== null && isset($n[$key])) $n[$key]++;
        }
        return $n;
    }

    /** The tier (0..5) from plays per theme: the weakest stamp's level. */
    public static function tier(array $counts): int
    {
        $min = 5;
        foreach (DailyThemes::keys() as $k) {
            $min = min($min, self::level((int) ($counts[$k] ?? 0)));
        }
        return $min;
    }

    /**
     * One city's stamps for the Passport: per client theme key {plays, level, toNext}, the tier, and the way to the
     * next tier: {tier, at (stamps already at its level), missing: [{theme, more}] fewest plays left first}.
     */
    public static function page(array $counts, bool $passHeld): array
    {
        $tier = max(self::tier($counts), $passHeld ? 1 : 0);
        $stamps = [];
        foreach (DailyThemes::keys() as $k) {
            $p = (int) ($counts[$k] ?? 0);
            $l = self::level($p);
            $stamps[DailyThemes::client($k)] = ['plays' => $p, 'level' => $l, 'toNext' => $l < 5 ? self::LEVELS[$l] - $p : 0];
        }
        $next = null;
        if ($tier < 5) {
            $need = self::LEVELS[$tier];
            $missing = [];
            foreach (DailyThemes::keys() as $k) {
                $p = (int) ($counts[$k] ?? 0);
                if ($p < $need) $missing[] = ['theme' => DailyThemes::client($k), 'more' => $need - $p];
            }
            usort($missing, static fn(array $a, array $b): int => $a['more'] <=> $b['more']);
            $next = ['tier' => $tier + 1, 'key' => self::TIERS[$tier + 1], 'at' => 7 - count($missing), 'missing' => $missing];
        }
        return ['stamps' => $stamps, 'tier' => $tier, 'tierKey' => self::TIERS[$tier] ?? null, 'nextTier' => $next];
    }

    /** The tier (0..5) of several players in one city, for the chat label. One query. */
    public static function tiersIn(array $userIds, string $cityId): array
    {
        if ($userIds === []) return [];
        try {
            $stmt = Database::pdo()->prepare("
                SELECT p.user_id, dc.theme, dc.challenge_date::text AS challenge_date
                FROM daily_proofs p JOIN daily_challenges dc ON dc.id = p.challenge_id
                WHERE p.city_id = ? AND p.user_id = ANY (string_to_array(?, ','))
                  AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo AND NOT p.is_suggestion");
            $stmt->execute([$cityId, implode(',', $userIds)]);
            $by = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $by[$r['user_id']][] = $r;
            $held = DailyLocalPass::holdersIn($userIds, $cityId);
            $out = [];
            foreach ($userIds as $uid) {
                $t = max(isset($by[$uid]) ? self::tier(self::countRows($by[$uid])) : 0, isset($held[$uid]) ? 1 : 0);
                if ($t > 0) $out[$uid] = $t;
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[daily] stamp tiers failed: ' . $e->getMessage());
            return [];
        }
    }
}
