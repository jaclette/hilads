<?php

declare(strict_types=1);

/**
 * UserBadgeService - resolves identity badges for users in a city context.
 *
 * Primary badge   (always one):
 *   ghost  Ghost    - anonymous guest session (no registered account)
 *   fresh  Fresh    - registered user, account < 60 days old
 *   regular  Crew    - registered user, account ≥ 60 days old
 *
 * Context badge   (at most one, city-specific):
 *   host   Legend   - ambassador role for this city
 *   null              - no context badge
 */
final class UserBadgeService
{
    // Threshold for "fresh" users: 60 days (roughly 2 months)
    private const FRESH_TTL = 60 * 24 * 3600;

    // Home-city name → ISO-2 country, built once from the (cached) cities list.
    private static ?array $cityCountryMap = null;

    private static function countryForCity(?string $cityName): ?string
    {
        if (!$cityName) return null;
        if (self::$cityCountryMap === null) {
            self::$cityCountryMap = [];
            foreach (CityRepository::all() as $c) {
                if (!empty($c['name'])) {
                    self::$cityCountryMap[mb_strtolower(trim($c['name']))] = $c['country'] ?? null;
                }
            }
        }
        return self::$cityCountryMap[mb_strtolower(trim($cityName))] ?? null;
    }

    // ISO-2 country for a 'city_<int>' channel id (the user's current_city_id).
    // More reliable than home_city for the World flag: home_city is often unset,
    // but current_city_id is stamped whenever a user is active in a city.
    private static function countryForCityChannelId(?string $cityChannelId): ?string
    {
        if (!is_string($cityChannelId) || !preg_match('/^city_(\d+)$/', $cityChannelId, $m)) return null;
        $c = CityRepository::findById((int) $m[1]);
        return $c['country'] ?? null;
    }


    // ── Single-user resolution ─────────────────────────────────────────────────

