<?php

declare(strict_types=1);

/**
 * The owner hears about the guessing teaser (2026-12-10): every guess (new or changed), "I'm in" tap and email left
 * is written to teaser_events, listed at the top of Admin › Seasons › Teaser (new rows since the tab was last opened,
 * the count on "Seasons" in the menu), and pushed to the owner's phone (ADMIN_TEST_USER_ID, the account that gets
 * the photo alerts), never to anyone else.
 *
 * Internal and test people never count: a test season, an internal account (AnalyticsService::internalIds), a guest or
 * app install tied to one, an email of one. Nothing is written, nothing is pushed.
 *
 * Alerts (Admin setting teaser_alerts_mode): every event (default) | a daily digest at a Saigon hour | off. With every
 * event, past AUTO_DIGEST_AFTER events in a Saigon day the pushes stop for the rest of that day (one push says so) and
 * that day goes into the next digest. The digest: the last 24 h against the 24 h before.
 *
 * Best effort: a failure here never breaks a guess or an "I'm in".
 */
final class TeaserAlerts
{
    public const MODES = ['every' => 'Every event', 'digest' => 'Daily digest', 'off' => 'Off'];
    public const AUTO_DIGEST_AFTER = 20;
    public const KINDS = ['guess' => 'Guess', 'change' => 'Changed guess', 'in' => 'I\'m in', 'email' => 'Email left'];
    public const SOURCES = ['app' => 'app', 'join' => '/join', 'web' => 'web home'];
    private const TZ = 'Asia/Ho_Chi_Minh';

    /** Pushes waiting for the response to be sent (flush()). */
    private static array $pending = [];

    // ── Settings ─────────────────────────────────────────────────────────────

    public static function mode(): string
    {
        $m = AppConfig::settings()['teaser_alerts_mode'] ?? 'every';
        return isset(self::MODES[$m]) ? $m : 'every';
    }

    /** The digest's hour, Saigon (0-23). */
    public static function digestHour(): int
    {
        $h = (int) (AppConfig::settings()['teaser_alerts_hour'] ?? 21);
        return $h >= 0 && $h <= 23 ? $h : 21;
    }

    public static function save(string $mode, int $hour, string $by): void
    {
        if (!isset(self::MODES[$mode])) throw new InvalidArgumentException('Unknown alert mode.');
        if ($hour < 0 || $hour > 23) throw new InvalidArgumentException('The digest hour: 0 to 23.');
        AppConfig::saveSetting('teaser_alerts_mode', $mode, $by);
        AppConfig::saveSetting('teaser_alerts_hour', (string) $hour, $by);
    }

    /** The Saigon date the pushes switched to the digest (past AUTO_DIGEST_AFTER events), or null. */
    public static function autoDigestDate(): ?string
    {
        $d = AppConfig::settings()['teaser_alerts_auto_digest'] ?? '';
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
    }

