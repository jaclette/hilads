<?php

declare(strict_types=1);

/**
 * Rate Hilads (owner, 2026-12-24, docs/mockups/rate-hilads.html).
 *
 * 1. The likes card: likes on my photos since the card last showed (likes_card_seen, one batch at a time, the last 7
 *    days at most): the photo with the most new likes, how many people, their countries, up to five faces. Real
 *    voters only (no deleted, banned, test or internal account).
 * 2. The review request: the app asks here before calling the store's own window, and the request is counted
 *    (review_requests). Allowed for a real account signed up at least a day ago with 2 photos or more, never asked
 *    in the last 60 days and fewer than 3 times in all; the likes moment also needs 3 likes on the card's photo.
 *    The stores never say whether the window appeared or what was rated: a request is all we know.
 * A review never gives points or anything else.
 */
final class StoreReview
{
    public const MOMENTS = ['likes_card', 'won_day', 'friend_streak'];
    public const MIN_PHOTOS = 2;
    public const MIN_LIKES = 3;
    public const GAP_DAYS = 60;
    public const MAX_ASKS = 3;

    /** Real voters (u = the voter). */
    public static function realVoter(): string
    {
        return "u.deleted_at IS NULL AND NOT (coalesce(u.is_review, false) OR coalesce(u.is_demo, false) OR coalesce(u.is_fake, false)
                OR coalesce(u.is_admin, false)) AND lower(coalesce(u.username, '')) NOT IN ('hilads', 'jaclette')
                AND NOT EXISTS (SELECT 1 FROM user_signups e WHERE e.user_id = u.id AND e.utm->>'utm_content' = 'test_e2e')
                AND NOT EXISTS (SELECT 1 FROM bans b WHERE b.user_id = u.id AND (b.expires_at IS NULL OR b.expires_at > now()))";
    }

    /** The likes card, or null when no new like came since it last showed. */
    public static function likesCard(string $userId): ?array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT vote_id FROM likes_card_seen WHERE user_id = ?");
        $st->execute([$userId]);
        $since = (int) ($st->fetchColumn() ?: 0);
        $blocked = BlockRepository::getBidirectional($userId, null)['user_ids'];
        $st = $pdo->prepare("
            SELECT v.id, v.proof_id, v.voter_user_id, coalesce(u.display_name, u.username) AS name, u.username,
                   coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo, coalesce(u.current_city_id, u.home_city_id) AS city
              FROM daily_votes v
              JOIN daily_proofs p ON p.id = v.proof_id AND p.user_id = :me AND NOT coalesce(p.is_seed, false) AND p.moderation_status <> 'removed'
              JOIN users u ON u.id = v.voter_user_id
             WHERE v.id > :since AND v.created_at > now() - interval '7 days' AND v.voter_user_id <> :me AND " . self::realVoter() . "
             ORDER BY v.id DESC LIMIT 500");
        $st->execute(['me' => $userId, 'since' => $since]);
        $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), static fn($r) => !in_array($r['voter_user_id'], $blocked, true)));
        if ($rows === []) return null;
        $batch = max(array_map(static fn($r) => (int) $r['id'], $rows));
        $by = [];
        foreach ($rows as $r) $by[$r['proof_id']][] = $r;
        uasort($by, static fn($a, $b) => count($b) <=> count($a) ?: (int) $b[0]['id'] <=> (int) $a[0]['id']);
        $proofId = (string) array_key_first($by);
        $likes = $by[$proofId];
        $countries = [];
        $faces = [];
        foreach ($likes as $r) {
            $country = null;
            if (preg_match('/^city_(\d+)$/', (string) $r['city'], $m)) $country = CityRepository::findById((int) $m[1])['country'] ?? null;
            if ($country) $countries[$country] = ($countries[$country] ?? 0) + 1;
            if (count($faces) < 5) $faces[] = ['id' => $r['voter_user_id'], 'name' => $r['name'] ?: $r['username'], 'photo' => $r['photo'], 'country' => $country];
        }
        arsort($countries);
        $p = $pdo->prepare("SELECT p.photo_url, c.challenge_date::text AS d FROM daily_proofs p JOIN daily_challenges c ON c.id = p.challenge_id WHERE p.id = ?");
        try { $p->execute([$proofId]); $row = $p->fetch(PDO::FETCH_ASSOC) ?: []; } catch (\Throwable) { $row = []; }
        // 2026-12-25 (owner): the card names the photo's day ("2 new likes on yesterday's photo") and the viewer it
        // opens lists these likers first, marked new. Older apps ignore the two fields.
        return ['batch' => $batch, 'proofId' => $proofId, 'count' => count($likes), 'countries' => array_slice(array_keys($countries), 0, 3),
                'faces' => $faces, 'thumb' => $row['photo_url'] ?? null, 'review' => self::eligible($userId),
                'date' => $row['d'] ?? null, 'today' => DailyClock::currentDate(),
                'newIds' => array_values(array_unique(array_map(static fn($r) => (string) $r['voter_user_id'], $likes)))];
    }

    /** The card was on screen: this batch is done (the next card needs newer likes). */
    public static function markSeen(string $userId, int $batch): void
    {
        Database::pdo()->prepare("INSERT INTO likes_card_seen (user_id, vote_id, seen_at) VALUES (?, ?, now())
                                  ON CONFLICT (user_id) DO UPDATE SET vote_id = GREATEST(likes_card_seen.vote_id, EXCLUDED.vote_id), seen_at = now()")
            ->execute([$userId, $batch]);
    }

    /** May the store's window be asked for this account now (everything but the moment's own condition)? */
    /** The review rules hold for this account. */
    public static function eligible(string $userId): bool
    {
        return self::reason($userId) === null;
    }

    /**
     * Why this account may not be asked now (null = it may): not_real (test, team, banned, deleted), new_account
     * (signed up less than a day ago, or today), few_photos (under 2), cooldown (asked in the last 60 days), max_asks
     * (asked 3 times already).
     */
    public static function reason(string $userId): ?string
    {
        $st = Database::pdo()->prepare("
            SELECT (" . self::realVoter() . ") AS real,
                   to_timestamp(u.created_at) < now() - interval '1 day' AND (to_timestamp(u.created_at) AT TIME ZONE 'UTC')::date < (now() AT TIME ZONE 'UTC')::date AS old_enough,
                   (SELECT count(*) FROM daily_proofs p WHERE p.user_id = u.id AND NOT coalesce(p.is_seed, false)
                     AND p.moderation_status NOT IN ('removed', 'rejected')) AS photos,
                   EXISTS (SELECT 1 FROM review_requests r WHERE r.user_id = u.id AND r.created_at > now() - make_interval(days => :gap)) AS recent,
                   (SELECT count(*) FROM review_requests r WHERE r.user_id = u.id) AS asks
              FROM users u WHERE u.id = :id");
        $st->execute(['id' => $userId, 'gap' => self::GAP_DAYS]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || !DailyProofRepository::bool($r['real'])) return 'not_real';
        if ((int) $r['asks'] >= self::MAX_ASKS) return 'max_asks';
        if (DailyProofRepository::bool($r['recent'])) return 'cooldown';
        if (!DailyProofRepository::bool($r['old_enough'])) return 'new_account';
        if ((int) $r['photos'] < self::MIN_PHOTOS) return 'few_photos';
        return null;
    }

    /** Why the app itself did not call the store window (it says so from the 26 Dec update on). */
    public const APP_SKIPS = ['no_window', 'store_unavailable', 'blocked_error', 'blocked_removed_photo', 'blocked_refusal',
                              'blocked_report', 'push_opened', 'screen_busy', 'not_called'];

    /**
     * The app reached a happy moment and asks here before calling the store's window: true (and counted) when allowed.
     * The likes moment needs 3 real likes on the card's photo; the others are checked by the app (its own celebration
     * just closed). With $skip the app says it won't call the window (and why): only recorded.
     * Every call is a row of review_events (Admin › Growth › Reviews), when migrated.
     */
    public static function request(string $userId, string $moment, string $platform, ?string $proofId, ?string $skip = null): bool
    {
        if (!in_array($moment, self::MOMENTS, true)) return false;
        $reason = self::reason($userId);
        $outcome = $reason;
        if ($skip !== null) {
            $outcome = in_array($skip, self::APP_SKIPS, true) ? $skip : 'not_called';
        } elseif ($reason === null && $moment === 'likes_card') {
            if ($proofId === null) $outcome = 'few_likes';
            else {
                $st = Database::pdo()->prepare("SELECT count(*) FROM daily_votes v JOIN daily_proofs p ON p.id = v.proof_id AND p.user_id = :me
                                                JOIN users u ON u.id = v.voter_user_id WHERE v.proof_id = :p AND v.voter_user_id <> :me AND " . self::realVoter());
                $st->execute(['me' => $userId, 'p' => $proofId]);
                if ((int) $st->fetchColumn() < self::MIN_LIKES) $outcome = 'few_likes';
            }
        }
        $platform = in_array($platform, ['ios', 'android'], true) ? $platform : 'other';
        $ok = $skip === null && $outcome === null;
        if ($ok) {
            Database::pdo()->prepare("INSERT INTO review_requests (user_id, moment, platform) VALUES (?, ?, ?)")->execute([$userId, $moment, $platform]);
        }
        self::logEvent($userId, 'check', $moment, $reason === null, $ok ? 'requested' : $outcome, $platform);
        return $ok;
    }

    /** One row of review_events (kinds: check, settings), never failing the caller. */
    public static function logEvent(?string $userId, string $kind, ?string $moment, ?bool $eligible, ?string $outcome, ?string $platform = null): void
    {
        try {
            if (!self::tracked()) return;
            $platform ??= Request::platform();
            Database::pdo()->prepare("INSERT INTO review_events (user_id, kind, moment, eligible, outcome, platform, app_version, country)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$userId, $kind, $moment, $eligible === null ? null : ($eligible ? 'true' : 'false'), $outcome,
                           in_array($platform, ['ios', 'android', 'web'], true) ? $platform : 'other', self::appVersion(), self::country($userId)]);
        } catch (\Throwable $e) {
            error_log('[store-review] event: ' . $e->getMessage());
        }
    }

    /** Settings › Send feedback: kept for Admin › Growth › Reviews. Never decides who is asked to rate. */
    public static function feedback(?string $userId, string $text): bool
    {
        $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '');
        if ($text === '' || !self::tracked()) return false;
        Database::pdo()->prepare("INSERT INTO app_feedback (user_id, text, platform, app_version, country) VALUES (?, ?, ?, ?, ?)")
            ->execute([$userId, mb_substr($text, 0, 2000), Request::platform(), self::appVersion(), self::country($userId)]);
        return true;
    }

    /** review_events and app_feedback exist (migrate.php ran). */
    public static function tracked(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try {
                $ok = (bool) Database::pdo()->query("SELECT to_regclass('public.review_events') IS NOT NULL AND to_regclass('public.app_feedback') IS NOT NULL")->fetchColumn();
            } catch (\Throwable) { $ok = false; }
        }
        return $ok;
    }

    private static function appVersion(): ?string
    {
        $v = trim((string) ($_SERVER['HTTP_X_APP_VERSION'] ?? ''));
        return preg_match('/^\d+(\.\d+){0,3}$/', $v) ? $v : null;
    }

    /** The player's country: their current city, else home. */
    private static function country(?string $userId): ?string
    {
        if ($userId === null) return null;
        try {
            $st = Database::pdo()->prepare("SELECT coalesce(current_city_id, home_city_id) FROM users WHERE id = ?");
            $st->execute([$userId]);
            if (preg_match('/^city_(\d+)$/', (string) $st->fetchColumn(), $m)) return CityRepository::findById((int) $m[1])['country'] ?? null;
        } catch (\Throwable) {}
        return null;
    }

    /** Admin › Dashboard: requests per Saigon day and moment, the last $days days. */
    public static function adminDays(int $days = 14): array
    {
        $st = Database::pdo()->prepare("
            SELECT to_char(created_at AT TIME ZONE 'Asia/Ho_Chi_Minh', 'YYYY-MM-DD') AS day, moment, platform, count(*) AS n
              FROM review_requests WHERE created_at > now() - make_interval(days => :d) GROUP BY 1, 2, 3 ORDER BY 1 DESC");
        $st->execute(['d' => $days]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['day']] ??= ['day' => $r['day'], 'likes_card' => 0, 'won_day' => 0, 'friend_streak' => 0, 'ios' => 0, 'android' => 0];
            $out[$r['day']][$r['moment']] = ($out[$r['day']][$r['moment']] ?? 0) + (int) $r['n'];
            if (isset($out[$r['day']][$r['platform']])) $out[$r['day']][$r['platform']] += (int) $r['n'];
        }
        return array_values($out);
    }
}