    /**
     * Resolve both badges for a single user in a city.
     *
     * @param array|null $user       Full user row (id, created_at, home_city, …)
     *                               or null for a guest session.
     * @param int        $cityChannelId  Integer city ID (e.g. 20 for 'city_20').
     * @param string     $cityName   City display name (e.g. 'Paris').
     */
    public static function resolveForCity(?array $user, int $cityChannelId, string $cityName): array
    {
        $primary = self::primaryForUser($user);
        $context = null;

        if ($user !== null) {
            $channelKey = 'city_' . $cityChannelId;

            // Ambassador check
            $stmt = Database::pdo()->prepare("
                SELECT 1 FROM user_city_roles
                WHERE user_id = ? AND city_id = ? AND role = 'ambassador'
            ");
            $stmt->execute([$user['id'], $channelKey]);
            if ($stmt->fetchColumn()) {
                $context = ['key' => 'host', 'label' => 'Legend'];
            }
        }

        return ['primaryBadge' => $primary, 'contextBadge' => $context];
    }

    // ── Batch resolution (messages and presence) ───────────────────────────────

    /**
     * Batch-resolve full badges for many registered users in one city.
     * Runs exactly two DB queries regardless of how many users there are.
     *
     * @param string[] $userIds       Array of registered user IDs.
     * @param int      $cityChannelId Integer city ID.
     * @param string   $cityName      City display name.
     * @return array   [ userId => ['primaryBadge' => …, 'contextBadge' => …] ]
     */
    public static function batchForCity(array $userIds, int $cityChannelId, string $cityName): array
    {
        if (empty($userIds)) {
            return [];
        }

        $channelKey = 'city_' . $cityChannelId;
        $in         = implode(',', array_fill(0, count($userIds), '?'));

        // 1 query: fetch created_at + home_city + vibe for all senders
        $stmt = Database::pdo()->prepare(
            "SELECT id, created_at, home_city, vibe FROM users WHERE id IN ($in)"
        );
        $stmt->execute($userIds);
        $userRows = [];
        foreach ($stmt->fetchAll() as $row) {
            $userRows[$row['id']] = $row;
        }

        // 2nd query: fetch ambassador roles for this city
        $ambassadors = [];
        $stmt = Database::pdo()->prepare(
            "SELECT user_id FROM user_city_roles
             WHERE city_id = ? AND role = 'ambassador' AND user_id IN ($in)"
        );
        $stmt->execute([$channelKey, ...$userIds]);
        foreach ($stmt->fetchAll() as $row) {
            $ambassadors[$row['user_id']] = true;
        }

        $result = [];
        foreach ($userIds as $userId) {
            $u       = $userRows[$userId] ?? null;
            $primary = self::primaryForUser($u);
            $context = null;

            if ($u !== null) {
                if (isset($ambassadors[$userId])) {
                    $context = ['key' => 'host', 'label' => 'Legend'];
                }
            }

            $result[$userId] = [
                'primaryBadge' => $primary,
                'contextBadge' => $context,
                'vibe'         => $u['vibe'] ?? 'chill',
            ];
        }

        return $result;
    }

    /**
     * Single-query batch: resolves full badges for ALL given user IDs in one round-trip.
     * Combines the batchForCity (2 queries) + ambassadorsForCity (1 query) pattern into 1.
     *
     * Use this when you need badge data for both messages and presence users simultaneously -
     * pass all unique IDs at once, then slice the result as needed.
     *
     * @param string[] $userIds        All registered user IDs to resolve (messages + presence).
     * @param int      $cityChannelId  Integer city ID.
     * @param string   $cityName       City display name.
     * @return array   [ userId => ['primaryBadge' => …, 'contextBadge' => …, 'vibe' => …] ]
     */
    public static function batchFull(array $userIds, int $cityChannelId, string $cityName): array
    {
        if (empty($userIds)) {
            return [];
        }

        $channelKey = 'city_' . $cityChannelId;
        $in         = implode(',', array_fill(0, count($userIds), '?'));

        // One query: user profile data + ambassador role (LEFT JOIN, no N+1).
        $stmt = Database::pdo()->prepare(
            "SELECT u.id, u.created_at, u.home_city, u.current_city_id, u.vibe, u.mode,
                    u.profile_thumb_photo_url, u.profile_photo_url,
                    (ucr.user_id IS NOT NULL) AS is_ambassador
             FROM users u
             LEFT JOIN user_city_roles ucr
               ON ucr.user_id = u.id AND ucr.city_id = ? AND ucr.role = 'ambassador'
             WHERE u.id IN ($in)"
        );
        $stmt->execute([$channelKey, ...$userIds]);
        $passes = $cityChannelId > 0 ? DailyLocalPass::holdersIn($userIds, $channelKey) : [];
        // The Local Pass tier (1..5, 2026-12-03): the chat shows its short name next to the pass mark.
        $tiers  = $cityChannelId > 0 ? DailyStampLevels::tiersIn($userIds, $channelKey) : [];

        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $uid           = $row['id'];
            $primary       = self::primaryForUser($row);
            $isAmbassador  = (bool) $row['is_ambassador'];

            if ($isAmbassador) {
                $context = ['key' => 'host', 'label' => 'Legend'];
            } else {
                $context = null;
            }

            $result[$uid] = [
                'primaryBadge'   => $primary,
                'contextBadge'   => $context,
                'vibe'           => $row['vibe'] ?? 'chill',
                'mode'           => $row['mode'] ?? null,
                'is_ambassador'  => $isAmbassador,
                // Holds this city's Daily Challenge Local Pass (V2-03).
                'localPass'      => isset($passes[$uid]),
                'localPassTier'  => $tiers[$uid] ?? null,
                // Small proxied thumbnail (never the full image) for the chat
                // message avatar. Prefer a pre-generated thumb; else proxy the full
                // photo through /img-thumb (≤400px) so we never ship a 100KB+ avatar.
                'thumbAvatarUrl' => R2Uploader::thumbProxy($row['profile_thumb_photo_url'] ?? $row['profile_photo_url'] ?? null),
                // Country (ISO-2) → flag next to the nickname in the World channel.
                // Prefer the CURRENT city (reliably stamped when a user is active),
                // fall back to home_city (often unset). Without this, most users
                // showed no flag because home_city was null.
                'country'        => self::countryForCityChannelId($row['current_city_id'] ?? null)
                                    ?? self::countryForCity($row['home_city'] ?? null),
            ];
        }

        return $result;
    }

    /**
     * Batch-check ambassador roles only (one query).
     * Used when we already have user data from a JOIN (presence list).
     *
     * @return array [ userId => true ] for ambassador users only.
     */
    public static function ambassadorsForCity(array $userIds, int $cityChannelId): array
    {
        if (empty($userIds)) {
            return [];
        }

        $channelKey = 'city_' . $cityChannelId;
        $in         = implode(',', array_fill(0, count($userIds), '?'));

        $stmt = Database::pdo()->prepare(
            "SELECT user_id FROM user_city_roles
             WHERE city_id = ? AND role = 'ambassador' AND user_id IN ($in)"
        );
        $stmt->execute([$channelKey, ...$userIds]);

        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[$row['user_id']] = true;
        }
        return $result;
    }

    // ── Primary badge helper (no DB needed) ───────────────────────────────────

    /**
     * Compute the primary badge from a user row or null (guest).
     * Safe to call with only { created_at } populated in the user array.
     */
    public static function primaryForUser(?array $user): array
    {
        if ($user === null) {
            return ['key' => 'ghost', 'label' => 'Ghost'];
        }

        $raw = $user['created_at'] ?? 0;
        $ts  = is_numeric($raw) ? (int) $raw : (int) strtotime((string) $raw);

        if ($ts > 0 && (time() - $ts) < self::FRESH_TTL) {
            return ['key' => 'fresh', 'label' => 'Fresh'];
        }

        return ['key' => 'regular', 'label' => 'Crew'];
    }
}
