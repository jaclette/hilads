<?php

declare(strict_types=1);

// Community › Friends (owner, 2026-12-22): friendships and friend requests over a date range, as Messages and
// Comments (Saigon days, Total / Per day). Real players only; @jaclette apart. Rules: AdminFriends.

admin_require_login();

$self  = '/admin/friends';
$tz    = 'Asia/Ho_Chi_Minh';
$view  = ($_GET['view'] ?? '') === 'daily' ? 'daily' : 'sum';
$today = AdminFriends::today();
$valid = static fn ($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
$from  = $valid($_GET['from'] ?? '') ?: gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - 6 * 86400);
$to    = $valid($_GET['to'] ?? '') ?: $today;
if ($to < $from) $to = $from;
if ((strtotime($to) - strtotime($from)) / 86400 > 92) $to = gmdate('Y-m-d', strtotime("{$from} 12:00:00 UTC") + 92 * 86400);
$ds    = AdminFriends::dayStart($from);
$de    = AdminFriends::dayStart(gmdate('Y-m-d', strtotime("{$to} 12:00:00 UTC") + 86400));
$range = $from === $to ? $from : "{$from} → {$to}";
$url   = fn (array $over = []): string => $self . '?' . http_build_query(array_filter($over + ['from' => $from, 'to' => $to, 'view' => $view], fn ($v) => $v !== null && $v !== ''));

// Opening the page clears its sidebar badge (friendships made since the last visit).
$seenTs = AdminSeen::epoch(AdminSeen::markSeen('friends', admin_actor()));

$error = null;
try {
    $fs = AdminFriends::friendships($ds, $de);
    $rq = AdminFriends::requests($ds, $de);
    $withFriend = AdminFriends::playersWithFriend();
} catch (\Throwable $e) {
    error_log('[admin/friends] ' . $e->getMessage());
    $error = 'Could not load the friendships.';
    $fs = $rq = [];
    $withFriend = 0;
}
$real    = array_values(array_filter($fs, fn ($f) => $f['kind'] === 'real'));
$jacF    = array_values(array_filter($fs, fn ($f) => $f['kind'] === 'jaclette'));
$realRq  = array_values(array_filter($rq, fn ($r) => $r['kind'] === 'real'));
$sentRq  = array_values(array_filter($realRq, fn ($r) => $r['sent_in']));
$accRq   = array_values(array_filter($realRq, fn ($r) => $r['acc_in']));
$jacSent = count(array_filter($rq, fn ($r) => $r['kind'] === 'jaclette' && $r['sent_in']));
$status  = ['pending' => 0, 'accepted' => 0, 'declined' => 0, 'cancelled' => 0];
foreach ($sentRq as $r) $status[$r['status']] = ($status[$r['status']] ?? 0) + 1;
$senders   = count(array_unique(array_column($sentRq, 'sender_id')));
$receivers = count(array_unique(array_column($sentRq, 'receiver_id')));

// Per day.
$days = [];
for ($d = $from; $d <= $to; $d = gmdate('Y-m-d', strtotime("{$d} 12:00:00 UTC") + 86400)) $days[$d] = ['f' => 0, 'sent' => 0, 'acc' => 0, 'jac' => 0];
foreach ($real as $f) if (isset($days[$f['day']])) $days[$f['day']]['f']++;
foreach ($jacF as $f) if (isset($days[$f['day']])) $days[$f['day']]['jac']++;
foreach ($sentRq as $r) if (isset($days[$r['sent_day']])) $days[$r['sent_day']]['sent']++;
foreach ($accRq as $r) if (isset($days[$r['acc_day']])) $days[$r['acc_day']]['acc']++;

