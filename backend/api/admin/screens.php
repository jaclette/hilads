<?php

declare(strict_types=1);

// Growth › Screens (owner, 2026-12-25; time in the app, rates and charts 2026-12-26): where players go in the app and
// how long they stay, without asking for a report. Numbers: AdminScreens (screen visits) and AdminScreenTime (sessions),
// from PostHog app events, real players only, cached a few minutes. Nothing here changes the app.

admin_require_login();
require_once __DIR__ . '/_chart.php';

$self   = '/admin/screens';
$period = (string) ($_GET['period'] ?? 'week');
$who    = isset(AdminScreens::WHO[$_GET['who'] ?? '']) ? (string) $_GET['who'] : 'all';
$plat   = isset(AdminScreens::PLATFORMS[$_GET['platform'] ?? '']) ? (string) $_GET['platform'] : 'all';
$team   = ($_GET['team'] ?? '') === '1';
$sort   = (string) ($_GET['sort'] ?? 'players');
$dir    = ($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$screen = preg_replace('/[^A-Za-z0-9_\-\[\]\/]/', '', (string) ($_GET['screen'] ?? ''));
$p      = AdminScreens::period($period, (string) ($_GET['from'] ?? ''), (string) ($_GET['to'] ?? ''));
$n      = fn ($v) => number_format((int) $v);
$pc     = fn (?float $r): string => $r === null ? '–' : (round($r * 100) >= 10 || $r == 0 ? (string) round($r * 100) : number_format($r * 100, 1)) . '%';
$secs   = function ($s): string {
    if ($s === null) return '–';
    $s = (float) $s;
    if ($s >= 3600) return floor($s / 3600) . ' h ' . (int) round(fmod($s, 3600) / 60) . ' min';
    if ($s >= 60) return floor($s / 60) . ' min' . ((int) round($s) % 60 ? ' ' . ((int) round($s) % 60) . ' s' : '');
    return round($s) . ' s';
};
$q      = fn (array $over = []): string => $self . '?' . http_build_query(array_filter(array_merge(
    ['period' => $period, 'from' => $period === 'custom' ? $p['from'] : null, 'to' => $period === 'custom' ? $p['to'] : null,
     'who' => $who !== 'all' ? $who : null, 'platform' => $plat !== 'all' ? $plat : null, 'team' => $team ? '1' : null,
     'sort' => $sort !== 'players' ? $sort : null, 'dir' => $dir !== 'desc' ? $dir : null, 'screen' => $screen ?: null], $over), fn ($v) => $v !== null && $v !== ''));
$few    = fn (int $players): string => $players < AdminScreens::FEW ? ' <span class="hint" title="Under ' . AdminScreens::FEW . ' players: too few to mean anything">few</span>' : '';
$name   = fn (string $s): string => $s === '' ? '(start / left)' : (str_starts_with($s, '(') ? $s : AdminScreens::label($s));

$error = null;
$data = $prev = $detail = $time = $flow = $firsts = null;
try {
    if (!AdminDashboard::posthogConfigured()) throw new RuntimeException('PostHog is not configured (POSTHOG_PERSONAL_API_KEY, POSTHOG_PROJECT_ID).');
    $data = AdminScreens::overview($p['from'], $p['to'], $who, $plat, $team);
    $prev = AdminScreens::overview($p['prevFrom'], $p['prevTo'], $who, $plat, $team);
    $data['rank'] = AdminScreens::compare($data['rank'], $prev['rank']);
    if (($_GET['format'] ?? '') !== 'csv') {
        $flow = AdminScreens::flow($p['from'], $p['to'], $who, $plat, $team);
        if ($screen !== '') $detail = AdminScreens::screen($screen, $p['from'], $p['to'], $who, $plat, $team);
        $time = AdminScreenTime::overview($p['from'], $p['to'], $team);
        $firsts = AdminScreenTime::firstSessions($p['from'], $p['to'], $team);
    }
} catch (\Throwable $e) {
    error_log('[screens] ' . $e->getMessage());
    $error = 'Could not load: ' . $e->getMessage();
}
$rows = $data ? AdminScreens::sortRows($data['rank'], $sort, $dir) : [];

// CSV of the table on show (same period, filters and sort).
if (($_GET['format'] ?? '') === 'csv' && $data) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="screens-' . $p['from'] . '-' . $p['to'] . '-' . $who . '-' . $plat . ($team ? '-team' : '') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['screen', 'route', 'players', 'visits', 'visits_per_player', 'share_of_time', 'median_seconds', 'median_without_under_1s', 'average_seconds',
                   'p90_seconds', 'bounce_under_2s', 'share_of_active', 'exit_rate', 'players_before', 'change']);
    foreach ($rows as $r) {
        fputcsv($out, [AdminScreens::label($r['screen']), $r['screen'], $r['players'], $r['visits'], round($r['perPlayer'], 2), round($r['timeShare'], 4),
                       $r['med'], $r['med1'], round($r['avg'], 1), $r['p90'], round($r['bounce'], 4), round($r['share'], 4), round($r['exitRate'], 4),
                       $r['prev'], $r['change'] === null ? '' : round($r['change'], 4)]);
    }
    exit;
}

