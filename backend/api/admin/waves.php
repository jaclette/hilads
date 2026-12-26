<?php

declare(strict_types=1);

// Community › Waves (owner, 2026-12-25): who waves, who waves back, and what a mutual wave leads to.
// Numbers: AdminWaves (one source with the Dashboard tile and the daily report). Every figure from the database.

admin_require_login();
require_once __DIR__ . '/_chart.php';

if (($_GET['format'] ?? '') === 'report') {
    header('Content-Type: text/plain; charset=utf-8');
    echo implode("\n", AdminWaves::reportLines()) . "\n";
    exit;
}

$self   = '/admin/waves';
$today  = AdminSignups::today();
$valid  = static fn ($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
$period = (string) ($_GET['period'] ?? '');
$from   = $valid($_GET['from'] ?? '');
$to     = $valid($_GET['to'] ?? '');
if ($period === 'yesterday') { $from = $to = AdminSignups::shift($today, -1); }
elseif ($period === 'today') { $from = $to = $today; }
elseif ($from === '' || $period === '7') { $period = $from === '' || $period === '7' ? '7' : $period; $from = AdminSignups::shift($today, -6); $to = $today; }
else { $period = 'custom'; if ($to === '' || $to > $today) $to = $today; if ($to < $from) [$from, $to] = [$to, $from]; if ((strtotime($to) - strtotime($from)) / 86400 > 92) $from = AdminSignups::shift($to, -92); }
$view   = ($_GET['view'] ?? '') === 'sum' ? 'sum' : 'daily';
$noTeam = ($_GET['team'] ?? '') !== '1';
$url    = fn (array $over = []) => $self . '?' . http_build_query(array_filter($over + ['period' => $period, 'from' => $period === 'custom' ? $from : null, 'to' => $period === 'custom' ? $to : null,
                                     'view' => $view === 'sum' ? 'sum' : null, 'team' => $noTeam ? null : '1', 'pane' => ui_pane_stats() ? 'stats' : null], fn ($v) => $v !== null && $v !== ''));
$n  = fn ($v) => number_format((int) $v);
$pc = fn (?float $r): string => $r === null ? '–' : round($r * 100) . '%';
$of = fn (int $p, int $w): string => $w > 0 ? round(100 * $p / $w) . '%' : '–';
$wait = fn (?float $s): string => $s === null ? '–' : ($s < 3600 ? round($s / 60) . ' min' : ($s < 86400 ? round($s / 3600, 1) . ' h' : round($s / 86400, 1) . ' d'));
$flag = static function (?string $cc): string {
    if (!$cc || !preg_match('/^[A-Za-z]{2}$/', $cc)) return '';
    $cc = strtoupper($cc);
    return mb_chr(127397 + ord($cc[0])) . mb_chr(127397 + ord($cc[1])) . ' ';
};
$error = null;
try {
    $S = AdminWaves::stats($from, $to, $noTeam);
    $team = AdminComments::team();
    $marks = admin_chart_marks($from);
} catch (\Throwable $ex) {
    error_log('[waves] ' . $ex->getMessage());
    $error = 'Could not load: ' . $ex->getMessage();
}

admin_head('Waves');
admin_nav($self);
echo '<div class="admin-main">';
echo ui_page_head('Community', 'Waves', 'Who waves, who waves back, and what a mutual wave leads to. Real players on both sides: seeded, demo, store review accounts and @hilads left out; "without the team" (the default) also leaves out @jaclette and the internal and tester lists. Saigon days (UTC+7). Every figure comes from the database, none from app events.');
if ($error) { echo '<div class="flash flash-error">' . ui_e($error) . '</div></div>'; admin_foot(); return; }
$T = $S['total'];
$dl = array_keys($S['days']);
$col = fn (string $k) => array_map(fn ($x) => $x[$k], $S['days']);
$C = fn (string $t, array $sr, array $o = []) => admin_chart($t, $dl, $sr, $o + ['marks' => $marks, 'height' => 180]);
?>
<?= ui_pane_tabs('Waves', $url(['pane' => null]), $url(['pane' => 'stats'])) ?>
<div class="card" style="margin-bottom:16px">
    <form class="toolbar" method="GET" action="<?= $self ?>" style="flex-wrap:wrap">
        <a class="btn btn-sm <?= $period === 'today' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['period' => 'today', 'from' => null, 'to' => null])) ?>">Today</a>
        <a class="btn btn-sm <?= $period === 'yesterday' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['period' => 'yesterday', 'from' => null, 'to' => null])) ?>">Yesterday</a>
        <a class="btn btn-sm <?= $period === '7' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['period' => '7', 'from' => null, 'to' => null])) ?>">Last 7 days</a>
        <input type="hidden" name="period" value="custom"><?php if (ui_pane_stats()): ?><input type="hidden" name="pane" value="stats"><?php endif; ?><?php if ($view === 'sum'): ?><input type="hidden" name="view" value="sum"><?php endif; ?><?php if (!$noTeam): ?><input type="hidden" name="team" value="1"><?php endif; ?>
        <input class="input" type="date" name="from" value="<?= ui_e($from) ?>" max="<?= $today ?>"><span class="hint" style="margin:0">to</span>
        <input class="input" type="date" name="to" value="<?= ui_e($to) ?>" max="<?= $today ?>"><button class="btn btn-sm" type="submit">Show</button>
        <span style="flex:1"></span>
        <a class="btn btn-sm <?= $view === 'sum' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['view' => 'sum'])) ?>">Total</a>
        <a class="btn btn-sm <?= $view === 'daily' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['view' => null])) ?>">Per day</a>
        <a class="btn btn-sm <?= $noTeam ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['team' => null])) ?>">Without the team</a>
        <a class="btn btn-sm <?= !$noTeam ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['team' => '1'])) ?>">With the team</a>
    </form>
    <p class="hint" style="margin:0"><?= ui_e($from === $to ? $from : "{$from} → {$to}") ?> · the team: <?= $team ? implode(', ', array_map(fn ($u) => '@' . ui_e($u), $team)) : 'nobody' ?>. A first wave is returned when the other player waves back within 7 days (its rate is counted on the first wave's day); a mutual pair is counted on the day of the wave back.</p>
</div>

<?php if (!ui_pane_stats()):
    // The list first (owner, 2026-12-26): the waves of the range, newest first; the numbers in the Stats tab.
    $P = $S['people'];
    $who = fn (string $id) => '<a href="/admin/users/' . rawurlencode($id) . '/edit">' . $flag($P[$id]['cc'] ?? '') . '@' . ui_e($P[$id]['username'] ?? '?') . '</a>';
    $lim = max(50, min(500, (int) ($_GET['limit'] ?? 50))); ?>
<div class="card" style="margin-bottom:16px"><h3 style="margin:0 0 8px">Waves <span class="muted">· <?= $n($T['sent']) ?> in the range, newest first</span></h3>
    <div class="table-wrapper"><table class="data"><thead><tr><th>When</th><th>From</th><th>City</th><th>To</th><th>City</th><th>Wave or wave back</th><th>Waved back</th><th>From the screen</th></tr></thead><tbody>
    <?php foreach (array_slice($S['latest'], 0, $lim) as $w): ?><tr>
        <td title="<?= ui_e(ui_when($w['ts'])) ?>" style="white-space:nowrap"><?= ui_e(ui_ago($w['ts'])) ?></td>
        <td><?= $who($w['f']) ?></td><td><?= ui_e(isset($P[$w['f']]['city']) ? CityNames::short((string) $P[$w['f']]['city']) : '–') ?></td>
        <td><?= $who($w['t']) ?></td><td><?= ui_e(isset($P[$w['t']]['city']) ? CityNames::short((string) $P[$w['t']]['city']) : '–') ?></td>
        <td><?= $w['b'] ? 'Wave back' : 'First wave' ?></td>
        <td><?= $w['b'] ? '–' : ($w['ret'] !== null ? 'Yes, after ' . ui_e($wait((float) ($w['ret'] - $w['ts']))) : 'Not yet') ?></td>
        <td><?= ui_e($w['src']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$S['latest']): ?><tr><td colspan="8" class="hint">No wave in this range.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if (count($S['latest']) > $lim): ?><p style="margin:12px 0 0"><a class="btn" href="<?= ui_e($url(['limit' => $lim + 50])) ?>">Load more</a> <span class="hint"><?= $n($lim) ?> of <?= $n(count($S['latest'])) ?> shown</span></p><?php endif; ?>
</div>
<div class="card" style="margin-bottom:16px"><h3 style="margin:0 0 8px">Today's mutual pairs that are not friends</h3>
    <div class="table-wrapper"><table class="data"><thead><tr><th>First wave</th><th>City</th><th>Waved back</th><th>City</th><th>When</th></tr></thead><tbody>
    <?php foreach ($S['todayPairs'] as $m): ?><tr><td><?= $who($m['a']) ?></td><td><?= ui_e((string) ($P[$m['a']]['city'] ?? '–')) ?></td><td><?= $who($m['b']) ?></td><td><?= ui_e((string) ($P[$m['b']]['city'] ?? '–')) ?></td>
        <td title="<?= ui_e(ui_when($m['at'])) ?>"><?= ui_e((new DateTimeImmutable('@' . $m['at']))->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'))->format('H:i')) ?> Saigon</td></tr><?php endforeach; ?>
    <?php if (!$S['todayPairs']): ?><tr><td colspan="5" class="hint"><?= $to === $today ? 'None so far.' : 'The range does not include today.' ?></td></tr><?php endif; ?>
    </tbody></table></div></div>
<?php echo '</div>'; admin_foot(); return; endif; ?>

<div class="grid kpis" style="margin-bottom:16px">
    <div class="card kpi"><div class="label">Waves sent</div><div class="value num"><?= $n($T['sent']) ?></div><div class="tile-note"><?= $n($T['first']) ?> first waves · <?= $n($T['senders']) ?> senders · <?= $n($T['receivers']) ?> receivers</div></div>
    <div class="card kpi"><div class="label">Return rate</div><div class="value num"><?= $pc($T['rate']) ?></div><div class="tile-note"><?= $n($T['returned']) ?> of <?= $n($T['first']) ?> first waves · median wait <?= $wait($T['medWait']) ?></div></div>
    <div class="card kpi"><div class="label">Mutual pairs</div><div class="value num"><?= $n($T['mutual']) ?></div><div class="tile-note">friend requests <?= $n($T['requests']) ?> · friendships <?= $n($T['friends']) ?></div></div>
    <div class="card kpi"><div class="label">Left unanswered</div><div class="value num"><?= $of($S['unanswered']['d1']['open'], $S['unanswered']['d1']['old']) ?></div><div class="tile-note">after 24 h (<?= $n($S['unanswered']['d1']['open']) ?>/<?= $n($S['unanswered']['d1']['old']) ?>) · after 7 days <?= $of($S['unanswered']['d7']['open'], $S['unanswered']['d7']['old']) ?> (<?= $n($S['unanswered']['d7']['open']) ?>/<?= $n($S['unanswered']['d7']['old']) ?>)</div></div>
</div>

<?php if ($view === 'daily'): ?>
<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(440px,1fr));gap:0 12px">
    <?= $C('a. Waves sent and returned', ['Waves sent' => $col('sent'), 'First waves returned' => $col('returned')]) ?>
    <?= $C('a. Return rate (first waves of the day)', ['Return rate' => $col('rate')], ['max' => 1.0, 'unit' => '%', 'grey' => array_fill_keys(array_keys(array_filter($S['days'], fn ($x) => $x['first'] < AdminWaves::FEW)), true), 'greyNote' => 'under 10 first waves',
        'counts' => ['Return rate' => array_map(fn ($x) => $x['first'] ? [$x['returned'], $x['first']] : null, $S['days'])], 'note' => 'Grey: under 10 first waves that day.']) ?>
    <?= $C('b. Senders and receivers', ['Distinct senders' => $col('senders'), 'Distinct receivers' => $col('receivers')]) ?>
    <?= $C('c. Mutual pairs, friend requests, friendships', ['Mutual pairs' => $col('mutual'), 'Friend requests sent' => $col('requests'), 'Friendships created' => $col('friends')], ['link' => ['/admin/friends', 'Friends']]) ?>
    <?= $C('d. Median time to the wave back', ['Minutes' => array_map(fn ($x) => $x['medWait'] === null ? null : $x['medWait'] / 60, $S['days'])], ['unit' => 'min']) ?>
</div>
<p class="hint" style="margin:0 0 16px">Dashed: A = app update, R = Render deploy, M = an ad change (Growth).</p>
<?php endif; ?>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:16px;margin-bottom:16px">
    <div class="card"><h3 style="margin:0 0 8px">What a mutual wave leads to</h3>
        <p class="hint" style="margin:0 0 6px">Within 24 hours of the wave back, by either player. "Opened the other's profile": the profile visits keep only each visitor's latest visit, so an earlier visit followed by a later one is missed.</p>
        <?php $F = $S['funnel']; ?>
        <table class="data"><tbody>
            <?php foreach ([['Mutual pairs', $F['pairs']], ["Opened the other's profile", $F['profile']], ['Opened a private chat', $F['chat']], ['Wrote a message', $F['message']], ['Sent a friend request', $F['request']], ['Became friends', $F['friends']], ["Liked or commented on the other's photo", $F['photo']]] as $i => [$l, $v]): ?>
                <tr><td><?= ui_e($l) ?></td><td class="num"><b><?= $n($v) ?></b></td><td class="num hint"><?= $i ? $of($v, $F['pairs']) : '' ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
        <?php if ($F['pairs'] < AdminWaves::FEW): ?><p class="hint" style="margin:6px 0 0">Under 10 pairs: too few to judge.</p><?php endif; ?>
    </div>
    <div class="card"><h3 style="margin:0 0 8px">Where waves are sent from</h3>
        <table class="data"><thead><tr><th>From</th><th class="num">Waves</th><th class="num">First waves</th><th class="num">Returned</th></tr></thead><tbody>
            <?php foreach ($S['sources'] as $l => $v): ?><tr><td><?= ui_e($l) ?></td><td class="num"><?= $n($v['waves']) ?></td><td class="num"><?= $n($v['first']) ?></td><td class="num"><?= $of($v['returned'], $v['first']) ?> <span class="hint">(<?= $n($v['returned']) ?>)</span></td></tr><?php endforeach; ?>
            <?php if (!$S['sources']): ?><tr><td colspan="4" class="hint">No wave.</td></tr><?php endif; ?>
        </tbody></table></div>
    <div class="card"><h3 style="margin:0 0 8px">Country pairs, top 10</h3>
        <p class="hint" style="margin:0 0 6px">First waves, the sender's country → the receiver's (home country, else the last one seen).</p>
        <table class="data"><tbody>
            <?php foreach ($S['countries'] as $k => $v): [$fc, $tc] = explode(' → ', $k); ?><tr><td><?= $flag($fc) . ui_e($fc) ?> → <?= $flag($tc) . ui_e($tc) ?></td><td class="num"><?= $n($v['first']) ?></td><td class="num"><?= $of($v['returned'], $v['first']) ?> <span class="hint">returned</span></td></tr><?php endforeach; ?>
            <?php if (!$S['countries']): ?><tr><td class="hint">No wave.</td></tr><?php endif; ?>
        </tbody></table></div>
    <div class="card"><h3 style="margin:0 0 8px">New players</h3>
        <?php $np = $S['newPlayers']; $j = $np['judged']; ?>
        <p class="hint" style="margin:0 0 6px">Accounts created in the range (<?= $n($np['accounts']) ?>). Back the next day: active on the next Saigon day (recorded from Dec 21; a day not over yet is left out).</p>
        <table class="data"><tbody>
            <tr><td>Sent or received a wave on day one</td><td class="num"><b><?= $of($np['waved'], $np['accounts']) ?></b> <span class="hint">(<?= $n($np['waved']) ?>/<?= $n($np['accounts']) ?>)</span></td></tr>
            <tr><td>Back the next day, with a wave</td><td class="num"><?= $j['waved'] < AdminWaves::FEW ? '<span class="hint">too few to judge</span>' : '<b>' . $of($j['wavedBack'], $j['waved']) . '</b>' ?> <span class="hint">(<?= $n($j['wavedBack']) ?>/<?= $n($j['waved']) ?>)</span></td></tr>
            <tr><td>Back the next day, without</td><td class="num"><?= $j['not'] < AdminWaves::FEW ? '<span class="hint">too few to judge</span>' : '<b>' . $of($j['notBack'], $j['not']) . '</b>' ?> <span class="hint">(<?= $n($j['notBack']) ?>/<?= $n($j['not']) ?>)</span></td></tr>
        </tbody></table></div>
</div>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:16px;margin-bottom:16px">
<?php $P = $S['people']; $who = fn (string $id) => '<a href="/admin/users/' . rawurlencode($id) . '/edit">' . $flag($P[$id]['cc'] ?? '') . '@' . ui_e($P[$id]['username'] ?? '?') . '</a>' . (isset($team[$id]) ? ' <span class="badge b-mute">team</span>' : ''); ?>
    <div class="card"><h3 style="margin:0 0 8px">Top wavers</h3><table class="data"><thead><tr><th>Player</th><th class="num">Sent</th><th class="num">Received</th><th class="num">Their first waves returned</th></tr></thead><tbody>
        <?php foreach ($S['topSenders'] as $r): ?><tr><td><?= $who($r['id']) ?></td><td class="num"><?= $n($r['sent']) ?></td><td class="num"><?= $n($r['received']) ?></td><td class="num"><?= $n($r['returned']) ?></td></tr><?php endforeach; ?>
        <?php if (!$S['topSenders']): ?><tr><td colspan="4" class="hint">No wave.</td></tr><?php endif; ?></tbody></table></div>
    <div class="card"><h3 style="margin:0 0 8px">Most waved at</h3><table class="data"><thead><tr><th>Player</th><th class="num">Received</th><th class="num">Sent</th><th class="num">Waved back</th></tr></thead><tbody>
        <?php foreach ($S['topReceivers'] as $r): ?><tr><td><?= $who($r['id']) ?></td><td class="num"><?= $n($r['received']) ?></td><td class="num"><?= $n($r['sent']) ?></td><td class="num"><?= $n($r['back']) ?></td></tr><?php endforeach; ?>
        <?php if (!$S['topReceivers']): ?><tr><td colspan="4" class="hint">No wave.</td></tr><?php endif; ?></tbody></table></div>
</div>

<?php
echo '</div>';
admin_foot();
