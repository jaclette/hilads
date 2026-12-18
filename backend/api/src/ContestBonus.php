<?php

declare(strict_types=1);

/**
 * The early guess bonus (2026-12-14, owner): an account with a recorded guess for the season's teaser before the
 * deadline (Admin › Launch Season › season form; default the reveal time) starts the contest with N points (default 10).
 *
 * - The same whatever was guessed: the guess's result never changes points, ranking or the prize.
 * - One per account and season (contest_bonuses, unique), and one per device: an account whose device (its first
 *   install id, else the guess's install id) already gave a bonus to another account this season gets none.
 * - Any account counts (app or older web accounts); guests can guess, the bonus needs an account.
 * - Never for internal or test accounts (AnalyticsService::internalIds, an internal person's install or address, a
 *   test_e2e campaign), review, demo, fake or hidden accounts.
 * - The network (keyed IP hash, never the address) is kept so Admin can flag several bonuses from one network.
 * - Counted in the season points (Contest::load) from the season's first day, only for a participant who counts;
 *   a player is ranked only after their first approved photo (Contest::rank). It never counts for "first to reach".
 * - Granted when an account guesses, when a guest guess becomes an account's, on the account's next Trip load
 *   (ensure()), and for every account that already guessed when Admin switches the bonus on (grantAll()).
 * - Off (guess_bonus_on false): nothing is granted and no client sees a word of it (payload() is null).
 */
final class ContestBonus
{
    public const TYPE = 'early_guess_bonus';
    public const DEFAULT_POINTS = 10;
    /** The ads' end-to-end test runs (TeaserFunnel::TEST_CONTENT): never a bonus. */
    public const TEST_CONTENT = ['test_e2e'];

    /** The deadline (unix): Admin's, else the teaser's reveal; null = none set (then no bonus can be granted). */
    public static function deadline(array $s): ?int
    {
        foreach (['guess_bonus_deadline', 'teaser_reveal_at'] as $k) {
            if (!empty($s[$k]) && ($t = strtotime((string) $s[$k])) !== false) return $t;
        }
        return null;
    }

    public static function on(array $s): bool
    {
        return !empty($s['guess_bonus_on']);
    }

    /** Can a bonus be granted now? On, a deadline set and not passed. */
    public static function open(array $s, ?int $now = null): bool
    {
        $d = self::deadline($s);
        return self::on($s) && $d !== null && ($now ?? time()) < $d;
    }

    public static function points(array $s): int
    {
        return max(0, (int) ($s['guess_bonus_points'] ?? self::DEFAULT_POINTS));
    }

    /** The account's bonus points this season, else null. */
    public static function mine(int $seasonId, string $userId): ?int
    {
        $st = Database::pdo()->prepare("SELECT points FROM contest_bonuses WHERE season_id = ? AND user_id = ? AND type = ?");
        $st->execute([$seasonId, $userId, self::TYPE]);
        $p = $st->fetchColumn();
        return $p === false ? null : (int) $p;
    }

    /**
     * What the apps and /join may show: null while the bonus is off (nothing shows), else the points, the deadline,
     * whether it can still be earned, and (for an account) whether it is banked.
     */
    public static function payload(array $s, ?string $userId): ?array
    {
        if (!self::on($s) || self::deadline($s) === null) return null;
        $mine = $userId !== null ? self::mine((int) $s['id'], $userId) : null;
        return [
            'points'   => $mine ?? self::points($s),
            'deadline' => gmdate('Y-m-d\TH:i:s\Z', (int) self::deadline($s)),
            'open'     => self::open($s),
            'banked'   => $mine !== null,
        ];
    }

    /** An account that has guessed and has no bonus yet: try now (cheap: one indexed lookup when there is one). */
    public static function ensure(array $s, string $userId): void
    {
        if (!self::open($s) || self::mine((int) $s['id'], $userId) !== null) return;
        self::grant($s, $userId);
    }

