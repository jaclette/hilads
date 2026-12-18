<?php

declare(strict_types=1);

/**
 * The guessing teaser (2026-12-09, the owner's slice 1): before the reveal, the season (even a draft for everything
 * else) shows one question with three options ("One Hilads player wins a 7-day trip. Where to?"). Anyone guesses,
 * sees how everyone guessed, and taps "I'm in" (ContestNotify, the pre-registration).
 *
 * NO LEAKS: the right answer (teaser_answer) never leaves the server before the reveal: not in a payload, not in a
 * banner, not in a result. The reveal = Admin ticked "answer confirmed" AND teaser_reveal_at has come; past the time
 * without the confirmation, the apps say "Answer coming soon" and nothing is revealed. While the teaser runs, the season
 * payload is built from an allowlist (Contest::teaserSeasonPayload): no prize, photo, itinerary, founder, souvenir or
 * destination.
 *
 * One guess per account; a guest (no account) per public guest id (GuestIdentity, the key it can't forge) and per app
 * install; changeable until the reveal. The percentages count each network (IP hash) at most IP_CAP times and show from
 * MIN_FOR_PCT guesses (1 since 2026-12-10, the owner: from the first guess, the team's guesses included). Guessing wins nothing (no points).
 */
final class ContestTeaser
{
    public const OPTION_KEYS = ['a', 'b', 'c'];
    public const IP_CAP = 5;
    public const MIN_FOR_PCT = 10;  // 20 → 1 → 10 → 1 on 2026-12-10; 10 since 2026-12-12 (the owner: empty bars until 10 counted guesses)
    public const MANY = 50;   // from this many guesses the count is said; below, "You're among the first to guess"

    /** The teaser runs: switched on and not revealed yet. */
    public static function active(array $s, ?int $now = null): bool
    {
        return !empty($s['teaser_on']) && !self::revealed($s, $now) && self::valid($s['teaser'] ?? null);
    }

    /** Revealed: the answer was confirmed in Admin and the reveal time has come. */
    public static function revealed(array $s, ?int $now = null): bool
    {
        return !empty($s['teaser_answer_confirmed_at']) && !empty($s['teaser_reveal_at'])
            && ($now ?? time()) >= strtotime((string) $s['teaser_reveal_at']);
    }

    /** Past the reveal time, not confirmed: "Answer coming soon", no countdown. */
    public static function comingSoon(array $s, ?int $now = null): bool
    {
        return self::active($s, $now) && (empty($s['teaser_reveal_at']) || ($now ?? time()) >= strtotime((string) $s['teaser_reveal_at']));
    }

    /** The texts are complete: a headline and a question in English, three options with an emoji and an English label. */
    public static function valid(mixed $t): bool
    {
        if (!is_array($t) || !is_array($t['options'] ?? null) || count($t['options']) !== 3) return false;
        if (trim((string) ($t['headline']['en'] ?? '')) === '' || trim((string) ($t['question']['en'] ?? '')) === '') return false;
        foreach ($t['options'] as $i => $o) {
            if (!is_array($o) || ($o['key'] ?? null) !== self::OPTION_KEYS[$i] || trim((string) ($o['label']['en'] ?? '')) === '') return false;
        }
        return true;
    }

    /** Admin's JSON (all languages) → the stored teaser, or an InvalidArgumentException naming what's wrong. */
    public static function parse(string $json): array
    {
        $t = json_decode($json, true);
        if (!is_array($t)) throw new InvalidArgumentException('Teaser texts: not valid JSON.');
        $txt = static function (mixed $v, string $what): array {
            if (!is_array($v) || trim((string) ($v['en'] ?? '')) === '') throw new InvalidArgumentException("Teaser texts: {$what} needs at least \"en\".");
            $out = [];
            foreach ($v as $l => $s) if (in_array($l, Contest::LOCALES, true) && is_string($s) && trim($s) !== '') $out[$l] = mb_substr(trim($s), 0, 200);
            return $out;
        };
        $opts = $t['options'] ?? null;
        if (!is_array($opts) || count($opts) !== 3) throw new InvalidArgumentException('Teaser texts: exactly three options.');
        $options = [];
        foreach (array_values($opts) as $i => $o) {
            $options[] = ['key' => self::OPTION_KEYS[$i], 'emoji' => mb_substr(trim((string) ($o['emoji'] ?? '')), 0, 16),
                          'label' => $txt($o['label'] ?? null, 'option ' . ($i + 1))];
        }
        return ['headline' => $txt($t['headline'] ?? null, 'the headline'), 'question' => $txt($t['question'] ?? null, 'the question'), 'options' => $options];
    }

