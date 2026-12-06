<?php

declare(strict_types=1);

/**
 * "New photo" pushes, under back office control (2026-12-06, Admin › Game › Settings, Super admin).
 *
 * The settings live in app_settings (keys new_photo.*), read through a 5-second cache: a change applies
 * within seconds, no deploy. The defaults are the behaviour before this existed (every photo, to everyone,
 * any hour), so shipping it changes nothing for anyone.
 *
 * - mode: off (none, the world fallback included) / every (each photo, to its scope) / capped (each photo,
 *   at most `cap` a person per local day) / digest (no per-photo push: at each digest time, local, the
 *   recipient's city if at least 3 photos came since their last digest).
 * - scope (every / capped): everyone (every account with Daily pushes on and every guest device) / city
 *   (the photo's city: an account's current city, a guest's last chat arrival) / friends (the author's
 *   mutual friends) / city_friends (both).
 * - quiet hours (default off): nothing between quiet_start and quiet_end, the recipient's local time.
 *   A photo during them is not told later (the digest or the world fallback can still be).
 * - world fallback (default off): at 19:00 local, to anyone told nothing new-photo today, when at least
 *   3 cities played today: "N cities played today's challenge".
 *
 * Always: never the author (their account, their guest device), never someone who blocked them, never
 * someone with "Daily challenge pushes" off in the app (one switch for every Daily push for now; a
 * separate "New photos" switch is a follow-up for the next app update). One push per person and photo
 * (PushOnce); digests and the fallback also go through PushOnce, so a tick run twice sends nothing twice.
 * Other notification types are untouched.
 */
final class NewPhotoPush
{
    public const MODES  = ['off' => 'Off', 'every' => 'Every photo', 'capped' => 'Capped', 'digest' => 'Digest'];
    public const SCOPES = ['everyone' => 'Everyone', 'city' => 'Same city only', 'friends' => 'Friends only', 'city_friends' => 'Same city + friends'];
    public const DEFAULTS = [
        'mode' => 'every', 'scope' => 'everyone', 'cap' => 3, 'digest_times' => ['12:00', '19:00'],
        'quiet' => false, 'quiet_start' => '22:00', 'quiet_end' => '08:00', 'world_fallback' => false,
    ];
    public const DIGEST_MIN     = 3;      // new photos since the last digest
    public const WORLD_MIN      = 3;      // cities that played today
    public const WORLD_TIME     = '19:00';
    public const SLOT_WINDOW    = 60;     // minutes after a digest / fallback time it may still go (the tick runs every 5 min)
    public const AUDIT_ACTION   = 'new_photo_push.save';
    private const PREFIX        = 'new_photo.';
    private const CACHE_KEY     = 'new_photo_push_settings';
    private const CACHE_SECONDS = 5;

    // ── Settings ─────────────────────────────────────────────────────────────