// A screen's players per day as a small line.
$spark = function (array $days) use ($p): string {
    $xs = [];
    for ($d = $p['from']; $d <= $p['to']; $d = AdminSignups::shift($d, 1)) $xs[] = (int) ($days[$d] ?? 0);
    if (count($xs) < 2) return '';
    $max = max(1, ...$xs);
    $pts = [];
    foreach ($xs as $i => $v) $pts[] = round(2 + 80 * $i / (count($xs) - 1), 1) . ',' . round(20 - 18 * $v / $max, 1);
    return '<svg class="spark" viewBox="0 0 84 22" role="img" aria-label="Players per day: ' . implode(', ', $xs) . '"><polyline points="' . implode(' ', $pts) . '"/></svg>';
};
$updown = function (?float $c, int $before): string {
    if ($c === null) return '<span class="hint">new</span>';
    $pct = (int) round($c * 100);
    if ($pct === 0) return '<span class="hint">= 0%</span> <span class="hint">(' . number_format($before) . ')</span>';
    return '<span class="' . ($pct > 0 ? 'updown-up' : 'updown-down') . '">' . ($pct > 0 ? '▲ +' : '▼ ') . $pct . '%</span> <span class="hint">(' . number_format($before) . ')</span>';
};
$top3 = fn (array $list): string => $list
    ? implode('<br>', array_map(fn ($x) => ui_e($name((string) $x[0])) . ' <span class="hint">' . round($x[1] * 100) . '%</span>', $list))
    : '<span class="hint">–</span>';