// Splits (real friendships; @jaclette's in its own column).
$mix = ['new_new' => 0, 'older' => 0];
foreach ($real as $f) $mix[$f['mix']]++;
$sameCountry = count(array_filter($real, fn ($f) => $f['sameCountry']));
$sameCity    = count(array_filter($real, fn ($f) => $f['sameCity']));
$byCountry = [];
foreach ($real as $f) foreach (['a', 'b'] as $s) { $c = $f[$s]['country'] ?: '?'; $byCountry[$c] = ($byCountry[$c] ?? 0) + 1; }
arsort($byCountry);
$bySource = [];
foreach ($sentRq as $r) { $bySource[$r['source']]['sent'] = ($bySource[$r['source']]['sent'] ?? 0) + 1; }
foreach ($real as $f) { $bySource[$f['source']]['made'] = ($bySource[$f['source']]['made'] ?? 0) + 1; }
uasort($bySource, fn ($x, $y) => (($y['made'] ?? 0) + ($y['sent'] ?? 0)) <=> (($x['made'] ?? 0) + ($x['sent'] ?? 0)));

$n = fn (int $v): string => number_format($v);
$flag = fn (?string $cc): string => $cc && preg_match('/^[A-Z]{2}$/', $cc) ? mb_chr(0x1F1E6 + ord($cc[0]) - 65) . mb_chr(0x1F1E6 + ord($cc[1]) - 65) . ' ' : '';
$who = function (array $p) use ($flag): string {
    return '<a href="/admin/users/' . rawurlencode($p['id']) . '/edit" style="color:var(--text)"><b>@' . ui_e((string) $p['username']) . '</b></a>'
         . '<div class="hint" style="margin:0">' . ui_e($flag($p['country']) . ($p['city'] ? (class_exists('CityNames') ? CityNames::short($p['city']) : $p['city']) : 'no city')) . '</div>';
};

