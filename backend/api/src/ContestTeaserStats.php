<?php

declare(strict_types=1);

/**
 * Admin › Launch Season › Teaser (2026-12-10, the owner): who guessed and who is "in" for a season's teaser.
 * Totals (guesses raw and counted per option, "I'm in", both) split by source (app, /join, web home: 2026-12-09), a daily
 * curve since the teaser went on, and the list of the people who are in (name or email, country, date, guess,
 * channel, campaign). Internal and test accounts (AnalyticsService::internalIds, and the guests and devices linked
 * to them) are kept out of every total and listed apart. Read-only; Admin only.
 *
 * Older rows (before 2026-12-10) have no country / platform / campaign: the platform is then inferred (an app
 * install id = the app, else the web; an account's "I'm in": its last platform seen), the country taken from the
 * account's sign-up, and the campaign from the account's sign-up when it had one.
 */
final class ContestTeaserStats
{
    /** Everything the Teaser tab shows, for one season. */
    public static function build(array $season): array
    {
        $sid = (int) $season['id'];
        $pdo = Database::pdo();
        [$internal, $guestOf, $installOf, $emailOf] = self::internalSets();

        // Guesses, each marked internal and counted (ContestTeaser::markCounted: internal out first, then a network
        // counts at most IP_CAP times). The public percentages count exactly these (ContestTeaser::counts).
        $st = $pdo->prepare("
            SELECT g.user_id, g.guest_id, g.install_id, g.option_key, g.created_at, g.updated_at, g.country, g.platform, g.surface, g.utm,
                   g.ip_hash, g.city, g.device, g.os, g.lang, g.referrer
            FROM contest_guesses g WHERE g.season_id = ?
        ");
        $st->execute([$sid]);
        $guesses = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $pdo->prepare("
            SELECT ci.user_id, ci.created_at, ci.email_ok, ci.email_unsubscribed_at, ci.country, ci.platform, ci.utm, ci.surface,
                   u.username, u.display_name, u.email, u.email_verified_at, u.deleted_at, u.home_country, u.last_seen_platform,
                   us.country AS signup_country, us.utm AS signup_utm
            FROM contest_interest ci
            JOIN users u ON u.id = ci.user_id
            LEFT JOIN user_signups us ON us.user_id = ci.user_id
            WHERE ci.season_id = ?
        ");
        $st->execute([$sid]);
        $accountsIn = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $pdo->prepare("SELECT guest_id, email, created_at, country, platform, utm, web_guest_id, surface, locale, city, device, os, referrer, ip_hash
                             FROM contest_interest_guest WHERE season_id = ?");
        $st->execute([$sid]);
        $guestsIn = $st->fetchAll(PDO::FETCH_ASSOC);

        $guessBy = ['u' => [], 'g' => []];
        foreach ($guesses as $g) {
            if ($g['user_id'] !== null) $guessBy['u'][(string) $g['user_id']] = $g;
            elseif ($g['guest_id'] !== null) $guessBy['g'][(string) $g['guest_id']] = $g;
        }
        $isInternalGuess = self::internalGuess($internal, $guestOf, $installOf);
        $guesses = ContestTeaser::markCounted($guesses, $isInternalGuess);

        // ── Totals ──────────────────────────────────────────────────────────────
        $segs = self::SOURCES;
        $zero = array_fill_keys($segs, 0);
        $t = self::guessTotals($guesses) + ['in' => $zero, 'both' => $zero, 'internalIn' => 0, 'accounts' => 0, 'guests' => 0];
        $content = [];   // utm_content → {guesses (counted), in}
        $byContent = static function (?string $json, string $what) use (&$content): void {
            $c = self::utmContent($json) ?? '';
            $content[$c] ??= ['guesses' => 0, 'in' => 0];
            $content[$c][$what]++;
        };
        foreach ($guesses as $g) if (!$g['internal'] && $g['counted']) $byContent($g['utm'], 'guesses');

        // ── The people who are in (one row each) ────────────────────────────────
        $people = [];
        foreach ($accountsIn as $r) {
            $uid = (string) $r['user_id'];
            $g = $guessBy['u'][$uid] ?? null;
            $emailOk = DailyProofRepository::bool($r['email_ok']) && $r['email_unsubscribed_at'] === null
                && $r['email'] !== null && $r['email_verified_at'] !== null && $r['deleted_at'] === null;
            $people[] = [
                'kind' => 'account', 'internal' => $internal[$uid] ?? null,
                'name' => trim(($r['display_name'] ?: '') . ($r['username'] ? ' (@' . $r['username'] . ')' : '')) ?: 'Account',
                'email' => $r['deleted_at'] === null ? $r['email'] : null,
                'country' => $r['country'] ?? $r['signup_country'] ?? $r['home_country'] ?? $g['country'] ?? null,
                'at' => (string) $r['created_at'],
                'guess' => $g['option_key'] ?? null,
                'channel' => $emailOk ? 'both' : 'push',
                'side' => self::source($r['surface'], $r['platform'] ?? $r['last_seen_platform'], false),
                'utm' => self::utm($r['utm']) ?? self::utm($r['signup_utm']),
                'utmJson' => $r['utm'],
                'utmContent' => self::utmContent($r['utm']) ?? self::utmContent($r['signup_utm']),
                // The account's address, confirmed by its sign-up link (users.email_verified_at).
                'emailConfirmed' => $r['email'] !== null && $r['deleted_at'] === null ? $r['email_verified_at'] !== null : null,
                'userId' => $uid,
            ];
        }
        foreach ($guestsIn as $r) {
            $web = $r['email'] !== null;
            $g = $web ? ($r['web_guest_id'] !== null ? ($guessBy['g'][(string) $r['web_guest_id']] ?? null) : null)
                      : ($guessBy['g'][(string) $r['guest_id']] ?? null);
            $int = !$web ? (isset($guestOf[(string) $r['guest_id']]) ? 'internal device' : null)
                : (isset($emailOf[mb_strtolower((string) $r['email'])]) ? 'internal address'
                  : ($r['web_guest_id'] !== null && isset($guestOf[(string) $r['web_guest_id']]) ? 'internal browser' : null));
            $people[] = [
                'kind' => $web ? 'web_email' : 'app_guest', 'internal' => $int,
                'name' => $web ? null : 'Guest device', 'email' => $web ? $r['email'] : null,
                'country' => $r['country'] ?? $g['country'] ?? null,
                'at' => (string) $r['created_at'],
                'guess' => $g['option_key'] ?? null,
                'channel' => $web ? 'email' : 'push',
                'side' => self::source($r['surface'], $r['platform'] ?? ($web ? 'web' : null), !$web),
                'utm' => self::utm($r['utm']),
                'utmJson' => $r['utm'],
                'utmContent' => self::utmContent($r['utm']),
                // A web address is never confirmed (no confirmation link); an app guest has none (push only).
                'emailConfirmed' => $web ? false : null,
                'userId' => null,
            ];
        }
        usort($people, static fn(array $a, array $b): int => strcmp($b['at'], $a['at']));
        foreach ($people as $p) {
            if ($p['internal'] !== null) { $t['internalIn']++; continue; }
            $t['in'][$p['side']]++;
            if ($p['guess'] !== null) $t['both'][$p['side']]++;
            $t[$p['kind'] === 'account' ? 'accounts' : 'guests']++;
            $byContent($p['utmJson'], 'in');
        }

        // ── The daily curve (new guesses, new "I'm in"), real people only, since the teaser went on ──
        $from = !empty($season['teaser_on_at']) ? substr((string) $season['teaser_on_at'], 0, 10) : null;
        $days = [];
        $blank = ['guesses' => array_fill_keys(self::SOURCES, 0), 'in' => array_fill_keys(self::SOURCES, 0)];
        $bump = static function (string $at, string $what, string $src) use (&$days, $blank): void {
            $d = substr($at, 0, 10);
            $days[$d] ??= $blank;
            $days[$d][$what][$src]++;
        };
        foreach ($guesses as $g) if (!$isInternalGuess($g)) $bump((string) $g['created_at'], 'guesses', self::source($g['surface'], $g['platform'], $g['install_id'] !== null));
        foreach ($people as $p) if ($p['internal'] === null) $bump($p['at'], 'in', $p['side']);
        if ($days) {
            $first = min(array_keys($days));
            $from = $from !== null && $from < $first ? $from : $first;
            $to = max(max(array_keys($days)), gmdate('Y-m-d'));
            // Stepped in UTC: strtotime() alone reads the server's zone, and east of UTC "+1 day" landed on the same UTC
            // date again, so this loop never ended (prod's Teaser tab hung on its first guess, 2026-12-09).
            for ($d = $from; $d <= $to; $d = gmdate('Y-m-d', strtotime($d . ' 12:00:00 UTC') + 86400)) $days[$d] ??= $blank;
            ksort($days);
        }

        // utm_content, most first; "" = none known, last.
        uksort($content, static fn($a, $b) => ($a === '') <=> ($b === '') ?: ($content[$b]['guesses'] + $content[$b]['in']) <=> ($content[$a]['guesses'] + $content[$a]['in']) ?: strcmp((string) $a, (string) $b));

        return ['totals' => $t, 'people' => $people, 'days' => $days, 'segments' => $segs, 'content' => $content,
                'guests' => self::guests($guesses, $guestsIn, $isInternalGuess, $guestOf, $emailOf)];
    }

    /**
     * The guests (no account) who guessed or tapped "I'm in" (2026-12-10, the owner), one row each: a web visitor's guess
     * and email joined by the browser's guest id, an app guest's by its guest id. Country (CF-IPCountry), approximate city
     * (CF-IPCity), platform, device and OS, language, first seen, source page, referring site, campaign, guess, I'm in, and
     * how many other guests share the network (the keyed IP hash; the address itself is never stored nor shown).
     * Internal ones apart (internal set). Newest first.
     */
    private static function guests(array $guesses, array $guestsIn, \Closure $isInternalGuess, array $guestOf, array $emailOf): array
    {
        $rows = [];
        $blank = ['email' => null, 'internal' => null, 'country' => null, 'city' => null, 'platform' => null, 'device' => null, 'os' => null,
                  'lang' => null, 'firstSeen' => null, 'source' => null, 'referrer' => null, 'utm' => null, 'utmContent' => null,
                  'guess' => null, 'in' => false, 'ipHash' => null];
        $fill = static function (array &$r, array $v): void {
            foreach ($v as $k => $x) if ($x !== null && $x !== '' && ($r[$k] ?? null) === null) $r[$k] = $x;
        };
        $first = static fn(?string $a, string $b): string => $a === null || $b < $a ? $b : $a;
        foreach ($guesses as $g) {
            if ($g['user_id'] !== null || $g['guest_id'] === null) continue;
            $k = 'g:' . $g['guest_id'];
            $rows[$k] ??= $blank;
            $app = $g['install_id'] !== null || in_array($g['platform'], ['ios', 'android'], true);
            $fill($rows[$k], ['internal' => $isInternalGuess($g) ? 'internal device or browser' : null, 'country' => $g['country'], 'city' => $g['city'],
                              'platform' => $app ? 'app' : 'web', 'device' => $g['device'], 'os' => $g['os'], 'lang' => $g['lang'],
                              'source' => self::source($g['surface'], $g['platform'], $g['install_id'] !== null), 'referrer' => $g['referrer'],
                              'utm' => self::utm($g['utm']), 'utmContent' => self::utmContent($g['utm']), 'guess' => $g['option_key'], 'ipHash' => $g['ip_hash']]);
            $rows[$k]['firstSeen'] = $first($rows[$k]['firstSeen'], (string) $g['created_at']);
        }
        foreach ($guestsIn as $r) {
            $web = $r['email'] !== null;
            $k = $web ? ($r['web_guest_id'] !== null ? 'g:' . $r['web_guest_id'] : 'e:' . mb_strtolower((string) $r['email'])) : 'g:' . $r['guest_id'];
            $rows[$k] ??= $blank;
            $int = !$web ? (isset($guestOf[(string) $r['guest_id']]) ? 'internal device' : null)
                : (isset($emailOf[mb_strtolower((string) $r['email'])]) ? 'internal address' : ($r['web_guest_id'] !== null && isset($guestOf[(string) $r['web_guest_id']]) ? 'internal browser' : null));
            // The "I'm in" row's own details win over the guess's for the email and the language.
            if ($web) $rows[$k]['email'] = (string) $r['email'];
            $rows[$k]['in'] = true;
            $fill($rows[$k], ['internal' => $int, 'country' => $r['country'], 'city' => $r['city'], 'platform' => $web ? 'web' : 'app',
                              'device' => $r['device'], 'os' => $r['os'], 'lang' => $r['locale'],
                              'source' => self::source($r['surface'], $r['platform'] ?? ($web ? 'web' : null), !$web), 'referrer' => $r['referrer'],
                              'utm' => self::utm($r['utm']), 'utmContent' => self::utmContent($r['utm']), 'ipHash' => $r['ip_hash']]);
            $rows[$k]['firstSeen'] = $first($rows[$k]['firstSeen'], (string) $r['created_at']);
        }
        // Same network: the other guests whose guess or "I'm in" came from the same keyed IP hash.
        $net = [];
        foreach ($rows as $r) if ($r['ipHash'] !== null) $net[$r['ipHash']] = ($net[$r['ipHash']] ?? 0) + 1;
        foreach ($rows as &$r) {
            $r['sameNetwork'] = $r['ipHash'] !== null ? $net[$r['ipHash']] - 1 : 0;
            unset($r['ipHash']);
        }
        unset($r);
        $rows = array_values($rows);
        usort($rows, static fn(array $a, array $b): int => strcmp((string) $b['firstSeen'], (string) $a['firstSeen']));
        return $rows;
    }

    /**
     * Admin's guess totals from rows marked by ContestTeaser::markCounted: raw and counted per option and source, and
     * the internal guesses apart. Pure; the public results are ContestTeaser::tally of the same rows (one test keeps
     * them equal).
     */
    public static function guessTotals(array $marked): array
    {
        $zero = array_fill_keys(self::SOURCES, 0);
        $t = ['raw' => array_fill_keys(ContestTeaser::OPTION_KEYS, $zero), 'counted' => array_fill_keys(ContestTeaser::OPTION_KEYS, $zero), 'internalGuesses' => 0];
        foreach ($marked as $g) {
            if ($g['internal']) { $t['internalGuesses']++; continue; }
            $k = (string) $g['option_key'];
            if (!isset($t['raw'][$k])) continue;
            $seg = self::source($g['surface'] ?? null, $g['platform'] ?? null, ($g['install_id'] ?? null) !== null);
            $t['raw'][$k][$seg]++;
            if ($g['counted']) $t['counted'][$k][$seg]++;
        }
        return $t;
    }

    /**
     * Who is internal (AnalyticsService::internalIds: admins, review, fake, demo, testers, ANALYTICS_INTERNAL_USERNAMES)
     * and the guests, app installs and addresses tied to them: [internal ids, guest ids, install ids, emails] as sets.
     */
    public static function internalSets(): array
    {
        $internal = AnalyticsService::internalIds();
        $ids = array_keys($internal);
        $guestOf = $installOf = $emailOf = [];
        if ($ids) {
            $pdo = Database::pdo();
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT guest_id FROM user_guest_links WHERE user_id IN ($ph)");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $g) $guestOf[(string) $g] = true;
            // The account's own guest id (stamped at sign-up), the same person.
            $st = $pdo->prepare("SELECT guest_id FROM users WHERE guest_id IS NOT NULL AND id IN ($ph)");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $g) $guestOf[(string) $g] = true;
            $st = $pdo->prepare("SELECT install_id FROM user_devices WHERE install_id IS NOT NULL AND user_id IN ($ph)");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $i) $installOf[(string) $i] = true;
            // Their addresses: a web "I'm in" typed with one of them is internal too.
            $st = $pdo->prepare("SELECT lower(email) FROM users WHERE email IS NOT NULL AND id IN ($ph)");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $e) $emailOf[(string) $e] = true;
        }
        return [$internal, $guestOf, $installOf, $emailOf];
    }

