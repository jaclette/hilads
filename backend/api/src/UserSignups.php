<?php

declare(strict_types=1);

/**
 * Where an account came from (Back office › Users): one row per account in
 * user_signups, written at sign-up, and the account's last activity on users
 * (last_seen_*), written at most every 5 minutes.
 *
 * Network: never the IP itself, only its salted hash (Invites::ipHash, the same
 * hash as user_devices, so one network can be spotted across accounts) and the
 * country / approximate city Cloudflare derives from it (CF-IPCountry,
 * CF-IPCity). Without CF-IPCity the city is the one the guest was in when
 * signing up (city_source 'arrival').
 *
 * Accounts created before this table get a row from what history still holds
 * (backfill: platform of the first device, country and city of the first
 * arrival, the inviter); its source says 'backfill'.
 */
final class UserSignups
{
    public const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid', 'ttclid', 'ref'];

    /** Short, stable id of a network for the back office: 8 hex characters of the salted hash. */
    public static function networkId(?string $ipHash): ?string
    {
        return $ipHash !== null && $ipHash !== '' ? substr($ipHash, 0, 8) : null;
    }

    /** The UTM / ad parameters kept from a client's `source.utm` (known keys, short strings). */
    public static function cleanUtm(mixed $utm): ?array
    {
        if (!is_array($utm)) return null;
        $out = [];
        foreach (self::UTM_KEYS as $k) {
            if (isset($utm[$k]) && is_scalar($utm[$k]) && trim((string) $utm[$k]) !== '') {
                $out[$k] = mb_substr(trim((string) $utm[$k]), 0, 120);
            }
        }
        // A link tagged test_e2e no longer flags whoever comes through it (owner, 2026-12-26: the dec_mystery Instagram
        // link carried it and caught real players). Kept as utm_content_was; only a flag set by hand in Admin › Users
        // makes a test account.
        if (($out['utm_content'] ?? null) === 'test_e2e') {
            unset($out['utm_content']);
            $out['utm_content_was'] = 'test_e2e';
        }
        return $out === [] ? null : $out;
    }

    /** The campaign keys a guess and a bonus keep (no click ids). */
    public const AD_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    /**
     * The sign-up's UTM: the client's `source.utm` (the web), else the Play install referrer's (2026-12-18: every Android
     * sign-up sent its referrer but the account's utm stayed empty, so the ad set was only in PostHog). Null when none.
     */
    public static function utmOf(mixed $utm, ?string $referrer): ?array
    {
        $clean = self::cleanUtm($utm);
        if ($clean !== null || $referrer === null || $referrer === '') return $clean;
        parse_str(preg_match('/%3D|%26/i', $referrer) ? urldecode($referrer) : $referrer, $parsed);
        return self::cleanUtm($parsed);
    }

