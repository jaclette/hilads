<?php

declare(strict_types=1);

/**
 * The owner hears about arrivals (2026-12-10): the badge on "Arrivals" in the sidebar (new arrivals since the page was
 * last opened, AdminSeen), the new rows highlighted on the page, and optional pushes to the owner's phone.
 *
 * An arrival = a city-chat join line (messages type=system event=join), as Admin › Arrivals lists it. Never counted:
 * internal and test people (AnalyticsService::internalIds and the guests tied to them, ContestTeaserStats::internalSets)
 * and the flagged arrivals the totals leave out ("not counted": two connections, payload flag).
 *
 * Pushes (Admin › Arrivals setting arrivals_alerts_mode): off (default) | every arrival | a daily digest at a Saigon
 * hour. With every arrival, past AUTO_DIGEST_AFTER in a Saigon day the pushes stop for the rest of that day (one push
 * says so) and that day goes into the next digest. Best effort: never breaks an arrival.
 */
final class ArrivalAlerts
{
    public const AUTO_DIGEST_AFTER = 20;
    public const DEFAULT_MODE = 'off';

    // ── Counting ─────────────────────────────────────────────────────────────

    /** The arrivals that count, as SQL on messages m + its parameters: not internal, not flagged. */
    private static function countedWhere(): array
    {
        [$internal, $guestOf] = ContestTeaserStats::internalSets();
        $arr = static fn(array $ids): string => '{' . implode(',', array_map(static fn($id) => '"' . str_replace(['"', '\\'], '', (string) $id) . '"', $ids)) . '}';
        return ["m.type = 'system' AND m.event = 'join' AND m.payload->>'flag' IS NULL
                 AND NOT (coalesce(m.user_id, '') = ANY(?::text[]) OR coalesce(m.guest_id, '') = ANY(?::text[]))",
                [$arr(array_keys($internal)), $arr(array_keys($guestOf))]];
    }

    /** AdminSeen's counter: arrivals newer than the seen-at text. */
    public static function countSinceSeen(string $seen): int
    {
        [$where, $p] = self::countedWhere();
        $st = Database::pdo()->prepare("SELECT count(*) FROM messages m WHERE m.created_at > ?::timestamptz AND $where");
        $st->execute(array_merge([$seen], $p));
        return (int) $st->fetchColumn();
    }

    /** The badge on "Arrivals". */
    public static function unseenCount(): int
    {
        return AdminSeen::count('arrivals');
    }

    // ── Pushes ───────────────────────────────────────────────────────────────

    public static function mode(): string
    {
        return AdminSeen::mode('arrivals', self::DEFAULT_MODE);
    }

    /**
     * One arrival was written (NotificationRepository::emitCityArrival). Off or digest: nothing to do here (no
     * query). Every arrival: one push, unless it's internal, flagged, or the day switched to the digest.
     */
    public static function record(?string $userId, string $guestId, string $nickname, ?string $cityName, string $platform, ?string $flag): void
    {
        try {
            if (self::mode() !== 'every' || $flag !== null) return;
            if (TeaserAlerts::isInternal($userId, $guestId)) return;
            $push = AdminSeen::everyOrSwitch('arrivals', 'Arrivals', self::countBetween(AdminSeen::dayStart(AdminSeen::today()), time() + 1),
                self::AUTO_DIGEST_AFTER, ['[Admin] Arrival', self::eventText($userId, $nickname, $cityName, $platform, MessageRepository::joinUtm()['utm_source'] ?? null)]);
            if ($push !== null && AdminPushes::allowed('arrivals')) AdminSeen::pushOwner($push[0], $push[1], AdminSeen::PAGES['arrivals'][1]);
        } catch (\Throwable $e) {
            error_log('[arrival-alerts] ' . $e->getMessage());
        }
    }

    /** "Alex · guest · Saigon · iOS · reddit". */
    public static function eventText(?string $userId, string $nickname, ?string $cityName, string $platform, ?string $utmSource): string
    {
        $plat = match ($platform) { 'ios' => 'iOS', 'android' => 'Android', 'web' => 'web', default => null };
        $city = $cityName !== null && $cityName !== '' ? CityNames::short($cityName) : null;
        return implode(' · ', array_filter([$nickname !== '' ? $nickname : null, $userId !== null ? 'account' : 'guest', $city, $plat, $utmSource],
            static fn($v) => $v !== null && $v !== ''));
    }

