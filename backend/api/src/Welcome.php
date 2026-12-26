<?php

declare(strict_types=1);

/**
 * The welcome message from @jaclette (owner, 2026-12-26): an ordinary private message to each new account, in the
 * player's app language, 20 minutes after the account is created (the cron), or at the player's next app open after
 * those 20 minutes when that comes first.
 *
 * - Never during the first photo: at 20 minutes, a player without a photo who was in the app in the last 3 minutes
 *   gets it after 3 quiet minutes or once the photo is posted, at the latest 80 minutes after sign-up.
 * - Templates (Admin › Messages › Welcome, English + 18 translations, app_settings welcome_dm): no photo yet
 *   (button: today's challenge), already posted (button: the profile editor), already posted with a profile photo
 *   (no button). "[ ... {city} ... ]" is the part dropped without a city.
 * - Once per account, never to a guest, a test, internal, review, seeded or banned account, nor when either side
 *   blocked the other. Sent even when the player turned private-message pushes off (it is still a message).
 * - The first two weeks after it is first switched on: one new account in two, at random (grp send / hold). Then all.
 * - Its rows (welcome_messages) give Admin the two groups and First session its steps; the message carries
 *   payload {kind: 'welcome'}, left out of every count of real players' messages.
 * Off by default.
 */
final class Welcome
{
    public const SETTINGS_KEY = 'welcome_dm';
    public const SENDER = 'jaclette';
    public const WAIT_S = 20 * 60;          // after sign-up
    public const QUIET_S = 3 * 60;          // no photo yet and in the app: wait for this much quiet
    public const LATEST_S = 80 * 60;        // ... at the latest
    /** No test since 2026-12-26 (owner: every new account gets it, not one in two). A stored testUntil is ended. */
    public const TEST_DAYS = 0;
    public const NO_TEST_SINCE = 1798268400;   // 2026-12-26 14:00 Saigon
    public const FIELDS = ['nophoto', 'posted', 'posted_face', 'btn_challenge', 'btn_profile'];
    public const DEFAULTS = [
        'nophoto'       => "Hey {name}, welcome! I'm Jacques, I made Hilads to discover how people live around the world. Today's challenge is \"{challenge}\". I'd love to see how it looks[ in {city}]. One photo and you're in.",
        'posted'        => "Hey {name}, welcome, and thanks for your first photo! I'm Jacques, I made Hilads to discover how people live around the world. One small thing: add your face to your profile, so people know who is saying hi[ from {city}].",
        'posted_face'   => "Hey {name}, welcome, and thanks for your first photo! I'm Jacques, I made Hilads to discover how people live around the world. Tell me what you think of the game, I read everything.",
        'btn_challenge' => "Open today's challenge",
        'btn_profile'   => 'Edit my profile',
    ];

    // ── Pure (tests/WelcomeTest.php) ──────────────────────────────────────────────────────────────────────────────

    /** The template for what the player has done: nophoto, posted, posted_face. */
    public static function template(bool $hasPhoto, bool $hasFace): string
    {
        return !$hasPhoto ? 'nophoto' : ($hasFace ? 'posted_face' : 'posted');
    }

    /** The button of each template by default (owner, 2026-12-26); Admin › Welcome message can change it (settings 'buttons'). */
    public const BUTTONS = ['nophoto' => 'today', 'posted' => 'profile_photo', 'posted_face' => 'reply'];

    /** The destination of a template's button (MessageButton), '' for none. */
    public static function buttonDest(array $s, string $template): string
    {
        $d = $s['buttons'][$template] ?? (self::BUTTONS[$template] ?? '');
        return is_string($d) && ($d === '' || isset(MessageButton::DESTS[$d])) ? $d : '';
    }

    /** Admin: the button of each template (a destination from MessageButton::DESTS, or '' for none). */
    public static function saveButtons(array $in, string $by): void
    {
        $s = self::settings();
        foreach (array_keys(self::BUTTONS) as $t) {
            $d = (string) ($in[$t] ?? '');
            $s['buttons'][$t] = isset(MessageButton::DESTS[$d]) ? $d : '';
        }
        self::save($s, $by);
    }

    /** The legacy button under a template, for the apps of 26 Dec morning: [action, label field] or null. */
    public static function button(string $template): ?array
    {
        return match ($template) { 'nophoto' => ['challenge', 'btn_challenge'], 'posted' => ['profile', 'btn_profile'], default => null };
    }