admin_head('Screens');
admin_nav($self);
echo '<div class="admin-main">';
echo ui_page_head('Growth', 'Screens', 'Where players go in the app and how long they stay. Real players only: deleted, seeded, demo and store review accounts out; without the team (the default) also internal and test accounts, contest testers, @hilads and @jaclette (the same as Admin › Users), and any PostHog person tied to one of them. Guests are counted by device. Saigon days (UTC+7).');
?>
<div class="card" style="margin-bottom:16px">
    <form method="get" action="<?= ui_e($self) ?>" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
        <?php foreach (['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'Last 7 days'] as $k => $label): ?>
            <a class="btn<?= $period === $k ? ' btn-primary' : '' ?>" href="<?= ui_e($q(['period' => $k, 'from' => null, 'to' => null])) ?>"><?= ui_e($label) ?></a>
        <?php endforeach; ?>
        <input type="hidden" name="period" value="custom">
        <?php if ($team): ?><input type="hidden" name="team" value="1"><?php endif; ?>
        <input type="date" name="from" value="<?= ui_e($p['from']) ?>" aria-label="From"> – <input type="date" name="to" value="<?= ui_e($p['to']) ?>" aria-label="To">
        <select name="who" aria-label="Who (the screens table)"><?php foreach (AdminScreens::WHO as $k => $label): ?><option value="<?= $k ?>"<?= $who === $k ? ' selected' : '' ?>><?= ui_e($label) ?></option><?php endforeach; ?></select>
        <select name="platform" aria-label="Platform (the screens table)"><?php foreach (AdminScreens::PLATFORMS as $k => $label): ?><option value="<?= $k ?>"<?= $plat === $k ? ' selected' : '' ?>><?= ui_e($label) ?></option><?php endforeach; ?></select>
        <button class="btn btn-primary" type="submit">Show</button>
        <?php if ($data): ?><a class="btn" href="<?= ui_e($q(['format' => 'csv'])) ?>">CSV</a><?php endif; ?>
    </form>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
        <a class="btn btn-sm<?= !$team ? ' btn-primary' : '' ?>" href="<?= ui_e($q(['team' => null])) ?>">Without the team</a>
        <a class="btn btn-sm<?= $team ? ' btn-primary' : '' ?>" href="<?= ui_e($q(['team' => '1'])) ?>">With the team</a>
    </div>
    <p class="hint" style="margin:8px 0 0"><?= ui_e($p['from'] === $p['to'] ? $p['from'] : $p['from'] . ' to ' . $p['to']) ?> · compared with <?= ui_e($p['prevFrom'] . ' to ' . $p['prevTo']) ?>
        · Who and platform filter the screens table and the paths; time in the app shows every group side by side. Source: PostHog app events, read <?= $data ? 'at ' . ui_e((new DateTimeImmutable('@' . $data['at']))->setTimezone(new DateTimeZone(AdminScreens::TZ))->format('H:i')) . ' Saigon, kept 5 minutes' : '–' ?>; events reach PostHog within a minute or two.</p>
</div>
<?php if ($error): echo '<div class="flash flash-error">' . ui_e($error) . '</div></div>'; admin_foot(); return; endif; ?>

<?php // ── 1. Time in the app ───────────────────────────────────────────────────────────────────────────────────
$T = $time['segments']; $all = $T['all']; $nDays = max(1, count($time['days'])); ?>
<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 4px">Time in the app</h3>
    <p class="hint" style="margin:0 0 12px">A session = one stretch in the app: from opening it (or coming back to it) to sending it to the background, or to 30 minutes without an event. Its length = from its first to its last event. When the app never says it went to the background (closed from the app switcher, a crash, some phones on lock), the time on the last screen is unknown: <b>every length here is a low estimate</b>. A session counts on the Saigon day it started. PostHog's own session id is not used here: it stays the same across short trips out of the app (one id over 5 hours of comings and goings), so it would count the time away.<?= $time['truncated'] ? ' <b>Over 100,000 sessions: the range was cut, choose a shorter one.</b>' : '' ?></p>
    <div class="grid kpis kpis-4" style="margin-bottom:10px">
        <div class="card kpi"><div class="label">A session</div><div class="value num"><?= $secs($all['session']['med']) ?></div><div class="tile-note">median · average <?= $secs($all['session']['avg']) ?> · 90% under <?= $secs($all['session']['p90']) ?> · longest <?= $secs($all['session']['max']) ?></div></div>
        <div class="card kpi"><div class="label">A player, a day</div><div class="value num"><?= $secs($all['playerDay']['med']) ?></div><div class="tile-note">median · average <?= $secs($all['playerDay']['avg']) ?> · 90% under <?= $secs($all['playerDay']['p90']) ?> · longest <?= $secs($all['playerDay']['max']) ?></div></div>
        <div class="card kpi"><div class="label">Sessions a player, a day</div><div class="value num"><?= number_format($all['perPlayerDay'], 1) ?></div><div class="tile-note"><?= $n($all['sessions']) ?> sessions · <?= $n($all['players']) ?> players · <?= $n($all['playerDays']) ?> player-days</div></div>
        <div class="card kpi"><div class="label">All players, a day</div><div class="value num"><?= $secs($all['total'] / $nDays) ?></div><div class="tile-note">total time in the app, average per day · <?= $secs($all['total']) ?> over the range</div></div>
    </div>

    <h4 style="margin:12px 0 6px">How long sessions last</h4>
    <?php $bucketColors = ['var(--bad)', 'var(--warn)', 'var(--info)', 'var(--violet)', 'var(--ok)', 'var(--brand)'];
          $sides = ['all' => 'All players', 'acct' => 'Accounts', 'guest' => 'Guests'];
          foreach ($sides as $k => $label): $sp = $time['spread'][$k]; if (!$sp['n']) continue; ?>
        <div style="display:grid;grid-template-columns:minmax(90px,140px) 1fr;gap:8px;align-items:center;margin-bottom:6px">
            <span class="hint"><?= ui_e($label) ?> <span class="num">(<?= $n($sp['n']) ?>)</span></span>
            <div class="spread" role="img" aria-label="<?= ui_e($label . ': ' . implode(', ', array_map(fn ($b, $v) => $b . ' ' . round($v * 100) . '%', array_keys($sp['shares']), $sp['shares']))) ?>">
                <?php $i = 0; foreach ($sp['shares'] as $b => $v): ?><span title="<?= ui_e($b . ': ' . round($v * 100) . '%') ?>" style="width:<?= round($v * 100, 2) ?>%;background:<?= $bucketColors[$i++] ?>"></span><?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Sessions</th><?php foreach (array_keys(AdminScreenTime::BUCKETS) as $i => $b): ?><th class="num"><span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:<?= $bucketColors[$i] ?>"></span> <?= ui_e($b) ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach ($sides as $k => $label): $sp = $time['spread'][$k]; ?>
            <tr><td><?= ui_e($label) ?></td><?php foreach ($sp['shares'] as $v): ?><td class="num"><?= $sp['n'] ? $pc($v) : '–' ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
    </tbody></table></div>

    <h4 style="margin:14px 0 6px">By group</h4>
    <p class="hint" style="margin:0 0 6px">New accounts = in their first 7 days. Posted = an account with a Daily photo that Saigon day (accounts only on both sides). Countries: the 10 with the most players (where PostHog places the phone). Grey "few" = under <?= AdminScreens::FEW ?> players. "A player, a day" = the total of a player's sessions on a day.</p>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Group</th><th class="num">Players</th><th class="num">Sessions</th><th class="num">Sessions a player, a day</th><th class="num">Session: median</th><th class="num">Average</th><th class="num">90%</th><th class="num">Longest</th><th class="num">A player, a day: median</th><th class="num">Average</th><th class="num">90%</th><th class="num">Longest</th></tr></thead><tbody>
    <?php $sep = ['acct' => 'Accounts and guests', 'new' => 'New and older accounts', 'android' => 'Platform', 'posted' => 'Posted that day'];
          if ($time['countries']) $sep['cc_' . $time['countries'][0]] = 'Countries';
          foreach ($T as $k => $g):
              if ($g['sessions'] === 0 && $k !== 'all') continue;
              if (isset($sep[$k])) echo '<tr><td colspan="12" class="hint" style="padding-top:10px"><b>' . ui_e($sep[$k]) . '</b></td></tr>'; ?>
        <tr><td><?= ui_e($g['label']) ?></td><td class="num"><?= $n($g['players']) ?><?= $few($g['players']) ?></td><td class="num"><?= $n($g['sessions']) ?></td><td class="num"><?= number_format($g['perPlayerDay'], 1) ?></td>
            <td class="num"><b><?= $secs($g['session']['med']) ?></b></td><td class="num"><?= $secs($g['session']['avg']) ?></td><td class="num"><?= $secs($g['session']['p90']) ?></td><td class="num"><?= $secs($g['session']['max']) ?></td>
            <td class="num"><b><?= $secs($g['playerDay']['med']) ?></b></td><td class="num"><?= $secs($g['playerDay']['avg']) ?></td><td class="num"><?= $secs($g['playerDay']['p90']) ?></td><td class="num"><?= $secs($g['playerDay']['max']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div>

<?php // ── 2. Charts per day ────────────────────────────────────────────────────────────────────────────────────
$S = $time['series']; $dl = $time['days']; $marks = admin_chart_marks($p['from']);
$C = fn (string $t, array $sr, array $o = []) => admin_chart($t, $dl, $sr, $o + ['height' => 170, 'marks' => $marks]);
$min = fn (array $xs) => array_map(fn ($v) => $v === null ? null : round($v / 60, 1), $xs);
$a1 = $a7 = $a30 = $ratio = [];
foreach ($dl as $d) {
    $x = $time['active'][$d] ?? null;
    $a1[$d] = $x['d1'] ?? null; $a7[$d] = $x['d7'] ?? null; $a30[$d] = $x['d30'] ?? null;
    $ratio[$d] = $x && $x['d7'] ? $x['d1'] / $x['d7'] : null;
}
// Share of the time on screens, the top 8 and the rest (the table's filters).
$ts = array_values(array_filter($data['rank'], fn ($r) => $r['tot'] > 0));
usort($ts, fn ($a, $b) => $b['tot'] <=> $a['tot']);
$tsum = max(1, array_sum(array_column($ts, 'tot')));
$tshare = array_map(fn ($r) => [AdminScreens::label($r['screen']), $r['tot'] / $tsum, $r['screen']], array_slice($ts, 0, 8));
$rest = array_sum(array_column(array_slice($ts, 8), 'tot'));
if ($rest > 0) $tshare[] = ['Other screens (' . (count($ts) - 8) . ')', $rest / $tsum, ''];
$hours = $time['hours']; $hmax = max(1, ...$hours);
?>
<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr));gap:12px;margin-bottom:16px">
    <?= $C('A session per day, median and average', ['Median' => $S['medLen'], 'Average' => $S['avgLen']], ['unit' => ' s', 'note' => 'Seconds, sessions started that day.']) ?>
    <?= $C('Time a player per day, median and average', ['Median' => $min($S['medPlayer']), 'Average' => $min($S['avgPlayer'])], ['unit' => ' min', 'note' => 'Minutes: the total of a player\'s sessions that day.']) ?>
    <?= $C('Active players', ['That day' => $a1, 'Over 7 days' => $a7, 'Over 30 days' => $a30], ['note' => 'Players with an app event that day, and over the 7 and the 30 days ending that day (web: a screen of the web app, not the pages around it).']) ?>
    <?= $C('Players that day ÷ players over 7 days', ['Day ÷ 7 days' => $ratio], ['unit' => '%', 'max' => 1, 'note' => 'How many of the week\'s players come on a given day.']) ?>
    <?= $C('Sessions a player per day', ['Sessions' => array_map(fn ($v) => round((float) $v, 2), $S['perPlayer'])], ['bars' => ['Sessions'], 'note' => 'Sessions ÷ players active that day.']) ?>
    <?= $C('Total time in the app per day, all players', ['Hours' => array_map(fn ($v) => round($v / 3600, 1), $S['total'])], ['bars' => ['Hours'], 'unit' => ' h']) ?>
    <div class="card card-pad"><h3 style="margin:0 0 8px">Sessions by hour of the day, the player's local time</h3>
        <div style="display:flex;align-items:flex-end;gap:3px;height:120px" role="img" aria-label="Sessions per local hour: <?= ui_e(implode(', ', $hours)) ?>">
        <?php foreach ($hours as $h => $v): ?><div title="<?= sprintf('%02d:00', $h) ?> · <?= $n($v) ?> sessions" style="flex:1;background:var(--brand);border-radius:3px 3px 0 0;height:<?= max(1, (int) round(110 * $v / $hmax)) ?>px"></div><?php endforeach; ?>
        </div>
        <div style="display:flex;justify-content:space-between" class="hint"><span>0 h</span><span>6 h</span><span>12 h</span><span>18 h</span><span>23 h</span></div>
        <p class="hint" style="margin:6px 0 0">The phone's time zone at the start of the session. Busiest: <?= sprintf('%02d h', (int) array_search(max($hours), $hours, true)) ?>.</p></div>
    <div class="card card-pad"><h3 style="margin:0 0 8px">Where the time goes</h3>
        <p class="hint" style="margin:0 0 8px">Share of the time spent on screens, the top 8 and the rest (the table's filters). Time on a screen = until the next screen or the session's last event.</p>
        <?php foreach ($tshare as [$label, $share, $scr]): ?>
            <div style="display:grid;grid-template-columns:minmax(110px,40%) 1fr 44px;gap:8px;align-items:center;margin-bottom:5px">
                <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= $scr !== '' ? '<a href="' . ui_e($q(['screen' => $scr])) . '#screen">' . ui_e($label) . '</a>' : ui_e($label) ?></span>
                <div style="background:var(--line);border-radius:4px;height:12px"><div style="width:<?= round($share * 100, 1) ?>%;background:var(--brand);height:12px;border-radius:4px"></div></div>
                <span class="num" style="text-align:right"><?= $pc($share) ?></span>
            </div>
        <?php endforeach; ?>
        <?php if (!$tshare): ?><p class="hint">No visit.</p><?php endif; ?>
    </div>
</div>

<?php if ($detail): $dr = null; foreach ($data['rank'] as $r) if ($r['screen'] === $screen) $dr = $r; ?>
<div class="card" style="margin-bottom:16px" id="screen">
    <p style="margin:0 0 6px"><a href="<?= ui_e($q(['screen' => null])) ?>">← All screens</a></p>
    <h3 style="margin:0 0 4px"><?= ui_e(AdminScreens::label($screen)) ?> <span class="hint"><?= ui_e($screen) ?></span></h3>
    <p class="hint" style="margin:0 0 10px"><?= $dr ? $n($dr['players']) . ' players' . $few($dr['players']) . ' · ' . $n($dr['visits']) . ' visits · median ' . $secs($dr['med']) . ' (' . $secs($dr['med1']) . ' without the visits under 1 s) · ' . $pc($dr['share']) . ' of active players' : 'No visit in this period.' ?></p>
    <?php $days = []; for ($d = $p['from']; $d <= $p['to']; $d = AdminSignups::shift($d, 1)) $days[$d] = $detail['days'][$d] ?? ['players' => 0, 'visits' => 0];
          echo admin_chart('Players per day', array_keys($days), ['Players' => array_map(fn ($x) => $x['players'], $days), 'Visits' => array_map(fn ($x) => $x['visits'], $days)], [
              'bars' => ['Players'], 'solid' => true, 'hidden' => ['Visits'], 'marks' => $marks, 'height' => 170, 'bare' => true,
              'note' => 'Players per day · A = app update · R = Render deploy · M = an ad change.',
          ]); ?>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(260px,100%),1fr));gap:16px;margin-top:14px">
        <?php foreach (['from' => 'Came from', 'next' => 'Went next'] as $k => $title): ?>
        <div><h4 style="margin:0 0 6px"><?= $title ?></h4><table class="data"><tbody>
            <?php foreach (array_slice($detail[$k], 0, 12) as $x): ?><tr><td><?= ui_e($name((string) $x['screen'])) ?></td><td class="num"><?= $n($x['visits']) ?></td><td class="num hint"><?= $n($x['players']) ?> pl.</td></tr><?php endforeach; ?>
            <?php if (!$detail[$k]): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php endforeach; ?>
        <div><h4 style="margin:0 0 6px">Shown, then acted on</h4>
            <p class="hint" style="margin:0 0 6px">Each "…_shown / _viewed / _seen" event and the most used event of the same name (tapped, opened…), by players. A guess from the names.</p>
            <table class="data"><tbody>
            <?php foreach ($detail['pairs'] as $x): ?><tr><td><?= ui_e($x['shown']) ?><br><span class="hint"><?= ui_e($x['acted'] ?? 'no follow-up event') ?></span></td><td class="num"><?= $n($x['actedBy']) ?>/<?= $n($x['players']) ?></td><td class="num"><b<?= $x['rate'] < 0.1 && $x['players'] >= AdminScreens::FEW ? ' style="color:var(--bad)"' : '' ?>><?= $pc($x['rate']) ?></b></td></tr><?php endforeach; ?>
            <?php if (!$detail['pairs']): ?><tr><td class="hint">No "shown" event on this screen.</td></tr><?php endif; ?>
            </tbody></table></div>
    </div>
    <h4 style="margin:14px 0 6px">What players do here</h4>
    <p class="hint" style="margin:0 0 6px">Events sent while this screen was on show, most players first. A tab's own "…_viewed" event can land on the screen just left (it is sent a moment before the screen change).</p>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Event</th><th class="num">Players</th><th class="num">Times</th></tr></thead><tbody>
    <?php foreach (array_slice($detail['events'], 0, 60, true) as $ev => $x): ?><tr><td><?= ui_e($ev) ?></td><td class="num"><?= $n($x['players']) ?></td><td class="num"><?= $n($x['n']) ?></td></tr><?php endforeach; ?>
    <?php if (!$detail['events']): ?><tr><td colspan="3" class="hint">No event.</td></tr><?php endif; ?>
    </tbody></table></div>
