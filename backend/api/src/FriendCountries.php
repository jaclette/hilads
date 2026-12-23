<?php

declare(strict_types=1);

/**
 * Friends' countries as Passport stamps (owner, 2026-12-23, docs/mockups/friends-ranking-countries.html).
 *
 * - A player's country = the country of the city they play in: their latest photo's city (60 days), else their
 *   current, last seen or home city. (14 days to 2026-12-23: 30 of 43 active players had no home city, and nobody
 *   posted outside their home country.)
 * - A stamp: I have a friend there AND we both posted on the same challenge day at least once since becoming friends.
 *   Kept for good (friend_stamps), even if the friendship ends. Until then: "1 friend, post the same day to get it".
 * - "Find one": up to 4 countries with the most players posting today where I have no friend, never my own.
 *   Each offers one free suggestion a day (the same all day: friend_country_suggestions).
 * - Plus: an interest test only (no price, no payment, no store product), behind Admin's plus_box switch (off).
 * No points, no contest effect. Reversal: DROP TABLE friend_stamps, friend_country_suggestions, plus_interest.
 */
final class FriendCountries
{
    public const FIND_MAX = 4;
    public const PLAYED_DAYS = 14;
    public const PLUS_SETTING = 'plus_box';

    private static function ready(string $table): bool
    {
        static $ok = [];
        if (isset($ok[$table])) return $ok[$table];
        try { return $ok[$table] = (bool) Database::pdo()->query("SELECT to_regclass('public.{$table}')")->fetchColumn(); }
        catch (\Throwable) { return $ok[$table] = false; }
    }

    /** @return array<string, string> user id => country code (the city they play in). */
    public static function countryOf(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare("
            SELECT u.id, coalesce(
                (SELECT c.country FROM daily_proofs p JOIN cities c ON c.channel_id = p.city_id
                  WHERE p.user_id = u.id AND p.moderation_status <> 'removed' AND NOT p.is_demo AND p.created_at > now() - interval '60 days'
                  ORDER BY p.created_at DESC LIMIT 1),
                (SELECT c.country FROM cities c WHERE c.channel_id = coalesce(u.current_city_id, u.last_seen_city_id, u.home_city_id))
            ) AS country
            FROM users u WHERE u.id IN ({$in})");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!empty($r['country'])) $out[(string) $r['id']] = strtoupper((string) $r['country']);
        return $out;
    }

    /** Real players' photos by country over a period (approved, no demo, no internal or test account). */
    private static function postersByCountry(string $fromDate, string $toDate): array
    {
        [$internal] = AdminFriends::people();
        $st = Database::pdo()->prepare("
            SELECT upper(c.country) AS cc, p.user_id
            FROM daily_proofs p JOIN daily_challenges dc ON dc.id = p.challenge_id
            JOIN cities c ON c.channel_id = p.city_id JOIN users u ON u.id = p.user_id
            WHERE dc.challenge_date BETWEEN ?::date AND ?::date AND p.moderation_status = 'approved' AND NOT p.is_demo
              AND u.deleted_at IS NULL AND NOT coalesce(u.is_fake, false) AND NOT coalesce(u.is_demo, false)
              AND NOT coalesce(u.is_review, false) AND NOT coalesce(u.is_admin, false)
            GROUP BY 1, 2");
        $st->execute([$fromDate, $toDate]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($internal[$r['user_id']])) continue;
            $out[(string) $r['cc']][(string) $r['user_id']] = true;
        }
        return $out;
    }

    /** M: the countries where Hilads is played (a real player posted there in the last 14 days). Cached 10 min. */
    public static function playedCountries(): int
    {
        $r = Cache::remember('friend_countries_played_v2', 600, static function (): array {
            $today = DailyClock::currentDate();
            $from = gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - (self::PLAYED_DAYS - 1) * 86400);
            return ['n' => count(self::postersByCountry($from, $today))];
        });
        return (int) ($r['n'] ?? 0);
    }