    /** Fill a template; without a city the "[...]" part goes, with one only its brackets. */
    public static function render(string $tpl, string $name, string $challenge, string $city): string
    {
        $tpl = $city === '' ? (string) preg_replace('/\[[^\]]*\]/u', '', $tpl) : str_replace(['[', ']'], '', $tpl);
        $out = strtr($tpl, ['{name}' => $name, '{challenge}' => $challenge, '{city}' => $city]);
        return trim((string) preg_replace('/  +/u', ' ', $out));   // never the space French puts before ! ? : ;
    }

    /** A translation keeps the placeholders and the "[...{city}...]" part of its English. */
    public static function validTranslation(string $english, string $t): bool
    {
        if (trim($t) === '') return false;
        foreach (['{name}', '{challenge}', '{city}'] as $p) if (str_contains($english, $p) !== str_contains($t, $p)) return false;
        $bracket = fn (string $s) => (bool) preg_match('/\[[^\]]*\{city\}[^\]]*\]/u', $s);
        return $bracket($english) === $bracket($t);
    }

    /** 'send' (now), 'wait', or 'late' (send: the latest time passed), for an account. Times in unix seconds. */
    public static function timing(int $now, int $created, ?int $lastSeen, bool $hasPhoto): string
    {
        if ($now < $created + self::WAIT_S) return 'wait';
        if ($hasPhoto || $lastSeen === null || $now - $lastSeen >= self::QUIET_S) return 'send';
        return $now >= $created + self::LATEST_S ? 'late' : 'wait';
    }

    /** The test group of a new account: during the test, one in two at random; after it, everyone. */
    public static function group(int $now, ?int $testUntil, ?int $coin = null): string
    {
        if ($testUntil !== null && $now < $testUntil) return (($coin ?? random_int(0, 1)) === 1) ? 'send' : 'hold';
        return 'send';
    }

    /** A rate shown only from 20 accounts in a group: [part, of, rate|null]. */
    public static function rate(int $part, int $of): array
    {
        return [$part, $of, $of >= 20 ? $part / $of : null];
    }

    // ── Settings ──────────────────────────────────────────────────────────────────────────────────────────────────

    public static function settings(): array
    {
        $v = json_decode((string) (AppConfig::settings()[self::SETTINGS_KEY] ?? ''), true);
        $v = is_array($v) ? $v : [];
        $en = is_array($v['en'] ?? null) ? $v['en'] : [];
        foreach (self::DEFAULTS as $k => $d) if (!isset($en[$k]) || trim((string) $en[$k]) === '') $en[$k] = $d;
        return ['enabled' => !empty($v['enabled']), 'enabledAt' => isset($v['enabledAt']) ? (int) $v['enabledAt'] : null,
                'testUntil' => isset($v['testUntil']) ? min((int) $v['testUntil'], self::NO_TEST_SINCE) : null, 'en' => $en,
                'i18n' => is_array($v['i18n'] ?? null) ? $v['i18n'] : [], 'src' => is_array($v['src'] ?? null) ? $v['src'] : [],
                'buttons' => is_array($v['buttons'] ?? null) ? $v['buttons'] : []];
    }