</div>
<?php endif; ?>

<?php // ── 3. Every screen ──────────────────────────────────────────────────────────────────────────────────────
$A = $data['active']; ?>
<div class="grid kpis kpis-4" style="margin-bottom:16px">
    <div class="card kpi"><div class="label">Active players</div><div class="value num"><?= $n($A['players']) ?></div><div class="tile-note">saw at least one screen · before: <?= $n($prev['active']['players']) ?></div></div>
    <div class="card kpi"><div class="label">Visits</div><div class="value num"><?= $n($A['visits']) ?></div><div class="tile-note"><?= $A['players'] ? round($A['visits'] / $A['players'], 1) : 0 ?> per player</div></div>
    <div class="card kpi"><div class="label">Time on a screen</div><div class="value num"><?= $secs($A['med']) ?></div><div class="tile-note">median · <?= $secs($A['med1']) ?> without the visits under 1 s · <?= $pc($A['visits'] ? $A['short'] / $A['visits'] : null) ?> of visits under 2 s</div></div>
    <div class="card kpi"><div class="label">Average on a screen</div><div class="value num"><?= $secs($A['avg']) ?></div><div class="tile-note">90% under <?= $secs($A['p90']) ?></div></div>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Every screen</h3>
    <p class="hint" style="margin:0 0 10px">Click a screen for its detail. Players = distinct players who opened it; visits = times it was shown (the same screen twice in a row, a reload or the Today double mount, counts once; a session that starts on a screen counts it). Time = until the next screen or the session's last event, capped at 30 minutes; hover a median for the median without the visits under 1 s. Of time = its share of all the time on screens. Bounce = visits under 2 seconds. Exit = visits after which the session ended. Came from / went to = the 3 screens most often just before and after, as a share of its visits ("start / left" = the session started or ended there). Change = players against <?= ui_e($p['prevFrom'] . ' – ' . $p['prevTo']) ?> (then). Trend = players per day. Grey "few" = under <?= AdminScreens::FEW ?> players.</p>
    <?php $th = function (string $col, string $label, bool $num = true) use ($q, $sort, $dir): string {
        $next = $sort === $col && $dir === 'desc' ? 'asc' : 'desc';
        return '<th' . ($num ? ' class="num"' : '') . '><a href="' . ui_e($q(['sort' => $col, 'dir' => $next])) . '">' . ui_e($label) . ($sort === $col ? ($dir === 'desc' ? ' ↓' : ' ↑') : '') . '</a></th>';
    }; ?>
    <div class="table-wrapper"><table class="data">
        <thead><tr><?= $th('screen', 'Screen', false) ?><?= $th('players', 'Players') ?><?= $th('visits', 'Visits') ?><?= $th('perPlayer', 'Per player') ?><?= $th('timeShare', 'Of time') ?><?= $th('med', 'Median') ?><?= $th('avg', 'Average') ?><?= $th('p90', '90%') ?><?= $th('bounce', 'Bounce') ?><?= $th('share', 'Of active') ?><th class="num">Exit</th><th>Came from</th><th>Went to</th><?= $th('change', 'Change') ?><th>Trend</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $fl = $flow[$r['screen']] ?? ['from' => [], 'to' => [], 'days' => []]; ?>
            <tr><td><a href="<?= ui_e($q(['screen' => $r['screen']])) ?>#screen"><?= ui_e(AdminScreens::label($r['screen'])) ?></a> <span class="hint"><?= ui_e($r['screen']) ?></span></td>
                <td class="num"><?= $n($r['players']) ?><?= $few($r['players']) ?></td><td class="num"><?= $n($r['visits']) ?></td>
                <td class="num"><?= number_format($r['perPlayer'], 1) ?></td><td class="num"><?= $pc($r['timeShare']) ?></td>
                <td class="num" title="Without the visits under 1 s: <?= ui_e($secs($r['med1'])) ?>"><?= $secs($r['med']) ?></td><td class="num"><?= $secs($r['avg']) ?></td><td class="num"><?= $secs($r['p90']) ?></td>
                <td class="num"><?= $pc($r['bounce']) ?></td><td class="num"><?= $pc($r['share']) ?></td><td class="num"><?= $pc($r['exitRate']) ?></td>
                <td style="min-width:150px;font-size:var(--fs-sm)"><?= $top3($fl['from']) ?></td><td style="min-width:150px;font-size:var(--fs-sm)"><?= $top3($fl['to']) ?></td>
                <td class="num" style="white-space:nowrap"><?= $updown($r['change'], (int) $r['prev']) ?></td><td><?= $spark($fl['days']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="15" class="hint">No visit in this period.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>

<?php // ── 4. Paths ─────────────────────────────────────────────────────────────────────────────────────────── ?>
<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(300px,100%),1fr));gap:16px;margin-bottom:8px">
    <?php foreach (['first' => ['First screen of a session', 'Where sessions start.'], 'last' => ['Last screen of a session', 'Where players leave.']] as $k => [$title, $hint]): ?>
    <div class="card"><h3 style="margin:0 0 6px"><?= $title ?></h3><p class="hint" style="margin:0 0 6px"><?= $hint ?> Share = of all sessions.</p>
        <table class="data"><tbody>
        <?php foreach (array_slice($data[$k], 0, 15) as $x): ?><tr><td><a href="<?= ui_e($q(['screen' => $x['screen']])) ?>#screen"><?= ui_e(AdminScreens::label($x['screen'])) ?></a></td><td class="num"><?= $n($x['sessions']) ?></td><td class="num"><b><?= $pc($x['ofSessions']) ?></b></td></tr><?php endforeach; ?>
        <?php if (!$data[$k]): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
    <?php endforeach; ?>
    <div class="card"><h3 style="margin:0 0 6px">Paths of 3 screens</h3><p class="hint" style="margin:0 0 6px">The 10 most common runs of 3 screens in a row in a session.</p>
        <table class="data"><tbody>
        <?php foreach ($data['paths'] as $x): ?><tr><td><?= ui_e(implode(' → ', array_map(AdminScreens::label(...), $x['path']))) ?></td><td class="num"><?= $n($x['n']) ?></td><td class="num hint"><?= $n($x['players']) ?> pl.</td></tr><?php endforeach; ?>
        <?php if (!$data['paths']): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
