<?php

declare(strict_types=1);

/**
 * Admin › Launch Season › Teaser (2026-12-10, the owner): who guessed and who is "in" for a season's teaser.
 * Totals (guesses raw and counted per option, "I'm in", both) split by accounts / guests and app / web, a daily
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
        $internal = AnalyticsService::internalIds();
        $internalIds = array_keys($internal);

        // Guests and app installs tied to an internal account (they're the same people on another identity).
        $guestOf = [];
        $installOf = [];
        if ($internalIds) {
            $ph = implode(',', array_fill(0, count($internalIds), '?'));
            $st = $pdo->prepare("SELECT guest_id FROM user_guest_links WHERE user_id IN ($ph)");
            $st->execute($internalIds);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $g) $guestOf[(string) $g] = true;
            $st = $pdo->prepare("SELECT install_id FROM user_devices WHERE install_id IS NOT NULL AND user_id IN ($ph)");
            $st->execute($internalIds);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $i) $installOf[(string) $i] = true;
        }

        // Guesses, each with its rank inside its network (the public results count a network at most IP_CAP times).
        $st = $pdo->prepare("
            SELECT g.user_id, g.guest_id, g.install_id, g.option_key, g.created_at, g.country, g.platform,
                   CASE WHEN g.ip_hash IS NULL THEN 1 ELSE row_number() OVER (PARTITION BY g.ip_hash ORDER BY g.updated_at DESC) END AS rn
            FROM contest_guesses g WHERE g.season_id = ?
        ");
        $st->execute([$sid]);
        $guesses = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $pdo->prepare("
            SELECT ci.user_id, ci.created_at, ci.email_ok, ci.email_unsubscribed_at, ci.country, ci.platform, ci.utm,
                   u.username, u.display_name, u.email, u.email_verified_at, u.deleted_at, u.home_country, u.last_seen_platform,
                   us.country AS signup_country, us.utm AS signup_utm
            FROM contest_interest ci
            JOIN users u ON u.id = ci.user_id
            LEFT JOIN user_signups us ON us.user_id = ci.user_id
            WHERE ci.season_id = ?
        ");
        $st->execute([$sid]);
        $accountsIn = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $pdo->prepare("SELECT guest_id, email, created_at, country, platform, utm, web_guest_id FROM contest_interest_guest WHERE season_id = ?");
        $st->execute([$sid]);
        $guestsIn = $st->fetchAll(PDO::FETCH_ASSOC);

        $guessBy = ['u' => [], 'g' => []];
        foreach ($guesses as $g) {
            if ($g['user_id'] !== null) $guessBy['u'][(string) $g['user_id']] = $g;
            elseif ($g['guest_id'] !== null) $guessBy['g'][(string) $g['guest_id']] = $g;
        }
        $isInternalGuess = static fn(array $g): bool => $g['user_id'] !== null ? isset($internal[(string) $g['user_id']])
            : (isset($guestOf[(string) $g['guest_id']]) || ($g['install_id'] !== null && isset($installOf[(string) $g['install_id']])));

        // ── Totals ──────────────────────────────────────────────────────────────
        $segs = ['account_app', 'account_web', 'guest_app', 'guest_web'];
        $zero = array_fill_keys($segs, 0);
        $t = ['raw' => array_fill_keys(ContestTeaser::OPTION_KEYS, $zero), 'counted' => array_fill_keys(ContestTeaser::OPTION_KEYS, $zero),
              'in' => $zero, 'both' => $zero, 'internalGuesses' => 0, 'internalIn' => 0];
        foreach ($guesses as $g) {
            if ($isInternalGuess($g)) { $t['internalGuesses']++; continue; }
            $seg = ($g['user_id'] !== null ? 'account_' : 'guest_') . self::side($g['platform'], $g['install_id'] !== null);
            $k = (string) $g['option_key'];
            if (!isset($t['raw'][$k])) continue;
            $t['raw'][$k][$seg]++;
            if ((int) $g['rn'] <= ContestTeaser::IP_CAP) $t['counted'][$k][$seg]++;
        }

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
                'side' => self::side($r['platform'] ?? $r['last_seen_platform'], false),
                'utm' => self::utm($r['utm']) ?? self::utm($r['signup_utm']),
                'userId' => $uid,
            ];
        }
        foreach ($guestsIn as $r) {
            $web = $r['email'] !== null;
            $g = $web ? ($r['web_guest_id'] !== null ? ($guessBy['g'][(string) $r['web_guest_id']] ?? null) : null)
                      : ($guessBy['g'][(string) $r['guest_id']] ?? null);
            $int = !$web && isset($guestOf[(string) $r['guest_id']]) ? 'internal' : null;
            $people[] = [
                'kind' => $web ? 'web_email' : 'app_guest', 'internal' => $int,
                'name' => $web ? null : 'Guest device', 'email' => $web ? $r['email'] : null,
                'country' => $r['country'] ?? $g['country'] ?? null,
                'at' => (string) $r['created_at'],
                'guess' => $g['option_key'] ?? null,
                'channel' => $web ? 'email' : 'push',
                'side' => $web ? 'web' : 'app',
                'utm' => self::utm($r['utm']),
                'userId' => null,
            ];
        }
        usort($people, static fn(array $a, array $b): int => strcmp($b['at'], $a['at']));
        foreach ($people as $p) {
            if ($p['internal'] !== null) { $t['internalIn']++; continue; }
            $seg = ($p['kind'] === 'account' ? 'account_' : 'guest_') . ($p['side'] === 'web' ? 'web' : 'app');
            $t['in'][$seg]++;
            if ($p['guess'] !== null) $t['both'][$seg]++;
        }

        // ── The daily curve (new guesses, new "I'm in"), real people only, since the teaser went on ──
        $from = !empty($season['teaser_on_at']) ? substr((string) $season['teaser_on_at'], 0, 10) : null;
        $days = [];
        $bump = static function (string $at, string $what) use (&$days): void {
            $d = substr($at, 0, 10);
            $days[$d] ??= ['guesses' => 0, 'in' => 0];
            $days[$d][$what]++;
        };
        foreach ($guesses as $g) if (!$isInternalGuess($g)) $bump((string) $g['created_at'], 'guesses');
        foreach ($people as $p) if ($p['internal'] === null) $bump($p['at'], 'in');
        if ($days) {
            $first = min(array_keys($days));
            $from = $from !== null && $from < $first ? $from : $first;
            $to = max(max(array_keys($days)), gmdate('Y-m-d'));
            for ($d = $from; $d <= $to; $d = gmdate('Y-m-d', strtotime($d . ' +1 day'))) $days[$d] ??= ['guesses' => 0, 'in' => 0];
            ksort($days);
        }

        return ['totals' => $t, 'people' => $people, 'days' => $days, 'segments' => $segs];
    }

    /** 'app' or 'web' from a recorded platform (ios | android | web), else inferred (an app install id = the app). */
    private static function side(?string $platform, bool $hasInstall): string
    {
        if ($platform === 'ios' || $platform === 'android') return 'app';
        if ($platform === 'web') return 'web';
        return $hasInstall ? 'app' : 'web';
    }

    /** A campaign as "source / medium / campaign", or null. */
    private static function utm(?string $json): ?string
    {
        if ($json === null || $json === '') return null;
        $u = json_decode($json, true);
        if (!is_array($u)) return null;
        $parts = array_values(array_filter([$u['utm_source'] ?? null, $u['utm_medium'] ?? null, $u['utm_campaign'] ?? null],
            static fn($v) => is_string($v) && $v !== ''));
        return $parts ? implode(' / ', $parts) : null;
    }
}
