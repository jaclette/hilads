<?php

declare(strict_types=1);

/**
 * What hides a reported photo, comment or message automatically (security audit 2026-11-30, H5): open reports from
 * distinct REAL accounts only, never guests (a guest identity costs nothing: three made-up ones hid anything).
 * A real account: registered, not deleted, not a demo / fake / review account, at least MIN_ACCOUNT_DAYS old. Every
 * report is still recorded and listed in the back office (Moderation › Reports, Photos), guests' included, with the
 * split between accounts and guests.
 */
final class Reports
{
    public const MIN_ACCOUNT_DAYS = 3;
    /** Reports per IP and hour, across the three endpoints, on top of each one's per-reporter limit. */
    public const PER_IP_HOUR = 20;

    /** table => [target column]. */
    private const TABLES = [
        'daily_proof_reports'   => 'proof_id',
        'photo_comment_reports' => 'comment_id',
        'message_reports'       => 'message_id',
    ];

    /** The SQL condition on a users row (alias u) for a report that counts (users.created_at is a unix timestamp). */
    public static function realAccountSql(string $u = 'u'): string
    {
        return "{$u}.deleted_at IS NULL AND NOT COALESCE({$u}.is_review, false) AND NOT COALESCE({$u}.is_demo, false)"
            . " AND NOT COALESCE({$u}.is_fake, false) AND {$u}.created_at < extract(epoch from now())::bigint - " . (self::MIN_ACCOUNT_DAYS * 86400);
    }

    /** Open reports on a target from distinct real accounts: what the automatic hide counts. */
    public static function countingReporters(string $table, string $targetId): int
    {
        $col = self::TABLES[$table] ?? throw new InvalidArgumentException('unknown report table');
        $stmt = Database::pdo()->prepare("
            SELECT count(DISTINCT r.reporter_user_id) FROM {$table} r JOIN users u ON u.id = r.reporter_user_id
            WHERE r.{$col} = ? AND r.status = 'open' AND " . self::realAccountSql());
        $stmt->execute([$targetId]);
        return (int) $stmt->fetchColumn();
    }

    /** Open reports on a target, split for the back office: ['accounts' => counting reporters, 'others' => the rest]. */
    public static function split(string $table, string $targetId): array
    {
        $col = self::TABLES[$table] ?? throw new InvalidArgumentException('unknown report table');
        $stmt = Database::pdo()->prepare("SELECT count(*) FROM {$table} WHERE {$col} = ? AND status = 'open'");
        $stmt->execute([$targetId]);
        $all = (int) $stmt->fetchColumn();
        $accounts = self::countingReporters($table, $targetId);
        return ['accounts' => $accounts, 'others' => max(0, $all - $accounts)];
    }

    /** The per-IP limit shared by the three report endpoints (DB-backed: it works without APCu). */
    public static function allowIp(string $ip): bool
    {
        return DbRateLimiter::allow('report_ip|' . $ip, self::PER_IP_HOUR, 3600);
    }
}
