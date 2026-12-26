<?php

declare(strict_types=1);

/**
 * "New since I last opened it" for Admin pages (2026-12-10), one mechanism for every page that has a badge in the
 * sidebar: the Teaser tab (Seasons) and Arrivals (Growth), and any page later.
 *
 * - When a page was last opened: app_settings "{page}_seen_at" (timestamptz text), one value for the back office.
 * - Opening the page: markSeen() returns the previous value (the page highlights the rows newer than it) and stores
 *   now; the badge resets.
 * - The count: each page's own counter (PAGES), rows newer than seenAt(), internal and test people out. 0 until the
 *   page has been opened once.
 * - The sidebar refreshes the counts every minute (GET /admin/badges, admin_badges()).
 * - Owner alerts: the settings "{page}_alerts_mode" (every | digest | off) and "{page}_alerts_hour", and pushOwner()
 *   to the owner's phone (ADMIN_TEST_USER_ID) only.
 *
 * To add a page: a counter in PAGES (a static method taking the seen-at text), a badge key in admin_badges() and on
 * the menu item, markSeen() at the top of the page before admin_head().
 */
final class AdminSeen
{
    /** page → [counter (callable string, takes seen-at text), where the badge and the push lead]. */
    public const PAGES = [
        'teaser'   => ['TeaserAlerts::countSinceSeen', '/admin/launch-season?tab=teaser'],
        'arrivals' => ['ArrivalAlerts::countSinceSeen', '/admin/arrivals'],
        'polls'    => ['Polls::countSinceSeen', '/admin/polls'],
        'messages' => ['AdminDashboard::messagesSince', '/admin/messages'],
        'comments' => ['AdminDashboard::commentsSince', '/admin/comments'],
        'friends'  => ['AdminFriends::countSinceSeen', '/admin/friends'],
        'hi'       => ['AdminHiAnswers::countSinceSeen', '/admin/hi-questions'],
    ];

    public const MODES = ['every' => 'Every event', 'digest' => 'Daily digest', 'off' => 'Off'];

    private const TZ = 'Asia/Ho_Chi_Minh';

    /** When the page was last opened (timestamptz text), '' never. */
    public static function seenAt(string $page): string
    {
        return (string) (AppConfig::settings()[$page . '_seen_at'] ?? '');
    }

