<?php

declare(strict_types=1);

/**
 * Admin › Growth › Arrivals: the metrics over the page's range, and the same over the range just before it.
 *
 * One person = an account (direct or the guest's linked account), else a guest (GuestLinks::personSql), as on
 * the dashboard. Left out: suspect arrivals (AdminDashboard::REAL_ARRIVAL), test / demo / review accounts
 * (REAL_PERSON) and internal people (AnalyticsService::internalIds: admins, testers, and their guests).
 * Cached 60 s per range. A range is at most 92 days (~30k join lines): every query is one pass over it
 * through idx_messages_join_time.
 */

/** The base of every metric: the counted arrivals of [ds, de). Params :ds, :de, :internal. */
function arrivals_metrics_base(): string
{
    $acc = GuestLinks::accountSql();
    return "FROM messages m
            LEFT JOIN cities ci ON ci.channel_id = m.channel_id
            WHERE m.type = 'system' AND m.event = 'join'
              AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz
              AND " . AdminDashboard::REAL_ARRIVAL . " AND " . AdminDashboard::REAL_PERSON . "
              AND NOT (coalesce($acc, '') = ANY(:internal::text[]))";
}

function arrivals_metrics(PDO $pdo, string $ds, string $de): array
{
    $internal = array_keys(AnalyticsService::internalIds());
    return Cache::remember('admin_arrivals_metrics_' . md5($ds . $de . implode(',', $internal)), 60, static function () use ($pdo, $ds, $de, $internal): array {
        $p = [':ds' => $ds, ':de' => $de,
              ':internal' => '{' . implode(',', array_map(static fn($id) => '"' . str_replace('"', '', (string) $id) . '"', $internal)) . '}'];
        $person = GuestLinks::personSql();
        $acc = GuestLinks::accountSql();
        $base = arrivals_metrics_base();

        $st = $pdo->prepare("
            SELECT count(*) AS arrivals,
                   count(DISTINCT $person) AS people,
                   count(DISTINCT $person) FILTER (WHERE $acc IS NOT NULL) AS accounts,
                   count(DISTINCT m.guest_id) FILTER (WHERE $acc IS NULL) AS guests,
                   -- First visit: a device whose first arrival ever is in the range.
                   count(DISTINCT m.guest_id) FILTER (WHERE NOT EXISTS (
                       SELECT 1 FROM messages e WHERE e.type = 'system' AND e.event = 'join' AND e.guest_id = m.guest_id AND e.created_at < :ds::timestamptz)) AS first_visits,
                   -- Played: a person whose account posted a photo in the range.
                   count(DISTINCT $person) FILTER (WHERE $acc IS NOT NULL AND EXISTS (
                       SELECT 1 FROM daily_proofs p WHERE p.user_id = $acc AND " . AdminDashboard::REAL_PHOTO . "
                         AND p.created_at >= :ds::timestamptz AND p.created_at < :de::timestamptz)) AS played,
                   count(DISTINCT m.channel_id) AS cities,
                   count(DISTINCT upper(m.country)) FILTER (WHERE m.country IS NOT NULL) AS countries
            $base
        ");
        $st->execute($p);
        $m = array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);

        // Sign-ups: real accounts created in the range (internal ones left out).
        $su = $pdo->prepare("
            SELECT count(*) FROM users u
            WHERE u.created_at >= extract(epoch FROM :ds::timestamptz) AND u.created_at < extract(epoch FROM :de::timestamptz)
              AND u.deleted_at IS NULL AND " . AdminDashboard::REAL_USER . " AND NOT (u.id = ANY(:internal::text[]))
        ");
        $su->execute($p);
        $m['signups'] = (int) $su->fetchColumn();

        // People by source: the visit's campaign (web, since 2026-12-05), else the signed-in account's sign-up
        // campaign; the apps are "app"; a web visit without one "direct" (before 2026-12-05: "unknown").
        $src = $pdo->prepare("
            SELECT CASE
                     WHEN m.platform IN ('ios', 'android') THEN 'app'
                     WHEN coalesce(m.payload->>'utm_source', s.utm->>'utm_source') IS NOT NULL
                          THEN lower(coalesce(m.payload->>'utm_source', s.utm->>'utm_source'))
                     WHEN m.user_id IS NOT NULL OR m.created_at >= to_timestamp(" . RECENT_ARRIVALS_UTM_SINCE . ") THEN 'direct'
                     ELSE 'unknown' END AS k,
                   count(DISTINCT $person) AS n
            FROM messages m
            LEFT JOIN cities ci ON ci.channel_id = m.channel_id
            LEFT JOIN user_signups s ON s.user_id = m.user_id
            " . substr($base, strpos($base, 'WHERE')) . "
            GROUP BY 1 ORDER BY 2 DESC
        ");
        $src->execute($p);
        $m['sources'] = array_map(static fn($r) => ['key' => $r['k'], 'n' => (int) $r['n']], $src->fetchAll(PDO::FETCH_ASSOC));

        $pl = $pdo->prepare("SELECT coalesce(m.platform, 'unknown') AS k, count(DISTINCT $person) AS n $base GROUP BY 1 ORDER BY 2 DESC");
        $pl->execute($p);
        $m['platforms'] = array_map(static fn($r) => ['key' => $r['k'], 'n' => (int) $r['n']], $pl->fetchAll(PDO::FETCH_ASSOC));

        $co = $pdo->prepare("SELECT upper(m.country) AS k, count(DISTINCT $person) AS n $base AND m.country IS NOT NULL GROUP BY 1 ORDER BY 2 DESC LIMIT 8");
        $co->execute($p);
        $m['countries_top'] = array_map(static fn($r) => ['key' => $r['k'], 'n' => (int) $r['n']], $co->fetchAll(PDO::FETCH_ASSOC));
        return $m;
    }) ?? [];
}

/** "+12%" / "−5%" / "new" against the previous period, coloured; '' when both are 0. */
function arrivals_delta(int $now, int $before): string
{
    if ($now === 0 && $before === 0) return '<div class="delta">–</div>';
    if ($before === 0) return '<div class="delta up">new</div>';
    // A tiny base makes the percentage shout (+1200%): the previous number alone.
    if ($before < 5) return '<div class="delta"><span style="font-weight:600;color:var(--faint)">vs ' . number_format($before) . '</span></div>';
    $pct = (int) round(($now - $before) / $before * 100);
    $cls = $pct > 0 ? 'up' : ($pct < 0 ? 'down' : '');
    return '<div class="delta ' . $cls . '">' . ($pct > 0 ? '+' : ($pct < 0 ? '−' : '±')) . abs($pct) . '% <span style="font-weight:600;color:var(--faint)">vs ' . number_format($before) . '</span></div>';
}

/** A short list with bars: [[label html, n], …] against their max. */
function arrivals_bars(array $rows, int $total): string
{
    if (!$rows) return '<p class="faint" style="margin:0">No arrivals.</p>';
    $max = max(array_column($rows, 1)) ?: 1;
    $h = '';
    foreach ($rows as [$label, $n]) {
        $pct = max(2, (int) round($n / $max * 100));
        $share = $total > 0 ? round($n / $total * 100) : 0;
        $h .= '<div style="display:flex;align-items:center;gap:10px;padding:5px 0">'
            . '<span style="width:150px;flex:none;font-size:13px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' . $label . '</span>'
            . '<span style="flex:1;height:14px;background:var(--surface-2);border-radius:4px;overflow:hidden"><span style="display:block;height:100%;width:' . $pct . '%;background:var(--accent, #FF7A3C);border-radius:4px"></span></span>'
            . '<span style="width:84px;text-align:right;font-size:13px;font-weight:700">' . number_format($n) . ' <span style="color:var(--faint);font-weight:600">' . $share . '%</span></span></div>';
    }
    return $h;
}