    /**
     * Grant the bonus if the account qualifies. Returns 'granted' | 'exists' | a reason it was not
     * (closed, no_guess, no_account, excluded, internal, test, same_device). Never throws on a duplicate.
     */
    public static function grant(array $s, string $userId, ?string $source = null, ?int $now = null): string
    {
        if (!self::open($s, $now)) return 'closed';
        $pdo = Database::pdo();
        $sid = (int) $s['id'];
        if (self::mine($sid, $userId) !== null) return 'exists';
        $st = $pdo->prepare("SELECT install_id, ip_hash, surface, platform, utm FROM contest_guesses WHERE season_id = ? AND user_id = ?");
        $st->execute([$sid, $userId]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g) return 'no_guess';
        $st = $pdo->prepare("SELECT deleted_at, is_review, is_demo, is_fake, hidden_from_rankings, first_install_id, email FROM users WHERE id = ?");
        $st->execute([$userId]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || $u['deleted_at'] !== null) return 'no_account';
        foreach (['is_review', 'is_demo', 'is_fake', 'hidden_from_rankings'] as $k) {
            if (DailyProofRepository::bool($u[$k] ?? false)) return 'excluded';
        }
        if (isset(AnalyticsService::internalIds()[$userId])) return 'internal';
        $install = self::firstNonEmpty($u['first_install_id'] ?? null, $g['install_id'] ?? null,
                                       class_exists('Invites') ? Invites::installId() : null);
        // A new account on an internal person's phone or address (2026-12-18, owner: test and internal accounts never get a
        // real bonus), the same people as Admin's totals.
        if (class_exists('TeaserAlerts') && TeaserAlerts::isInternal(null, null, $u['email'] ?? null, $install)) return 'internal';
        // The campaign: the guess's own, else the account's sign-up (the Play referrer). A test run (utm_content test_e2e,
        // the ads' end-to-end check) never gets one.
        $utm = is_string($g['utm'] ?? null) ? json_decode($g['utm'], true) : null;
        if (!is_array($utm) || $utm === []) $utm = class_exists('UserSignups') ? (UserSignups::adUtm($userId) ?? []) : [];
        $signup = class_exists('UserSignups') ? (UserSignups::adUtm($userId) ?? []) : [];
        foreach ([$utm, $signup] as $set) {
            if (in_array(strtolower((string) ($set['utm_content'] ?? '')), self::TEST_CONTENT, true)) return 'test';
        }
        if ($install !== null) {
            $st = $pdo->prepare("SELECT 1 FROM contest_bonuses WHERE season_id = ? AND install_id = ? AND user_id <> ? LIMIT 1");
            $st->execute([$sid, $install, $userId]);
            if ($st->fetchColumn() !== false) return 'same_device';
        }
        $utmContent = is_array($utm) && is_string($utm['utm_content'] ?? null) && $utm['utm_content'] !== '' ? $utm['utm_content'] : null;
        $utmSource = is_array($utm) && is_string($utm['utm_source'] ?? null) && $utm['utm_source'] !== '' ? $utm['utm_source'] : null;
        $utmCampaign = is_array($utm) && is_string($utm['utm_campaign'] ?? null) && $utm['utm_campaign'] !== '' ? $utm['utm_campaign'] : null;
        $source ??= self::source($g['surface'] ?? null, $g['platform'] ?? null);
        $ins = $pdo->prepare("INSERT INTO contest_bonuses (season_id, user_id, type, points, source, utm_source, utm_campaign, utm_content, install_id, ip_hash)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (season_id, user_id, type) DO NOTHING");
        $ins->execute([$sid, $userId, self::TYPE, self::points($s), $source, $utmSource, $utmCampaign, $utmContent, $install,
                       self::firstNonEmpty($g['ip_hash'] ?? null, class_exists('Invites') ? Invites::ipHash() : null)]);
        if ($ins->rowCount() === 0) return 'exists';
        if (class_exists('Contest')) Contest::forget($sid);
        AnalyticsService::capture('bonus_granted', $userId, array_filter([
            'season_id' => $sid, 'type' => self::TYPE, 'points' => self::points($s), 'source' => $source,
            'utm_source' => $utmSource, 'utm_campaign' => $utmCampaign, 'utm_content' => $utmContent,
        ], static fn($v) => $v !== null));
        return 'granted';
    }

    /** Every account that already guessed (Admin switched the bonus on). Returns [result => count]. */
    public static function grantAll(array $s): array
    {
        $out = [];
        if (!self::open($s)) return ['closed' => 1];
        $st = Database::pdo()->prepare("SELECT user_id FROM contest_guesses WHERE season_id = ? AND user_id IS NOT NULL ORDER BY created_at");
        $st->execute([(int) $s['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $r = self::grant($s, (string) $uid, 'existing');
            $out[$r] = ($out[$r] ?? 0) + 1;
        }
        return $out;
    }

    /** Where the guess was made: join (/join) | web (hilads.live) | app. */
    public static function source(?string $surface, ?string $platform): string
    {
        if (in_array($surface, ['app', 'join', 'web'], true)) return $surface;
        return in_array($platform, ['ios', 'android'], true) ? 'app' : 'web';
    }

    /**
     * Admin › Teaser: every bonus with its account, source, utm_content, date and how many other bonuses share its
     * network (the keyed IP hash is never returned).
     */
    public static function adminRows(int $seasonId): array
    {
        $st = Database::pdo()->prepare("
            SELECT b.user_id, b.points, b.granted_at, b.source, b.utm_content, u.username, u.display_name, g.country,
                   CASE WHEN b.ip_hash IS NULL THEN 0
                        ELSE (SELECT count(*) FROM contest_bonuses o WHERE o.season_id = b.season_id AND o.ip_hash = b.ip_hash AND o.id <> b.id) END AS same_network
            FROM contest_bonuses b
            LEFT JOIN users u ON u.id = b.user_id
            LEFT JOIN contest_guesses g ON g.season_id = b.season_id AND g.user_id = b.user_id
            WHERE b.season_id = ? AND b.type = ?
            ORDER BY b.granted_at DESC");
        $st->execute([$seasonId, self::TYPE]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** user id => points, for the standings. */
    public static function forSeason(int $seasonId): array
    {
        $st = Database::pdo()->prepare("SELECT user_id, sum(points) FROM contest_bonuses WHERE season_id = ? GROUP BY user_id");
        $st->execute([$seasonId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    private static function firstNonEmpty(?string ...$v): ?string
    {
        foreach ($v as $x) if ($x !== null && $x !== '') return $x;
        return null;
    }
}
