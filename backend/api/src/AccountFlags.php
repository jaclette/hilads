<?php

declare(strict_types=1);

/**
 * The flags that set an account apart from real players (owner, 2026-12-26), shown and changed in Admin › Users, each
 * change written to admin_audit_log (action 'user_flag', entity 'user').
 *
 * - review: users.is_review (the store review account);
 * - demo: users.is_demo; seeded: users.is_fake;
 * - hidden: users.hidden_from_rankings;
 * - tester: a row in contest_testers (on: added to the newest season; off: removed from every season);
 * - test_signup: the sign-up came from a link tagged utm_content = test_e2e (user_signups.utm, contest_guesses.utm).
 *   Off keeps the old value as utm_content_was, so the ad source and campaign stay as they were.
 */
final class AccountFlags
{
    public const ALL = ['review', 'demo', 'seeded', 'hidden', 'tester', 'test_signup'];
    public const LABELS = [
        'review' => 'Store review', 'demo' => 'Demo', 'seeded' => 'Seeded', 'hidden' => 'Hidden from rankings',
        'tester' => 'Tester', 'test_signup' => 'Test sign-up (test_e2e)',
    ];
    private const COLUMN = ['review' => 'is_review', 'demo' => 'is_demo', 'seeded' => 'is_fake', 'hidden' => 'hidden_from_rankings'];

    /** [flag => bool] for one account. */
    public static function of(string $userId): array
    {
        $st = Database::pdo()->prepare("
            SELECT u.is_review, u.is_demo, u.is_fake, u.hidden_from_rankings,
                   EXISTS (SELECT 1 FROM contest_testers t WHERE t.user_id = u.id) AS tester,
                   EXISTS (SELECT 1 FROM user_signups s WHERE s.user_id = u.id AND s.utm->>'utm_content' = 'test_e2e') AS test_signup
            FROM users u WHERE u.id = ?");
        $st->execute([$userId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return [];
        $b = static fn($v) => $v === true || $v === 't' || $v === 1 || $v === '1';
        return ['review' => $b($r['is_review']), 'demo' => $b($r['is_demo']), 'seeded' => $b($r['is_fake']),
                'hidden' => $b($r['hidden_from_rankings']), 'tester' => $b($r['tester']), 'test_signup' => $b($r['test_signup'])];
    }

    /**
     * The accounts that play and are seen but never win the day (owner, 2026-12-26): @jaclette (the organiser), the
     * testers and the test sign-ups, plus the internal ones (AnalyticsService::internalIds). Never a real player: only
     * flags set by hand put an account here. [user id => true].
     */
    public static function noWinIds(): array
    {
        $ids = class_exists('AnalyticsService') ? array_fill_keys(array_map('strval', array_keys(AnalyticsService::internalIds())), true) : [];
        $st = Database::pdo()->query("SELECT user_id FROM contest_testers
                                      UNION SELECT user_id FROM user_signups WHERE utm->>'utm_content' = 'test_e2e' AND user_id IS NOT NULL
                                      UNION SELECT id FROM users WHERE lower(username) = 'jaclette'");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(string) $id] = true;
        return $ids;
    }

    /** noWinIds as a Postgres array literal (hex ids). */
    public static function noWinPg(): string
    {
        return '{' . implode(',', array_map(static fn($v) => '"' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $v) . '"', array_keys(self::noWinIds()))) . '}';
    }

    /** [user id => [flag, ...]] for a page of accounts (the Users list). */
    public static function forIds(array $ids): array
    {
        if ($ids === []) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        $st = Database::pdo()->prepare("SELECT DISTINCT user_id FROM contest_testers WHERE user_id IN ($in)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(string) $id][] = 'tester';
        $st = Database::pdo()->prepare("SELECT user_id FROM user_signups WHERE user_id IN ($in) AND utm->>'utm_content' = 'test_e2e'");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(string) $id][] = 'test_signup';
        return $out;
    }

    /** Turn one flag on or off; logged. Returns false when nothing changed. */
    public static function set(string $userId, string $flag, bool $on): bool
    {
        if (!in_array($flag, self::ALL, true)) throw new InvalidArgumentException('flag');
        $before = self::of($userId);
        if ($before === [] || $before[$flag] === $on) return false;
        $pdo = Database::pdo();
        if (isset(self::COLUMN[$flag])) {
            $pdo->prepare('UPDATE users SET ' . self::COLUMN[$flag] . ' = ? WHERE id = ?')->execute([$on ? 'true' : 'false', $userId]);
        } elseif ($flag === 'tester') {
            if ($on) {
                $season = $pdo->query("SELECT id FROM contest_seasons ORDER BY id DESC LIMIT 1")->fetchColumn();
                if ($season === false) return false;
                $pdo->prepare("INSERT INTO contest_testers (season_id, user_id) VALUES (?, ?) ON CONFLICT DO NOTHING")->execute([(int) $season, $userId]);
            } else {
                $pdo->prepare("DELETE FROM contest_testers WHERE user_id = ?")->execute([$userId]);
            }
        } else {
            foreach (['user_signups', 'contest_guesses'] as $t) {
                $pdo->prepare($on
                    ? "UPDATE $t SET utm = coalesce(utm, '{}'::jsonb) - 'utm_content_was' || '{\"utm_content\": \"test_e2e\"}'::jsonb WHERE user_id = ?"
                    : "UPDATE $t SET utm = (utm - 'utm_content') || jsonb_build_object('utm_content_was', utm->>'utm_content')
                       WHERE user_id = ? AND utm->>'utm_content' = 'test_e2e'")->execute([$userId]);
            }
            if (!$on) $pdo->prepare("UPDATE contest_bonuses SET utm_content = NULL WHERE user_id = ? AND utm_content = 'test_e2e'")->execute([$userId]);
        }
        $after = self::of($userId);
        if (class_exists('DailyAdminService')) {
            DailyAdminService::audit('user_flag', 'user', $userId, [$flag => $before[$flag]], [$flag => $after[$flag] ?? $on]);
        }
        if (class_exists('Cache')) Cache::forget('hidden_accounts_v1');
        return true;
    }

    /** The flag changes of one account, newest first: [{at, by, flag, on}]. */
    public static function history(string $userId, int $limit = 30): array
    {
        $st = Database::pdo()->prepare("
            SELECT created_at, admin_username, before::text AS before, after::text AS after FROM admin_audit_log
            WHERE entity_type = 'user' AND entity_id = ? AND action = 'user_flag' ORDER BY created_at DESC LIMIT " . (int) $limit);
        $st->execute([$userId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $a = json_decode((string) $r['after'], true) ?: [];
            foreach ($a as $flag => $on) $out[] = ['at' => strtotime((string) $r['created_at']), 'by' => (string) ($r['admin_username'] ?? ''), 'flag' => (string) $flag, 'on' => (bool) $on];
        }
        return $out;
    }
}