    public static function today(?int $now = null): string
    {
        return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone(self::TZ))->format('Y-m-d');
    }

    // ── Recording ────────────────────────────────────────────────────────────

    /**
     * One teaser interaction. $kind: guess | change | in | email. $origin: ContestNotify::origin() (country, surface,
     * platform, utm JSON). $installId: the app install (a guest's device tied to an internal account).
     */
    public static function record(array $season, string $kind, ?string $userId, ?string $guestId, ?string $option,
                                  array $origin, ?string $email = null, ?string $installId = null): void
    {
        try {
            if (!isset(self::KINDS[$kind]) || !empty($season['is_test'])) return;
            if (self::isInternal($userId, $guestId, $email, $installId)) return;
            $utm = is_string($origin['utm'] ?? null) ? (json_decode($origin['utm'], true) ?: []) : [];
            $surface = $origin['surface'] ?? null;
            if (!isset(self::SOURCES[$surface ?? ''])) {
                $p = $origin['platform'] ?? null;
                $surface = $p === 'ios' || $p === 'android' ? 'app' : ($p === 'web' ? 'web' : null);
            }
            $row = [
                'season_id' => (int) $season['id'], 'kind' => $kind, 'option_key' => $option,
                'user_id' => $userId, 'guest_id' => $guestId, 'country' => $origin['country'] ?? null, 'surface' => $surface,
                'utm_source' => isset($utm['utm_source']) ? mb_substr((string) $utm['utm_source'], 0, 100) : null,
                'utm_content' => isset($utm['utm_content']) ? mb_substr((string) $utm['utm_content'], 0, 100) : null,
            ];
            Database::pdo()->prepare("
                INSERT INTO teaser_events (season_id, kind, option_key, user_id, guest_id, country, surface, utm_source, utm_content)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute(array_values($row));
            self::queuePush($season, $row);
        } catch (\Throwable $e) {
            error_log('[teaser-alerts] record ' . $kind . ': ' . $e->getMessage());
        }
    }

    /** An internal person: the account, a guest or install tied to an internal account, or an internal account's email. */
    public static function isInternal(?string $userId, ?string $guestId, ?string $email = null, ?string $installId = null): bool
    {
        // The same people as Admin's totals and the public results (ContestTeaserStats::internalSets).
        [$internal, $guestOf, $installOf, $emailOf] = ContestTeaserStats::internalSets();
        if ($userId !== null) return isset($internal[$userId]);
        return ($guestId !== null && isset($guestOf[$guestId]))
            || ($installId !== null && $installId !== '' && isset($installOf[$installId]))
            || ($email !== null && $email !== '' && isset($emailOf[mb_strtolower(trim($email))]));
    }

    // ── Pushes ───────────────────────────────────────────────────────────────

    private static function queuePush(array $season, array $row): void
    {
        if (self::mode() !== 'every') return;
        $today = self::today();
        if (self::autoDigestDate() === $today) return;   // switched for the rest of the day
        $n = self::countSince(self::dayStart($today));
        if ($n > self::AUTO_DIGEST_AFTER) {
            // Once a day: the switch, said in one push and in Admin.
            if (PushOnce::claim("teaser_auto_digest:{$today}", ['owner']) !== []) {
                AppConfig::saveSetting('teaser_alerts_auto_digest', $today, 'auto');
                self::$pending[] = ['[Admin] Teaser · busy day', 'More than ' . self::AUTO_DIGEST_AFTER . ' events today: switched to the daily digest until tomorrow.'];
            }
            return;
        }
        self::$pending[] = ['[Admin] Teaser', self::eventText($season, $row)];
    }

    /** "New guess: Japan · India · /join", "New I'm in · guest · app". */
    public static function eventText(array $season, array $row): string
    {
        $who = $row['user_id'] !== null ? 'account' : 'guest';
        $country = $row['country'] !== null ? self::countryName((string) $row['country']) : null;
        $src = self::SOURCES[$row['surface'] ?? ''] ?? null;
        $tail = array_filter([$country, $src, $row['utm_source'] ?? null]);
        $opt = self::optionLabel($season, $row['option_key'] ?? null);
        return match ($row['kind']) {
            'guess'  => 'New guess: ' . implode(' · ', array_filter([$opt, ...$tail])),
            'change' => 'Guess changed: ' . implode(' · ', array_filter([$opt, ...$tail])),
            'in'     => 'New I\'m in · ' . implode(' · ', [$who, ...$tail]),
            default  => 'New email · ' . implode(' · ', $tail ?: ['web']),
        };
    }

    /** Send the queued pushes: call after the response went out (Response::jsonAndContinue). */
    public static function flush(): void
    {
        $todo = self::$pending;
        self::$pending = [];
        foreach ($todo as [$title, $body]) {
            try {
                self::pushOwner($title, $body);
            } catch (\Throwable $e) {
                error_log('[teaser-alerts] push: ' . $e->getMessage());
            }
        }
    }

    /** Whether pushes are waiting (the route then answers with jsonAndContinue). */
    public static function hasPending(): bool
    {
        return self::$pending !== [];
    }

    /** To the owner's devices only (the photo alerts' account and Android channel); opens the Teaser tab. */
    private static function pushOwner(string $title, string $body): void
    {
        $ownerId = trim((string) getenv('ADMIN_TEST_USER_ID'));
        if ($ownerId === '') return;
        $st = Database::pdo()->prepare('SELECT token, platform, admin_channel FROM mobile_push_tokens WHERE user_id = ?');
        $st->execute([$ownerId]);
        $own = $plain = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            if ($t['platform'] === 'android' && $t['admin_channel'] === PhotoWatch::ADMIN_CHANNEL) $own[] = $t['token']; else $plain[] = $t['token'];
        }
        $base = rtrim(getenv('API_PUBLIC_URL') ?: 'https://api.hilads.live', '/');
        // type admin_photo: the apps open adminUrl in the browser for it (no app update needed).
        $data = ['adminUrl' => $base . '/admin/launch-season?tab=teaser'];
        MobilePushService::sendToTokens($own, $title, $body, $data, 'admin_photo', 'default', PhotoWatch::ADMIN_CHANNEL);
        MobilePushService::sendToTokens($plain, $title, $body, $data, 'admin_photo');
    }

    // ── The digest ───────────────────────────────────────────────────────────

    /**
     * From the cron (every few minutes): once a Saigon day, from the chosen hour, the digest of the last 24 h, when
     * the mode is the digest or the pushes switched to it within those 24 h. Nothing when nothing happened.
     */
    public static function tick(?int $now = null): bool
    {
        $now ??= time();
        $mode = self::mode();
        if ($mode === 'off') return false;
        $today = self::today($now);
        $at = self::dayStart($today) + self::digestHour() * 3600;
        if ($now < $at) return false;
        if ($mode === 'every') {
            $auto = self::autoDigestDate();
            if ($auto === null || self::dayStart($auto) < $at - 2 * 86400) return false;
        }
        $d = self::digest($at);
        if ($d['events'] === 0) return false;
        if (PushOnce::claim("teaser_digest:{$today}", ['owner']) === []) return false;
        self::pushOwner('[Admin] Teaser · last 24 h', self::digestText($d));
        return true;
    }

    /**
     * The 24 h before $end (epoch) against the 24 h before that: guesses per option (new and changed), "I'm in",
     * emails, top sources (utm_source, else the page).
     */
    public static function digest(int $end, ?array $season = null): array
    {
        $season ??= self::currentSeason();
        $cur = self::window($end - 86400, $end);
        $prev = self::window($end - 2 * 86400, $end - 86400);
        $opts = [];
        foreach (ContestTeaser::OPTION_KEYS as $k) {
            $opts[$k] = ['label' => self::optionLabel($season, $k) ?? strtoupper($k), 'n' => $cur['options'][$k] ?? 0, 'prev' => $prev['options'][$k] ?? 0];
        }
        arsort($cur['sources']);
        return ['from' => $end - 86400, 'to' => $end, 'events' => $cur['events'], 'options' => $opts,
                'guesses' => $cur['guesses'], 'guessesPrev' => $prev['guesses'],
                'in' => $cur['in'], 'inPrev' => $prev['in'], 'emails' => $cur['emails'], 'emailsPrev' => $prev['emails'],
                'sources' => array_slice($cur['sources'], 0, 3, true)];
    }

    /** "Guesses 9 (+3): Vietnam 5 · Japan 3 · Mexico 1 · I'm in 4 (+1) · Emails 2 (−1) · Top: reddit 4, /join 3". */
    public static function digestText(array $d): string
    {
        $diff = static function (int $n, int $p): string {
            $x = $n - $p;
            return $x === 0 ? '(=)' : '(' . ($x > 0 ? '+' : '−') . abs($x) . ')';
        };
        $opts = implode(' · ', array_map(static fn($o) => $o['label'] . ' ' . $o['n'], array_filter($d['options'], static fn($o) => $o['n'] > 0)));
        $parts = ['Guesses ' . $d['guesses'] . ' ' . $diff($d['guesses'], $d['guessesPrev']) . ($opts !== '' ? ': ' . $opts : ''),
                  'I\'m in ' . $d['in'] . ' ' . $diff($d['in'], $d['inPrev']),
                  'Emails ' . $d['emails'] . ' ' . $diff($d['emails'], $d['emailsPrev'])];
        if ($d['sources']) {
            $parts[] = 'Top: ' . implode(', ', array_map(static fn($k, $n) => "{$k} {$n}", array_keys($d['sources']), $d['sources']));
        }
        return implode(' · ', $parts);
    }

    private static function window(int $from, int $to): array
    {
        $st = Database::pdo()->prepare("
            SELECT kind, option_key, surface, utm_source FROM teaser_events
            WHERE created_at >= to_timestamp(?) AND created_at < to_timestamp(?)
        ");
        $st->execute([$from, $to]);
        $out = ['events' => 0, 'guesses' => 0, 'in' => 0, 'emails' => 0, 'options' => [], 'sources' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out['events']++;
            if ($r['kind'] === 'guess' || $r['kind'] === 'change') {
                $out['guesses']++;
                $k = (string) $r['option_key'];
                $out['options'][$k] = ($out['options'][$k] ?? 0) + 1;
            } elseif ($r['kind'] === 'in') {
                $out['in']++;
            } else {
                $out['emails']++;
            }
            $src = $r['utm_source'] ?? (self::SOURCES[$r['surface'] ?? ''] ?? 'unknown');
            $out['sources'][$src] = ($out['sources'][$src] ?? 0) + 1;
        }
        return $out;
    }

    // ── Admin reads ──────────────────────────────────────────────────────────

    /** Events since the Teaser tab was last opened (the badge on "Seasons"). */
    public static function unseenCount(): int
    {
        $seen = AppConfig::settings()['teaser_seen_at'] ?? '';
        $st = Database::pdo()->prepare("SELECT count(*) FROM teaser_events WHERE created_at > coalesce(nullif(?, '')::timestamptz, '-infinity')");
        $st->execute([$seen]);
        return (int) $st->fetchColumn();
    }

    /** The Teaser tab opens: returns when it was last opened (timestamptz text, '' the first time), then marks now. */
    public static function markSeen(string $by): string
    {
        $prev = AppConfig::settings()['teaser_seen_at'] ?? '';
        Database::pdo()->prepare("
            INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES ('teaser_seen_at', now()::text, now(), ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by
        ")->execute([$by]);
        AppConfig::forgetSettings();
        return $prev;
    }

    /**
     * The feed, newest first: a guess and an "I'm in" (or an email) by the same person within PAIR_WINDOW seconds
     * are one line ("In + guessed"). Each line: at (epoch), kinds, option, who (account / guest), user, country,
     * source, utm_source, utm_content.
     */
    public const PAIR_WINDOW = 1800;

    public static function feed(int $seasonId, int $limit = 100): array
    {
        $st = Database::pdo()->prepare("
            SELECT e.id, e.kind, e.option_key, e.user_id, e.guest_id, e.country, e.surface, e.utm_source, e.utm_content,
                   EXTRACT(EPOCH FROM e.created_at)::bigint AS at, u.username, u.display_name
            FROM teaser_events e LEFT JOIN users u ON u.id = e.user_id
            WHERE e.season_id = ? ORDER BY e.created_at DESC, e.id DESC LIMIT ?
        ");
        $st->execute([$seasonId, $limit * 2]);
        return self::pair($st->fetchAll(PDO::FETCH_ASSOC), $limit);
    }

    /** Rows newest first → lines; a guess and an in/email of the same person close in time merge. */
    public static function pair(array $rows, int $limit = 100): array
    {
        $lines = [];
        $used = [];
        foreach ($rows as $i => $r) {
            if (isset($used[$i])) continue;
            $line = $r + ['kinds' => [$r['kind']]];
            $who = $r['user_id'] !== null ? 'u:' . $r['user_id'] : ($r['guest_id'] !== null ? 'g:' . $r['guest_id'] : null);
            $isGuess = in_array($r['kind'], ['guess', 'change'], true);
            if ($who !== null) {
                foreach ($rows as $j => $o) {
                    if ($j <= $i || isset($used[$j])) continue;
                    if (abs((int) $r['at'] - (int) $o['at']) > self::PAIR_WINDOW) break;
                    $oWho = $o['user_id'] !== null ? 'u:' . $o['user_id'] : ($o['guest_id'] !== null ? 'g:' . $o['guest_id'] : null);
                    if ($oWho !== $who || in_array($o['kind'], ['guess', 'change'], true) === $isGuess) continue;
                    $used[$j] = true;
                    $line['kinds'][] = $o['kind'];
                    foreach (['option_key', 'country', 'surface', 'utm_source', 'utm_content'] as $k) $line[$k] ??= $o[$k];
                    break;
                }
            }
            $lines[] = $line;
            if (count($lines) >= $limit) break;
        }
        return $lines;
    }

    /** The running teaser season (not a test one), for the digest's option names. */
    public static function currentSeason(): ?array
    {
        $id = Database::pdo()->query("SELECT season_id FROM teaser_events ORDER BY created_at DESC LIMIT 1")->fetchColumn();
        return $id ? Contest::season((int) $id) : null;
    }

    public static function optionLabel(?array $season, ?string $key): ?string
    {
        if ($key === null || $season === null) return $key !== null ? strtoupper($key) : null;
        $i = array_search($key, ContestTeaser::OPTION_KEYS, true);
        $o = $i === false ? null : ($season['teaser']['options'][$i] ?? null);
        $l = is_array($o) ? trim((string) ($o['label']['en'] ?? '')) : '';
        return $l !== '' ? $l : strtoupper($key);
    }

    public static function countryName(string $cc): string
    {
        return class_exists('CountryNames') ? CountryNames::en($cc) : strtoupper($cc);
    }

    private static function countSince(int $from): int
    {
        $st = Database::pdo()->prepare("SELECT count(*) FROM teaser_events WHERE created_at >= to_timestamp(?)");
        $st->execute([$from]);
        return (int) $st->fetchColumn();
    }

    /** Saigon midnight of a date, epoch. */
    public static function dayStart(string $date): int
    {
        return (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone(self::TZ)))->getTimestamp();
    }
}