    /** @return array<string, int> country => real players who posted today, most first. Cached 2 min. */
    public static function postingToday(): array
    {
        $today = DailyClock::currentDate();
        return Cache::remember('friend_countries_today_v1_' . $today, 120, static function () use ($today): array {
            $out = array_map('count', self::postersByCountry($today, $today));
            arsort($out);
            return $out;
        }) ?? [];
    }

    /**
     * The Passport's Friends tab: {countries, played, stamps: [{country, name, friends, stamped}], find: [{country, name,
     * postedToday}], next, plus: {shown, interested}}. Stamps earned since are written here (kept for good).
     */
    public static function view(array $viewer): array
    {
        $me = (string) $viewer['id'];
        $locale = DailyI18n::current();
        $friends = FriendStreaks::friendIds($me);
        $cc = self::countryOf([$me, ...$friends]);
        $myCountry = $cc[$me] ?? null;
        $s = FriendStreaks::streaksOf($me);
        $byCountry = [];
        foreach ($friends as $f) {
            if (!isset($cc[$f])) continue;
            $byCountry[$cc[$f]]['friends'] = ($byCountry[$cc[$f]]['friends'] ?? 0) + 1;
            if (!empty($s['friends'][$f]['ever'])) $byCountry[$cc[$f]]['earn'] = $f;
        }
        $kept = self::stamps($me);
        foreach ($byCountry as $country => $x) {
            if (isset($x['earn']) && !isset($kept[$country])) {
                self::stamp($me, $country, $x['earn']);
                $kept[$country] = date('c');
            }
        }
        $stamps = [];
        foreach (array_unique([...array_keys($kept), ...array_keys($byCountry)]) as $country) {
            $stamps[] = ['country' => $country, 'name' => CountryNamesI18n::name($country, $locale),
                         'friends' => $byCountry[$country]['friends'] ?? 0, 'stamped' => isset($kept[$country]),
                         'stampedAt' => $kept[$country] ?? null];
        }
        usort($stamps, static fn($a, $b) => [$b['stamped'], $b['friends'], $a['name']] <=> [$a['stamped'], $a['friends'], $b['name']]);
        $find = [];
        foreach (self::postingToday() as $country => $n) {
            if ($country === $myCountry || isset($byCountry[$country]) || isset($kept[$country])) continue;
            $find[] = ['country' => $country, 'name' => CountryNamesI18n::name($country, $locale), 'postedToday' => $n];
            if (count($find) >= self::FIND_MAX) break;
        }
        return [
            'countries' => count(array_filter($stamps, static fn($x) => $x['friends'] > 0)),
            'stamped'   => count($kept),
            'played'    => max(self::playedCountries(), count($byCountry)),
            'myCountry' => $myCountry,
            'stamps'    => $stamps,
            'find'      => $find,
            'next'      => $find[0] ?? null,
            'plus'      => ['shown' => self::plusOn(), 'interested' => self::plusInterested($me),
                            'countries' => array_slice(array_column($find, 'country'), 0, 4)],
        ];
    }

    /** @return array<string, string> my stamps: country => when. */
    private static function stamps(string $userId): array
    {
        if (!self::ready('friend_stamps')) return [];
        $st = Database::pdo()->prepare("SELECT country, created_at::text FROM friend_stamps WHERE user_id = ?");
        $st->execute([$userId]);
        return array_column($st->fetchAll(PDO::FETCH_NUM), 1, 0);
    }

    /** Writes a stamp; true when it is new. */
    private static function stamp(string $userId, string $country, string $friendId): bool
    {
        if (!self::ready('friend_stamps')) return false;
        $st = Database::pdo()->prepare("INSERT INTO friend_stamps (user_id, country, friend_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING");
        $st->execute([$userId, $country, $friendId]);
        return $st->rowCount() > 0;
    }

