<?php

declare(strict_types=1);

// Growth › First session (owner, 2026-12-25): do new players post on day one, and where do they stop?
// Numbers: AdminFirstSession (the one source of the Dashboard tile, this page and the daily report).

admin_require_login();

// The daily report reads the same lines (?format=report, plain text).
if (($_GET['format'] ?? '') === 'report') {
    header('Content-Type: text/plain; charset=utf-8');
    echo implode("\n", AdminFirstSession::reportLines()) . "\n";
    exit;
}

$self  = '/admin/first-session';

// "I've seen it" (2026-12-25): hides the menu's alert sign until the figures change or the next Saigon day.
if ($method === 'POST') {
    csrf_verify();
    if (($_POST['do'] ?? '') === 'ack') AdminFirstSession::acknowledge(admin_actor());
    admin_redirect($self . (isset($_GET['since']) ? '?since=' . rawurlencode((string) $_GET['since']) : ''));
}
$days  = 30;
$today = AdminSignups::today();
$from  = AdminSignups::shift($today, -($days - 1));
$n     = fn ($v) => number_format((int) $v);
$pc    = fn (?float $r): string => $r === null ? '–' : round($r * 100) . '%';
$of    = fn (int $part, int $all): string => $all > 0 ? round(100 * $part / $all) . '%' : '–';
$error = null;
try {
    $acc    = AdminFirstSession::accounts($from, $today);
    $ev     = AdminFirstSession::events($acc);
    $evErr  = $ev['error'] ?? null;
    $rows   = AdminFirstSession::funnel($acc, $ev, $days);
    $tile   = AdminFirstSession::tile();
    $hours  = AdminFirstSession::hours($acc);
    $marks  = AdminFirstSession::marks($from);
    $regs   = AdminFirstSession::regularsByDay($days);
    $contest = AdminFirstSession::contest();
    $alert  = AdminFirstSession::alertState();
    $hoursF = AdminFirstSession::hoursFunnel($acc, $ev);
    $avg3   = AdminFirstSession::trailing($rows, 3);
    $avg7   = AdminFirstSession::trailing($rows, 7);
    $latest = AdminFirstSession::latestUpdate();
    $launch = AdminFirstSession::launches(14);
    // "Since": ?since=YYYY-MM-DDTHH:MM (UTC), default the latest app update that phones ran.
    $sinceIn = (string) ($_GET['since'] ?? '');
    $sinceTs = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $sinceIn) ? (int) strtotime($sinceIn . ':00 UTC') : ($latest['at'] ?? null);
    $sinceRow = $sinceTs ? AdminFirstSession::since($acc, $ev, $sinceTs) : null;
} catch (\Throwable $e) {
    error_log('[first-session] ' . $e->getMessage());
    $error = 'Could not load: ' . $e->getMessage();
}
$entryOf = fn (array $a): string => isset($ev[$a['id']]) ? (string) ($ev[$a['id']]['entry'] ?: 'unknown') : 'unknown';