    /** The settings in force (defaults for anything not saved). */
    public static function settings(): array
    {
        $saved = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, static function (): array {
            try {
                $rows = Database::pdo()->query("SELECT key, value FROM app_settings WHERE key LIKE 'new_photo.%'")->fetchAll(PDO::FETCH_KEY_PAIR);
            } catch (\Throwable $e) {
                return [];
            }
            $out = [];
            foreach ($rows as $k => $v) {
                $out[substr((string) $k, strlen(self::PREFIX))] = (string) $v;
            }
            return $out;
        }) ?? [];
        return self::normalize($saved);
    }

    /** Raw strings (the database, a form) → valid settings; anything invalid falls back to its default. */
    public static function normalize(array $raw): array
    {
        $d = self::DEFAULTS;
        $mode  = (string) ($raw['mode'] ?? $d['mode']);
        $scope = (string) ($raw['scope'] ?? $d['scope']);
        $cap   = (int) ($raw['cap'] ?? $d['cap']);
        $times = $raw['digest_times'] ?? $d['digest_times'];
        if (is_string($times)) {
            $times = preg_split('/[\s,]+/', $times, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $times = array_values(array_unique(array_filter(array_map([self::class, 'clock'], (array) $times))));
        sort($times);
        $bool = static fn($v, bool $def): bool => $v === null ? $def : in_array(strtolower((string) $v), ['1', 'true', 'on', 'yes'], true);
        return [
            'mode'           => isset(self::MODES[$mode]) ? $mode : $d['mode'],
            'scope'          => isset(self::SCOPES[$scope]) ? $scope : $d['scope'],
            'cap'            => $cap >= 1 && $cap <= 50 ? $cap : $d['cap'],
            'digest_times'   => $times !== [] ? array_slice($times, 0, 4) : $d['digest_times'],
            'quiet'          => $bool($raw['quiet'] ?? null, $d['quiet']),
            'quiet_start'    => self::clock((string) ($raw['quiet_start'] ?? '')) ?? $d['quiet_start'],
            'quiet_end'      => self::clock((string) ($raw['quiet_end'] ?? '')) ?? $d['quiet_end'],
            'world_fallback' => $bool($raw['world_fallback'] ?? null, $d['world_fallback']),
        ];
    }

    /** "9:5" / "09:05" → "09:05"; anything else → null. */
    public static function clock(?string $v): ?string
    {
        if ($v === null || !preg_match('/^\s*(\d{1,2}):(\d{1,2})\s*$/', $v, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    /** Save a form's settings (normalized), by $actor. Returns [before, after]. */
    public static function save(array $post, ?string $actor): array
    {
        $before = self::settings();
        $after  = self::normalize([
            'mode' => $post['mode'] ?? null, 'scope' => $post['scope'] ?? null, 'cap' => $post['cap'] ?? null,
            'digest_times' => $post['digest_times'] ?? null,
            'quiet' => !empty($post['quiet']) ? '1' : '0', 'quiet_start' => $post['quiet_start'] ?? null, 'quiet_end' => $post['quiet_end'] ?? null,
            'world_fallback' => !empty($post['world_fallback']) ? '1' : '0',
        ]);
        $stmt = Database::pdo()->prepare("
            INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES (?, ?, now(), ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by
        ");
        foreach (self::serialize($after) as $k => $v) {
            if ((self::serialize($before)[$k] ?? null) !== $v || self::savedKeyMissing($k)) {
                $stmt->execute([self::PREFIX . $k, $v, $actor]);
            }
        }
        Cache::forget(self::CACHE_KEY);
        return [$before, $after];
    }

    private static function savedKeyMissing(string $k): bool
    {
        $s = Database::pdo()->prepare("SELECT 1 FROM app_settings WHERE key = ?");
        $s->execute([self::PREFIX . $k]);
        return $s->fetchColumn() === false;
    }

    /** Settings as the strings stored (and compared, and shown in the change log). */
    public static function serialize(array $s): array
    {
        return [
            'mode' => $s['mode'], 'scope' => $s['scope'], 'cap' => (string) $s['cap'],
            'digest_times' => implode(',', $s['digest_times']),
            'quiet' => $s['quiet'] ? '1' : '0', 'quiet_start' => $s['quiet_start'], 'quiet_end' => $s['quiet_end'],
            'world_fallback' => $s['world_fallback'] ? '1' : '0',
        ];
    }

    // ── Pure rules (tested) ──────────────────────────────────────────────────

    /** Minutes since local midnight. */
    public static function minuteOf(DateTimeImmutable $now, string $tz): int
    {
        $l = $now->setTimezone(self::zone($tz));
        return (int) $l->format('G') * 60 + (int) $l->format('i');
    }

    public static function minutes(string $clock): int
    {
        [$h, $m] = array_map('intval', explode(':', $clock));
        return $h * 60 + $m;
    }

    /** Is $minute inside [start, end), a window that may cross midnight (22:00–08:00)? */
    public static function inQuiet(int $minute, string $start, string $end): bool
    {
        $s = self::minutes($start);
        $e = self::minutes($end);
        if ($s === $e) {
            return false;
        }
        return $s < $e ? ($minute >= $s && $minute < $e) : ($minute >= $s || $minute < $e);
    }

    /** Is $minute in [slot, slot + SLOT_WINDOW)? */
    public static function inSlot(int $minute, string $slot): bool
    {
        $s = self::minutes($slot);
        $d = ($minute - $s + 1440) % 1440;
        return $d < self::SLOT_WINDOW;
    }

    /**
     * May this recipient hear about this photo, now? $r: key, userId, guestId, tz, city.
     * $photo: authorUserId, authorGuestId, city, blockedBy (key => true), friends (user id => true).
     * $sentToday: new-photo pushes this recipient already got today (Capped).
     */
    public static function allowedForPhoto(array $r, array $photo, array $s, DateTimeImmutable $now, int $sentToday = 0): bool
    {
        if ($s['mode'] === 'off' || $s['mode'] === 'digest') {
            return false;
        }
        if (($r['userId'] !== null && $r['userId'] === $photo['authorUserId'])
            || ($r['guestId'] !== null && $r['guestId'] === ($photo['authorGuestId'] ?? null))
            || isset($photo['blockedBy'][$r['key']])) {
            return false;
        }
        $sameCity = $r['city'] !== null && $photo['city'] !== null && (string) $r['city'] === (string) $photo['city'];
        $friend   = $r['userId'] !== null && isset($photo['friends'][$r['userId']]);
        $inScope  = match ($s['scope']) {
            'city'         => $sameCity,
            'friends'      => $friend,
            'city_friends' => $sameCity || $friend,
            default        => true,
        };
        if (!$inScope) {
            return false;
        }
        if ($s['quiet'] && self::inQuiet(self::minuteOf($now, $r['tz']), $s['quiet_start'], $s['quiet_end'])) {
            return false;
        }
        return $s['mode'] !== 'capped' || $sentToday < $s['cap'];
    }

    // ── Recipients ───────────────────────────────────────────────────────────

    /**
     * Everyone a new-photo push could reach, key => [key, userId, guestId, tz, locale, city, cityName, tokens]:
     * accounts with Daily pushes on and a device, then guest devices not linked to an account.
     */
    public static function recipients(): array
    {
        $pdo = Database::pdo();
        $out = [];
        foreach ($pdo->query("
            SELECT u.id, u.timezone AS user_tz, u.locale, u.current_city_id AS city, ch.name AS city_name, ci.timezone AS city_tz,
                   max(t.timezone) AS token_tz, array_to_string(array_agg(t.token), ' ') AS tokens
            FROM mobile_push_tokens t
            JOIN users u ON u.id = t.user_id AND u.deleted_at IS NULL
            LEFT JOIN cities ci ON ci.channel_id = u.current_city_id
            LEFT JOIN channels ch ON ch.id = u.current_city_id
            LEFT JOIN notification_preferences np ON np.user_id = u.id
            WHERE t.user_id IS NOT NULL AND COALESCE(np.daily_challenge_push, true)
            GROUP BY u.id, u.timezone, u.locale, u.current_city_id, ch.name, ci.timezone
        ")->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $key = 'u:' . $u['id'];
            $out[$key] = ['key' => $key, 'userId' => (string) $u['id'], 'guestId' => null,
                'tz' => DailyPushes::pickTimezone($u['user_tz'], $u['token_tz'], $u['city_tz']),
                'locale' => DailyI18n::normalize($u['locale']), 'city' => $u['city'], 'cityName' => $u['city_name'],
                'tokens' => preg_split('/\s+/', (string) $u['tokens'], -1, PREG_SPLIT_NO_EMPTY)];
        }
        // Guest devices: the city of their last chat arrival (the only city a guest has on the server).
        foreach ($pdo->query("
            SELECT t.guest_id, max(t.timezone) AS tz, max(t.locale) AS locale, array_to_string(array_agg(t.token), ' ') AS tokens,
                   j.channel_id AS city, ch.name AS city_name, ci.timezone AS city_tz
            FROM mobile_push_tokens t
            LEFT JOIN LATERAL (
                SELECT m.channel_id FROM messages m
                WHERE m.guest_id = t.guest_id AND m.type = 'system' AND m.event = 'join'
                ORDER BY m.created_at DESC LIMIT 1
            ) j ON true
            LEFT JOIN cities ci ON ci.channel_id = j.channel_id
            LEFT JOIN channels ch ON ch.id = j.channel_id
            WHERE t.user_id IS NULL AND t.guest_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM users u WHERE u.guest_id = t.guest_id)
            GROUP BY t.guest_id, j.channel_id, ch.name, ci.timezone
        ")->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $key = 'g:' . $g['guest_id'];
            $out[$key] = ['key' => $key, 'userId' => null, 'guestId' => (string) $g['guest_id'],
                'tz' => DailyPushes::pickTimezone($g['tz'], $g['city_tz']),
                'locale' => DailyI18n::normalize($g['locale']), 'city' => $g['city'], 'cityName' => $g['city_name'],
                'tokens' => preg_split('/\s+/', (string) $g['tokens'], -1, PREG_SPLIT_NO_EMPTY)];
        }
        return $out;
    }

    /** New-photo pushes (per photo) each recipient got since their local midnight: key => count. */
    public static function sentTodayCounts(array $recipients, DateTimeImmutable $now, string $like = 'new_photo:%'): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT recipient_key, created_at FROM push_once
            WHERE event_key LIKE ? AND created_at >= now() - interval '26 hours'
        ");
        $stmt->execute([$like]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $r = $recipients[$row['recipient_key']] ?? null;
            if ($r === null) {
                continue;
            }
            $midnight = $now->setTimezone(self::zone($r['tz']))->setTime(0, 0);
            if (new DateTimeImmutable((string) $row['created_at']) >= $midnight) {
                $out[$r['key']] = ($out[$r['key']] ?? 0) + 1;
            }
        }
        return $out;
    }

    // ── Per photo (DailyPushes::sendNewPhoto) ────────────────────────────────

    /**
     * The devices to tell about this photo, key => [locale, tokens], under the settings in force.
     * $proof: id, user_id, city_id.
     */
    public static function devicesForPhoto(array $proof, DateTimeImmutable $now): array
    {
        $s = self::settings();
        if ($s['mode'] === 'off' || $s['mode'] === 'digest') {
            return [];
        }
        $pdo    = Database::pdo();
        $author = (string) $proof['user_id'];
        $stmt   = $pdo->prepare("SELECT blocker_user_id, blocker_guest_id FROM blocks WHERE blocked_user_id = ?");
        $stmt->execute([$author]);
        $blockedBy = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $blockedBy[$b['blocker_user_id'] !== null ? 'u:' . $b['blocker_user_id'] : 'g:' . $b['blocker_guest_id']] = true;
        }
        $g = $pdo->prepare("SELECT guest_id FROM users WHERE id = ?");
        $g->execute([$author]);
        $friends = [];
        if (in_array($s['scope'], ['friends', 'city_friends'], true)) {
            $f = $pdo->prepare("SELECT friend_id FROM user_friends WHERE user_id = ?");
            $f->execute([$author]);
            $friends = array_fill_keys(array_map('strval', $f->fetchAll(PDO::FETCH_COLUMN)), true);
        }
        $photo = ['authorUserId' => $author, 'authorGuestId' => ($g->fetchColumn() ?: null), 'city' => $proof['city_id'] ?? null,
                  'blockedBy' => $blockedBy, 'friends' => $friends];

        $recipients = self::recipients();
        $sent       = $s['mode'] === 'capped' ? self::sentTodayCounts($recipients, $now) : [];
        $devices    = [];
        foreach ($recipients as $key => $r) {
            if ($r['tokens'] !== [] && self::allowedForPhoto($r, $photo, $s, $now, $sent[$key] ?? 0)) {
                $devices[$key] = [$r['locale'], $r['tokens']];
            }
        }
        return $devices;
    }

    // ── Digest and world fallback (DailyDrop::tick, every 5 minutes) ─────────

    /** Send the digests and world fallbacks due now. Never throws. */
    public static function sendDue(DateTimeImmutable $now): array
    {
        try {
            $s = self::settings();
            if ($s['mode'] === 'off' || ($s['mode'] !== 'digest' && !$s['world_fallback'])) {
                return ['status' => 'idle', 'mode' => $s['mode']];
            }
            $date      = DailyClock::currentDate($now);
            $challenge = DailyChallengeRepository::findPublishedByDate($date);
            if ($challenge === null || !DailyClock::isActive($date, $now)) {
                return ['status' => 'no_challenge'];
            }
            $photos     = self::todayPhotos((string) $challenge['id']);
            $recipients = self::recipients();
            $out = ['digest' => 0, 'world' => 0];
            if ($s['mode'] === 'digest') {
                $out['digest'] = self::sendDigests($challenge, $photos, $recipients, $s, $now);
            }
            if ($s['world_fallback']) {
                $out['world'] = self::sendWorld($challenge, $photos, $recipients, $s, $now);
            }
            if ($out['digest'] + $out['world'] > 0) {
                MobilePushService::flush();
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[new-photo-push] sendDue failed: ' . $e->getMessage());
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }

    /** Today's live players' photos: [city, user, at]. */
    private static function todayPhotos(string $challengeId): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT city_id AS city, user_id AS user, COALESCE(approved_at, created_at) AS at FROM daily_proofs
            WHERE challenge_id = ? AND moderation_status = 'approved'
              AND NOT COALESCE(is_demo, false) AND NOT COALESCE(is_seed, false) AND NOT COALESCE(is_suggestion, false)
        ");
        $stmt->execute([$challengeId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Digest: for each recipient with a city, at each digest time (local, within the hour): "12 people in
     * Saigon played today's challenge" when at least DIGEST_MIN photos came in that city since their last
     * digest today (or since the drop). Quiet hours apply.
     */
    private static function sendDigests(array $challenge, array $photos, array $recipients, array $s, DateTimeImmutable $now): int
    {
        $date = (string) $challenge['challenge_date'];
        $last = self::lastDigests($date);
        $sent = 0;
        foreach ($recipients as $r) {
            if ($r['city'] === null || $r['tokens'] === []) {
                continue;
            }
            $minute = self::minuteOf($now, $r['tz']);
            if ($s['quiet'] && self::inQuiet($minute, $s['quiet_start'], $s['quiet_end'])) {
                continue;
            }
            foreach ($s['digest_times'] as $slot) {
                if (!self::inSlot($minute, $slot)) {
                    continue;
                }
                $since = $last[$r['key']] ?? null;
                $new = 0;
                $people = [];
                foreach ($photos as $p) {
                    if ((string) $p['city'] !== (string) $r['city']) {
                        continue;
                    }
                    $people[(string) $p['user']] = true;
                    if ($since === null || new DateTimeImmutable((string) $p['at']) > $since) {
                        $new++;
                    }
                }
                if ($new < self::DIGEST_MIN || count($people) < 2) {
                    continue;
                }
                $local = $now->setTimezone(self::zone($r['tz']))->format('Y-m-d');
                if (PushOnce::claim("new_photo_digest:{$date}:{$local}:{$slot}", [$r['key']]) === []) {
                    continue;
                }
                $msg = DailyPushes::newPhotoDigestMessage($date, count($people), (string) $r['cityName'], $r['locale']);
                $sent += DailyPushes::sendToDevices($r['tokens'], $msg['title'], $msg['body'], $msg['data'], 'daily_new_photo');
            }
        }
        return $sent;
    }

    /** recipient key => when their last digest of this challenge went. */
    private static function lastDigests(string $date): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT recipient_key, max(created_at) AS at FROM push_once WHERE event_key LIKE ? GROUP BY recipient_key
        ");
        $stmt->execute(["new_photo_digest:{$date}:%"]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['recipient_key']] = new DateTimeImmutable((string) $row['at']);
        }
        return $out;
    }

    /**
     * World fallback: at 19:00 local (within the hour), to everyone told nothing new-photo since their local
     * midnight (per-photo pushes, digests), when at least WORLD_MIN cities played today. Once a person a day;
     * players included; quiet hours apply.
     */
    private static function sendWorld(array $challenge, array $photos, array $recipients, array $s, DateTimeImmutable $now): int
    {
        $cities = count(array_unique(array_filter(array_map(static fn($p) => $p['city'], $photos))));
        if ($cities < self::WORLD_MIN) {
            return 0;
        }
        $date = (string) $challenge['challenge_date'];
        $told = self::sentTodayCounts($recipients, $now, 'new_photo%');
        $sent = 0;
        foreach ($recipients as $r) {
            if ($r['tokens'] === [] || ($told[$r['key']] ?? 0) > 0) {
                continue;
            }
            $minute = self::minuteOf($now, $r['tz']);
            if (!self::inSlot($minute, self::WORLD_TIME)
                || ($s['quiet'] && self::inQuiet($minute, $s['quiet_start'], $s['quiet_end']))) {
                continue;
            }
            if (PushOnce::claim("new_photo_world:{$date}", [$r['key']]) === []) {
                continue;
            }
            $msg = DailyPushes::newPhotoWorldMessage($date, $cities, $r['locale']);
            $sent += DailyPushes::sendToDevices($r['tokens'], $msg['title'], $msg['body'], $msg['data'], 'daily_new_photo');
        }
        return $sent;
    }

    // ── Back office numbers ──────────────────────────────────────────────────

    /**
     * Today (UTC): new-photo pushes sent (per photo, digests, fallbacks; one per person each), the people
     * told, the people active today (a device registered today), and the day's pace per person told.
     */
    public static function stats(DateTimeImmutable $now): array
    {
        $pdo = Database::pdo();
        $row = $pdo->query("
            SELECT count(*) AS sent, count(DISTINCT recipient_key) AS people,
                   count(*) FILTER (WHERE event_key LIKE 'new_photo:%') AS per_photo,
                   count(*) FILTER (WHERE event_key LIKE 'new_photo_digest:%') AS digests,
                   count(*) FILTER (WHERE event_key LIKE 'new_photo_world:%') AS world
            FROM push_once WHERE event_key LIKE 'new_photo%' AND created_at >= date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC'
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $active = (int) $pdo->query("
            SELECT count(DISTINCT COALESCE('u:' || user_id, 'g:' || guest_id)) FROM mobile_push_tokens
            WHERE last_used_at >= date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC'
        ")->fetchColumn();
        $sent   = (int) ($row['sent'] ?? 0);
        $people = (int) ($row['people'] ?? 0);
        $hours  = max(1.0, ((int) $now->setTimezone(new DateTimeZone('UTC'))->format('G') * 60 + (int) $now->format('i')) / 60);
        return [
            'sent' => $sent, 'people' => $people, 'active' => $active,
            'per_photo' => (int) ($row['per_photo'] ?? 0), 'digests' => (int) ($row['digests'] ?? 0), 'world' => (int) ($row['world'] ?? 0),
            'per_person' => $people > 0 ? round($sent / $people, 1) : 0.0,
            'per_active' => $active > 0 ? round($sent / $active, 1) : null,
            'pace'       => self::pace($sent, $people, $hours),
        ];
    }

    /** Pushes per person per day at today's rate so far ($hours elapsed, at least 1). */
    public static function pace(int $sent, int $people, float $hours): float
    {
        return $people > 0 ? round($sent / $people * 24 / max(1.0, min(24.0, $hours)), 1) : 0.0;
    }

    /** The last $n saves of these settings: [at, who, changes => [key => [old, new]]]. */
    public static function recentChanges(int $n = 10): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT admin_username, to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') AS at, before, after
            FROM admin_audit_log WHERE action = ? ORDER BY id DESC LIMIT " . max(1, min(50, $n))
        );
        $stmt->execute([self::AUDIT_ACTION]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $b = json_decode((string) $row['before'], true) ?: [];
            $a = json_decode((string) $row['after'], true) ?: [];
            $changes = [];
            foreach ($a as $k => $v) {
                if (($b[$k] ?? null) !== $v) {
                    $changes[$k] = [$b[$k] ?? null, $v];
                }
            }
            $out[] = ['at' => $row['at'], 'who' => (string) $row['admin_username'], 'changes' => $changes];
        }
        return $out;
    }

    private static function zone(string $tz): DateTimeZone
    {
        try {
            return new DateTimeZone($tz);
        } catch (\Throwable $e) {
            return new DateTimeZone('UTC');
        }
    }
}