    public static function save(array $s, string $by): void
    {
        Database::pdo()->prepare("
            INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES (?, ?, now(), ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by
        ")->execute([self::SETTINGS_KEY, json_encode($s, JSON_UNESCAPED_UNICODE), $by]);
        AppConfig::forgetSettings();
    }

    /** On, off. The first switch-on starts the two-week test. */
    public static function setEnabled(bool $on, string $by): void
    {
        $s = self::settings();
        $s['enabled'] = $on;
        if ($on && $s['enabledAt'] === null) {
            $s['enabledAt'] = time();
            $s['testUntil'] = time();   // no test: every new account gets it
        }
        self::save($s, $by);
    }

    /**
     * Save the English; regenerate the translations of the fields whose English changed (a hand edit of another field
     * stays). Returns the locales that could not be translated (the English then shows for them).
     */
    public static function saveEnglish(array $en, string $by): array
    {
        $s = self::settings();
        $changed = [];
        $need = [];   // field => [locale => true]: every language when its English changed, else the ones still without a text
        foreach (self::FIELDS as $k) {
            $t = trim((string) ($en[$k] ?? ''));
            if ($t === '') $t = self::DEFAULTS[$k];
            $new = ($s['src'][$k] ?? null) !== $t;
            foreach (DailyI18n::LOCALES as $l) {
                if ($l !== 'en' && ($new || trim((string) ($s['i18n'][$l][$k] ?? '')) === '')) $need[$k][$l] = true;
            }
            if (isset($need[$k])) $changed[$k] = $t;
            $s['en'][$k] = $t;
        }
        $failed = [];
        if ($changed) {
            $tr = class_exists('WelcomeTranslate') ? WelcomeTranslate::translate($changed) : [];
            $done = array_fill_keys(array_keys($changed), true);
            foreach (DailyI18n::LOCALES as $l) {
                if ($l === 'en') continue;
                foreach ($changed as $k => $english) {
                    if (!isset($need[$k][$l])) continue;   // a hand edit of an unchanged English stays
                    $t = (string) ($tr[$l][$k] ?? '');
                    if (self::validTranslation($english, $t)) { $s['i18n'][$l][$k] = $t; continue; }
                    // No usable translation: what is there stays (a hand edit is never erased), the next save tries again.
                    $failed[$l] = true; $done[$k] = false;
                }
            }
            // A field counts as translated only when every language got it: otherwise the next save tries it again.
            foreach ($changed as $k => $english) if ($done[$k]) $s['src'][$k] = $english; else unset($s['src'][$k]);
        }
        self::save($s, $by);
        return array_keys($failed);
    }

    /** Why the last translation gave nothing, or null. */
    public static function translateError(): ?string
    {
        return class_exists('WelcomeTranslate') ? WelcomeTranslate::$error : 'The translation is not available.';
    }

    /** A hand edit of one language. Returns false when it lost a placeholder (nothing saved). */
    public static function saveLocale(string $locale, array $fields, string $by): bool
    {
        if (!in_array($locale, DailyI18n::LOCALES, true) || $locale === 'en') return false;
        $s = self::settings();
        foreach (self::FIELDS as $k) {
            $t = trim((string) ($fields[$k] ?? ''));
            if ($t === '') { unset($s['i18n'][$locale][$k]); continue; }
            if (!self::validTranslation($s['en'][$k], $t)) return false;
            $s['i18n'][$locale][$k] = $t;
        }
        self::save($s, $by);
        return true;
    }

    /** A field in a language, English when it has none. */
    public static function text(array $s, string $locale, string $field): string
    {
        $t = $locale === 'en' ? '' : trim((string) ($s['i18n'][$locale][$field] ?? ''));
        return $t !== '' ? $t : (string) $s['en'][$field];
    }

    // ── Sending ───────────────────────────────────────────────────────────────────────────────────────────────────

    public static function senderId(): ?string
    {
        static $id = false;
        if ($id === false) {
            $st = Database::pdo()->prepare("SELECT id FROM users WHERE username = ? AND deleted_at IS NULL LIMIT 1");
            $st->execute([self::SENDER]);
            $id = ($v = $st->fetchColumn()) !== false ? (string) $v : null;
        }
        return $id;
    }

    /** The cron: new accounts get their row, the due ones their message. */
    public static function tick(): void
    {
        $s = self::settings();
        if (!$s['enabled']) return;
        self::enroll($s);
        $st = Database::pdo()->query("SELECT user_id FROM welcome_messages WHERE grp = 'send' AND sent_at IS NULL AND skipped IS NULL
                                       AND due_at <= now() AND created_at > now() - interval '2 days' ORDER BY due_at LIMIT 50");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            try { self::attempt((string) $uid, $s); } catch (\Throwable $e) { error_log('[welcome] ' . $uid . ': ' . $e->getMessage()); }
        }
    }

    /** An app open (UserSignups::touch, at most every 5 minutes): a due message goes now. */
    public static function onAppOpen(string $userId): void
    {
        $s = self::settings();
        if (!$s['enabled']) return;
        $st = Database::pdo()->prepare("SELECT 1 FROM users WHERE id = ? AND created_at > extract(epoch FROM now() - interval '2 days')
                                           AND created_at <= extract(epoch FROM now()) - ?");
        $st->execute([$userId, self::WAIT_S]);
        if ($st->fetchColumn() === false) return;
        self::enroll($s, $userId);
        self::attempt($userId, $s, true);
    }

    /** Rows for the accounts created since it was switched on (the last 2 days), with their group or why they're out. */
    private static function enroll(array $s, ?string $only = null): void
    {
        $since = max((int) $s['enabledAt'], time() - 2 * 86400);
        foreach (self::candidates($since, null, false, $only) as $u) {
            $grp = $u['why'] !== null ? 'skip' : self::group(time(), $s['testUntil']);
            // Without the catchup column (works before the migration too).
            Database::pdo()->prepare("INSERT INTO welcome_messages (user_id, grp, due_at, skipped) VALUES (?, ?, to_timestamp(?), ?) ON CONFLICT DO NOTHING")
                ->execute([(string) $u['id'], $grp, (int) $u['created_at'] + self::WAIT_S, $u['why']]);
        }
    }

    /**
     * Accounts created in [since, until) without a welcome row, each with why it may not get the message (null: it may).
     * $noPhoto: only accounts that never posted a real photo.
     */
    private static function candidates(int $since, ?int $until, bool $noPhoto, ?string $only = null, int $limit = 200): array
    {
        $pdo = Database::pdo();
        $args = [$since];
        $sql = "
            SELECT u.id, u.created_at, u.username, u.email, u.google_id, coalesce(u.is_fake, false) AS fake, coalesce(u.is_demo, false) AS demo,
                   coalesce(u.is_review, false) AS review, coalesce(u.is_admin, false) AS admin, u.deleted_at,
                   EXISTS (SELECT 1 FROM contest_testers t WHERE t.user_id = u.id) AS tester,
                   EXISTS (SELECT 1 FROM user_signups us WHERE us.user_id = u.id AND us.utm->>'utm_content' = 'test_e2e') AS e2e
              FROM users u
             WHERE u.created_at >= ? AND NOT EXISTS (SELECT 1 FROM welcome_messages w WHERE w.user_id = u.id)";
        if ($until !== null) { $sql .= " AND u.created_at < ?"; $args[] = $until; }
        if ($noPhoto) $sql .= " AND NOT EXISTS (SELECT 1 FROM daily_proofs p WHERE p.user_id = u.id AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false))";
        if ($only !== null) { $sql .= " AND u.id = ?"; $args[] = $only; }
        $st = $pdo->prepare($sql . " ORDER BY u.created_at LIMIT " . (int) $limit);
        $st->execute($args);
        $internal = class_exists('AnalyticsService') ? AnalyticsService::internalIds() : [];
        $sender = self::senderId();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $t = fn ($v) => $v === true || $v === 't' || $v === 1 || $v === '1';
            $why = match (true) {
                $u['deleted_at'] !== null => 'deleted',
                ($u['email'] ?? null) === null && ($u['google_id'] ?? null) === null => 'guest',
                $t($u['fake']) || $t($u['demo']) => 'seeded',
                $t($u['review']) => 'review',
                $t($u['admin']) || isset($internal[$u['id']]) || $u['username'] === 'hilads' || $u['id'] === $sender => 'internal',
                $t($u['tester']) || $t($u['e2e']) => 'test',
                default => null,
            };
            $out[] = ['id' => (string) $u['id'], 'created_at' => (int) $u['created_at'], 'why' => $why];
        }
        return $out;
    }

    /** Earlier accounts (2026-12-26, Admin): signed up on CATCHUP_FROM or later, before the switch-on, never posted. */
    public const CATCHUP_FROM = '2026-12-16';

    private static function catchupRange(): array
    {
        $s = self::settings();
        $since = (int) (new DateTimeImmutable(self::CATCHUP_FROM . ' 00:00:00', new DateTimeZone('Asia/Ho_Chi_Minh')))->getTimestamp();
        return [$since, $s['enabledAt'] !== null ? (int) $s['enabledAt'] : time()];
    }

    /** The catchup column exists (after the migration). */
    /** welcome_messages.done_at and button_backfilled_at exist (migrate 2026-12-26). */
    public static function hasButtonCols(): bool
    {
        static $has = null;
        return $has ??= (bool) Database::pdo()->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'welcome_messages' AND column_name = 'button_backfilled_at'")->fetchColumn();
    }

    public static function hasCatchup(): bool
    {
        static $has = null;
        return $has ??= (bool) Database::pdo()->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'welcome_messages' AND column_name = 'catchup'")->fetchColumn();
    }

    /** How many earlier accounts would get it now. */
    public static function catchupCount(): int
    {
        [$since, $until] = self::catchupRange();
        return count(array_filter(self::candidates($since, $until, true, null, 5000), fn ($u) => $u['why'] === null));
    }

    /** Queue the message for every earlier account (the 5-minute job sends 50 a run). Returns how many were queued. */
    public static function catchUp(): int
    {
        $s = self::settings();
        if (!$s['enabled']) return 0;
        [$since, $until] = self::catchupRange();
        $ins = Database::pdo()->prepare("INSERT INTO welcome_messages (user_id, grp, due_at, catchup) VALUES (?, 'send', now(), true) ON CONFLICT DO NOTHING");
        $n = 0;
        foreach (self::candidates($since, $until, true, null, 5000) as $u) {
            if ($u['why'] !== null) continue;   // left without a row: the rule may change later
            $ins->execute([$u['id']]);
            $n += $ins->rowCount();
        }
        return $n;
    }

    /** Send the message if it is due and the player may get it. */
    private static function attempt(string $uid, array $s, bool $fromApp = false): void
    {
        $pdo = Database::pdo();
        $sender = self::senderId();
        if ($sender === null) return;
        $st = $pdo->prepare("
            SELECT w.grp, w.sent_at, w.skipped, u.created_at, u.display_name, u.username, u.locale, u.current_city_id, u.deleted_at,
                   (u.profile_photo_url IS NOT NULL AND u.profile_photo_url <> '') AS face,
                   extract(epoch FROM u.last_seen_at)::bigint AS seen,
                   EXISTS (SELECT 1 FROM daily_proofs p WHERE p.user_id = u.id AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false)) AS photo
              FROM welcome_messages w JOIN users u ON u.id = w.user_id WHERE w.user_id = ?");
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['grp'] !== 'send' || $r['sent_at'] !== null || $r['skipped'] !== null) return;
        $b = fn ($v) => $v === true || $v === 't';
        $skip = fn (string $why) => $pdo->prepare("UPDATE welcome_messages SET skipped = ? WHERE user_id = ? AND sent_at IS NULL")->execute([$why, $uid]);
        if ($r['deleted_at'] !== null) { $skip('deleted'); return; }
        if (class_exists('BanRepository') && BanRepository::isBanned(null, null, $uid)) { $skip('banned'); return; }
        if (class_exists('BlockRepository') && BlockRepository::isBlockedBetween($uid, null, $sender, null)) { $skip('blocked'); return; }
        // The app reports a visit at most every 5 minutes: an open is a visit right now, not one to wait out.
        $seen = $fromApp ? null : ($r['seen'] !== null ? (int) $r['seen'] : null);
        if (self::timing(time(), (int) $r['created_at'], $seen, $b($r['photo'])) === 'wait') return;

        // Never twice (2026-12-26): a welcome message already in our chat, whatever this table says, ends it here.
        $dup = $pdo->prepare("SELECT 1 FROM conversation_messages m JOIN conversations c ON c.id = m.conversation_id
                               WHERE m.sender_id = ? AND m.payload->>'kind' = 'welcome' AND c.id IN (
                                     SELECT conversation_id FROM conversation_participants WHERE user_id = ?) LIMIT 1");
        $dup->execute([$sender, $uid]);
        if ($dup->fetchColumn() !== false) { $skip('already'); return; }

        // Claim it (one message, even when the cron and an app open meet).
        $claim = $pdo->prepare("UPDATE welcome_messages SET sent_at = now() WHERE user_id = ? AND sent_at IS NULL AND skipped IS NULL AND grp = 'send'");
        $claim->execute([$uid]);
        if ($claim->rowCount() === 0) return;

        $locale = DailyI18n::normalize((string) ($r['locale'] ?? ''));
        $tpl = self::template($b($r['photo']), $b($r['face']));
        $name = trim((string) ($r['display_name'] ?: $r['username'] ?: ''));
        $text = self::render(self::text($s, $locale, $tpl), $name, self::challengeTitle($locale), self::cityName((string) ($r['current_city_id'] ?? ''), $locale));
        $payload = ['kind' => 'welcome', 'template' => $tpl, 'locale' => $locale];
        // The button (MessageButton): its destination; the apps write its label in the reader's language.
        $dest = self::buttonDest($s, $tpl);
        $btn = $dest !== '' ? MessageButton::make($dest) : null;
        if ($btn !== null) $payload['button'] = $btn;
        // The apps of 26 Dec morning read action + label (today's challenge, the profile editor).
        $legacy = ['today' => ['challenge', 'btn_challenge'], 'photo' => ['challenge', 'btn_challenge'], 'profile_photo' => ['profile', 'btn_profile']][$dest] ?? null;
        if ($legacy !== null) $payload += ['action' => $legacy[0], 'label' => self::text($s, $locale, $legacy[1])];

        $conv = ConversationRepository::findOrCreateDirect($sender, $uid, 'welcome');
        $id = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO conversation_messages (id, conversation_id, sender_id, content, type, payload) VALUES (?, ?, ?, ?, 'text', ?::jsonb)")
            ->execute([$id, $conv['id'], $sender, $text, json_encode($payload, JSON_UNESCAPED_UNICODE)]);
        ConversationRepository::touchUpdatedAt((string) $conv['id']);
        $pdo->prepare("UPDATE welcome_messages SET template = ?, locale = ?, conversation_id = ?, message_id = ? WHERE user_id = ?")
            ->execute([$tpl, $locale, $conv['id'], $id, $uid]);
        if (class_exists('WinnerAnnounce')) WinnerAnnounce::broadcast((string) $conv['id'], ConversationRepository::findMessageById($id) ?? []);
        $from = self::senderName($sender);
        NotificationRepository::create($uid, 'dm_message', $from . ' sent you a message', mb_substr($text, 0, 100),
            ['conversationId' => $conv['id'], 'senderName' => $from, 'senderUserId' => $sender]);
        if (class_exists('AnalyticsService')) AnalyticsService::capture('welcome_sent', $uid, ['template' => $tpl, 'language' => $locale, 'from_app_open' => $fromApp]);
    }

    private static function senderName(string $id): string
    {
        $st = Database::pdo()->prepare("SELECT coalesce(nullif(display_name, ''), username) FROM users WHERE id = ?");
        $st->execute([$id]);
        return (string) ($st->fetchColumn() ?: 'Jacques');
    }

    /** Today's challenge title in a language (its headline, else its text), English when it has none. */
    public static function challengeTitle(string $locale): string
    {
        $st = Database::pdo()->prepare("SELECT headline_i18n, text_i18n FROM daily_challenges WHERE challenge_date = ? AND status = 'published' LIMIT 1");
        $st->execute([DailyClock::currentDate()]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return '';
        foreach (['headline_i18n', 'text_i18n'] as $col) {
            $m = json_decode((string) ($r[$col] ?? ''), true);
            if (!is_array($m)) continue;
            $t = trim((string) ($m[$locale] ?? '')) ?: trim((string) ($m['en'] ?? ''));
            if ($t !== '') return $t;
        }
        return '';
    }

    /** The player's city in a language ('' without one). */
    public static function cityName(string $cityId, string $locale): string
    {
        if (!preg_match('/^city_(\d+)$/', $cityId, $m) || !class_exists('CityRepository')) return '';
        $c = CityRepository::findById((int) $m[1]);
        return $c ? (string) (CityNames::short($c['name'] ?? null, $locale) ?: ($c['name'] ?? '')) : '';
    }

    // ── What the player did with it ───────────────────────────────────────────────────────────────────────────────

    /** The player read the chat (POST .../read): the first time, the welcome counts as opened. */
    public static function conversationRead(string $conversationId, string $userId): void
    {
        $st = Database::pdo()->prepare("UPDATE welcome_messages SET opened_at = now() WHERE conversation_id = ? AND user_id = ? AND sent_at IS NOT NULL AND opened_at IS NULL");
        $st->execute([$conversationId, $userId]);
        if ($st->rowCount() > 0 && class_exists('AnalyticsService')) AnalyticsService::capture('welcome_opened', $userId, []);
    }

    /** The player wrote in the chat: the first time, the welcome counts as replied. */
    public static function replied(string $conversationId, string $userId): void
    {
        $st = Database::pdo()->prepare("UPDATE welcome_messages SET replied_at = now(), opened_at = coalesce(opened_at, now())
                                         WHERE conversation_id = ? AND user_id = ? AND sent_at IS NOT NULL AND replied_at IS NULL");
        $st->execute([$conversationId, $userId]);
        if ($st->rowCount() > 0 && class_exists('AnalyticsService')) AnalyticsService::capture('welcome_replied', $userId, []);
    }

    /** The button was tapped (POST /api/v1/welcome/tapped): the first time. */
    /** The action of the button was done after a tap (a photo posted, a profile photo set): the first time counts. */
    public static function done(string $userId, string $dest): void
    {
        $st = Database::pdo()->prepare("UPDATE welcome_messages SET done_at = now() WHERE user_id = ? AND tapped_at IS NOT NULL AND done_at IS NULL");
        $st->execute([$userId]);
        if ($st->rowCount() > 0 && class_exists('AnalyticsService')) AnalyticsService::capture('welcome_button_done', $userId, ['dest' => $dest]);
    }

    public static function tapped(string $userId, string $action): void
    {
        $st = Database::pdo()->prepare("UPDATE welcome_messages SET tapped_at = now() WHERE user_id = ? AND sent_at IS NOT NULL AND tapped_at IS NULL");
        $st->execute([$userId]);
        if (class_exists('AnalyticsService')) AnalyticsService::capture('welcome_button_tapped', $userId, ['action' => $action, 'first' => $st->rowCount() > 0]);
    }

    /** The welcome chats of the sender's list (Hi): [conversation id => true]. */
    public static function conversationsOf(string $viewerId, array $conversationIds): array
    {
        if ($conversationIds === [] || $viewerId !== self::senderId()) return [];
        try {
            $st = Database::pdo()->prepare("SELECT conversation_id FROM welcome_messages WHERE conversation_id = ANY(string_to_array(?, ','))");
            $st->execute([implode(',', $conversationIds)]);
            return array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
        } catch (\Throwable) {
            return [];   // before the migration
        }
    }

    // ── Admin ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Both groups side by side, for the accounts of the test (sign-up at least 24 h ago for the day-one figures, the
     * next day over for "back the next day", 8 days old for "back within 7 days"). Saigon days.
     */
    public static function results(): array
    {
        $tz = 'Asia/Ho_Chi_Minh';
        $st = Database::pdo()->query("
            SELECT w.grp, w.sent_at IS NOT NULL AS sent, w.opened_at IS NOT NULL AS opened, w.tapped_at IS NOT NULL AS tapped, " . (self::hasButtonCols() ? 'w.done_at IS NOT NULL' : 'false') . " AS done, w.replied_at IS NOT NULL AS replied,
                   u.created_at, (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date AS d0,
                   (u.profile_photo_url IS NOT NULL AND u.profile_photo_url <> '') AS face,
                   (SELECT min(p.created_at) FROM daily_proofs p WHERE p.user_id = u.id AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false)) AS first_photo,
                   EXISTS (SELECT 1 FROM user_active_days a WHERE a.user_id = u.id AND a.day = (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date + 1) AS d1,
                   EXISTS (SELECT 1 FROM user_active_days a WHERE a.user_id = u.id AND a.day BETWEEN (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date + 1
                                                                                                   AND (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date + 7) AS d7
              FROM welcome_messages w JOIN users u ON u.id = w.user_id
             WHERE w.grp IN ('send', 'hold') AND u.deleted_at IS NULL " . (self::hasCatchup() ? " AND NOT w.catchup" : '') . "");
        $now = time();
        $today = (new DateTimeImmutable('now', new DateTimeZone($tz)))->format('Y-m-d');
        $b = fn ($v) => $v === true || $v === 't';
        $out = [];
        foreach (['send', 'hold'] as $g) $out[$g] = ['n' => 0, 'sent' => 0, 'opened' => 0, 'tapped' => 0, 'done' => 0, 'replied' => 0, 'day1Photo' => [0, 0], 'photo24h' => [0, 0],
                                                      'face' => [0, 0], 'reply' => [0, 0], 'backNext' => [0, 0], 'back7' => [0, 0]];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $g = $r['grp'];
            $o = &$out[$g];
            $o['n']++;
            foreach (['sent', 'opened', 'tapped', 'done', 'replied'] as $k) if ($b($r[$k])) $o[$k]++;
            $created = (int) $r['created_at'];
            $fp = $r['first_photo'] !== null ? strtotime((string) $r['first_photo']) : null;
            $fpDay = $fp !== null ? (new DateTimeImmutable('@' . $fp))->setTimezone(new DateTimeZone($tz))->format('Y-m-d') : null;
            if ($now - $created >= 86400) {
                $o['day1Photo'][1]++; if ($fpDay === $r['d0']) $o['day1Photo'][0]++;
                $o['photo24h'][1]++;  if ($fp !== null && $fp - $created <= 86400) $o['photo24h'][0]++;
                $o['face'][1]++;      if ($b($r['face'])) $o['face'][0]++;
                if ($g === 'send') { $o['reply'][1]++; if ($b($r['replied'])) $o['reply'][0]++; }
            }
            if ((string) $r['d0'] <= WelcomeDay::shift($today, -2)) { $o['backNext'][1]++; if ($b($r['d1'])) $o['backNext'][0]++; }
            if ((string) $r['d0'] <= WelcomeDay::shift($today, -8)) { $o['back7'][1]++; if ($b($r['d7'])) $o['back7'][0]++; }
            unset($o);
        }
        return $out;
    }

    /** The first real photo after the message: SQL for one welcome row w (2026-12-26). */
    private const PHOTO_AFTER = "(SELECT min(p.created_at) FROM daily_proofs p WHERE p.user_id = w.user_id AND p.created_at > w.sent_at
                                    AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false))";

    /**
     * Did they read it, and post after it? (owner, 2026-12-26) For the messages sent, new accounts and earlier ones
     * apart: sent, read (opened the chat), a photo after the message, a photo after reading it, button tapped, replied.
     */
    public static function readStats(): array
    {
        // The players who had never posted when it went out ('No photo yet'), new and earlier accounts apart; the ones
        // who had already posted on their own row (owner, 2026-12-26: the question is the first group).
        $grp = "CASE WHEN w.template IS DISTINCT FROM 'nophoto' THEN 'posted'" . (self::hasCatchup() ? " WHEN w.catchup THEN 'earlier'" : '') . " ELSE 'new' END";
        // The messages whose button was added later (scripts/welcome_backfill_buttons.php): their taps on their own rows.
        $bf = self::hasButtonCols();
        if ($bf) $grp = "($grp) || CASE WHEN w.button_backfilled_at IS NOT NULL THEN '_bf' ELSE '' END";
        $done = $bf ? 'w.done_at' : 'NULL::timestamptz';
        $st = Database::pdo()->query("
            SELECT g, count(*) AS sent, count(opened_at) AS read, count(photo) AS photo, count(*) FILTER (WHERE photo > opened_at) AS photo_after_read,
                   count(tapped_at) AS tapped, count(done_at) AS done, count(replied_at) AS replied
              FROM (SELECT $grp AS g, w.opened_at, w.tapped_at, $done AS done_at, w.replied_at, " . self::PHOTO_AFTER . " AS photo
                      FROM welcome_messages w JOIN users u ON u.id = w.user_id WHERE w.sent_at IS NOT NULL AND u.deleted_at IS NULL) x
             GROUP BY g");
        $out = [];
        foreach (['new', 'earlier', 'posted', 'new_bf', 'earlier_bf', 'posted_bf'] as $g) $out[$g] = ['sent' => 0, 'read' => 0, 'photo' => 0, 'photo_after_read' => 0, 'tapped' => 0, 'done' => 0, 'replied' => 0];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['g']] = array_map('intval', array_diff_key($r, ['g' => 0]));
        return $out;
    }

    /** The first real photo after each listed account's message: [user_id => unix time]. */
    public static function photosAfter(array $userIds): array
    {
        if ($userIds === []) return [];
        $st = Database::pdo()->prepare("SELECT w.user_id, extract(epoch FROM " . self::PHOTO_AFTER . ")::bigint AS at FROM welcome_messages w
                                         WHERE w.sent_at IS NOT NULL AND w.user_id = ANY(?::text[])");
        $st->execute(['{' . implode(',', array_map(fn ($v) => '"' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $v) . '"', $userIds)) . '}']);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($r['at'] !== null) $out[(string) $r['user_id']] = (int) $r['at'];
        return $out;
    }

    /** Per sign-up day: in the test, sent, opened, replied (First session). [day => [...]] */
    public static function byDay(string $from): array
    {
        $tz = 'Asia/Ho_Chi_Minh';
        $st = Database::pdo()->prepare("
            SELECT (to_timestamp(u.created_at) AT TIME ZONE '{$tz}')::date::text AS d,
                   count(*) FILTER (WHERE w.grp = 'send') AS send, count(*) FILTER (WHERE w.grp = 'hold') AS hold,
                   count(w.sent_at) AS sent, count(w.opened_at) AS opened, count(w.replied_at) AS replied
              FROM welcome_messages w JOIN users u ON u.id = w.user_id
             WHERE w.grp IN ('send', 'hold') AND u.created_at >= extract(epoch FROM ?::timestamptz) GROUP BY 1");
        $st->execute([$from . ' 00:00:00+07:00']);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['d']] = array_map('intval', array_diff_key($r, ['d' => 0]));
        return $out;
    }
}

/** Y-m-d arithmetic for Welcome (AdminSignups is an Admin class; Welcome runs in the API too). */
final class WelcomeDay
{
    public static function shift(string $day, int $days): string
    {
        return gmdate('Y-m-d', strtotime("{$day} 12:00:00 UTC") + 86400 * $days);
    }
}