    // ── The digest ───────────────────────────────────────────────────────────

    /** From the cron: once a Saigon day, from the chosen hour, the last 24 h (digest mode, or after a busy day). */
    public static function tick(?int $now = null): bool
    {
        $at = AdminSeen::digestDue('arrivals', self::DEFAULT_MODE, $now ?? time(), static fn(int $at): bool => self::countBetween($at - 86400, $at) > 0);
        if ($at === null || !AdminPushes::allowed('arrivals')) return false;
        AdminSeen::pushOwner('[Admin] Arrivals · last 24 h', self::digestText(self::digest($at)), AdminSeen::PAGES['arrivals'][1]);
        return true;
    }

    /** The 24 h before $end against the 24 h before that: arrivals, guests / accounts, top cities, top sources. */
    public static function digest(int $end): array
    {
        $cur = self::window($end - 86400, $end);
        $prev = self::window($end - 2 * 86400, $end - 86400);
        return ['from' => $end - 86400, 'to' => $end, 'arrivals' => $cur['arrivals'], 'arrivalsPrev' => $prev['arrivals'],
                'accounts' => $cur['accounts'], 'guests' => $cur['arrivals'] - $cur['accounts'],
                'cities' => array_slice($cur['cities'], 0, 3, true), 'sources' => array_slice($cur['sources'], 0, 3, true)];
    }

    /** "Arrivals 14 (+3): 11 guests, 3 accounts · Top cities: Saigon 6, Berlin 3 · Top: app 8, reddit 4". */
    public static function digestText(array $d): string
    {
        $x = $d['arrivals'] - $d['arrivalsPrev'];
        $diff = $x === 0 ? '(=)' : '(' . ($x > 0 ? '+' : '−') . abs($x) . ')';
        $parts = ["Arrivals {$d['arrivals']} {$diff}: {$d['guests']} guest" . ($d['guests'] === 1 ? '' : 's') . ", {$d['accounts']} account" . ($d['accounts'] === 1 ? '' : 's')];
        $list = static fn(array $m): string => implode(', ', array_map(static fn($k, $n) => "{$k} {$n}", array_keys($m), $m));
        if ($d['cities']) $parts[] = 'Top cities: ' . $list($d['cities']);
        if ($d['sources']) $parts[] = 'Top: ' . $list($d['sources']);
        return implode(' · ', $parts);
    }

    private static function countBetween(int $from, int $to): int
    {
        [$where, $p] = self::countedWhere();
        $st = Database::pdo()->prepare("SELECT count(*) FROM messages m WHERE m.created_at >= to_timestamp(?) AND m.created_at < to_timestamp(?) AND $where");
        $st->execute(array_merge([$from, $to], $p));
        return (int) $st->fetchColumn();
    }

    private static function window(int $from, int $to): array
    {
        [$where, $p] = self::countedWhere();
        $st = Database::pdo()->prepare("
            SELECT m.user_id, m.platform, m.payload->>'utm_source' AS src, ch.name AS city
            FROM messages m LEFT JOIN channels ch ON ch.id = m.channel_id
            WHERE m.created_at >= to_timestamp(?) AND m.created_at < to_timestamp(?) AND $where
        ");
        $st->execute(array_merge([$from, $to], $p));
        $out = ['arrivals' => 0, 'accounts' => 0, 'cities' => [], 'sources' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out['arrivals']++;
            if ($r['user_id'] !== null) $out['accounts']++;
            $city = $r['city'] !== null ? CityNames::short((string) $r['city']) : 'unknown';
            $out['cities'][$city] = ($out['cities'][$city] ?? 0) + 1;
            $src = $r['src'] ?? (in_array($r['platform'], ['ios', 'android'], true) ? 'app' : 'direct');
            $out['sources'][$src] = ($out['sources'][$src] ?? 0) + 1;
        }
        arsort($out['cities']);
        arsort($out['sources']);
        return $out;
    }
}