</div>
<p class="hint" style="margin:0 0 16px">First / last screen, paths and the screens table use PostHog's session id (a new one after 30 minutes without an event): a session there can include short trips out of the app.</p>

<?php $F = $firsts; ?>
<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 4px">First session of new accounts</h3>
    <p class="hint" style="margin:0 0 10px">Accounts created in the range (<?= $n($F['n']) ?> with a session in the data): their first session as an account, the one they signed up in (a session as in "Time in the app": one stretch in the app). Came back = any app event on the next Saigon day, or on one of the 7 days after; only accounts whose next day or 7 days are over count there.</p>
    <div class="grid kpis kpis-4" style="margin-bottom:10px">
        <div class="card kpi"><div class="label">How long</div><div class="value num"><?= $secs($F['len']['med']) ?></div><div class="tile-note">median · average <?= $secs($F['len']['avg']) ?> · 90% under <?= $secs($F['len']['p90']) ?></div></div>
        <div class="card kpi"><div class="label">Screens</div><div class="value num"><?= $F['screens']['med'] === null ? '–' : $n($F['screens']['med']) ?></div><div class="tile-note">median screen changes · average <?= $F['screens']['avg'] === null ? '–' : number_format($F['screens']['avg'], 1) ?></div></div>
        <div class="card kpi"><div class="label">Came back the next day</div><div class="value num"><?= $pc($F['next']['n'] ? $F['next']['back'] / $F['next']['n'] : null) ?></div><div class="tile-note"><?= $n($F['next']['back']) ?> of <?= $n($F['next']['n']) ?> accounts</div></div>
        <div class="card kpi"><div class="label">Within 7 days</div><div class="value num"><?= $pc($F['week']['n'] ? $F['week']['back'] / $F['week']['n'] : null) ?></div><div class="tile-note"><?= $n($F['week']['back']) ?> of <?= $n($F['week']['n']) ?> accounts<?= $F['week']['n'] === 0 && $F['n'] > 0 ? ' (none 7 days old yet: choose an earlier range)' : '' ?></div></div>
    </div>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(300px,100%),1fr));gap:16px">
        <div><h4 style="margin:0 0 6px">Where it ends</h4><table class="data"><tbody>
            <?php $fe = max(1, array_sum($F['ends'])); foreach (array_slice($F['ends'], 0, 10, true) as $s => $c): ?><tr><td><?= ui_e($name((string) $s)) ?></td><td class="num"><?= $n($c) ?></td><td class="num"><b><?= $pc($c / $fe) ?></b></td></tr><?php endforeach; ?>
            <?php if (!$F['ends']): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
        <div><h4 style="margin:0 0 6px">Came back, by the screens seen in the first session</h4>
            <div class="table-wrapper"><table class="data"><thead><tr><th>Saw</th><th class="num">Accounts</th><th class="num">Next day</th><th class="num">Within 7 days</th></tr></thead><tbody>
            <?php foreach (array_slice($F['byScreen'], 0, 20, true) as $s => $x): ?>
                <tr><td><?= ui_e(AdminScreens::label((string) $s)) ?></td><td class="num"><?= $n($x['n']) ?><?= $few($x['n']) ?></td>
                    <td class="num"><?= $x['n1'] ? $pc($x['b1'] / $x['n1']) . ' <span class="hint">(' . $n($x['b1']) . '/' . $n($x['n1']) . ')</span>' : '–' ?></td>
                    <td class="num"><?= $x['n7'] ? $pc($x['b7'] / $x['n7']) . ' <span class="hint">(' . $n($x['b7']) . '/' . $n($x['n7']) . ')</span>' : '–' ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$F['byScreen']): ?><tr><td colspan="4" class="hint">No new account in the range.</td></tr><?php endif; ?>
            </tbody></table></div>
            <p class="hint" style="margin:6px 0 0">An account counts under every screen it saw. Seeing a screen is not why someone came back: the accounts that see more screens are the more curious ones to start with.</p></div>
    </div>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Quiet corners</h3>
    <?php $seen = array_column($data['rank'], 'screen'); $quiet = array_filter($rows, fn ($r) => $r['share'] < AdminScreens::QUIET); ?>
    <p class="hint" style="margin:0 0 6px">Screens opened by under <?= round(AdminScreens::QUIET * 100) ?>% of active players in this period (<?= count($quiet) ?>):</p>
    <p style="margin:0 0 12px"><?= $quiet ? implode(' · ', array_map(fn ($r) => '<a href="' . ui_e($q(['screen' => $r['screen']])) . '#screen">' . ui_e(AdminScreens::label($r['screen'])) . '</a> <span class="hint">' . $n($r['players']) . '</span>', $quiet)) : '<span class="hint">None.</span>' ?></p>
    <p class="hint" style="margin:0 0 6px">Routes of the app with no visit in this period (old screens still reachable by a link or a push; a redirect lands on its target and sends no visit of its own):</p>
    <p style="margin:0 0 12px"><?= implode(' · ', array_map(fn ($s) => ui_e($s) . (isset(AdminScreens::REDIRECTS[$s]) ? ' <span class="hint">→ ' . ui_e(AdminScreens::REDIRECTS[$s]) . '</span>' : ''), array_values(array_diff(AdminScreens::ROUTES, $seen)))) ?></p>
    <p class="hint" style="margin:0 0 6px">Seen by players but not screens, so missing from the ranking (their own event, where they have one):</p>
    <ul style="margin:0 0 0 18px"><?php foreach (AdminScreens::NO_EVENT as $what => $ev): ?><li><?= ui_e($what) ?> <span class="hint"><?= ui_e($ev) ?></span></li><?php endforeach; ?></ul>
</div>
<?php
echo '</div>';
admin_foot();