    /**
     * After a photo (with FriendStreaks::notifyPosted): each friend who also posted today gives the author a stamp of
     * their country, and gets the author's. A new stamp sends "New stamp: [country]. You and [name] both posted today."
     */
    public static function afterPost(array $proof): void
    {
        $author = (string) ($proof['user_id'] ?? '');
        if ($author === '' || !empty($proof['is_demo']) || !self::ready('friend_stamps')) return;
        $today = (string) ($proof['challenge_date'] ?? DailyClock::currentDate());
        $s = FriendStreaks::streaksOf($author, $today);
        $both = array_keys(array_filter($s['friends'], static fn($x) => $x['posted']));
        if ($both === []) return;
        $cc = self::countryOf([$author, ...$both]);
        $names = self::names([$author, ...$both]);
        foreach ($both as $f) {
            foreach ([[$author, $f], [$f, $author]] as [$who, $other]) {
                $country = $cc[$other] ?? null;
                if ($country === null || !self::stamp($who, $country, $other)) continue;
                try {
                    $loc = self::localeOf($who);
                    $data = ['actorId' => $other, 'actorName' => $names[$other] ?? '', 'country' => $country,
                             'countryName' => CountryNamesI18n::name($country, $loc), 'date' => $today];
                    [$title, $body] = FriendStreaks::text('friend_stamp', $loc, $data);
                    NotificationRepository::create($who, 'friend_stamp', $title, $body, $data);
                } catch (\Throwable $e) {
                    error_log('[friend-countries] stamp push: ' . $e->getMessage());
                }
            }
        }
    }

    private static function names(array $ids): array
    {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare("SELECT id, coalesce(nullif(username, ''), display_name) FROM users WHERE id IN ({$in})");
        $st->execute($ids);
        return array_column($st->fetchAll(PDO::FETCH_NUM), 1, 0);
    }

    private static function localeOf(string $userId): string
    {
        $st = Database::pdo()->prepare("SELECT locale FROM users WHERE id = ?");
        $st->execute([$userId]);
        return (string) ($st->fetchColumn() ?: 'en');
    }

    // ── "Find a friend in [country]": one free suggestion a day ──────────────

