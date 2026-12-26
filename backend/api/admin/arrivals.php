<?php

declare(strict_types=1);

admin_require_login();
require_once __DIR__ . '/_people.php';
require_once __DIR__ . '/_recent_arrivals.php';
require_once __DIR__ . '/_arrivals_metrics.php';

$pdo = Database::pdo();

// Arrivals are stored as city-channel system messages (type='system',
// event='join'); nickname = who arrived. channels.id === messages.channel_id
// (city = "city_<n>"). Day boundaries computed in UTC for determinism.
$channel = trim($_GET['channel'] ?? '');

// ── Date range ──────────────────────────────────────────────────────────────
// Back-compat: a legacy ?date= maps to from=to=date.
$today = date('Y-m-d');
$valid = static fn($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
$legacy = $valid($_GET['date'] ?? '');
$from = $valid($_GET['from'] ?? '') ?: ($legacy ?: $today);
$to   = $valid($_GET['to']   ?? '') ?: ($legacy ?: $from);
if ($to < $from) { $to = $from; }
// Cap the window so the aggregate query stays bounded.
if ((strtotime($to) - strtotime($from)) / 86400 > 92) {
    $to = (new DateTime($from))->modify('+92 days')->format('Y-m-d');
}
// Tabs (2026-12-05 redesign): recent (default) | sum (by city) | daily | sources.
$view = in_array($_GET['view'] ?? '', ['recent', 'sum', 'daily', 'sources'], true) ? (string) $_GET['view'] : 'recent';

// UTC bounds for [from, to] inclusive.
$ds = $from . ' 00:00:00+07:00';
$de = (new DateTime($to . ' 00:00:00', new DateTimeZone('Asia/Ho_Chi_Minh')))
          ->modify('+1 day')->format('Y-m-d H:i:s') . '+07:00';
$rangeLabel = $from === $to ? $from : "$from → $to";

// Per-city colour palette (stable within the page; assigned by total desc).
$PALETTE = ['#FF7A3C','#3b82f6','#22c55e','#a855f7','#eab308','#ec4899',
            '#14b8a6','#f97316','#8b5cf6','#06b6d4','#ef4444','#84cc16'];

// ISO-2 → flag emoji (regional-indicator pair). Empty when missing/invalid.
// Shared by every view (city list, charts, city-detail header).
$isoFlag = static function (?string $cc): string {
    if (!$cc || !preg_match('/^[A-Za-z]{2}$/', $cc)) return '';
    $cc = strtoupper($cc);
    return mb_chr(127397 + ord($cc[0])) . mb_chr(127397 + ord($cc[1]));
};

// Alerts to the owner's phone for arrivals (ArrivalAlerts): off, every arrival, or a daily digest at an hour.
$me = AdminAuth::user();
$by = (string) ($me['email'] ?? 'admin');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        AdminSeen::saveAlerts('arrivals', (string) ($_POST['mode'] ?? ''), (int) ($_POST['hour'] ?? 21), $by);
        $m = ArrivalAlerts::mode();
        flash_set('success', 'Arrival alerts: ' . AdminSeen::MODES[$m] . ($m === 'digest' ? ' at ' . sprintf('%02d:00', AdminSeen::digestHour('arrivals')) . ' Saigon' : '') . '.');
    } catch (\Throwable $e) {
        flash_set('error', $e->getMessage());
    }
    header('Location: /admin/arrivals');
    exit;
}

// Opening the page resets the "Arrivals" badge (AdminSeen); the rows newer than the last visit are highlighted.
$arrivalsSeenPrev = $channel === '' ? AdminSeen::markSeen('arrivals', $by) : AdminSeen::seenAt('arrivals');
$arrivalsSeenTs = AdminSeen::epoch($arrivalsSeenPrev);
$arrivalsNew = $channel === '' && $arrivalsSeenPrev !== '' ? ArrivalAlerts::countSinceSeen($arrivalsSeenPrev) : 0;