admin_head('First session');
admin_nav($self);
echo '<div class="admin-main">';
echo ui_page_head('Growth', 'First session', 'Do new players post on day one? Real players only: deleted, seeded, demo, store review, internal and test accounts, contest testers, @hilads and @jaclette left out (the same accounts as Admin › Users). Saigon days (UTC+7). Accounts and photos from the database; the columns marked "event" come from PostHog app events and show a dash on days before the event existed.');
if ($error) { echo '<div class="flash flash-error">' . ui_e($error) . '</div></div>'; admin_foot(); return; }
if ($evErr) echo '<div class="flash flash-error">Event columns unavailable: ' . ui_e($evErr) . '</div>';
$w = $tile['window'] ?? null;
if ($w && $w['state'] === 'red'): ?>
<div class="callout bad" style="margin-bottom:16px;align-items:center">
    <div style="flex:1"><b>Alert:</b> <?= $n($w['posted']) ?> of the <?= $n($w['n']) ?> latest new accounts posted within 3 hours, against <?= $pc($w['ref']) ?> for the other accounts of the last 7 days (<?= $n($w['refPosted']) ?> of <?= $n($w['refN']) ?>). The latest accounts: created since <?= ui_e((new DateTimeImmutable('@' . $w['since']))->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'))->format('M j, H:i')) ?> Saigon, each at least 3 hours old.</div>
    <?php if (!$alert['acked']): ?><form method="POST" action="<?= ui_e($self) ?>" style="margin:0"><?= csrf_input() ?><button class="btn btn-sm" name="do" value="ack">I've seen it</button></form>
    <?php else: ?><span class="hint" style="margin:0">Seen: the menu sign comes back when the figures change or tomorrow.</span><?php endif; ?>
</div>
<?php endif; ?>
<div class="grid kpis" style="margin-bottom:16px">
    <div class="card kpi"><div class="label">Posted on day one, 7 days</div><div class="value num"><?= $pc($tile['week']['rate'] ?? null) ?></div>
        <div class="tile-note"><?= $n($tile['week']['posted'] ?? 0) ?> of <?= $n($tile['week']['n'] ?? 0) ?> accounts at least 24 h old, posted within 24 hours</div></div>
    <div class="card kpi"><div class="label">Today so far</div><div class="value num"><?= $pc($tile['today']['rate'] ?? null) ?></div>
        <div class="tile-note"><?= $n($tile['today']['posted'] ?? 0) ?> of <?= $n($tile['today']['n'] ?? 0) ?> accounts created today</div></div>
    <div class="card kpi"><div class="label">Yesterday</div><div class="value num"><?= $pc($tile['yesterday']['rate'] ?? null) ?></div>
        <div class="tile-note"><?= $n($tile['yesterday']['posted'] ?? 0) ?> of <?= $n($tile['yesterday']['n'] ?? 0) ?><?= !empty($tile['yesterday']['open']) ? ' · some still within 24 h' : '' ?></div></div>
    <div class="card kpi"><div class="label">Averages</div><div class="value num"><?= $pc($tile['avg3'] ?? null) ?></div>
        <div class="tile-note">3 days (today so far included) · 7 days <?= $pc($tile['avg7'] ?? null) ?></div></div>
    <div class="card kpi"><div class="label">Within 3 hours, latest <?= AdminFirstSession::WINDOW ?> accounts</div>
        <div class="value num" style="<?= ($w['state'] ?? '') === 'red' ? 'color:var(--bad)' : (($w['state'] ?? '') === 'grey' ? 'color:var(--muted)' : '') ?>"><?= ($w['state'] ?? 'grey') === 'grey' ? '–' : $pc($w['rate']) ?></div>
        <div class="tile-note"><?= ($w['state'] ?? 'grey') === 'grey' ? 'too few to judge (' . $n($w['n'] ?? 0) . ' accounts at least 3 h old in 7 days)' : $n($w['posted']) . ' of ' . $n($w['n']) . ' · the other accounts of 7 days: ' . $pc($w['ref']) ?></div></div>
    <div class="card kpi"><div class="label">Within 3 hours, today</div>
        <div class="value num" style="<?= ($tile['state'] ?? '') === 'red' ? 'color:var(--danger,#d33)' : (($tile['state'] ?? '') === 'grey' ? 'color:var(--muted)' : '') ?>"><?= ($tile['state'] ?? '') === 'grey' ? '–' : $pc($tile['today3h']['rate'] ?? null) ?></div>
        <div class="tile-note"><?= ($tile['state'] ?? '') === 'grey' ? 'too few to judge (' . $n($tile['today3h']['eligible'] ?? 0) . ' accounts at least 3 h old)' : $n($tile['today3h']['posted'] ?? 0) . ' of ' . $n($tile['today3h']['eligible'] ?? 0) . ' · 7 days: ' . $pc($tile['week3h'] ?? null) ?></div></div>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Day-one rate, 30 days</h3>
    <p class="hint" style="margin:0 0 10px">Accounts created that day that posted within 24 hours (today: posted so far). Marks: app updates (first day phones ran them, 3 phones or more) and Render deploys<?= getenv('RENDER_API_KEY') ? '' : ' (recorded from 2026-12-25 on; set RENDER_API_KEY and RENDER_SERVICE_ID in Render for the earlier ones)' ?>.</p>
    <?php $chart = array_reverse($rows); $byDayMarks = []; foreach ($marks as $m) $byDayMarks[$m['day']][] = $m; ?>
    <div style="display:flex;align-items:flex-end;gap:3px;height:180px;border-bottom:1px solid var(--line);padding-top:24px;position:relative">
    <?php foreach ($chart as $r): $rate = $r['created'] ? ($r['day'] === $today ? $r['posted'] : $r['within24h']) / $r['created'] : null; $dm = $byDayMarks[$r['day']] ?? []; ?>
        <div style="flex:1;height:100%;position:relative;display:flex;flex-direction:column;justify-content:flex-end" title="<?= ui_e($r['day'] . ': ' . $pc($rate) . ' (' . ($r['day'] === $today ? $r['posted'] : $r['within24h']) . '/' . $r['created'] . ')' . ($dm ? "\n" . implode("\n", array_column($dm, 'label')) : '')) ?>">
            <?php foreach ($dm as $i => $m): ?><div style="position:absolute;top:<?= -20 + 0 * $i ?>px;bottom:0;left:<?= $m['kind'] === 'app' ? '30' : '70' ?>%;border-left:2px dashed <?= $m['kind'] === 'app' ? 'var(--accent,#e86520)' : 'var(--muted,#888)' ?>"></div><?php endforeach; ?>
            <?php if ($dm): ?><div style="position:absolute;top:-22px;left:0;font-size:10px;white-space:nowrap"><?= implode('', array_map(fn ($m) => $m['kind'] === 'app' ? 'A' : 'R', $dm)) ?></div><?php endif; ?>
            <div style="height:<?= $rate === null ? 0 : max(2, round(100 * $rate)) ?>%;background:<?= $r['created'] < AdminFirstSession::MIN_ACCOUNTS ? 'var(--line-strong,#bbb)' : 'var(--accent,#e86520)' ?>;border-radius:3px 3px 0 0"></div>
        </div>
    <?php endforeach; ?>
    <?php $cn = count($chart); $line = function (array $avg) use ($chart, $cn): string {
        $pts = [];
        foreach ($chart as $i => $r) { $v = $avg[$r['day']] ?? null; if ($v !== null) $pts[] = round(($i + 0.5) * 100 / $cn, 2) . ',' . round(100 - 100 * $v, 2); }
        return implode(' ', $pts);
    }; ?>
    <svg viewBox="0 0 100 100" preserveAspectRatio="none" style="position:absolute;left:0;right:0;bottom:0;height:calc(100% - 24px);width:100%;pointer-events:none" aria-hidden="true">
        <polyline fill="none" stroke="var(--info)" stroke-width="2" vector-effect="non-scaling-stroke" points="<?= $line($avg3) ?>"/>
        <polyline fill="none" stroke="var(--text)" stroke-width="2" stroke-dasharray="5 3" vector-effect="non-scaling-stroke" points="<?= $line($avg7) ?>"/>
    </svg>
    </div>
    <div style="display:flex;justify-content:space-between" class="hint"><span><?= ui_e($from) ?></span><span>Line: 3-day average · dashed: 7-day average (accounts pooled) · A = app update · R = Render deploy · grey bar = under <?= AdminFirstSession::MIN_ACCOUNTS ?> accounts</span><span><?= ui_e($today) ?></span></div>
    <?php if ($marks): ?><details style="margin-top:8px"><summary class="hint">The marks</summary><ul style="margin:6px 0 0 18px">
        <?php foreach ($marks as $m): ?><li><?= ui_e($m['day'] . ' · ' . $m['label']) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Since the last app update</h3>
    <form class="toolbar" method="GET" action="<?= ui_e($self) ?>" style="margin:0 0 8px">
        <span class="hint" style="margin:0">Accounts created since</span>
        <input class="input" type="datetime-local" name="since" value="<?= $sinceTs ? gmdate('Y-m-d\TH:i', $sinceTs) : '' ?>">
        <span class="hint" style="margin:0">UTC</span><button class="btn btn-sm" type="submit">Show</button>
        <?php if ($sinceIn !== ''): ?><a class="btn btn-sm btn-ghost" href="<?= ui_e($self) ?>">The last update</a><?php endif; ?>
    </form>
    <p class="hint" style="margin:0 0 8px"><?php if ($sinceIn === '' && $latest): ?>Default: the latest app update that 3 phones or more ran (<?= ui_e($latest['label']) ?>, first seen <?= ui_e(gmdate('M j, H:i', $latest['at'])) ?> UTC). Pick the update that touched the first session if it is an older one.<?php elseif ($sinceIn === ''): ?>No app update found in the last 7 days: pick a start.<?php else: ?>Start picked by hand.<?php endif; ?></p>
    <?php if ($sinceRow): ?>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th></th><th>Created</th><?php foreach (AdminFirstSession::EVENT_STEPS as [$label]): ?><th><?= ui_e($label) ?> <span class="hint">event</span></th><?php endforeach; ?><th>Posted</th><th>Within 3 h <span class="hint">of accounts 3 h old</span></th></tr></thead>
        <tbody><tr><td>All</td><td class="num"><?= $n($sinceRow['created']) ?></td>
            <?php foreach (array_keys(AdminFirstSession::EVENT_STEPS) as $k): ?><td class="num"><?= $sinceRow[$k] === null ? '–' : $n($sinceRow[$k]) . ' <span class="hint">' . $of($sinceRow[$k], $sinceRow['created']) . '</span>' ?></td><?php endforeach; ?>
            <td class="num"><?= $n($sinceRow['posted']) ?> <span class="hint"><?= $of($sinceRow['posted'], $sinceRow['created']) ?></span></td>
            <td class="num"><?= $n($sinceRow['old3hPosted3h']) ?>/<?= $n($sinceRow['old3h']) ?> <span class="hint"><?= $of($sinceRow['old3hPosted3h'], $sinceRow['old3h']) ?></span></td></tr>
        <?php foreach ($sinceRow['byPlatform'] as $pf => $v): ?><tr><td><?= ui_e($pf) ?></td><td class="num"><?= $n($v['n']) ?></td><?php foreach (AdminFirstSession::EVENT_STEPS as $_): ?><td></td><?php endforeach; ?>
            <td class="num"><?= $n($v['posted']) ?> <span class="hint"><?= $of($v['posted'], $v['n']) ?></span></td><td class="num"><?= $n($v['old3hPosted3h']) ?>/<?= $n($v['old3h']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    <?php if ($sinceRow['created'] < AdminFirstSession::MIN_ACCOUNTS): ?><p class="hint" style="margin:6px 0 0">Under <?= AdminFirstSession::MIN_ACCOUNTS ?> accounts: too few to conclude.</p><?php endif; ?>
    <?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">By sign-up day</h3>
    <p class="hint" style="margin:0 0 10px">Counts, and each step's rate of the accounts created. "Event" columns: the first 24 hours after sign-up, from app events.</p>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th>Day</th><th>Created</th>
            <?php foreach (AdminFirstSession::EVENT_STEPS as [$label]): ?><th><?= ui_e($label) ?> <span class="hint">event</span></th><?php endforeach; ?>
            <th>Posted</th><th>Within 3 h</th><th>Within 24 h</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr><td><?= ui_e($r['day']) ?></td><td class="num"><?= $n($r['created']) ?></td>
                <?php foreach (array_keys(AdminFirstSession::EVENT_STEPS) as $k): ?>
                    <td class="num"><?= $r[$k] === null ? '–' : $n($r[$k]) . ' <span class="hint">' . $of($r[$k], $r['created']) . '</span>' ?></td>
                <?php endforeach; ?>
                <td class="num"><?= $n($r['posted']) ?> <span class="hint"><?= $of($r['posted'], $r['created']) ?></span></td>
                <td class="num"><?= $n($r['within3h']) ?> <span class="hint"><?= $of($r['within3h'], $r['created']) ?></span></td>
                <td class="num"><?= $n($r['within24h']) ?> <span class="hint"><?= $of($r['within24h'], $r['created']) ?></span><?= $r['open24h'] ? ' <span class="hint">open</span>' : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;margin-bottom:16px">
<?php foreach (['Platform' => fn ($a) => $a['platform'], 'Entry point (event)' => $entryOf, 'Ad source' => fn ($a) => $a['ad'], 'App language' => fn ($a) => $a['lang']] as $title => $key):
    $sp = AdminFirstSession::split($acc, $key); ?>
    <div class="card"><h3 style="margin:0 0 8px"><?= ui_e($title) ?></h3>
        <p class="hint" style="margin:0 0 6px">Accounts at least 24 h old, last 30 days: posted within 24 h.</p>
        <table class="data"><tbody>
        <?php foreach (array_slice($sp, 0, 12, true) as $k => $v): ?>
            <tr><td><?= ui_e($k) ?></td><td class="num"><?= $n($v['posted']) ?>/<?= $n($v['n']) ?></td><td class="num"><b><?= $v['n'] < AdminFirstSession::MIN_ACCOUNTS ? '<span class="hint">' . $pc($v['rate']) . '</span>' : $pc($v['rate']) ?></b></td></tr>
        <?php endforeach; ?>
        <?php if (!$sp): ?><tr><td class="hint">No accounts.</td></tr><?php endif; ?>
        </tbody></table></div>
<?php endforeach; ?>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Today, hour by hour</h3>
    <p class="hint" style="margin:0 0 6px">Saigon hours, by the hour the account was created. Event rows: within its first 24 hours.</p>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th>Hour</th><?php for ($h = 0; $h < 24; $h++): ?><th class="num"><?= $h ?></th><?php endfor; ?></tr></thead>
        <tbody>
            <tr><td>Created</td><?php foreach ($hoursF as $h): ?><td class="num"><?= $h['created'] ?: '' ?></td><?php endforeach; ?></tr>
            <?php foreach (AdminFirstSession::EVENT_STEPS as $k => [$label]): ?><tr><td><?= ui_e($label) ?> <span class="hint">event</span></td><?php foreach ($hoursF as $h): ?><td class="num"><?= $h[$k] === null ? '–' : ($h[$k] ?: '') ?></td><?php endforeach; ?></tr><?php endforeach; ?>
            <tr><td>Posted</td><?php foreach ($hours as $h): ?><td class="num"><?= $h['posted'] ?: '' ?></td><?php endforeach; ?></tr>
            <tr><td>Within 3 h</td><?php foreach ($hours as $h): ?><td class="num"><?= $h['within3h'] ?: '' ?></td><?php endforeach; ?></tr>
        </tbody>
    </table></div>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Today's new accounts that haven't posted</h3>
    <p class="hint" style="margin:0 0 10px">No email shown. Entry point, last screen and time spent: app events (time = first to last event in its first 24 hours).</p>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th>Player</th><th>Created</th><th>Platform</th><th>Entry point <span class="hint">event</span></th><th>Last screen <span class="hint">event</span></th><th>Time spent <span class="hint">event</span></th></tr></thead>
        <tbody>
        <?php $none = true; foreach (array_reverse($acc) as $a): if ($a['day'] !== $today || $a['posted']) continue; $none = false; $x = $ev[$a['id']] ?? null; ?>
            <tr><td><a href="/admin/users/<?= rawurlencode($a['id']) ?>/edit"><?= $a['username'] ? '@' . ui_e($a['username']) : ui_e(substr($a['id'], 0, 8)) ?></a></td>
                <td><?= ui_e((new DateTimeImmutable('@' . $a['created']))->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'))->format('H:i')) ?></td>
                <td><?= ui_e($a['platform']) ?></td>
                <td><?= $x ? ui_e((string) ($x['entry'] ?: '–')) : '–' ?></td>
                <td><?= $x ? ui_e((string) ($x['last_screen'] ?: '–')) : '–' ?></td>
                <td class="num"><?= $x && $x['secs'] !== null && (int) $x['secs'] >= 0 ? ui_e(gmdate((int) $x['secs'] >= 3600 ? 'G\h i\m' : 'i\m s\s', max(0, (int) $x['secs']))) : '–' ?></td></tr>
        <?php endforeach; ?>
        <?php if ($none): ?><tr><td colspan="6" class="hint">None so far.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Launch time to the first screen</h3>
    <p class="hint" style="margin:0 0 10px">Every app start of real players (PostHog): the native launch (app_launch_ms, the wait for an update included) plus our boot (to the first screen). Stuck at the cap: the native launch reached <?= AdminFirstSession::LAUNCH_CAP_MS / 1000 ?> s, the 10-second update wait ran out. No screen: our code started but no screen followed. Abandoned: a start that never reached our code (sent from Dec 25's update on). Under 10 launches: too few to conclude.</p>
    <?php if (isset($launch['error'])): ?><p class="hint"><?= ui_e($launch['error']) ?></p><?php else:
        $sec = fn ($ms) => $ms === null ? '–' : number_format($ms / 1000, 1) . ' s'; ?>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th>Day</th><?php foreach (['Android', 'iOS'] as $os): ?><th class="num"><?= $os ?> launches</th><th class="num">median</th><th class="num">slowest 10%</th><th class="num">at the cap</th><th class="num">no screen</th><th class="num">abandoned</th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($launch['days'] as $d => $byOs): ?><tr><td><?= ui_e($d) ?></td>
            <?php foreach (['Android', 'iOS'] as $os): $r = $byOs[$os] ?? null; ?>
                <td class="num"><?= $r ? $n($r['launches']) : '' ?></td><td class="num"><?= $r ? $sec($r['med']) : '' ?></td><td class="num"><?= $r ? $sec($r['p90']) : '' ?></td>
                <td class="num"><?= $r && $r['capped'] ? $n($r['capped']) : '' ?></td><td class="num"><?= $r && $r['no_screen'] ? $n($r['no_screen']) : '' ?></td>
                <td class="num"><?= isset($launch['abandoned'][$d][$os]) ? $n($launch['abandoned'][$d][$os]) : '' ?></td>
            <?php endforeach; ?></tr><?php endforeach; ?>
        </tbody></table></div>
    <h4 style="margin:14px 0 6px">By country, last 7 days</h4>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th>Country</th><th class="num">Launches</th><th class="num">median</th><th class="num">slowest 10%</th><th class="num">at the cap</th><th class="num">no screen</th></tr></thead>
        <tbody><?php foreach ($launch['countries'] as $r): ?><tr><td><?= ui_e($r['c']) ?></td><td class="num"><?= $n($r['launches']) ?></td><td class="num"><?= $sec($r['med']) ?></td><td class="num"><?= $sec($r['p90']) ?></td><td class="num"><?= $r['capped'] ? $n($r['capped']) : '' ?></td><td class="num"><?= $r['no_screen'] ? $n($r['no_screen']) : '' ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px">
    <div class="card"><h3 style="margin:0 0 8px">Players who posted on 3 of the last 7 days</h3>
        <p class="hint" style="margin:0 0 6px">Real players, per day over 30 days (each day: the 7 days ending on it, challenge dates).</p>
        <?php $mx = max(1, ...array_values($regs)); ?>
        <div style="display:flex;align-items:flex-end;gap:3px;height:120px;border-bottom:1px solid var(--line)">
        <?php foreach ($regs as $d => $v): ?><div title="<?= ui_e("{$d}: {$v}") ?>" style="flex:1;height:<?= max(2, round(100 * $v / $mx)) ?>%;background:var(--accent,#e86520);border-radius:3px 3px 0 0"></div><?php endforeach; ?>
        </div>
        <div class="hint" style="display:flex;justify-content:space-between"><span><?= ui_e((string) array_key_first($regs)) ?></span><span>today: <b><?= $n(end($regs)) ?></b></span></div>
    </div>
    <div class="card"><h3 style="margin:0 0 8px">Contest counter since Dec 17</h3>
        <?php if (isset($contest['error'])): ?><p class="hint"><?= ui_e($contest['error']) ?></p><?php else: ?>
        <p class="hint" style="margin:0 0 6px"><?= ui_e($contest['season']) ?>'s rules (<?= $n($contest['threshold']) ?> approved photo<?= $contest['threshold'] === 1 ? '' : 's' ?>, its exclusions), on challenges from 2026-12-17 to today.</p>
        <div class="grid kpis"><div class="card kpi"><div class="label">Would count</div><div class="value num"><?= $n($contest['counted']) ?></div><div class="tile-note"><?= $contest['goal'] ? 'goal ' . $n($contest['goal']) : 'no goal' ?> · <?= $n($contest['excluded']) ?> left out by the rules</div></div>
            <div class="card kpi"><div class="label">One photo short</div><div class="value num"><?= $n($contest['short']) ?></div><div class="tile-note">real accounts with <?= $n($contest['threshold'] - 1) ?> approved photo<?= $contest['threshold'] - 1 === 1 ? '' : 's' ?></div></div></div>
        <?php endif; ?>
    </div>
</div>
<?php
echo '</div>';
admin_foot();