    /**
     * {country, name, postedToday, suggestion: {user, reason: posted_there}|null}. The same player all day (stored on
     * first ask): active (posted today or yesterday in that country), never banned, blocked, test, internal, a friend,
     * someone with a request open, or someone who turned friend-request pushes off.
     */
    public static function suggestion(array $viewer, string $country): array
    {
        $me = (string) $viewer['id'];
        $country = strtoupper($country);
        $today = DailyClock::currentDate();
        $out = ['country' => $country, 'name' => CountryNamesI18n::name($country, DailyI18n::current()),
                'postedToday' => self::postingToday()[$country] ?? 0, 'suggestion' => null];
        $pdo = Database::pdo();
        // The most wanted countries (Admin): a sheet opened counts once per player, country and day.
        self::record($me, 'sheet', $country);
        $picked = null;
        if (self::ready('friend_country_suggestions')) {
            $st = $pdo->prepare("SELECT suggested_id FROM friend_country_suggestions WHERE user_id = ? AND country = ? AND day = ?::date");
            $st->execute([$me, $country, $today]);
            $picked = $st->fetchColumn() ?: null;
        }
        if ($picked === null) {
            $yesterday = gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - 86400);
            $posters = self::postersByCountry($yesterday, $today)[$country] ?? [];
            $ids = array_keys($posters);
            shuffle($ids);
            $rows = FriendStreaks::eligible($me, $ids, "AND NOT EXISTS (SELECT 1 FROM notification_preferences np WHERE np.user_id = u.id AND NOT np.friend_request_push)");
            $picked = $rows[0]['id'] ?? null;
            if ($picked !== null && self::ready('friend_country_suggestions')) {
                $pdo->prepare("INSERT INTO friend_country_suggestions (user_id, country, day, suggested_id) VALUES (?, ?, ?::date, ?) ON CONFLICT DO NOTHING")
                    ->execute([$me, $country, $today, $picked]);
            }
        }
        if ($picked !== null) {
            // Still eligible (it may have become a friend, a request, a block since this morning).
            $row = FriendStreaks::eligible($me, [(string) $picked])[0] ?? null;
            $sent = false;
            if ($row === null) {
                $st = $pdo->prepare("SELECT 1 FROM friend_requests WHERE sender_id = ? AND receiver_id = ? AND status IN ('pending', 'declined')");
                $st->execute([$me, $picked]);
                $sent = (bool) $st->fetchColumn();
                if ($sent) $row = self::bare((string) $picked);
            }
            if ($row !== null) $out['suggestion'] = ['user' => FriendStreaks::publicPerson($row), 'reason' => 'posted_there', 'sent' => $sent];
        }
        return $out;
    }

    private static function bare(string $id): ?array
    {
        $st = Database::pdo()->prepare("SELECT u.id, u.username, u.display_name, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo,
                   coalesce(u.current_city_id, u.last_seen_city_id, u.home_city_id) AS city_id FROM users u WHERE u.id = ? AND u.deleted_at IS NULL");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // ── Plus: an interest test ────────────────────────────────────────────────

    public static function plusOn(): bool
    {
        try {
            $st = Database::pdo()->prepare("SELECT value FROM app_settings WHERE key = ?");
            $st->execute([self::PLUS_SETTING]);
            return (string) $st->fetchColumn() === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    private static function plusInterested(string $userId): bool
    {
        if (!self::ready('plus_interest')) return false;
        $st = Database::pdo()->prepare("SELECT 1 FROM plus_interest WHERE user_id = ? AND kind = 'button' LIMIT 1");
        $st->execute([$userId]);
        return (bool) $st->fetchColumn();
    }

    /** kind: shown (the box seen, once a day), chip (a country tapped), button ("Tell me when Plus opens", once). */
    public static function recordPlus(string $userId, string $kind, ?string $country): void
    {
        if (in_array($kind, ['shown', 'chip', 'button'], true)) self::record($userId, $kind, $country);
    }

    private static function record(string $userId, string $kind, ?string $country): void
    {
        if (!self::ready('plus_interest')) return;
        $country = in_array($kind, ['chip', 'sheet'], true) && $country !== null && preg_match('/^[A-Za-z]{2}$/', $country) ? strtoupper($country) : null;
        if (in_array($kind, ['chip', 'sheet'], true) && $country === null) return;
        Database::pdo()->prepare("INSERT INTO plus_interest (user_id, kind, country, day) VALUES (?, ?, coalesce(?, ''), ?::date) ON CONFLICT DO NOTHING")
            ->execute([$userId, $kind, $country, $kind === 'button' ? '2000-01-01' : DailyClock::currentDate()]);
    }

    /** Admin › Friends: players with a stamp, stamps per player, the most wanted countries (sheets opened + Plus chips), the Plus funnel. */
    public static function adminStats(): array
    {
        [$internal] = AdminFriends::people();
        $pdo = Database::pdo();
        $out = ['withStamp' => 0, 'avgStamps' => 0.0, 'wanted' => [], 'plus' => ['on' => self::plusOn(), 'saw' => 0, 'chip' => 0, 'button' => 0]];
        if (self::ready('friend_stamps')) {
            $per = [];
            foreach ($pdo->query("SELECT user_id, count(*) FROM friend_stamps GROUP BY 1")->fetchAll(PDO::FETCH_NUM) as [$u, $n]) {
                if (!isset($internal[$u])) $per[$u] = (int) $n;
            }
            $out['withStamp'] = count($per);
            $out['avgStamps'] = $per ? round(array_sum($per) / count($per), 1) : 0.0;
        }
        if (self::ready('plus_interest')) {
            $rows = $pdo->query("SELECT user_id, kind, country FROM plus_interest")->fetchAll(PDO::FETCH_ASSOC);
            $users = ['shown' => [], 'chip' => [], 'button' => [], 'sheet' => []];
            $wanted = [];
            foreach ($rows as $r) {
                if (isset($internal[$r['user_id']])) continue;
                $users[$r['kind']][$r['user_id']] = true;
                if (in_array($r['kind'], ['chip', 'sheet'], true) && $r['country'] !== '') $wanted[$r['country']] = ($wanted[$r['country']] ?? 0) + 1;
            }
            arsort($wanted);
            $out['wanted'] = array_slice($wanted, 0, 8, true);
            $out['plus'] = ['on' => self::plusOn(), 'saw' => count($users['shown']), 'chip' => count($users['chip']), 'button' => count($users['button'])];
        }
        return $out;
    }
}
