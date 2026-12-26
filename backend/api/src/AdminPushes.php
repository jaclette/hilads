<?php

declare(strict_types=1);

/**
 * The pushes to the owner's phone (ADMIN_TEST_USER_ID), one switch each, and quiet hours in the owner's time zone
 * (owner, 2026-12-26; Admin › Settings › Admin notifications). Every admin push asks allowed($key) before it goes out.
 *
 * New player and First photo (AdminNewPlayers) are new; the others existed before this page. "New guess" (Teaser) is
 * gone. Quiet hours hold every push except "Daily challenge problems" (nothing went live, results failed: never muted).
 */
final class AdminPushes
{
    /** key => [label, what it says, on by default, held by quiet hours]. */
    public const KEYS = [
        'new_player'   => ['New player', '"[Admin] New player · @name · flag city · platform and version · ad source", real accounts only; more than 3 in 10 minutes come as one push. Opens the player in Admin.', true, true],
        'first_photo'  => ['First photo', '"[Admin] First photo · @name · city" when a new player posts their first photo. Opens the photo in the app.', true, true],
        'photo_check'  => ['New photo to check', '"[Admin] New photo to check · city": every published photo, at most one push every few minutes (Back office › Photos).', true, true],
        'review_queue' => ['Photos waiting for review', '"New photo to review": only while automatic approval is off.', true, true],
        'proposals'    => ['Challenge proposals', '"Daily Challenge · N challenge proposals are waiting", at most every 30 minutes.', true, true],
        'twists'       => ['Local Twist proposals', '"Daily Challenge · N Local Twist proposals", at most every 30 minutes.', true, true],
        'arrivals'     => ['Arrivals', '"[Admin] Arrival" or the daily digest; its own mode on Growth › Arrivals (off by default).', true, true],
        'daily_drop'   => ['Daily challenge problems', 'Nothing went live, a reserve was used, results failed, not translated, days to plan. Never held by quiet hours.', true, false],
    ];

    /** Shown on the page, not pushes today (a badge in the menu only). */
    public const NOT_PUSHES = [
        'Reports (photos and comments)', 'New answer on Hi questions', 'Winner proposals', 'Replies to @hilads', 'The First session alert',
    ];

    public const TIMEZONES = ['Asia/Ho_Chi_Minh', 'Europe/Paris', 'Europe/London', 'America/New_York', 'America/Los_Angeles', 'Asia/Manila', 'Asia/Tokyo', 'Australia/Sydney'];

    public static function on(string $key): bool
    {
        if (!isset(self::KEYS[$key])) return false;
        if ($key === 'photo_check') return AppConfig::adminPhotoAlerts();   // the same switch as Back office › Photos
        $v = AppConfig::settings()['admin_push_' . $key] ?? null;
        return $v === null ? self::KEYS[$key][2] : $v === '1';
    }

    /** May this push go out now: its switch, then quiet hours. */
    public static function allowed(string $key, ?int $now = null): bool
    {
        if (!self::on($key)) return false;
        return !(self::KEYS[$key][3] && self::quiet($now));
    }

    /** @return array{from: int, to: int, tz: string, on: bool} */
    public static function quietHours(): array
    {
        $s = AppConfig::settings();
        $tz = (string) ($s['admin_push_tz'] ?? 'Asia/Ho_Chi_Minh');
        return ['from' => (int) ($s['admin_push_quiet_from'] ?? 23), 'to' => (int) ($s['admin_push_quiet_to'] ?? 7),
                'tz' => in_array($tz, self::TIMEZONES, true) ? $tz : 'Asia/Ho_Chi_Minh', 'on' => ($s['admin_push_quiet'] ?? '0') === '1'];
    }

    public static function quiet(?int $now = null): bool
    {
        $q = self::quietHours();
        if (!$q['on'] || $q['from'] === $q['to']) return false;
        return self::inQuiet((int) (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone($q['tz']))->format('G'), $q['from'], $q['to']);
    }

    /** Pure: the hour inside [from, to), across midnight when from > to. */
    public static function inQuiet(int $hour, int $from, int $to): bool
    {
        return $from < $to ? ($hour >= $from && $hour < $to) : ($hour >= $from || $hour < $to);
    }

    public static function save(array $on, bool $quiet, int $from, int $to, string $tz, string $by): void
    {
        foreach (array_keys(self::KEYS) as $k) {
            $v = !empty($on[$k]) ? '1' : '0';
            if ($k === 'photo_check') AppConfig::saveSetting('admin_photo_alerts', $v, $by);
            else AppConfig::saveSetting('admin_push_' . $k, $v, $by);
        }
        AppConfig::saveSetting('admin_push_quiet', $quiet ? '1' : '0', $by);
        AppConfig::saveSetting('admin_push_quiet_from', (string) max(0, min(23, $from)), $by);
        AppConfig::saveSetting('admin_push_quiet_to', (string) max(0, min(23, $to)), $by);
        AppConfig::saveSetting('admin_push_tz', in_array($tz, self::TIMEZONES, true) ? $tz : 'Asia/Ho_Chi_Minh', $by);
    }
}