    // ── The reveal (2026-12-10, slice 2) ──────────────────────────────────────

    /** The reveal shows for 7 days after the reveal time (then the season's usual screens). */
    public const REVEAL_DAYS = 7;

    /** The answer is out and still shown: the teaser was on, the answer confirmed, the time come, within REVEAL_DAYS. */
    public static function revealWindow(array $s, ?int $now = null): bool
    {
        $now ??= time();
        return !empty($s['teaser_on']) && self::revealed($s, $now) && self::valid($s['teaser'] ?? null)
            && $now < strtotime((string) $s['teaser_reveal_at']) + self::REVEAL_DAYS * 86400;
    }

    /** The answer as an option {key, emoji, label} in a locale (only ever called once revealed). */
    public static function answer(array $s, string $locale): ?array
    {
        foreach (self::options($s, $locale) as $o) if ($o['key'] === ($s['teaser_answer'] ?? null)) return $o;
        return null;
    }

    /** GET /contest's reveal block: the answer, my guess and whether it was right, the final results. */
    public static function revealPayload(array $s, string $locale, ?string $myGuess): array
    {
        $c = self::counts((int) $s['id']);
        $answer = self::answer($s, $locale);
        return [
            'answer'   => $answer,
            'options'  => self::options($s, $locale),
            'myGuess'  => $myGuess,
            'right'    => $myGuess === null || $answer === null ? null : $myGuess === $answer['key'],
            'results'  => ['total' => $c['total'], 'many' => $c['total'] >= self::MANY, 'pct' => self::percentages($c['counts'])],
            'revealAt' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $s['teaser_reveal_at'])),
        ];
    }

    /** The Today banner while the reveal shows (pure): "It's Vietnam 🇻🇳", my result or the start, "See the trip". */
    public static function revealBanner(string $answerText, ?bool $right, string $startText): array
    {
        return ['state' => 'revealed', 'title' => 'itsAnswer', 'sub' => $right === true ? 'youGuessedIt' : 'startsOn',
                'params' => ['answer' => $answerText, 'date' => $startText], 'progress' => null, 'action' => 'seeTrip',
                'countdown' => null, 'tone' => 'prize'];
    }

    /** "Guessed it" (the Passport line, like Early player): the season whose revealed answer was my guess, else null. */
    public static function guessedIt(string $userId): ?array
    {
        $st = Database::pdo()->prepare("SELECT s.name FROM contest_guesses g JOIN contest_seasons s ON s.id = g.season_id
            WHERE g.user_id = ? AND s.teaser_on AND s.teaser_answer IS NOT NULL AND g.option_key = s.teaser_answer
              AND s.teaser_answer_confirmed_at IS NOT NULL AND s.teaser_reveal_at <= now() AND NOT s.is_test
            ORDER BY s.teaser_reveal_at DESC LIMIT 1");
        $st->execute([$userId]);
        $name = $st->fetchColumn();
        return $name === false ? null : ['season' => (string) $name];
    }

    // ── Clues (2026-12-10) ─────────────────────────────────────────────────────

    /** Admin's clues JSON → [{date, text: {en, …}}] sorted by date, or an InvalidArgumentException. Empty = no clues. */
    public static function parseClues(string $json): array
    {
        if (trim($json) === '') return [];
        $c = json_decode($json, true);
        if (!is_array($c) || !array_is_list($c)) throw new InvalidArgumentException('Clues: a JSON list, e.g. [{"date": "2026-12-15", "text": {"en": "…"}}].');
        $out = [];
        foreach ($c as $i => $x) {
            $d = (string) ($x['date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
                throw new InvalidArgumentException('Clue ' . ($i + 1) . ': a date YYYY-MM-DD.');
            }
            $t = $x['text'] ?? null;
            if (!is_array($t) || trim((string) ($t['en'] ?? '')) === '') throw new InvalidArgumentException('Clue ' . ($i + 1) . ': its text needs at least "en".');
            $text = [];
            foreach ($t as $l => $v) if (in_array($l, Contest::LOCALES, true) && is_string($v) && trim($v) !== '') $text[$l] = mb_substr(trim($v), 0, 200);
            $out[] = ['date' => $d, 'text' => $text];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($a['date'], $b['date']));
        $dates = array_column($out, 'date');
        if (count($dates) !== count(array_unique($dates))) throw new InvalidArgumentException('Clues: one clue per date.');
        return $out;
    }

    /**
     * The clues out (date ≤ the challenge day: they appear at the daily drop), numbered, in a locale; the next clue's
     * date only (never its text); newClue = one came out today. {clues: [{n, date, text}], nextClue, newClue}.
     */
    public static function cluesPayload(array $s, string $locale, ?string $today = null): array
    {
        $today ??= DailyClock::currentDate();
        $out = []; $next = null;
        foreach (array_values($s['teaser_clues'] ?? []) as $i => $c) {
            if ($c['date'] <= $today) $out[] = ['n' => $i + 1, 'date' => $c['date'], 'text' => self::tr($c['text'], $locale)];
            elseif ($next === null) $next = $c['date'];
        }
        return ['clues' => $out, 'nextClue' => $next, 'newClue' => $out !== [] && end($out)['date'] === $today];
    }

    /**
     * The clues are app-only (owner, 2026-12-12): anything but the app (the web, /join, a crawler) gets each clue's
     * number and date, never its text. The app sends X-Platform ios/android.
     */
    public static function cluesFor(array $payload, ?string $platform = null): array
    {
        $platform ??= class_exists('Request') ? Request::platform() : 'unknown';
        if (in_array($platform, ['ios', 'android'], true)) return $payload;
        $payload['clues'] = array_map(static fn(array $c): array => ['n' => $c['n'], 'date' => $c['date']], $payload['clues']);
        return $payload;
    }

    /** A text in a locale, else English. */
    /** A text without its "*word*" marks. */
    public static function plain(string $v): string
    {
        return trim((string) preg_replace('/\s{2,}/u', ' ', str_replace('*', '', $v)));
    }

    private static function tr(array $v, string $l): string
    {
        return (string) ($v[$l] ?? $v['en'] ?? '');
    }

    /** The options in a locale: [{key, emoji, label}], never which one is right. */
    public static function options(array $s, string $locale): array
    {
        return array_map(static fn(array $o): array => ['key' => $o['key'], 'emoji' => $o['emoji'], 'label' => self::tr($o['label'], $locale)],
                         $s['teaser']['options'] ?? []);
    }

    /** "🇯🇵 Japan" for an option key. */
    public static function optionText(array $s, string $key, string $locale): ?string
    {
        foreach (self::options($s, $locale) as $o) if ($o['key'] === $key) return trim($o['emoji'] . ' ' . $o['label']);
        return null;
    }

    // ── Guesses ────────────────────────────────────────────────────────────────

    /** My guess (an option key), by account or, for a guest, by public guest id or this app install. */
    public static function myGuess(int $seasonId, ?string $userId, ?string $guestId, ?string $installId): ?string
    {
        $pdo = Database::pdo();
        if ($userId !== null) {
            $st = $pdo->prepare("SELECT option_key FROM contest_guesses WHERE season_id = ? AND user_id = ?");
            $st->execute([$seasonId, $userId]);
            $k = $st->fetchColumn();
            return is_string($k) ? $k : self::claimGuestGuess($seasonId, $userId, $installId);
        } elseif ($guestId !== null || $installId !== null) {
            $st = $pdo->prepare("SELECT option_key FROM contest_guesses WHERE season_id = ? AND user_id IS NULL
                                 AND (guest_id = ? OR (install_id IS NOT NULL AND install_id = ?)) ORDER BY updated_at DESC LIMIT 1");
            $st->execute([$seasonId, $guestId ?? '', $installId ?? '']);
        } else {
            return null;
        }
        $k = $st->fetchColumn();
        return is_string($k) ? $k : null;
    }

    /** The origin columns a guess keeps (contest_guesses), in this order. */
    private const ORIGIN = ['country', 'platform', 'surface', 'utm', 'city', 'device', 'os', 'lang', 'referrer'];

    /**
     * An account with no guess takes over its guest guess (2026-12-10, the owner): the guess made before signing up or
     * signing in, on the web or in the app: the guest the account was created from (users.guest_id), this request's guest,
     * or this app install's. The row becomes the account's (one guess, counted once, never asked again). Null when none.
     */
    public static function claimGuestGuess(int $seasonId, string $userId, ?string $installId): ?string
    {
        $pdo = Database::pdo();
        $current = class_exists('GuestIdentity') ? GuestIdentity::current() : null;
        $st = $pdo->prepare("SELECT g.id, g.option_key FROM contest_guesses g
                             WHERE g.season_id = ? AND g.user_id IS NULL
                               AND (g.guest_id = (SELECT guest_id FROM users WHERE id = ?) OR g.guest_id = ? OR (g.install_id IS NOT NULL AND g.install_id = ?))
                             ORDER BY g.updated_at DESC LIMIT 1");
        $st->execute([$seasonId, $userId, $current ?? '', $installId ?? '']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        try {
            $pdo->prepare("UPDATE contest_guesses SET user_id = ? WHERE id = ? AND user_id IS NULL")->execute([$userId, $row['id']]);
        } catch (PDOException $e) {
            // The account guessed meanwhile (a second request): its own guess stands.
            if ($e->getCode() !== '23505') throw $e;
            $st = $pdo->prepare("SELECT option_key FROM contest_guesses WHERE season_id = ? AND user_id = ?");
            $st->execute([$seasonId, $userId]);
            $k = $st->fetchColumn();
            return is_string($k) ? $k : null;
        }
        Cache::forget(self::resultsKey($seasonId));
        self::fillUtm($seasonId, $userId);
        // The early guess bonus (2026-12-14): the guess is now an account's.
        if (class_exists('ContestBonus') && ($season = Contest::season($seasonId)) !== null) ContestBonus::grant($season, $userId);
        return (string) $row['option_key'];
    }

    /**
     * Guess (or change the guess) while the teaser runs. One per account; a guest: one per public guest id and per app
     * install (a second guest id on the same install changes that install's guess). Returns 'new' | 'changed' | 'same'.
     */
    public static function guess(array $s, ?string $userId, ?string $guestId, ?string $installId, ?string $ipHash, string $option,
                                 array $origin = []): string
    {
        // Where it was made (ContestNotify::origin: country, platform, surface, utm, city, device, os, referrer; + lang),
        // kept from the guess's first time.
        $o = array_map(static fn($k) => isset($origin[$k]) && is_string($origin[$k]) ? $origin[$k] : null, array_combine(self::ORIGIN, self::ORIGIN));
        if (!self::active($s)) throw new InvalidArgumentException('closed');
        if (!in_array($option, self::OPTION_KEYS, true)) throw new InvalidArgumentException('invalid_option');
        if ($userId === null && $guestId === null) throw new InvalidArgumentException('no_identity');
        $pdo = Database::pdo();
        $before = self::myGuess((int) $s['id'], $userId, $guestId, $installId);
        if ($before === $option) return 'same';
        if ($userId !== null) {
            // country / platform (Admin's stats, 2026-12-10): where the guess was made, kept from its first time.
            $keep = implode(', ', array_map(static fn($c) => "{$c} = coalesce(contest_guesses.{$c}, EXCLUDED.{$c})", self::ORIGIN));
            $pdo->prepare("INSERT INTO contest_guesses (season_id, user_id, install_id, ip_hash, option_key, " . implode(', ', self::ORIGIN) . ")
                           VALUES (?, ?, ?, ?, ?" . str_repeat(', ?', count(self::ORIGIN)) . ")
                           ON CONFLICT (season_id, user_id) WHERE user_id IS NOT NULL
                           DO UPDATE SET option_key = EXCLUDED.option_key, updated_at = now(), {$keep}")
                ->execute([$s['id'], $userId, $installId, $ipHash, $option, ...array_values($o)]);
            self::fillUtm((int) $s['id'], $userId);
            // The early guess bonus (2026-12-14): an account with a guess.
            if ($before === null && class_exists('ContestBonus')) ContestBonus::grant($s, $userId);
        } else {
            // The install's earlier guest guess first (one per install), then this guest id's.
            $up = $pdo->prepare("UPDATE contest_guesses SET option_key = ?, updated_at = now() WHERE season_id = ? AND user_id IS NULL
                                 AND (guest_id = ? OR (install_id IS NOT NULL AND install_id = ?))");
            $up->execute([$option, $s['id'], $guestId, $installId ?? '']);
            if ($up->rowCount() === 0) {
                $pdo->prepare("INSERT INTO contest_guesses (season_id, guest_id, install_id, ip_hash, option_key, " . implode(', ', self::ORIGIN) . ")
                               VALUES (?, ?, ?, ?, ?" . str_repeat(', ?', count(self::ORIGIN)) . ")
                               ON CONFLICT (season_id, guest_id) WHERE user_id IS NULL DO UPDATE SET option_key = EXCLUDED.option_key, updated_at = now()")
                    ->execute([$s['id'], $guestId, $installId, $ipHash, $option, ...array_values($o)]);
            }
        }
        Cache::forget(self::resultsKey((int) $s['id']));
        return $before === null ? 'new' : 'changed';
    }

    /**
     * An account's guess with no campaign takes its account's ad set (2026-12-18, owner): an app guess sends none (it is made
     * before the Play referrer is read), the sign-up keeps the referrer. Never overwrites a guess's own utm. Never throws.
     */
    public static function fillUtm(int $seasonId, string $userId): void
    {
        try {
            if (!class_exists('UserSignups') || ($ad = UserSignups::adUtm($userId)) === null) return;
            Database::pdo()->prepare("UPDATE contest_guesses SET utm = ?::jsonb WHERE season_id = ? AND user_id = ? AND utm IS NULL")
                ->execute([json_encode($ad, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $seasonId, $userId]);
        } catch (\Throwable $e) {
            error_log('[contest-teaser] utm: ' . $e->getMessage());
        }
    }

    private static function resultsKey(int $seasonId): string
    {
        return "contest_teaser_results_v1_{$seasonId}";
    }

    /**
     * How everyone guessed, as the players see it: {total, raw, counts: {a, b, c}}. Internal guesses never count (since
     * 2026-12-12, the owner: the public numbers are the counted totals; they were included from 2026-12-10), the same
     * rule as Admin's totals (ContestTeaserStats::internalGuess); a network (IP hash) counts at most IP_CAP times. Admin › Teaser shows these numbers ("What players see") beside its real-people totals. Cached 30 s,
     * forgotten on a guess.
     */
    public static function counts(int $seasonId): array
    {
        return Cache::remember(self::resultsKey($seasonId), 30, static function () use ($seasonId): array {
            $st = Database::pdo()->prepare("SELECT user_id, guest_id, install_id, ip_hash, option_key, updated_at FROM contest_guesses WHERE season_id = ?");
            $st->execute([$seasonId]);
            [$internal, $guestOf, $installOf] = ContestTeaserStats::internalSets();
            return self::tally(self::markCounted($st->fetchAll(PDO::FETCH_ASSOC), ContestTeaserStats::internalGuess($internal, $guestOf, $installOf)));
        }) ?? ['total' => 0, 'raw' => 0, 'counts' => array_fill_keys(self::OPTION_KEYS, 0)];
    }

    /**
     * Each guess row + internal (bool) + counted (bool): internal rows never count, and of the others a network counts
     * its IP_CAP latest guesses (updated_at); no network known = counted. Pure: Admin's totals and the public results.
     */
    public static function markCounted(array $rows, \Closure $isInternal): array
    {
        $byNet = [];
        foreach ($rows as $i => $r) {
            $rows[$i]['internal'] = $isInternal($r);
            $rows[$i]['counted'] = !$rows[$i]['internal'] && $r['ip_hash'] === null;
            if (!$rows[$i]['internal'] && $r['ip_hash'] !== null) $byNet[(string) $r['ip_hash']][] = $i;
        }
        foreach ($byNet as $idx) {
            usort($idx, static fn($a, $b) => strcmp((string) $rows[$b]['updated_at'], (string) $rows[$a]['updated_at']));
            foreach (array_slice($idx, 0, self::IP_CAP) as $i) $rows[$i]['counted'] = true;
        }
        return $rows;
    }

    /** {total, raw, counts} of rows from markCounted(): raw = the real (not internal) guesses. Pure. */
    public static function tally(array $rows): array
    {
        $counts = array_fill_keys(self::OPTION_KEYS, 0);
        $raw = 0;
        foreach ($rows as $r) {
            if ($r['internal'] || !isset($counts[$r['option_key']])) continue;
            $raw++;
            if ($r['counted']) $counts[$r['option_key']]++;
        }
        return ['total' => array_sum($counts), 'raw' => $raw, 'counts' => $counts];
    }

    /** Whole percentages that add up to 100 (largest remainders), or null under MIN_FOR_PCT guesses (pure). */
    public static function percentages(array $counts): ?array
    {
        $total = array_sum($counts);
        if ($total < self::MIN_FOR_PCT) return null;
        $floor = []; $rest = [];
        foreach ($counts as $k => $n) { $x = $n * 100 / $total; $floor[$k] = (int) floor($x); $rest[$k] = $x - floor($x); }
        arsort($rest);
        $left = 100 - array_sum($floor);
        foreach (array_keys($rest) as $k) { if ($left-- <= 0) break; $floor[$k]++; }
        return $floor;
    }

    // ── What the apps get ──────────────────────────────────────────────────────

    /**
     * The teaser block of GET /contest: {headline, question, options, revealAt, comingSoon, myGuess, results}. results
     * only once I guessed: {total, many, pct: {a, b, c} | null}. Never the answer.
     */
    public static function payload(array $s, string $locale, ?string $myGuess): array
    {
        $l = DailyI18n::normalize($locale);
        $results = null;
        if ($myGuess !== null) {
            $c = self::counts((int) $s['id']);
            // unlockAt / left (2026-12-10, the owner): below the threshold the apps draw three empty bars and
            // "Results unlock at N guesses · M to go" (the guesses players see, the network cap applied).
            $results = ['total' => $c['total'], 'many' => $c['total'] >= self::MANY, 'pct' => self::percentages($c['counts']),
                        'unlockAt' => self::MIN_FOR_PCT, 'left' => max(0, self::MIN_FOR_PCT - $c['total'])];
        }
        return [
            // The headline's key word marked "*word*" in Admin's texts (2026-12-10, owner): the new cards draw it under a
            // yellow marker (headlineMarked); everything else (old apps, share text, push, page titles) gets it plain.
            'headline' => self::plain(self::tr($s['teaser']['headline'], $l)),
            'headlineMarked' => self::tr($s['teaser']['headline'], $l),
            'question' => self::plain(self::tr($s['teaser']['question'], $l)),
            'options'  => self::options($s, $l),
            'revealAt' => !empty($s['teaser_reveal_at']) ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $s['teaser_reveal_at'])) : null,
            'comingSoon' => self::comingSoon($s),
            'myGuess'  => $myGuess,
            'results'  => $results,
        ];
    }

    /**
     * The Today banner while the teaser runs (pure; ContestTeaserTest), the same shape as Contest::bannerState:
     * not guessed → Guess; guessed → I'm in; in → Invite a friend. "Answer in {{time}}" (to the reveal) or "Answer
     * coming soon"; progress: the time from the teaser's start to the reveal.
     */
    public static function bannerState(string $headline, ?string $guessText, bool $in, bool $comingSoon, ?string $from, bool $newClue = false, ?string $marked = null): array
    {
        // A clue out today: "New clue today" (2026-12-10), else the time to the answer.
        $sub = $comingSoon ? 'answerSoon' : ($newClue ? 'newClue' : 'answerIn');
        $countdown = $comingSoon ? null : 'reveal';
        $progress = $comingSoon || $from === null ? null : ['kind' => 'time', 'to' => 'reveal', 'from' => $from];
        $b = static fn(string $state, string $title, array $params, string $action): array
            => ['state' => $state, 'title' => $title, 'sub' => $sub, 'params' => $params, 'progress' => $progress,
                'action' => $action, 'countdown' => $countdown, 'tone' => 'teaser'];
        // text: plain (old apps); marked: with its "*word*" marks, for the cards that draw them.
        if ($guessText === null) return $b('teaserGuess', 'text', ['text' => self::plain($headline), 'marked' => $marked ?? $headline], 'guess');
        if (!$in) return $b('teaserGuessed', 'yourGuess', ['guess' => $guessText], 'notify');
        return $b('teaserIn', 'youreIn', [], 'invite');
    }
}