    /** The account's ad set (AD_KEYS only) from its sign-up row, or null. */
    public static function adUtm(string $userId): ?array
    {
        try {
            $st = Database::pdo()->prepare("SELECT utm, store_referrer FROM user_signups WHERE user_id = ?");
            $st->execute([$userId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$r) return null;
        $utm = self::utmOf(is_string($r['utm'] ?? null) ? json_decode($r['utm'], true) : null, $r['store_referrer'] ?? null);
        $ad = $utm === null ? [] : array_intersect_key($utm, array_flip(self::AD_KEYS));
        return $ad === [] ? null : $ad;
    }

    /** First language tag of a locale or Accept-Language value ("fr-FR,fr;q=0.9" → "fr-FR"), or null. */
    public static function language(?string $raw): ?string
    {
        $tag = trim(explode(';', explode(',', (string) $raw)[0])[0]);
        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $tag) ? $tag : null;
    }

    /** The store an app came from: from the platform (and Android's install referrer). */
    public static function store(string $platform, ?string $referrer): ?string
    {
        return match ($platform) {
            'ios'     => 'App Store',
            'android' => 'Google Play' . ($referrer !== null && $referrer !== '' && !str_contains($referrer, 'organic') ? ' (referred)' : ''),
            default   => null,
        };
    }

    private static function appVersion(): ?string
    {
        $v = trim((string) ($_SERVER['HTTP_X_APP_VERSION'] ?? ''));
        return preg_match('/^\d+(\.\d+){0,3}$/', $v) ? $v : null;
    }

    /** The city the guest was in when signing up: [channel id, name] of their latest arrival, or nulls. */
    private static function arrivalCity(?string $guestId): array
    {
        if ($guestId === null || $guestId === '') return [null, null];
        $stmt = Database::pdo()->prepare("
            SELECT m.channel_id, ch.name FROM messages m JOIN channels ch ON ch.id = m.channel_id
            WHERE m.guest_id = ? AND m.type = 'system' AND m.event = 'join' ORDER BY m.created_at DESC LIMIT 1
        ");
        $stmt->execute([$guestId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ? [$r['channel_id'], $r['name']] : [null, null];
    }

    /**
     * The sign-up's campaign for PostHog (user_registered): the web's UTM / click ids (this visit's,
     * else the first ones the browser kept) and, on Android, the Play install referrer's. One
     * `signup_source` to split by: the utm_source, else the network of a click id, else 'none'.
     */
    public static function analyticsSource(?array $body): array
    {
        $source = is_array($body['source'] ?? null) ? $body['source'] : [];
        $utm = self::cleanUtm($source['utm'] ?? null) ?? [];
        $ref = is_string($source['store_referrer'] ?? null) ? $source['store_referrer'] : '';
        if (!$utm && $ref !== '') {
            parse_str(str_contains($ref, '%3D') ? urldecode($ref) : $ref, $parsed);
            $utm = self::cleanUtm($parsed) ?? [];
        }
        $out = [];
        foreach ($utm as $k => $v) {
            $out['signup_' . $k] = $v;
        }
        $out['signup_source'] = strtolower($utm['utm_source']
            ?? (isset($utm['ttclid']) ? 'tiktok' : (isset($utm['fbclid']) ? 'meta' : (isset($utm['gclid']) ? 'google' : 'none'))));
        $out['signup_platform'] = class_exists('Request') ? (Request::platform() ?? 'web') : null;
        return $out;
    }

    /** Record a fresh sign-up. $body: the sign-up request (locale?, source? {utm, share, store_referrer}). */
    public static function record(array $user, array $body, ?string $guestId, ?string $method = null): void
    {
        try {
            $source   = is_array($body['source'] ?? null) ? $body['source'] : [];
            $platform = Request::platform();
            $referrer = is_string($source['store_referrer'] ?? null) ? mb_substr($source['store_referrer'], 0, 300) : null;
            $ipCity   = Request::city();
            [$arrivalId, $arrivalName] = $ipCity === null ? self::arrivalCity($guestId) : [null, null];
            $stmt = Database::pdo()->prepare("SELECT invited_by_user_id, invite_code FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $inv = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            Database::pdo()->prepare("
                INSERT INTO user_signups (user_id, signed_up_at, method, platform, app_version, locale, country, city, city_channel_id,
                                          city_source, ip_hash, guest_id, invite_code, inviter_user_id, share_link, utm, store, store_referrer, source)
                VALUES (?, now(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, 'signup')
                ON CONFLICT (user_id) DO NOTHING
            ")->execute([
                // method: 'email' (the email and password screen), 'email_code' (the sheet, a code), 'email_sheet' (the sheet,
                // created on the address alone, 2026-12-17), 'google'.
                $user['id'], $method ?? (!empty($user['google_id']) ? 'google' : 'email'), $platform, self::appVersion(),
                self::language(is_string($body['locale'] ?? null) ? $body['locale'] : ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null)),
                Request::country(), $ipCity ?? $arrivalName, $arrivalId, $ipCity !== null ? 'ip' : ($arrivalName !== null ? 'arrival' : null),
                Invites::ipHash() ?: null, $guestId ?: null,
                is_string($body['invite_code'] ?? null) ? mb_substr($body['invite_code'], 0, 40) : null, $inv['invited_by_user_id'] ?? null,
                is_string($source['share'] ?? null) ? mb_substr($source['share'], 0, 300) : null,
                ($u = self::utmOf($source['utm'] ?? null, $referrer)) !== null ? json_encode($u) : null,
                self::store($platform, $referrer), $referrer,
            ]);
        } catch (\Throwable $e) {
            error_log('[signups] record skipped: ' . $e->getMessage());
        }
        self::saveLocale($user['id'], $body);
    }

    /**
     * The new account in the app's language (2026-12-24): the sign-up's locale (every app sends its language), else
     * the X-App-Locale header. users.locale stayed at its 'en' default before, so pushes, the bell and emails came in
     * English to Spanish and French phones. A tag we don't support leaves it as it is.
     */
    public static function saveLocale(string $userId, array $body): void
    {
        $raw = is_string($body['locale'] ?? null) ? self::language($body['locale']) : null;
        $locale = $raw !== null && (DailyI18n::normalize($raw) !== 'en' || str_starts_with(strtolower($raw), 'en'))
            ? DailyI18n::normalize($raw) : DailyI18n::appHeader();
        if ($locale === null) {
            return;
        }
        try {
            Database::pdo()->prepare("UPDATE users SET locale = ? WHERE id = ? AND locale IS DISTINCT FROM ?")
                ->execute([$locale, $userId, $locale]);
        } catch (\Throwable $e) {
            error_log('[signups] locale not saved: ' . $e->getMessage());
        }
    }

    /**
     * Note the account's activity: time, platform, app version, country, city. At most every 5 minutes.
     * $row: the users row the caller already has (the session's): when it says the last note is under
     * 5 minutes old, nothing is sent (the UPDATE below would change nothing). With a city, always sent.
     */
    public static function touch(string $userId, ?string $cityChannelId = null, ?array $row = null): void
    {
        if ($cityChannelId === null && $row !== null && ($row['id'] ?? null) === $userId && !empty($row['last_seen_at'])) {
            $at = strtotime((string) $row['last_seen_at']);
            // 295 s, not 300: a clock a few seconds apart from the database never skips a write SQL would do.
            if ($at !== false && time() - $at < 295) return;
        }
        try {
            $platform = Request::platform();
            $up = Database::pdo()->prepare("
                UPDATE users SET last_seen_at = now(),
                       last_seen_platform    = CASE WHEN ?::text <> 'unknown' THEN ?::text ELSE last_seen_platform END,
                       last_seen_app_version = coalesce(?::text, CASE WHEN ?::text = 'web' THEN NULL ELSE last_seen_app_version END),
                       last_seen_country     = coalesce(?::text, last_seen_country),
                       last_seen_city_id     = coalesce(?::text, current_city_id, last_seen_city_id)
                WHERE id = ? AND (last_seen_at IS NULL OR last_seen_at < now() - interval '5 minutes' OR ?::text IS NOT NULL)
            ");
            $up->execute([$platform, $platform, self::appVersion(), $platform, Request::country(), $cityChannelId, $userId, $cityChannelId]);
            if ($up->rowCount() === 0) return;
        } catch (\Throwable $e) {
            error_log('[signups] touch skipped: ' . $e->getMessage());
            return;
        }
        // The Saigon days the account used Hilads (2026-12-21): Admin's retention reads them (came back the next day,
        // or on day 7 or later). One row a day; only when the note above was written (at most every 5 minutes).
        try {
            Database::pdo()->prepare("INSERT INTO user_active_days (user_id, day) VALUES (?, (now() AT TIME ZONE 'Asia/Ho_Chi_Minh')::date)
                                      ON CONFLICT DO NOTHING")->execute([$userId]);
        } catch (\Throwable) {
            // before the migration
        }
        // @jaclette's welcome message, due at this app open (Welcome; off by default).
        try {
            if (class_exists('Welcome')) Welcome::onAppOpen($userId);
        } catch (\Throwable $e) {
            error_log('[welcome] app open: ' . $e->getMessage());
        }
    }

    /** A row for each account without one, from what history holds. Returns the number of rows written. */
    public static function backfill(): int
    {
        $pdo = Database::pdo();
        return (int) $pdo->exec("
            INSERT INTO user_signups (user_id, signed_up_at, method, platform, country, city, city_channel_id, city_source,
                                      guest_id, invite_code, inviter_user_id, store, source)
            SELECT u.id, to_timestamp(u.created_at),
                   CASE WHEN u.google_id IS NOT NULL THEN 'google' ELSE 'email' END,
                   d.platform, fa.country, fa.city_name, fa.channel_id, CASE WHEN fa.channel_id IS NOT NULL THEN 'arrival' END,
                   u.guest_id, NULL, u.invited_by_user_id,
                   CASE d.platform WHEN 'ios' THEN 'App Store' WHEN 'android' THEN 'Google Play' END,
                   'backfill'
            FROM users u
            LEFT JOIN LATERAL (SELECT platform FROM user_devices WHERE user_id = u.id AND platform IS NOT NULL
                               ORDER BY first_seen LIMIT 1) d ON true
            LEFT JOIN LATERAL (
                SELECT m.country, m.channel_id, ch.name AS city_name FROM messages m JOIN channels ch ON ch.id = m.channel_id
                WHERE m.type = 'system' AND m.event = 'join'
                  AND (m.user_id = u.id OR m.guest_id IN (SELECT guest_id FROM user_guest_links WHERE user_id = u.id))
                ORDER BY m.created_at LIMIT 1
            ) fa ON true
            WHERE NOT EXISTS (SELECT 1 FROM user_signups s WHERE s.user_id = u.id)
            ON CONFLICT (user_id) DO NOTHING
        ");
    }
}
