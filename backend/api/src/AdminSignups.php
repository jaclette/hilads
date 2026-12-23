<?php

declare(strict_types=1);

/**
 * Sign-ups (2026-12-23): accounts created per Saigon day (UTC+7). The one source for every sign-up number in the
 * back office: Admin › Users (the Sign-ups line and the "N users" of the period), the Dashboard's Sign-ups block
 * and its "New sign-ups" tile.
 *
 * An account counts when it isn't deleted, seeded, a demo or a store review account, and isn't internal or a test
 * account (AdminFriends::people: the internal list, test_e2e sign-ups, the @hilads account, and @jaclette too).
 */
final class AdminSignups
{
    private const TZ = 'Asia/Ho_Chi_Minh';

    /** [sql, params]: the condition on `users u` (named params, prefixed :su_). Platform and country as Admin › Users filters them. */
    public static function where(string $platform = '', string $country = ''): array
    {
        [$ex, $jac] = AdminFriends::people();
        if ($jac !== null) $ex[$jac] = true;
        $sql = "u.deleted_at IS NULL AND " . AdminDashboard::REAL_USER . " AND u.id <> ALL(string_to_array(:su_ex, ','))";
        $params = [':su_ex' => implode(',', array_map('strval', array_keys($ex)))];
        if ($platform !== '') {
            $sql .= " AND (u.last_seen_platform = :su_pf OR EXISTS (SELECT 1 FROM user_signups sp WHERE sp.user_id = u.id AND sp.platform = :su_pf))";
            $params[':su_pf'] = $platform;
        }
        if ($country !== '') {
            $sql .= " AND EXISTS (SELECT 1 FROM user_signups sc WHERE sc.user_id = u.id AND sc.country = :su_cc)";
            $params[':su_cc'] = strtoupper($country);
        }
        return [$sql, $params];
    }

    /** Today (Saigon calendar day). */
    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format('Y-m-d');
    }

    /** Y-m-d plus $days. */
    public static function shift(string $day, int $days): string
    {
        return gmdate('Y-m-d', strtotime("{$day} 12:00:00 UTC") + 86400 * $days);
    }

    /** Saigon midnight of $day, as a unix time (users.created_at is a unix time). */
    public static function startOf(string $day): int
    {
        return (new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone(self::TZ)))->getTimestamp();
    }

    /** [Y-m-d => accounts created that day], every day from $from to $to (inclusive), zeros included. */
    public static function byDay(string $from, string $to, string $platform = '', string $country = ''): array
    {
        $out = [];
        for ($d = $from; $d <= $to; $d = self::shift($d, 1)) $out[$d] = 0;
        if ($out === []) return [];
        [$where, $params] = self::where($platform, $country);
        $st = Database::pdo()->prepare("
            SELECT (to_timestamp(u.created_at) AT TIME ZONE '" . self::TZ . "')::date::text AS d, count(*) AS n
            FROM users u
            WHERE u.created_at >= :su_ds AND u.created_at < :su_de AND {$where}
            GROUP BY 1
        ");
        $st->execute($params + [':su_ds' => self::startOf($from), ':su_de' => self::startOf(self::shift($to, 1))]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($out[$r['d']])) $out[$r['d']] = (int) $r['n'];
        }
        return $out;
    }

    /** Accounts created from $from to $to (inclusive). */
    public static function total(string $from, string $to, string $platform = '', string $country = ''): int
    {
        return array_sum(self::byDay($from, $to, $platform, $country));
    }

    /**
     * The summary next to the line: today, yesterday, the last 7 days (today included) and the 7 days before,
     * with the change in % (null when the 7 days before had none), and the 14 days for the line.
     */
    public static function summary(string $platform = '', string $country = ''): array
    {
        $today = self::today();
        $days = self::byDay(self::shift($today, -13), $today, $platform, $country);
        $vals = array_values($days);
        $week = array_sum(array_slice($vals, 7));
        $prev = array_sum(array_slice($vals, 0, 7));
        return [
            'days'      => $days,
            'today'     => $vals[13],
            'yesterday' => $vals[12],
            'week'      => $week,
            'prevWeek'  => $prev,
            'change'    => $prev > 0 ? (int) round(100 * ($week - $prev) / $prev) : null,
        ];
    }

    /** The Dashboard's numbers (no filter), cached a minute like the other tiles. */
    public static function dashboard(): array
    {
        try {
            return Cache::remember('admin_signups_dash_v1', 60, fn (): array => self::summary()) ?? self::summary();
        } catch (\Throwable $e) {
            error_log('[admin] sign-ups: ' . $e->getMessage());
            return ['error' => 'Sign-ups could not be loaded.'];
        }
    }
}
