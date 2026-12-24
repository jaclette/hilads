<?php

declare(strict_types=1);

/**
 * The guest welcome (owner, 2026-12-24, docs/mockups/guest-welcome.html): a full screen for a guest who opens the app
 * again (from the second launch, once a day, never after three closes; the app decides when). This serves what it
 * shows: five real faces of players who posted today (a profile photo, an approved photo today, one per country first),
 * the number of countries that posted today, the trip's count, and Admin's switch (app_settings guest_welcome, on by
 * default). It also keeps its events for Admin › Dashboard (guest_welcome_events).
 */
class GuestWelcome
{
    public const KINDS = ['shown', 'tapped', 'closed', 'stopped', 'created'];

    public static function enabled(): bool
    {
        try {
            $v = Database::pdo()->query("SELECT value FROM app_settings WHERE key = 'guest_welcome'")->fetchColumn();
            return $v === false || $v !== '0';
        } catch (\Throwable) {
            return true;
        }
    }

    public static function setEnabled(bool $on, string $by): void
    {
        Database::pdo()->prepare("
            INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES ('guest_welcome', ?, now(), ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by
        ")->execute([$on ? '1' : '0', $by]);
    }

    /** Today's real approved photos: [user_id, photo, city_id], newest first. No demo, seed or suggestion photo. */
    private static function todayRows(): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT p.user_id, u.profile_photo_url, p.city_id, u.guest_id, u.locale
            FROM daily_proofs p
            JOIN daily_challenges c ON c.id = p.challenge_id
            JOIN users u ON u.id = p.user_id
            WHERE c.challenge_date = ? AND c.status IN ('scheduled', 'published')
              AND p.moderation_status = 'approved'
              AND NOT COALESCE(p.is_demo, false) AND NOT COALESCE(p.is_seed, false) AND NOT COALESCE(p.is_suggestion, false)
              AND u.deleted_at IS NULL AND NOT COALESCE(u.is_fake, false) AND NOT COALESCE(u.is_demo, false)
              AND NOT COALESCE(u.is_review, false) AND NOT COALESCE(u.is_admin, false)
              AND lower(coalesce(u.username, '')) NOT IN ('hilads', 'jaclette')
              AND NOT EXISTS (SELECT 1 FROM contest_testers ct WHERE ct.user_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM user_signups e2e WHERE e2e.user_id = u.id AND e2e.utm->>'utm_content' = 'test_e2e')
              AND NOT EXISTS (SELECT 1 FROM bans b WHERE (b.user_id = u.id OR (u.guest_id IS NOT NULL AND b.guest_id = u.guest_id))
                              AND (b.expires_at IS NULL OR b.expires_at > now()))
            ORDER BY p.created_at DESC
            LIMIT 500
        ");
        $stmt->execute([DailyClock::currentDate()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The screen's content: {enabled, faces: [{photoUrl, country, locale}], countries, trip: {count, goal, started, reached} | null}. */
    public static function payload(?string $guestId): array
    {
        if (!self::enabled()) {
            return ['enabled' => false, 'faces' => [], 'countries' => 0, 'trip' => null];
        }
        $rows = self::todayRows();
        $blocked = [];
        if ($guestId !== null && $guestId !== '' && class_exists('BlockRepository')) {
            try { $blocked = array_map('strval', BlockRepository::getBidirectional(null, $guestId)['user_ids'] ?? []); } catch (\Throwable) {}
        }
        $countries = [];
        $byCountry = [];
        $seen = [];
        foreach ($rows as $r) {
            $cc = CityRepository::countryOf($r['city_id'] ?? null);
            if ($cc !== null) $countries[$cc] = true;
            $uid = (string) $r['user_id'];
            if (isset($seen[$uid]) || in_array($uid, $blocked, true) || trim((string) $r['profile_photo_url']) === '') continue;
            $seen[$uid] = true;
            $byCountry[$cc ?? '?'][] = ['photoUrl' => R2Uploader::thumbProxy($r['profile_photo_url']), 'country' => $cc,
                                         'locale' => DailyI18n::normalize($r['locale'] ?? null)];
        }
        // Five faces, one per country first, then more from the same countries.
        $faces = [];
        for ($round = 0; count($faces) < 5 && $round < 5; $round++) {
            foreach ($byCountry as $list) {
                if (isset($list[$round]) && count($faces) < 5) $faces[] = $list[$round];
            }
        }
        return ['enabled' => true, 'faces' => $faces, 'countries' => count($countries), 'trip' => self::trip()];
    }

    /**
     * The trip band's numbers: before the start the "I'm in" count (saidIn), from the start the unlock counter (count).
     */
    private static function trip(): ?array
    {
        if (!class_exists('Contest')) return null;
        try {
            $s = Contest::visibleFor(null);   // the season the Trip tab shows a guest
            if ($s === null) return null;
            $phase = Contest::phase($s);
            if (in_array($phase, ['ended', 'archived', 'over', 'draft'], true)) return null;
            $goal = ($s['prize_threshold_players'] ?? null) !== null && (int) $s['prize_threshold_players'] > 0 ? (int) $s['prize_threshold_players'] : null;
            $started = !in_array($phase, ['teaser', 'upcoming'], true);
            // Before the start (owner, 2026-12-24): no bar and no "of 500", only "N people already said I'm in"
            // (saidIn: real accounts and guests only; it doesn't move the unlock counter). count stays null so
            // the app of the morning of 2026-12-24 (which read count as "of 500") hides its bar too.
            // From the start: count = the unlock counter (Contest::standings, ContestCounter's rules).
            $saidIn = !$started ? self::saidIn((int) $s['id']) : null;
            $count = $started ? (int) (Contest::standings($s)['counter']['players'] ?? 0) : null;
            return ['count' => $count, 'saidIn' => $saidIn, 'goal' => $goal, 'phase' => $phase, 'started' => $started,
                    'reached' => $goal !== null && $count !== null && $count >= $goal, 'startDate' => (string) $s['start_date']];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * "N people already said I'm in": the season's "I'm in" (ContestNotify's accounts and guests) without deleted, review,
     * demo, fake (seeded), admin or hidden accounts, testers, @hilads / @jaclette, test sign-ups (test_e2e) and banned
     * accounts or guests; a guest who has since made an account counts once (as the account, when it is real).
     */
    public static function saidIn(int $seasonId): int
    {
        $st = Database::pdo()->prepare("
            SELECT (SELECT count(*) FROM contest_interest ci JOIN users u ON u.id = ci.user_id
                     WHERE ci.season_id = :s AND u.deleted_at IS NULL
                       AND NOT (u.is_review OR u.is_demo OR u.is_fake OR u.is_admin OR u.hidden_from_rankings)
                       AND lower(coalesce(u.username, '')) NOT IN ('hilads', 'jaclette')
                       AND NOT EXISTS (SELECT 1 FROM contest_testers t WHERE t.user_id = u.id)
                       AND NOT EXISTS (SELECT 1 FROM user_signups e WHERE e.user_id = u.id AND e.utm->>'utm_content' = 'test_e2e')
                       AND NOT EXISTS (SELECT 1 FROM bans b WHERE (b.user_id = u.id OR (u.guest_id IS NOT NULL AND b.guest_id = u.guest_id))
                                       AND (b.expires_at IS NULL OR b.expires_at > now())))
                 + (SELECT count(*) FROM contest_interest_guest g
                     WHERE g.season_id = :s AND coalesce(g.utm->>'utm_content', '') <> 'test_e2e'
                       AND (g.guest_id IS NULL OR NOT EXISTS (SELECT 1 FROM users u WHERE u.guest_id = g.guest_id))
                       AND NOT EXISTS (SELECT 1 FROM bans b WHERE b.guest_id IS NOT NULL AND b.guest_id = g.guest_id
                                       AND (b.expires_at IS NULL OR b.expires_at > now())))
        ");
        $st->execute(['s' => $seasonId]);
        return (int) $st->fetchColumn();
    }

    /** One event (kind in KINDS) for Admin, from a guest (or the account it just became, for 'created'). */
    public static function record(string $kind, ?string $guestId, ?string $userId, array $props): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('unknown kind');
        }
        Database::pdo()->prepare("
            INSERT INTO guest_welcome_events (guest_id, user_id, kind, launch, guessed, created_at) VALUES (?, ?, ?, ?, ?, now())
        ")->execute([$guestId ?: null, $userId, $kind, isset($props['launch']) ? max(0, min(10000, (int) $props['launch'])) : null,
                     isset($props['guessed']) ? (($props['guessed'] === true) ? 'true' : 'false') : null]);
    }

    /** Admin › Dashboard: per Saigon day, distinct guests who saw it, tapped "I'm in", created an account from it. */
    public static function adminDays(int $days = 14): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT to_char(created_at AT TIME ZONE 'Asia/Ho_Chi_Minh', 'YYYY-MM-DD') AS day,
                   count(DISTINCT guest_id) FILTER (WHERE kind = 'shown')   AS shown,
                   count(DISTINCT guest_id) FILTER (WHERE kind = 'tapped')  AS tapped,
                   count(DISTINCT coalesce(user_id, guest_id)) FILTER (WHERE kind = 'created') AS created
            FROM guest_welcome_events WHERE created_at > now() - make_interval(days => ?)
            GROUP BY 1 ORDER BY 1 DESC
        ");
        $stmt->execute([$days]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