    /** The page opens: returns when it was last opened ('' the first time), then stores now. */
    public static function markSeen(string $page, string $by): string
    {
        $prev = self::seenAt($page);
        Database::pdo()->prepare("
            INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES (?, now()::text, now(), ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by
        ")->execute([$page . '_seen_at', $by]);
        AppConfig::forgetSettings();
        if (function_exists('admin_badges_changed')) admin_badges_changed();
        return $prev;
    }

    /** New rows since the page was last opened; 0 before the first opening. */
    public static function count(string $page): int
    {
        $seen = self::seenAt($page);
        if ($seen === '' || !isset(self::PAGES[$page])) return 0;
        return (int) call_user_func(self::PAGES[$page][0], $seen);
    }

    /** Epoch of a seen-at text, 0 for '' (everything is new then: nothing to compare with). */
    public static function epoch(string $seen): int
    {
        if ($seen === '') return 0;
        try { return (new DateTimeImmutable($seen))->getTimestamp(); } catch (\Throwable) { return 0; }
    }

    // ── Owner alerts ─────────────────────────────────────────────────────────

    public static function mode(string $page, string $default): string
    {
        $m = AppConfig::settings()[$page . '_alerts_mode'] ?? $default;
        return isset(self::MODES[$m]) ? $m : $default;
    }

    /** The digest's hour, Saigon (0-23). */
    public static function digestHour(string $page): int
    {
        $h = (int) (AppConfig::settings()[$page . '_alerts_hour'] ?? 21);
        return $h >= 0 && $h <= 23 ? $h : 21;
    }

    public static function saveAlerts(string $page, string $mode, int $hour, string $by): void
    {
        if (!isset(self::MODES[$mode])) throw new InvalidArgumentException('Unknown alert mode.');
        if ($hour < 0 || $hour > 23) throw new InvalidArgumentException('The digest hour: 0 to 23.');
        AppConfig::saveSetting($page . '_alerts_mode', $mode, $by);
        AppConfig::saveSetting($page . '_alerts_hour', (string) $hour, $by);
    }

    /** The Saigon date the page's pushes switched to the digest for the rest of the day, or null. */
    public static function autoDigestDate(string $page): ?string
    {
        $d = AppConfig::settings()[$page . '_alerts_auto_digest'] ?? '';
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
    }

    /**
     * With "every event": may this event push? Past $max events today (Saigon) the page switches to the digest for the
     * rest of the day: returns the one push that says so, once; null = push nothing. [title, body] = push this event.
     */
    public static function everyOrSwitch(string $page, string $label, int $eventsToday, int $max, array $push): ?array
    {
        $today = self::today();
        if (self::autoDigestDate($page) === $today) return null;
        if ($eventsToday <= $max) return $push;
        if (PushOnce::claim("{$page}_auto_digest:{$today}", ['owner']) === []) return null;
        AppConfig::saveSetting($page . '_alerts_auto_digest', $today, 'auto');
        return ["[Admin] {$label} · busy day", "More than {$max} today: switched to the daily digest until tomorrow."];
    }

    /**
     * From the cron: is the digest due now (once a Saigon day, from the hour), in digest mode or after an automatic
     * switch within about 2 days? Returns the end of the 24 h window (epoch) or null. Claims the day.
     */
    public static function digestDue(string $page, string $default, int $now, callable $hasEvents): ?int
    {
        $mode = self::mode($page, $default);
        if ($mode === 'off') return null;
        $today = self::today($now);
        $at = self::dayStart($today) + self::digestHour($page) * 3600;
        if ($now < $at) return null;
        if ($mode === 'every') {
            $auto = self::autoDigestDate($page);
            if ($auto === null || self::dayStart($auto) < $at - 2 * 86400) return null;
        }
        if (!$hasEvents($at)) return null;
        if (PushOnce::claim("{$page}_digest:{$today}", ['owner']) === []) return null;
        return $at;
    }

    /** To the owner's devices only (the photo alerts' account and Android channel); the push opens $path. */
    public static function pushOwner(string $title, string $body, string $path): void
    {
        $base = rtrim(getenv('API_PUBLIC_URL') ?: 'https://api.hilads.live', '/');
        // type admin_photo: the apps open adminUrl in the browser for it (no app update needed).
        self::pushOwnerData($title, $body, ['adminUrl' => $base . $path], 'admin_photo');
    }

    /** To the owner's devices with the push's own data and type (daily_new_photo: the app opens the photo). */
    public static function pushOwnerData(string $title, string $body, array $data, string $type): void
    {
        $ownerId = trim((string) getenv('ADMIN_TEST_USER_ID'));
        if ($ownerId === '') return;
        $st = Database::pdo()->prepare('SELECT token, platform, admin_channel FROM mobile_push_tokens WHERE user_id = ?');
        $st->execute([$ownerId]);
        $own = $plain = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            if ($t['platform'] === 'android' && $t['admin_channel'] === PhotoWatch::ADMIN_CHANNEL) $own[] = $t['token']; else $plain[] = $t['token'];
        }
        MobilePushService::sendToTokens($own, $title, $body, $data, $type, 'default', PhotoWatch::ADMIN_CHANNEL);
        MobilePushService::sendToTokens($plain, $title, $body, $data, $type);
    }

    public static function today(?int $now = null): string
    {
        return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone(self::TZ))->format('Y-m-d');
    }

    /** Saigon midnight of a date, epoch. */
    public static function dayStart(string $date): int
    {
        return (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone(self::TZ)))->getTimestamp();
    }
}