admin_head('Arrivals');
admin_nav('/admin/arrivals');
?>
<div class="admin-main">
<?php if ($channel !== ''):
    // ── City mode: who arrived in this city over the range ──────────────────
    $chStmt = $pdo->prepare("
        SELECT c.id, c.type, c.name, ci.country
        FROM channels c LEFT JOIN cities ci ON ci.channel_id = c.id
        WHERE c.id = :id
    ");
    $chStmt->execute([':id' => $channel]);
    $ch = $chStmt->fetch();

    if (!$ch) {
        echo '<h1 class="page-title">City not found</h1>';
        echo '<p style="margin-top:12px"><a href="/admin/arrivals" class="btn btn-secondary btn-sm">← Back</a></p>';
        echo '</div>';
        admin_foot();
        return;
    }

    $perPage = 200;
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $offset  = ($page - 1) * $perPage;

    $cntStmt = $pdo->prepare("
        SELECT COUNT(*) FROM messages
        WHERE channel_id = :cid AND type = 'system' AND event = 'join'
          AND created_at >= :ds::timestamptz AND created_at < :de::timestamptz
    ");
    $cntStmt->execute([':cid' => $channel, ':ds' => $ds, ':de' => $de]);
    $total = (int) $cntStmt->fetchColumn();
    $pages = (int) ceil($total / $perPage);

    $aStmt = $pdo->prepare("
        SELECT id, nickname, user_id, guest_id, country, platform, ip_address IS NOT NULL AS has_ip, ip_hash, geo_city, payload->>'how' AS how, payload->>'flag' AS flag,
               EXTRACT(EPOCH FROM created_at)::INTEGER AS created_ts
        FROM messages
        WHERE channel_id = :cid AND type = 'system' AND event = 'join'
          AND created_at >= :ds::timestamptz AND created_at < :de::timestamptz
        ORDER BY created_at DESC
        LIMIT :lim OFFSET :off
    ");
    $aStmt->bindValue(':cid', $channel);
    $aStmt->bindValue(':ds', $ds);
    $aStmt->bindValue(':de', $de);
    $aStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $aStmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $aStmt->execute();
    $arrivals = $aStmt->fetchAll();

    // Guests who later signed up (GuestLinks): their account, and the first arrival of each account
    // (the guest's first visit, where the "New sign-up" badge goes when the account came after it).
    $links = GuestLinks::accountsFor(array_column(array_filter($arrivals, fn ($a) => $a['user_id'] === null), 'guest_id'));
    $accIds = array_values(array_unique(array_filter(array_merge(array_column($arrivals, 'user_id'), array_column($links, 'user_id')))));
    $firstArrival = [];
    $accounts = [];
    if ($accIds !== []) {
        $in = implode(',', array_fill(0, count($accIds), '?'));
        $st = $pdo->prepare("
            SELECT x.uid, min(x.at) AS first FROM (
                SELECT m.user_id AS uid, m.created_at AS at FROM messages m WHERE m.type = 'system' AND m.event = 'join' AND m.user_id IN ($in)
                UNION ALL
                SELECT gl.user_id, m.created_at FROM user_guest_links gl JOIN messages m ON m.guest_id = gl.guest_id AND m.type = 'system' AND m.event = 'join'
                WHERE gl.user_id IN ($in)
            ) x GROUP BY x.uid
        ");
        $st->execute(array_merge($accIds, $accIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $firstArrival[$r['uid']] = strtotime((string) $r['first']);
        $st = $pdo->prepare("SELECT id, username, display_name, created_at FROM users WHERE id IN ($in)");
        $st->execute($accIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $accounts[$r['id']] = $r;
    }

    $backHref = '/admin/arrivals?from=' . urlencode($from) . '&to=' . urlencode($to) . '&view=' . urlencode($view);
    ?>
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px">
        <h1 class="page-title" style="margin-bottom:0">
            <span class="badge b-info">City</span>
            <?php $chFlag = $isoFlag($ch['country'] ?? ''); if ($chFlag) echo '<span style="margin-right:2px">' . $chFlag . '</span> '; ?><?= htmlspecialchars(people_city($ch['name'] ?? '') ?: '(untitled)', ENT_QUOTES) ?>
            <span style="color:var(--faint);font-size:14px;font-weight:400"><?= number_format($total) ?> arrivals · <?= htmlspecialchars($rangeLabel, ENT_QUOTES) ?></span>
        </h1>
        <a href="<?= $backHref ?>" class="btn btn-secondary btn-sm">← Back</a>
    </div>
    <div style="margin-bottom:16px"></div>

    <div class="table-wrapper">
        <table>
            <thead><tr><th style="width:160px">When</th><th>Who arrived</th><th style="width:150px" title="Country and approximate city of the connection, and a network id (the same id on two rows = the same connection). Full IPs: super admins only, kept 30 days.">From</th><th style="width:150px" title="How this city was chosen. Recorded since 2026-11-27 (older arrivals and older apps: —).">How</th><th style="width:110px">Platform</th><th style="width:90px">Actions</th></tr></thead>
            <tbody>
            <?php if (empty($arrivals)): ?>
                <tr><td colspan="6" class="no-results">No arrivals in this range.</td></tr>
            <?php else:
                // Platform → label + emoji. Unknown/legacy rows (pre-capture) show "—".
                $platformBadge = static function (?string $p): string {
                    return match ($p) {
                        'ios'     => '<span style="color:var(--text);font-size:12px">🍎 iOS</span>',
                        'android' => '<span style="color:var(--text);font-size:12px">🤖 Android</span>',
                        'web'     => '<span style="color:var(--text);font-size:12px">🌐 Web</span>',
                        default   => '<span style="color:var(--faint)">—</span>',
                    };
                };
                // How the city was chosen (the join's payload), in plain words.
                $howLabel = static function (?string $h): string {
                    [$label, $tip] = match ($h) {
                        'ip'     => ['📍 By IP', 'Placed in the city of their connection (home page, no GPS)'],
                        'gps'    => ['🛰 GPS', 'Their phone or browser location'],
                        'link'   => ['🔗 City link', 'Opened a link to this city: its page, an event, a challenge or a plan'],
                        'picked' => ['👆 Picked', 'Chose the city themselves (city picker or switch)'],
                        'saved'  => ['↩ Returning', 'Came back to the city of their last visit'],
                        default  => ['—', 'Not recorded (before 2026-11-27, or an older app)'],
                    };
                    return '<span title="' . htmlspecialchars($tip, ENT_QUOTES) . '" style="font-size:12px;color:' . ($h === null ? 'var(--faint)' : 'var(--text)') . '">' . $label . '</span>';
                };
                $cityCc = strtoupper((string) ($ch['country'] ?? ''));
                foreach ($arrivals as $a):
                $who = $a['nickname'] ?: '(no name)';
                $wasGuest = null;
                $accId = $a['user_id'] ?? ($links[$a['guest_id'] ?? '']['user_id'] ?? null);
                $newSignup = false;
                $deviceOf = null;
                // A guest arrival on a device whose guest id an account used BEFORE this arrival (signed out, an old
                // browser): still a guest, "device of @x". Only a guest who signed up afterwards shows as the account.
                if ($a['user_id'] === null && $accId !== null) {
                    $acc0 = $accounts[$accId] ?? null;
                    if ($acc0 !== null && (int) $acc0['created_at'] < (int) $a['created_ts'] - 60) {
                        $deviceOf = $acc0['username'] ? '@' . $acc0['username'] : $acc0['display_name'];
                        $accId = null;
                    }
                }
                if ($a['user_id'] === null && $accId !== null) {
                    // A guest who later signed up: their handle, "was guest ElectricWolf".
                    $acc = $accounts[$accId] ?? null;
                    $wasGuest = $who;
                    $who = $acc ? ($acc['username'] ? '@' . $acc['username'] : $acc['display_name']) : $who;
                    $newSignup = isset($firstArrival[$accId]) && $firstArrival[$accId] === (int) $a['created_ts']
                        && $acc !== null && (int) $acc['created_at'] >= (int) $a['created_ts'] - 60;
                }
                if ($accId !== null) {
                    $idBadge = '<span class="badge badge-registered" title="An account">Reg.</span>';
                    $profile = '/admin/users/' . urlencode($accId) . '/edit';
                } elseif ($a['guest_id'] !== null) {
                    $idBadge = '<span class="badge badge-guest" title="' . htmlspecialchars($a['guest_id'], ENT_QUOTES) . '">Guest</span>';
                    $profile = null;
                } else { $idBadge = ''; $profile = null; }
                ?>
                <tr>
                    <td style="color:var(--faint);white-space:nowrap">✨ <?= date('M d, H:i', (int) $a['created_ts']) ?></td>
                    <td>
                        <?= $idBadge ?>
                        <?php if ($profile): ?>
                            <a href="<?= $profile ?>" style="color:var(--text);margin-left:4px"><?= htmlspecialchars($who, ENT_QUOTES) ?></a>
                        <?php else: ?>
                            <span style="color:var(--muted);margin-left:4px"><?= htmlspecialchars($who, ENT_QUOTES) ?></span>
                        <?php endif; ?>
                        <?php if ($newSignup): ?><span class="badge b-ok" style="margin-left:4px" title="This guest's first visit; they created an account afterwards">New sign-up</span><?php endif; ?>
                        <?php if ($wasGuest !== null): ?><div style="color:var(--faint);font-size:11px;margin-top:2px">was guest <?= htmlspecialchars($wasGuest, ENT_QUOTES) ?></div><?php endif; ?>
                        <?php if ($deviceOf !== null): ?><div style="color:var(--faint);font-size:11px;margin-top:2px" title="Signed out: this device or browser was used by that account before">device of <?= htmlspecialchars((string) $deviceOf, ENT_QUOTES) ?></div><?php endif; ?>
                    </td>
                    <td style="white-space:nowrap"><?= people_where($a['country'] ?? null, $a['geo_city'] ?? null, $a['ip_hash'] ?? null,
                        DailyProofRepository::bool($a['has_ip']) ? ['message', $a['id']] : null) ?></td>
                    <td style="white-space:nowrap">
                        <?= $howLabel($a['how'] ?? null) ?>
                        <?php if (($a['flag'] ?? null) === 'datacenter'): ?><div><span class="badge" style="background:var(--surface-2);color:var(--bad, #c0392b);font-size:11px" title="From a data centre / cloud / proxy network (a link previewer, a crawler): not a person. Not counted in the dashboard or the city totals.">⚠ Bot network, not counted</span></div><?php endif; ?>
                        <?php if (($a['flag'] ?? null) === 'ip_mismatch'): ?><div><span class="badge" style="background:var(--surface-2);color:var(--bad, #c0392b);font-size:11px" title="Placed by an IP lookup made from another connection than this arrival (another country): a rotating proxy, a VPN switching exits, usually a bot. Not counted in the dashboard or the city totals.">⚠ Other IP, not counted</span></div><?php endif; ?>
                        <?php if ($cityCc !== '' && !empty($a['country']) && strtoupper($a['country']) !== $cityCc): ?>
                            <div><span class="badge" style="background:var(--surface-2);color:var(--muted);font-size:11px" title="Connected from another country than the city's (<?= htmlspecialchars(strtoupper($a['country']), ENT_QUOTES) ?> ≠ <?= htmlspecialchars($cityCc, ENT_QUOTES) ?>): browsing from abroad, travelling, or a VPN">Remote</span></div>
                        <?php endif; ?>
                    </td>
                    <td style="white-space:nowrap"><?= $platformBadge($a['platform'] ?? null) ?></td>
                    <td>
                        <?php if ($a['guest_id'] !== null): ?>
                            <form method="POST" action="/admin/bans/add"
                                  data-confirm="Ban <?= htmlspecialchars($who, ENT_QUOTES) ?> for good?" data-confirm-text="The guest and the IP addresses they arrived or posted from can't post anymore, with no end date. You can lift it on the Bans page." data-confirm-button="Ban">
                                <?= csrf_input() ?>
                                <input type="hidden" name="target" value="guest_fanout">
                                <input type="hidden" name="value" value="<?= htmlspecialchars($a['guest_id'], ENT_QUOTES) ?>">
                                <input type="hidden" name="reason" value="arrival ban">
                                <input type="hidden" name="days" value="0">
                                <button type="submit" class="btn btn-danger btn-sm">Ban</button>
                            </form>
                        <?php else: ?>
                            <span style="color:var(--faint);font-size:11px">-</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($pages > 1): ?>
        <div class="pagination">
            <?php $qs = 'channel=' . urlencode($channel) . '&from=' . urlencode($from) . '&to=' . urlencode($to) . '&view=' . urlencode($view); ?>
            <?php if ($page > 1): ?><a href="?<?= $qs ?>&page=<?= $page - 1 ?>">← Prev</a> <span class="sep">|</span><?php endif; ?>
            <span>Page <span class="current"><?= $page ?></span> of <?= $pages ?></span>
            <?php if ($page < $pages): ?><span class="sep">|</span> <a href="?<?= $qs ?>&page=<?= $page + 1 ?>">Next →</a><?php endif; ?>
        </div>
    <?php endif; ?>

<?php else:
    // ── Range views (2026-12-05 redesign): metrics, then the tabs; Recent arrivals first ──────────────────
    $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
    $pFrom = (new DateTime($from))->modify("-{$days} days")->format('Y-m-d');
    $pDs = $pFrom . ' 00:00:00+07:00';
    $met  = arrivals_metrics($pdo, $ds, $de);
    $prev = arrivals_metrics($pdo, $pDs, $ds);
    $mv = static fn(string $k, array $a): int => (int) ($a[$k] ?? 0);
    $yesterday = (new DateTime($today))->modify('-1 day')->format('Y-m-d');
    $presets = [
        'Today'     => [$today, $today],
        'Yesterday' => [$yesterday, $yesterday],
        '7 days'    => [(new DateTime($today))->modify('-6 days')->format('Y-m-d'), $today],
        '30 days'   => [(new DateTime($today))->modify('-29 days')->format('Y-m-d'), $today],
    ];
    $tabHref = static fn(string $v): string => '/admin/arrivals?' . http_build_query(['from' => $from, 'to' => $to, 'view' => $v]);
    $prevLabel = $days === 1 ? 'the day before' : "the {$days} days before";
    ?>
    <?= ui_page_head('Growth', 'Arrivals', 'People who opened Hilads in a city ("X arrived" in the city chat): who they are, where they came from, and whether they played.') ?>

    <!-- Range: presets, then a custom From / To -->
    <form method="GET" action="/admin/arrivals" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:16px">
        <nav class="seg" aria-label="Range">
            <?php foreach ($presets as $label => [$pf, $pt]): ?>
                <a href="<?= ui_e('/admin/arrivals?' . http_build_query(['from' => $pf, 'to' => $pt, 'view' => $view])) ?>"<?= $from === $pf && $to === $pt ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </nav>
        <span style="color:var(--faint);font-size:13px;font-weight:600;margin-left:6px">From</span>
        <input type="date" name="from" value="<?= ui_e($from) ?>" max="<?= $today ?>" onchange="this.form.submit()" onclick="if(this.showPicker)this.showPicker()"
               style="background:var(--surface);border:1px solid var(--line);color:var(--text);border-radius:6px;padding:6px 8px;font-size:13px" aria-label="From">
        <span style="color:var(--faint);font-size:13px;font-weight:600">to</span>
        <input type="date" name="to" value="<?= ui_e($to) ?>" max="<?= $today ?>" onchange="this.form.submit()" onclick="if(this.showPicker)this.showPicker()"
               style="background:var(--surface);border:1px solid var(--line);color:var(--text);border-radius:6px;padding:6px 8px;font-size:13px" aria-label="To">
        <input type="hidden" name="view" value="<?= ui_e($view) ?>">
        <span style="color:var(--faint);font-size:12px">UTC+7 · compared with <?= $prevLabel ?></span>
    </form>

    <!-- Metrics: internal people, test accounts and suspect arrivals left out. The list first (owner, 2026-12-26):
         the tiles show with the stats views (By city, Per day, Sources), not above Recent arrivals. -->
    <?php if ($view !== 'recent'): ?>
    <div class="grid kpis arr-kpis" style="margin-bottom:18px">
        <div class="card kpi" title="Different people (an account, else a guest) who arrived in a city. Internal people, test / demo / review accounts and suspect arrivals left out.">
            <div class="label">People arrived</div><div class="value num"><?= number_format($mv('people', $met)) ?></div><?= arrivals_delta($mv('people', $met), $mv('people', $prev)) ?>
            <div class="tile-note"><?= number_format($mv('guests', $met)) ?> guests · <?= number_format($mv('accounts', $met)) ?> accounts</div></div>
        <div class="card kpi" title="Devices whose first arrival ever is in this range (a new guest id). The rest of the people came back.">
            <div class="label">First visits</div><div class="value num"><?= number_format($mv('first_visits', $met)) ?></div><?= arrivals_delta($mv('first_visits', $met), $mv('first_visits', $prev)) ?>
            <div class="tile-note"><?= number_format(max(0, $mv('people', $met) - $mv('first_visits', $met))) ?> returning</div></div>
        <div class="card kpi" title="Accounts created in this range (test / demo / review and internal accounts left out).">
            <div class="label">Sign-ups</div><div class="value num"><?= number_format($mv('signups', $met)) ?></div><?= arrivals_delta($mv('signups', $met), $mv('signups', $prev)) ?>
            <div class="tile-note"><?= $mv('people', $met) > 0 && $mv('signups', $met) <= $mv('people', $met) ? round($mv('signups', $met) / $mv('people', $met) * 100) . '% of people' : 'accounts created' ?></div></div>
        <div class="card kpi" title="People who arrived and posted a photo in this range (guests can't post: only with an account).">
            <div class="label">Played</div><div class="value num"><?= number_format($mv('played', $met)) ?></div><?= arrivals_delta($mv('played', $met), $mv('played', $prev)) ?>
            <div class="tile-note"><?= $mv('people', $met) > 0 ? round($mv('played', $met) / $mv('people', $met) * 100) . '% of people' : '–' ?></div></div>
        <div class="card kpi" title="Hilads cities with at least one arrival, and the countries people connected from.">
            <div class="label">Cities</div><div class="value num"><?= number_format($mv('cities', $met)) ?></div><?= arrivals_delta($mv('cities', $met), $mv('cities', $prev)) ?>
            <div class="tile-note"><?= number_format($mv('countries', $met)) ?> countries</div></div>
        <?php $topSrc = null; foreach ($met['sources'] ?? [] as $sr) { if (!in_array($sr['key'], ['app', 'direct', 'unknown'], true)) { $topSrc = $sr; break; } } ?>
        <a class="card kpi" href="<?= ui_e($tabHref('sources')) ?>" title="People by where they came from: the campaign of the visit (web), else the account's sign-up campaign. Opens the Sources tab.">
            <div class="label">Top campaign</div><div class="value" style="font-size:20px;margin-top:8px"><?= $topSrc ? ui_e($topSrc['key']) : '<span class="faint">none</span>' ?></div>
            <div class="tile-note"><?= $topSrc ? number_format($topSrc['n']) . ' people' : 'no campaign traffic' ?></div></a>
    </div>
    <?php endif; ?>

    <?= ui_tabs([
        ['Recent arrivals', $tabHref('recent'), null, $view === 'recent'],
        ['By city', $tabHref('sum'), $mv('cities', $met), $view === 'sum'],
        ['Per day', $tabHref('daily'), null, $view === 'daily'],
        ['Sources', $tabHref('sources'), null, $view === 'sources'],
    ], 'Arrivals view') ?>
    <div style="height:14px"></div>

    <?php
    if ($view === 'recent'):
        // The latest arrivals of every city in the range (filters, Load more, 60 s refresh).
        $cityOptions = $pdo->prepare("
            SELECT c.id, c.name, ci.country, COUNT(*) AS n
            FROM messages m JOIN channels c ON c.id = m.channel_id LEFT JOIN cities ci ON ci.channel_id = c.id
            WHERE m.type = 'system' AND m.event = 'join' AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz
            GROUP BY c.id, c.name, ci.country ORDER BY n DESC LIMIT 200
        ");
        $cityOptions->execute([':ds' => $ds, ':de' => $de]);
        $aMode = ArrivalAlerts::mode();
        $aHour = AdminSeen::digestHour('arrivals');
        $aAuto = AdminSeen::autoDigestDate('arrivals');
        $sgn = static fn(int $ts): string => (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'))->format('M j, H:i');
        ?>
        <?= flash_html() ?>
        <div class="card" style="padding:12px 14px;margin:0 0 12px">
            <p style="margin:0 0 8px">
                <?php if ($arrivalsSeenTs > 0): ?>
                    <b><?= $arrivalsNew ?> new arrival<?= $arrivalsNew === 1 ? '' : 's' ?></b> since your last visit (<?= ui_e($sgn($arrivalsSeenTs)) ?> Saigon)<?= $arrivalsNew > 0 ? ', highlighted below' : '' ?>.
                <?php else: ?>
                    From now on, the arrivals since your last visit are counted on "Arrivals" in the menu and highlighted here.
                <?php endif; ?>
                <span style="color:var(--faint);font-size:12px">Internal and test people, and arrivals marked "not counted", never count.</span>
            </p>
            <form method="POST" action="/admin/arrivals" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:0">
                <?= csrf_input() ?>
                <span>Alerts to your phone:</span>
                <?php foreach (['off' => 'Off', 'every' => 'Every arrival', 'digest' => 'Daily digest'] as $k => $l): ?>
                    <label><input type="radio" name="mode" value="<?= $k ?>"<?= $aMode === $k ? ' checked' : '' ?>> <?= $l ?></label>
                <?php endforeach; ?>
                <label>digest at <select name="hour"><?php for ($h = 0; $h < 24; $h++): ?><option value="<?= $h ?>"<?= $h === $aHour ? ' selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option><?php endfor; ?></select> Saigon</label>
                <button type="submit" class="btn btn-sm">Save</button>
            </form>
            <p style="margin:6px 0 0;color:var(--faint);font-size:12px">Every arrival: one push each, to your account only. Past <?= ArrivalAlerts::AUTO_DIGEST_AFTER ?> in a day (Saigon) the pushes stop until midnight and that day goes into a digest at <?= sprintf('%02d:00', $aHour) ?>.</p>
            <?php if ($aAuto !== null && $aAuto === AdminSeen::today()): ?>
                <p class="flash" style="margin:8px 0 0;background:var(--warn-soft);color:var(--text)">More than <?= ArrivalAlerts::AUTO_DIGEST_AFTER ?> arrivals today: switched to the daily digest (<?= sprintf('%02d:00', $aHour) ?> Saigon) for the rest of the day. Every arrival again tomorrow.</p>
            <?php endif; ?>
        </div>
        <?php
        $raFilters = recent_arrivals_filters($_GET, $ds, $de);
        $raFilters['seen'] = $arrivalsSeenTs;
        echo recent_arrivals_section($pdo, $raFilters, $from, $to, 'recent', $cityOptions->fetchAll(PDO::FETCH_ASSOC));

    elseif ($view === 'sources'):
        // Where people came from, and on what.
        $people = $mv('people', $met);
        $srcLabel = static fn(string $k): string => match ($k) {
            'app' => '📱 App', 'direct' => '🌐 Direct (web)', 'unknown' => '<span class="faint">Unknown (web, before 2026-12-05)</span>',
            default => ui_e($k),
        };
        ?>
        <div class="grid cols-3">
            <div class="card card-pad"><h2 style="margin:0 0 10px;font-size:15px">Sources</h2>
                <?= arrivals_bars(array_map(static fn($r) => [$srcLabel($r['key']), $r['n']], $met['sources'] ?? []), $people) ?>
                <p class="faint" style="font-size:12px;margin:10px 0 0">The campaign of the web visit (utm_source), else the account's sign-up campaign. A person can count in two sources.</p></div>
            <div class="card card-pad"><h2 style="margin:0 0 10px;font-size:15px">Platforms</h2>
                <?= arrivals_bars(array_map(static fn($r) => [people_platform($r['key']), $r['n']], $met['platforms'] ?? []), $people) ?></div>
            <div class="card card-pad"><h2 style="margin:0 0 10px;font-size:15px">Connected from</h2>
                <?= arrivals_bars(array_map(static fn($r) => [people_flag($r['key']) . ' ' . ui_e($r['key']), $r['n']], $met['countries_top'] ?? []), $people) ?></div>
        </div>
    <?php
    elseif ($view === 'daily'):
        // Per-(city, UTC-day) counts pivoted in PHP.
        $stmt = $pdo->prepare("
            SELECT c.id, c.name, ci.country,
                   (m.created_at AT TIME ZONE 'Asia/Ho_Chi_Minh')::date AS day,
                   COUNT(m.id) AS cnt
            FROM channels c
            JOIN messages m ON m.channel_id = c.id
            LEFT JOIN cities ci ON ci.channel_id = c.id
            WHERE c.type = 'city'
              AND m.type = 'system' AND m.event = 'join' AND (m.payload IS NULL OR m.payload->>'flag' IS NULL)
              AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz
            GROUP BY c.id, c.name, ci.country, day
        ");
        $stmt->execute([':ds' => $ds, ':de' => $de]);
        $rows = $stmt->fetchAll();

        $daily = []; $dayTotals = []; $cityTotals = []; $cityName = []; $cityFlag = [];
        foreach ($rows as $r) {
            $cid = $r['id']; $day = $r['day']; $cnt = (int) $r['cnt'];
            $daily[$day][$cid] = $cnt;
            $dayTotals[$day]   = ($dayTotals[$day] ?? 0) + $cnt;
            $cityTotals[$cid]  = ($cityTotals[$cid] ?? 0) + $cnt;
            $cityName[$cid]    = people_city($r['name']);
            $cityFlag[$cid]    = $isoFlag($r['country'] ?? '');
        }
        arsort($cityTotals);
        $cityColor = [];
        $i = 0;
        foreach ($cityTotals as $cid => $t) { $cityColor[$cid] = $PALETTE[$i % count($PALETTE)]; $i++; }
        $maxDayTotal = $dayTotals ? max($dayTotals) : 0;
        $grandTotal  = array_sum($cityTotals);
        ?>
        <p style="color:var(--faint);font-size:13px;margin:0 0 12px"><?= count($cityTotals) ?> cities · <?= number_format($grandTotal) ?> arrivals · <?= htmlspecialchars($rangeLabel, ENT_QUOTES) ?> (UTC+7)</p>

        <?php if (empty($cityTotals)): ?>
            <p class="no-results" style="padding:30px 0">No arrivals in this range.</p>
        <?php else:
            $legendHref = static fn(string $id): string =>
                '/admin/arrivals?channel=' . urlencode($id) . '&from=' . urlencode($from) . '&to=' . urlencode($to);
            $segHref = static fn(string $id, string $day): string =>
                '/admin/arrivals?channel=' . urlencode($id) . '&from=' . urlencode($day) . '&to=' . urlencode($day);
            include __DIR__ . '/_daily_stacked_chart.php';
        endif; ?>

    <?php else:
        // Accumulation: sum per city over the whole range.
        $cityStmt = $pdo->prepare("
            SELECT c.id, c.name, ci.country,
                   COUNT(m.id)        AS cnt,
                   MAX(m.created_at)  AS last_at
            FROM channels c
            JOIN messages m ON m.channel_id = c.id
            LEFT JOIN cities ci ON ci.channel_id = c.id
            WHERE c.type = 'city'
              AND m.type = 'system' AND m.event = 'join' AND (m.payload IS NULL OR m.payload->>'flag' IS NULL)
              AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz
            GROUP BY c.id, c.name, ci.country
            ORDER BY cnt DESC, c.name ASC
        ");
        $cityStmt->execute([':ds' => $ds, ':de' => $de]);
        $cities = $cityStmt->fetchAll();
        foreach ($cities as &$cr) { $cr['name'] = people_city($cr['name']); } unset($cr);   // Hilads names ("Saigon")
        $totalArr = 0;
        foreach ($cities as $r) { $totalArr += (int) $r['cnt']; }
        // One colour per city (by rank).
        $barColors = [];
        $i = 0;
        foreach ($cities as $r) { $barColors[$r['id']] = $PALETTE[$i % count($PALETTE)]; $i++; }
        ?>
        <p style="color:var(--faint);font-size:13px;margin:0 0 12px"><?= count($cities) ?> cities · <?= number_format($totalArr) ?> arrivals · <?= htmlspecialchars($rangeLabel, ENT_QUOTES) ?> (UTC+7)</p>

        <?php
        // A bar filters Recent arrivals to its city (the table's "Who arrived →" still opens the city detail).
        $chartLink = static fn(string $id): string =>
            '/admin/arrivals?' . http_build_query(['from' => $from, 'to' => $to, 'view' => 'recent', 'ra_city' => $id]) . '#recent';
        include __DIR__ . '/_city_bar_chart.php';
        ?>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr><th>City</th><th style="width:120px">Arrivals</th><th style="width:150px">Last arrival</th><th style="width:130px">Actions</th></tr>
                </thead>
                <tbody>
                <?php if (empty($cities)): ?>
                    <tr><td colspan="4" class="no-results">No city had arrivals in this range.</td></tr>
                <?php else: foreach ($cities as $c):
                    $lastTs = $c['last_at'] ? strtotime($c['last_at']) : 0;
                    ?>
                    <tr>
                        <td>
                            <span style="width:10px;height:10px;border-radius:3px;background:<?= $barColors[$c['id']] ?>;display:inline-block;margin-right:6px"></span>
                            <?php $cFlag = $isoFlag($c['country'] ?? ''); if ($cFlag) echo '<span style="margin-right:4px">' . $cFlag . '</span>'; ?>
                            <strong><?= htmlspecialchars(people_city($c['name'] ?? '') ?: '(untitled)', ENT_QUOTES) ?></strong>
                        </td>
                        <td><strong style="color:var(--text);font-size:15px"><?= number_format((int) $c['cnt']) ?></strong></td>
                        <td style="color:var(--faint);white-space:nowrap"><?= $lastTs ? date('M d, H:i', $lastTs) : '-' ?></td>
                        <td><a href="/admin/arrivals?channel=<?= urlencode($c['id']) ?>&from=<?= urlencode($from) ?>&to=<?= urlencode($to) ?>" class="btn btn-primary btn-sm">Who arrived →</a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

<?php endif; ?>
</div>
<?php
admin_foot();
