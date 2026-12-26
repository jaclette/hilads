<?php

declare(strict_types=1);

/**
 * The owner's pushes about new players (owner, 2026-12-26; switches in Admin › Settings › Admin notifications).
 *
 * New player: from the 5-minute tick, each real account created 2 to 60 minutes ago and not pushed yet:
 *   "[Admin] New player · @name · 🇲🇽 Mexico City · iOS 2.3.2 · instagram", opening the player in Admin.
 *   More than 3 waiting (they arrive within the 10 minutes of two ticks): one push "[Admin] 5 new players · Mexico 3,
 *   Argentina 2", opening Admin › Users.
 * First photo: right after a real player's first Daily photo, "[Admin] First photo · @name · city", opening the photo
 *   in the app (type daily_new_photo, which every app opens), to like it or comment while they are still there.
 * Real accounts only: never internal (admins, testers, the team, a second account on their phones), test sign-ups,
 * store review, demo or seeded accounts.
 */
final class AdminNewPlayers
{
    public const GROUP_OVER = 3;

    /** From the cron (every 5 minutes). Returns how many accounts it pushed about. */
    public static function tick(?int $now = null): int
    {
        $now ??= time();
        if (!self::ready() || trim((string) getenv('ADMIN_TEST_USER_ID')) === '') return 0;
        $pdo = Database::pdo();
        $st = $pdo->prepare("
            SELECT u.id, u.username, u.display_name, u.email, u.created_at, s.platform, s.app_version, s.utm->>'utm_source' AS utm_source,
                   s.store_referrer, coalesce(u.current_city_id, s.city_channel_id) AS city_id
              FROM users u LEFT JOIN user_signups s ON s.user_id = u.id
             WHERE u.deleted_at IS NULL AND u.created_at BETWEEN ? AND ?
               AND NOT u.is_review AND NOT u.is_demo AND NOT u.is_fake AND NOT coalesce(u.is_admin, false)
               AND NOT EXISTS (SELECT 1 FROM admin_player_pushes p WHERE p.user_id = u.id)
             ORDER BY u.created_at");
        $st->execute([$now - 3600, $now - 120]);
        $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), static fn($r) => self::isReal($r)));
        if ($rows === []) return 0;
        // Claimed first: a push goes out once even when two ticks meet.
        $ins = $pdo->prepare("INSERT INTO admin_player_pushes (user_id, grouped) VALUES (?, ?) ON CONFLICT DO NOTHING");
        $mine = [];
        $grouped = count($rows) > self::GROUP_OVER;
        foreach ($rows as $r) { $ins->execute([$r['id'], $grouped ? 'true' : 'false']); if ($ins->rowCount() > 0) $mine[] = $r; }
        if ($mine === [] || !AdminPushes::allowed('new_player', $now)) return 0;   // off or quiet: counted, not pushed
        if (count($mine) > self::GROUP_OVER) {
            [$title, $body] = self::groupPush($mine);
            AdminSeen::pushOwner($title, $body, '/admin/users');
        } else {
            foreach ($mine as $r) {
                [$title, $body] = self::push($r);
                AdminSeen::pushOwner($title, $body, '/admin/users/' . rawurlencode((string) $r['id']) . '/edit');
            }
        }
        return count($mine);
    }

    /** [title, body]: "[Admin] New player · @name", "🇲🇽 Mexico City · iOS 2.3.2 · instagram" (a phone cuts a long title). */
    public static function push(array $r): array
    {
        $name = $r['username'] ? '@' . $r['username'] : (string) ($r['display_name'] ?: 'someone');
        [$country, $city] = self::place($r['city_id'] ?? null);
        $where = $city !== null ? trim(self::flag($country) . ' ' . $city) : ($country !== null ? self::flag($country) : null);
        $plat = match ($r['platform'] ?? null) { 'ios' => 'iOS', 'android' => 'Android', 'web' => 'web', default => null };
        $platform = $plat !== null ? trim($plat . ' ' . (string) ($r['app_version'] ?? '')) : null;
        $rest = implode(' · ', array_filter([$where, $platform, self::adSource($r)], static fn($v) => $v !== null && $v !== ''));
        return ['[Admin] New player · ' . $name, $rest !== '' ? $rest : 'New account'];
    }

    /** [title, body]: "[Admin] 5 new players · Mexico 3, Argentina 2". */
    public static function groupPush(array $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            [$cc] = self::place($r['city_id'] ?? null);
            $name = $cc !== null ? (CountryNames::EN[$cc] ?? $cc) : 'Unknown';
            $by[$name] = ($by[$name] ?? 0) + 1;
        }
        arsort($by);
        $parts = [];
        foreach (array_slice($by, 0, 4, true) as $c => $n) $parts[] = "{$c} {$n}";
        return ['[Admin] ' . count($rows) . ' new players', implode(', ', $parts)];
    }

    /** Right after a Daily photo (the post route, after the answer): the player's first ever. */
    public static function firstPhoto(array $proof): void
    {
        try {
            if (!self::ready() || !AdminPushes::allowed('first_photo')) return;
            $pdo = Database::pdo();
            $st = $pdo->prepare("SELECT count(*) FROM daily_proofs WHERE user_id = ? AND NOT coalesce(is_seed, false) AND NOT coalesce(is_demo, false)");
            $st->execute([$proof['user_id']]);
            if ((int) $st->fetchColumn() !== 1) return;
            $st = $pdo->prepare("SELECT u.id, u.username, u.display_name, u.email, u.is_review, u.is_demo, u.is_fake, u.is_admin FROM users u WHERE u.id = ?");
            $st->execute([$proof['user_id']]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            $b = static fn($v) => $v === true || $v === 't';
            if (!$u || $b($u['is_review']) || $b($u['is_demo']) || $b($u['is_fake']) || $b($u['is_admin']) || !self::isReal($u)) return;
            if (PushOnce::claim('admin_first_photo:' . $proof['user_id'], ['owner']) === []) return;
            $name = $u['username'] ? '@' . $u['username'] : (string) ($u['display_name'] ?: 'someone');
            $city = ($proof['city_name'] ?? '') !== '' ? CityNames::short((string) $proof['city_name']) : null;
            AdminSeen::pushOwnerData('[Admin] First photo · ' . $name, ($city ?? 'Daily photo') . (($proof['caption'] ?? '') !== '' ? ' · ' . mb_substr((string) $proof['caption'], 0, 80) : ''),
                ['proofId' => (string) $proof['id'], 'date' => (string) ($proof['challenge_date'] ?? '')], 'daily_new_photo');
        } catch (\Throwable $e) {
            error_log('[admin-new-players] first photo: ' . $e->getMessage());
        }
    }

    /** Not internal (AnalyticsService, a second account on their phones), not a tester, not a test sign-up. */
    public static function isReal(array $u): bool
    {
        static $no = null;
        if ($no === null) {
            $no = AccountFlags::noWinIds();   // internal, testers, test sign-ups, the organiser
            [, , $installOf] = ContestTeaserStats::internalSets();
            $no += self::idsOnInstalls(array_keys($installOf));
        }
        if (isset($no[(string) $u['id']])) return false;
        $email = mb_strtolower((string) ($u['email'] ?? ''));
        return !preg_match('/@(test\.com|hilads\.live|example\.(com|org))$/', $email);
    }

    private static function idsOnInstalls(array $installs): array
    {
        if ($installs === []) return [];
        $st = Database::pdo()->prepare("SELECT DISTINCT user_id FROM user_devices WHERE install_id = ANY (string_to_array(?, ','))");
        $st->execute([implode(',', array_map('strval', $installs))]);
        return array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** [country code, short city name] of a city id ("city_123" or 123). */
    private static function place(mixed $cityId): array
    {
        $num = is_numeric($cityId) ? (int) $cityId : (preg_match('/^city_(\d+)$/', (string) $cityId, $m) ? (int) $m[1] : null);
        if ($num === null) return [null, null];
        $c = CityRepository::findById($num);
        $cc = CityRepository::countryOf($num);
        return [$cc !== null ? strtoupper($cc) : null, $c ? CityNames::short((string) $c['name']) : null];
    }

    public static function flag(?string $cc): string
    {
        if ($cc === null || !preg_match('/^[A-Z]{2}$/', $cc)) return '';
        return mb_chr(0x1F1E6 + ord($cc[0]) - 65) . mb_chr(0x1F1E6 + ord($cc[1]) - 65);
    }

    /** The ad source: utm_source, else the store's own referrer ("google-play organic"), else nothing. */
    private static function adSource(array $r): ?string
    {
        $u = trim((string) ($r['utm_source'] ?? ''));
        if ($u !== '') return mb_substr($u, 0, 30);
        if (preg_match('/utm_source(?:=|%3D)([A-Za-z0-9_.-]+)/', (string) ($r['store_referrer'] ?? ''), $m)) return mb_substr($m[1], 0, 30);
        return null;
    }

    private static function ready(): bool
    {
        static $has = null;
        return $has ??= (bool) Database::pdo()->query("SELECT to_regclass('public.admin_player_pushes') IS NOT NULL")->fetchColumn();
    }
}