admin_head('Friends');
admin_nav($self);
echo '<div class="admin-main">';
echo ui_page_head('Community', 'Friends', 'Friend requests and friendships between real players (no test, internal, fake, demo or store-review accounts). @jaclette\'s are counted apart. Saigon days (UTC+7), as on the Dashboard.');
echo flash_html();
if ($error) echo '<div class="flash flash-error">' . ui_e($error) . '</div>';
?>
<div class="card">
    <form class="toolbar" method="GET" action="<?= $self ?>" style="flex-wrap:wrap">
        <input type="hidden" name="view" value="<?= ui_e($view) ?>">
        <span class="hint" style="margin:0">From</span>
        <input class="input" type="date" name="from" value="<?= ui_e($from) ?>" max="<?= $today ?>" data-autosubmit>
        <span class="hint" style="margin:0">to</span>
        <input class="input" type="date" name="to" value="<?= ui_e($to) ?>" max="<?= $today ?>" data-autosubmit>
        <a class="btn btn-sm" href="<?= ui_e($url(['from' => $today, 'to' => $today])) ?>">Today</a>
        <a class="btn btn-sm" href="<?= ui_e($url(['from' => gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - 29 * 86400), 'to' => $today])) ?>">30 days</a>
    </form>
    <div style="display:flex;gap:8px;align-items:center;margin:0 0 12px;flex-wrap:wrap">
        <a class="btn btn-sm <?= $view === 'sum' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['view' => 'sum'])) ?>">Total</a>
        <a class="btn btn-sm <?= $view === 'daily' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['view' => 'daily'])) ?>">Per day</a>
        <span class="hint" style="margin:0 0 0 8px"><?= ui_e($range) ?></span>
    </div>

    <div class="grid kpis" style="margin-bottom:16px">
        <div class="card kpi"><div class="label">New friendships</div><div class="value num"><?= $n(count($real)) ?></div>
            <div class="tile-note"><?= $n($mix['new_new']) ?> new-new · <?= $n($mix['older']) ?> with an older player · <?= $n(count($jacF)) ?> with @jaclette</div></div>
        <div class="card kpi"><div class="label">Requests sent</div><div class="value num"><?= $n(count($sentRq)) ?></div>
            <div class="tile-note"><?= $n($status['accepted']) ?> accepted · <?= $n($status['declined']) ?> declined · <?= $n($status['pending']) ?> pending · <?= $n($status['cancelled']) ?> cancelled<?= $jacSent ? ' · ' . $n($jacSent) . ' more from or to @jaclette' : '' ?></div></div>
        <div class="card kpi"><div class="label">Players who sent / received</div><div class="value num"><?= $n($senders) ?> / <?= $n($receivers) ?></div>
            <div class="tile-note">at least one request in the range</div></div>
        <div class="card kpi"><div class="label">Players with a friend</div><div class="value num"><?= $n($withFriend) ?></div>
            <div class="tile-note">now, all time (a friend with @jaclette only doesn't count)</div></div>
    </div>

    <?php if ($view === 'daily'): $max = max(1, ...array_map(fn ($d) => max($d['f'], $d['sent']), array_values($days))); ?>
    <div class="table-wrapper" style="margin-bottom:16px"><table class="data">
        <thead><tr><th style="width:130px">Day</th><th>New friendships</th><th>Requests sent</th><th>Accepted</th><th>With @jaclette</th></tr></thead><tbody>
        <?php foreach ($days as $d => $v): ?>
            <tr><td><?= ui_e($d) ?></td>
                <td><div style="display:flex;align-items:center;gap:8px"><span style="display:inline-block;height:10px;border-radius:3px;background:var(--brand);width:<?= max(2, (int) round(200 * $v['f'] / $max)) ?>px"></span><b><?= $n($v['f']) ?></b></div></td>
                <td><?= $n($v['sent']) ?></td><td><?= $n($v['acc']) ?></td><td><?= $n($v['jac']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;margin-bottom:16px">
        <div><h3 style="margin:0 0 6px">Who with whom</h3>
            <table class="data"><tbody>
                <tr><td>Both new (signed up in the 7 days before)</td><td class="num"><?= $n($mix['new_new']) ?></td></tr>
                <tr><td>With an older player</td><td class="num"><?= $n($mix['older']) ?></td></tr>
                <tr><td>With @jaclette</td><td class="num"><?= $n(count($jacF)) ?></td></tr>
                <tr><td>Same country</td><td class="num"><?= $n($sameCountry) ?> of <?= $n(count($real)) ?></td></tr>
                <tr><td>Same city</td><td class="num"><?= $n($sameCity) ?> of <?= $n(count($real)) ?></td></tr>
            </tbody></table></div>
        <div><h3 style="margin:0 0 6px">By country</h3>
            <?php if ($byCountry === []): ?><p class="muted">No friendship in this range.</p><?php else: ?>
            <table class="data"><thead><tr><th>Country (sign-up, else city)</th><th>Players in a new friendship</th></tr></thead><tbody>
            <?php foreach ($byCountry as $cc => $c): ?><tr><td><?= ui_e($flag((string) $cc) . $cc) ?></td><td class="num"><?= $n($c) ?></td></tr><?php endforeach; ?>
            </tbody></table><?php endif; ?></div>
        <div><h3 style="margin:0 0 6px">By screen</h3>
            <?php if ($bySource === []): ?><p class="muted">Nothing in this range.</p><?php else: ?>
            <table class="data"><thead><tr><th>Sent from</th><th>Requests</th><th>Friendships</th></tr></thead><tbody>
            <?php foreach ($bySource as $s => $c): ?><tr><td title="<?= ui_e((string) $s) ?>"><?= ui_e(AdminFriends::sourceLabel((string) $s)) ?></td><td class="num"><?= $n($c['sent'] ?? 0) ?></td><td class="num"><?= $n($c['made'] ?? 0) ?></td></tr><?php endforeach; ?>
            </tbody></table><?php endif; ?>
            <p class="hint">The app records the screen from 22 Dec 2026 (an update); the web says "Web profile".</p></div>
    </div>

    <?php
    $since = $seenTs > 0 ? ' since your last visit (' . ui_when($seenTs) . ')' : '';
    $newF = count(array_filter($fs, fn ($f) => $seenTs > 0 && $f['ts'] > $seenTs));
    $newR = count(array_filter($rq, fn ($r) => $r['sent_in'] && $seenTs > 0 && $r['ts'] > $seenTs));
    if ($seenTs > 0): ?>
        <p class="hint" style="margin:0 0 12px"><b><?= $n($newR) ?></b> request<?= $newR === 1 ? '' : 's' ?> sent and <b><?= $n($newF) ?></b> friendship<?= $newF === 1 ? '' : 's' ?> made<?= ui_e($since) ?>, marked <span class="badge b-info">new</span> below.</p>
    <?php endif;
    $friendTable = function (array $list, string $title, string $empty) use ($who, $seenTs, $n): void { ?>
        <h3 style="margin:16px 0 6px"><?= ui_e($title) ?> <span class="muted">· <?= $n(count($list)) ?></span></h3>
        <?php if ($list === []): ?><p class="muted"><?= ui_e($empty) ?></p><?php return; endif; ?>
        <div class="table-wrapper"><table class="data">
            <thead><tr><th>Player</th><th>Player</th><th>How</th><th>When</th></tr></thead><tbody>
            <?php foreach (array_slice($list, 0, 100) as $f): $isNew = $seenTs > 0 && $f['ts'] > $seenTs; ?>
                <tr<?= $isNew ? ' style="background:var(--info-bg,#eef5ff)"' : '' ?>><td><?= $who($f['a']) ?></td><td><?= $who($f['b']) ?></td>
                    <td><?= ui_e(AdminFriends::sourceLabel($f['source'])) ?>
                        <div class="hint" style="margin:0"><?= $f['mix'] === 'new_new' ? 'both new' : 'with an older player' ?><?= $f['sameCity'] ? ' · same city' : ($f['sameCountry'] ? ' · same country' : '') ?></div></td>
                    <td title="<?= ui_e(ui_when($f['ts'])) ?>" style="white-space:nowrap"><?= ui_e($f['day']) ?> · <?= ui_e(ui_ago($f['ts'])) ?><?= $isNew ? ' <span class="badge b-info">new</span>' : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
    <?php };
    $requestTable = function (array $list, string $title, string $empty) use ($who, $seenTs, $n): void { ?>
        <h3 style="margin:16px 0 6px"><?= ui_e($title) ?> <span class="muted">· <?= $n(count($list)) ?></span></h3>
        <?php if ($list === []): ?><p class="muted"><?= ui_e($empty) ?></p><?php return; endif; ?>
        <div class="table-wrapper"><table class="data">
            <thead><tr><th>From</th><th>To</th><th>Now</th><th>Sent from</th><th>Sent</th></tr></thead><tbody>
            <?php foreach (array_slice($list, 0, 100) as $r): $isNew = $seenTs > 0 && $r['ts'] > $seenTs;
                $acceptedNew = $r['status'] === 'accepted' && $seenTs > 0 && (int) $r['updated_ts'] > $seenTs && !$isNew; ?>
                <tr<?= $isNew || $acceptedNew ? ' style="background:var(--info-bg,#eef5ff)"' : '' ?>><td><?= $who($r['a']) ?></td><td><?= $who($r['b']) ?></td>
                    <td><?= ui_e(['pending' => 'Pending', 'accepted' => 'Accepted', 'declined' => 'Declined', 'cancelled' => 'Cancelled'][$r['status']] ?? $r['status']) ?><?= $acceptedNew ? ' <span class="badge b-info">new</span>' : '' ?></td>
                    <td><?= ui_e(AdminFriends::sourceLabel($r['source'])) ?></td>
                    <td title="<?= ui_e(ui_when($r['ts'])) ?>" style="white-space:nowrap"><?= ui_e(ui_ago($r['ts'])) ?><?= $isNew ? ' <span class="badge b-info">new</span>' : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
    <?php };
    $realReqList = array_values(array_filter($rq, fn ($r) => $r['kind'] === 'real' && $r['sent_in']));
    $jacReqList  = array_values(array_filter($rq, fn ($r) => $r['kind'] === 'jaclette' && $r['sent_in']));
    $friendTable($real, 'Latest friendships', 'Nobody became friends in this range.');
    $requestTable($realReqList, 'Latest requests', 'No request sent in this range.');
    $friendTable($jacF, 'With @jaclette: friendships', 'None in this range.');
    $requestTable($jacReqList, 'With @jaclette: requests', 'None in this range.');
    ?>
</div>
</div>
<?php
admin_foot();