    /** A guess row (user_id, guest_id, install_id) → internal? Pure, from internalSets(). */
    public static function internalGuess(array $internal, array $guestOf, array $installOf): \Closure
    {
        return static fn(array $g): bool => $g['user_id'] !== null ? isset($internal[(string) $g['user_id']])
            : (isset($guestOf[(string) $g['guest_id']]) || ($g['install_id'] !== null && isset($installOf[(string) $g['install_id']])));
    }

    /** Where a guess or "I'm in" happened: app | join (/join, or the web visit a /join button opened) | web (hilads.live). */
    public const SOURCES = ['app', 'join', 'web'];

    /** The recorded source (from 2026-12-09), else inferred from the platform (an app install id = the app; older web rows = web). */
    private static function source(?string $surface, ?string $platform, bool $hasInstall): string
    {
        if (in_array($surface, self::SOURCES, true)) return $surface;
        if ($platform === 'ios' || $platform === 'android') return 'app';
        if ($platform === 'web') return 'web';
        return $hasInstall ? 'app' : 'web';
    }

    /** A campaign's utm_content, or null. */
    private static function utmContent(?string $json): ?string
    {
        $u = $json ? json_decode($json, true) : null;
        $c = is_array($u) ? ($u['utm_content'] ?? null) : null;
        return is_string($c) && $c !== '' ? $c : null;
    }

    /** A campaign as "source / medium / campaign / content", or null. */
    private static function utm(?string $json): ?string
    {
        if ($json === null || $json === '') return null;
        $u = json_decode($json, true);
        if (!is_array($u)) return null;
        $parts = array_values(array_filter([$u['utm_source'] ?? null, $u['utm_medium'] ?? null, $u['utm_campaign'] ?? null, $u['utm_content'] ?? null],
            static fn($v) => is_string($v) && $v !== ''));
        return $parts ? implode(' / ', $parts) : null;
    }
}
