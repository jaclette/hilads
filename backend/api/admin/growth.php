<?php

declare(strict_types=1);

// Growth › Growth (owner, 2026-12-25): growth as curves. Numbers: AdminGrowth (each figure from the same rules as its
// detailed page). Ad marks are entered here by hand.

admin_require_login();
require_once __DIR__ . '/_chart.php';

$self = '/admin/growth';
$back = $self . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
if ($method === 'POST') {
    csrf_verify();
    $before = AdminGrowth::adMarksAll();
    try {
        if (($_POST['do'] ?? '') === 'mark') AdminGrowth::addMark((string) ($_POST['day'] ?? ''), (string) ($_POST['note'] ?? ''), admin_actor());
        if (($_POST['do'] ?? '') === 'unmark') AdminGrowth::deleteMark((string) ($_POST['id'] ?? ''), admin_actor());
        if (class_exists('AdminAuth')) AdminAuth::log('growth.ad_marks', 'app_settings', 'growth_ad_marks', $before, AdminGrowth::adMarksAll());
    } catch (\InvalidArgumentException $ex) {
        admin_redirect($back . (str_contains($back, '?') ? '&' : '?') . 'markerr=1');
    }
    admin_redirect($back);
}

$today  = AdminSignups::today();
$valid  = static fn ($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
$period = (string) ($_GET['period'] ?? '30');
$from   = $valid($_GET['from'] ?? '');
$to     = $valid($_GET['to'] ?? '');
if ($period === 'custom' && $from !== '') {
    if ($to === '' || $to > $today) $to = $today;
    if ($to < $from) [$from, $to] = [$to, $from];
} else {
    if (!in_array($period, ['7', '30', '90', 'since'], true)) $period = '30';
    $to = $today;
    $from = $period === 'since' ? AdminGrowth::CAMPAIGN_START : AdminSignups::shift($today, -((int) $period - 1));
}
if ((strtotime($to) - strtotime($from)) / 86400 > 365) $from = AdminSignups::shift($to, -365);
$gran   = ($_GET['by'] ?? '') === 'week' ? 'week' : 'day';
$noTeam = ($_GET['team'] ?? '') !== '1';
$url    = fn (array $over = []) => $self . '?' . http_build_query(array_filter($over + ['period' => $period, 'from' => $period === 'custom' ? $from : null, 'to' => $period === 'custom' ? $to : null,
                                     'by' => $gran === 'week' ? 'week' : null, 'team' => $noTeam ? null : '1'], fn ($v) => $v !== null && $v !== ''));
$n  = fn ($v) => number_format((float) $v);
$error = null;
try {
    $G = AdminGrowth::stats($from, $to, $noTeam);
    if (isset($G['error'])) $error = $G['error'];
    $marks = admin_chart_marks(AdminSignups::shift($from, -7));
    $team = AdminComments::team();
} catch (\Throwable $ex) {
    error_log('[growth] ' . $ex->getMessage());
    $error = 'Could not load: ' . $ex->getMessage();
}

admin_head('Growth');
admin_nav($self);
echo '<div class="admin-main">';
echo ui_page_head('Growth', 'Growth', 'Growth as curves. Real players: seeded, demo, store review and deleted accounts and @hilads left out; "without the team" (the default) also leaves out @jaclette and the internal, tester and test accounts. Saigon days (UTC+7). Every figure comes from the database, none from app events, and each one from the same rules as the page it links to.');
if ($error) { echo '<div class="flash flash-error">' . ui_e($error) . '</div></div>'; admin_foot(); return; }

$week = $gran === 'week';
$rows = $week ? $G['weeks'] : $G['days'];
$xs = array_keys($rows);
$col = fn (string $k) => array_map(fn ($r) => $r[$k], $rows);
// Marks on a week chart go to the week's Monday.
$cm = $week ? array_map(fn ($m) => ['day' => AdminGrowth::weekOf($m['day'])] + $m, $marks) : $marks;
$C = fn (string $t, array $s, array $o = []) => admin_chart($t, $xs, $s, $o + ['marks' => $cm, 'height' => 230, 'week' => $week]);
$ret = $week ? array_map(fn ($r) => $r['ret'], $G['weeks']) : $G['returns'];
$rate = fn (string $k) => array_map(fn ($r) => $r[$k . 'n'] > 0 ? $r[$k] / $r[$k . 'n'] : null, $ret);
$grey = array_fill_keys(array_keys(array_filter($ret, fn ($r) => $r['n'] < AdminGrowth::FEW)), true);
$T = $G['tiles']['now']; $P = $G['tiles']['prev'];
$spark = function (array $vals): string {
    $vals = array_values($vals);
    $c = count($vals); $max = max(1, ...$vals); $pts = [];
    foreach ($vals as $i => $v) $pts[] = round($c > 1 ? 100 * $i / ($c - 1) : 50, 1) . ',' . round(24 - 22 * $v / $max, 1);
    return '<svg viewBox="0 0 100 26" preserveAspectRatio="none" style="width:100%;height:26px;display:block;margin-top:4px" aria-hidden="true"><polyline fill="none" stroke="var(--accent,#e86520)" stroke-width="1.5" vector-effect="non-scaling-stroke" points="' . implode(' ', $pts) . '"/></svg>';
};
$delta = function (float $now, float $prev) {
    $c = AdminGrowth::change($now, $prev);
    if ($c === null) return '<div class="tile-note hint">no figure before</div>';
    $s = $c >= 0 ? '+' : '−';
    return '<div class="tile-note" style="color:var(' . ($c >= 0 ? '--ok' : '--bad') . ')">' . $s . round(abs($c) * 100) . '% vs the period before</div>';
};
$tiles = [
    ['Accounts in total', 'total', 'total', '/admin/users'], ['New accounts', 'new', 'new', '/admin/users'],
    ['Active players', 'active', 'active', '/admin'], ['Players who posted', 'posters', 'posters', '/admin/first-session'],
    ['Photos', 'photos', 'photos', '/admin/photos'], ['Likes', 'likes', 'likes', '/admin/comments'],
    ['Comments', 'comments', 'comments', '/admin/comments'], ['Friendships', 'friendships', 'newPairs', '/admin/friends'],
];
?>
<div class="card" style="margin-bottom:16px">
    <form class="toolbar" method="GET" action="<?= $self ?>" style="flex-wrap:wrap">
        <?php foreach (['7' => '7 days', '30' => '30 days', '90' => '90 days', 'since' => 'Since 17 Dec'] as $k => $l): ?>
            <a class="btn btn-sm <?= $period === $k ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['period' => $k, 'from' => null, 'to' => null])) ?>"><?= $l ?></a>
        <?php endforeach; ?>
        <input type="hidden" name="period" value="custom"><?php if ($week): ?><input type="hidden" name="by" value="week"><?php endif; ?><?php if (!$noTeam): ?><input type="hidden" name="team" value="1"><?php endif; ?>
        <input class="input" type="date" name="from" value="<?= ui_e($from) ?>" max="<?= $today ?>"><span class="hint" style="margin:0">to</span>
        <input class="input" type="date" name="to" value="<?= ui_e($to) ?>" max="<?= $today ?>"><button class="btn btn-sm" type="submit">Show</button>
        <span style="flex:1"></span>
        <a class="btn btn-sm <?= !$week ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['by' => null])) ?>">Day</a>
        <a class="btn btn-sm <?= $week ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['by' => 'week'])) ?>">Week</a>
        <a class="btn btn-sm <?= $noTeam ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['team' => null])) ?>">Without the team</a>
        <a class="btn btn-sm <?= !$noTeam ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['team' => '1'])) ?>">With the team</a>
    </form>
    <p class="hint" style="margin:0"><?= ui_e("{$from} → {$to}") ?> · compared with <?= ui_e("{$G['prevFrom']} → {$G['prevTo']}") ?> · computed <?= ui_e(ui_when($G['at'])) ?> (kept 5 minutes)<?= $week ? ' · weeks start on Monday; a week cut by the range counts only its days in it' : '' ?>.
        Dashed lines: A = app update, R = Render deploy, M = an ad change (the form at the bottom).</p>
</div>

<div class="grid kpis" style="margin-bottom:16px">
<?php foreach ($tiles as [$label, $tk, $sk, $href]): ?>
    <a class="card kpi" href="<?= $href ?>"><div class="label"><?= ui_e($label) ?></div><div class="value num"><?= $n($T[$tk]) ?></div>
        <?= $delta((float) $T[$tk], (float) $P[$tk]) ?><?= $spark(array_map(fn ($r) => $r[$sk], $G['days'])) ?></a>
<?php endforeach; ?>
</div>
<p class="hint" style="margin:-8px 0 16px">Tiles: the whole range (players counted once) against the range of the same length before it; accounts in total at the end of each range.</p>

<?= $C('a. Accounts in total, new accounts ' . ($week ? 'per week' : 'per day'), ['Accounts in total' => $col('total'), 'New accounts' => $col('new')], ['bars' => ['New accounts'], 'link' => ['/admin/users', 'Users']]) ?>
<?= $C('b. Active players', $week ? ['Active that week' => $col('active')] : ['Active that day' => $col('active'), 'Active in the 7 days to that day' => $col('activeWeek')], ['link' => ['/admin', 'Dashboard'], 'note' => 'Active: opened the app (recorded from Dec 21) or did something (city arrival, photo, like, comment, chat or private message), the Dashboard\'s came-back rule.']) ?>
<?php
$post = $col('posters');
$avg = [];
if (!$week) { $ad = $G['all']; $keys = array_keys($ad); foreach ($xs as $d) { $i = array_search($d, $keys, true); $sl = array_slice($ad, max(0, $i - 6), 7); $avg[$d] = array_sum(array_column($sl, 'posters')) / max(1, count($sl)); } }
echo $C('c. Players who posted', $week ? ['Posted that week' => $post] : ['Posted that day' => $post, '7-day average' => $avg], ['link' => ['/admin/first-session', 'First session']]);
echo $C('d. The habit: players who posted on at least 3 of the last 7 days', ['Players' => $col('habit')], ['link' => ['/admin/first-session', 'First session'], 'note' => $week ? 'Per week: the value on the week\'s last day.' : null]);
echo $C('e. Photos, likes and comments', ['Photos' => $col('photos'), 'Likes' => $col('likes'), 'Comments' => $col('comments')], ['link' => ['/admin/comments', 'Comments']]);
echo $C('f. Players who liked, commented or waved', ['Liked' => $col('likers'), 'Commented' => $col('commenters'), 'Waved' => $col('wavers')], ['link' => ['/admin/waves', 'Waves']]);
echo $C('g. Friendships', ['Pairs of friends in total' => $col('pairs'), 'Players with at least one friend' => $col('withFriend')], ['link' => ['/admin/friends', 'Friends']]);
echo $C('h. Countries and cities with at least one photo', ['Countries' => $col('countries'), 'Cities' => $col('cities')], ['link' => ['/admin/photos', 'Photos']]);
echo $C('i. Returns of each ' . ($week ? "week's" : "day's") . ' sign-ups', ['Back the next day' => $rate('d1'), 'Back within 7 days' => $rate('d7')],
        ['max' => 1.0, 'unit' => '%', 'grey' => $grey, 'greyNote' => 'under 10 sign-ups',
         'counts' => ['Back the next day' => array_map(fn ($r) => $r['d1n'] ? [$r['d1'], $r['d1n']] : null, $ret), 'Back within 7 days' => array_map(fn ($r) => $r['d7n'] ? [$r['d7'], $r['d7n']] : null, $ret)], 'link' => ['/admin/first-session', 'First session'], 'note' => 'Back: active on the next Saigon day, or on one of the 7 days after the sign-up day. A day not over yet is left out. Grey: under 10 accounts.']);
$srcNames = array_keys($G['sourceTotals']);
$top = array_slice($srcNames, 0, 5);
$stack = [];
foreach ($top as $s) $stack[$s] = $week ? array_map(fn ($w) => $w['src'][$s] ?? 0, $G['weeks']) : array_map(fn ($d) => $G['sources'][$s][$d] ?? 0, array_combine($xs, $xs));
if (count($srcNames) > 5) {
    $rest = array_slice($srcNames, 5);
    $stack['Other sources'] = $week ? array_map(fn ($w) => array_sum(array_intersect_key($w['src'] ?? [], array_flip($rest))), $G['weeks'])
                                    : array_map(fn ($d) => array_sum(array_map(fn ($s) => $G['sources'][$s][$d] ?? 0, $rest)), array_combine($xs, $xs));
}
echo $C('j. New accounts per ad source', $stack ?: ['None' => []], ['stack' => array_keys($stack), 'link' => ['/admin/users', 'Users'],
        'note' => 'From the sign-up\'s link (utm source · campaign). "Without source": no link recorded. Over the range: ' . ui_e(implode(' · ', array_map(fn ($s, $v) => "{$s} {$v}", array_keys($G['sourceTotals']), $G['sourceTotals']))) . '.']);
?>

<div class="card" id="ad-marks" style="margin-bottom:16px"><h3 style="margin:0 0 8px">Ad marks</h3>
    <p class="hint" style="margin:0 0 8px">Admin can't see Meta: add the day an ad set was changed, it shows as M on every chart (Growth, Waves, Comments).</p>
    <?php if (isset($_GET['markerr'])): ?><div class="flash flash-error">A mark needs a date and a note.</div><?php endif; ?>
    <form class="toolbar" method="POST" action="<?= ui_e($back) ?>" style="flex-wrap:wrap"><?= csrf_input() ?>
        <input class="input" type="date" name="day" value="<?= $today ?>" max="<?= $today ?>" required>
        <input class="input" type="text" name="note" maxlength="120" placeholder="What changed (e.g. new ad set FR, budget ×2)" style="min-width:320px" required>
        <button class="btn btn-sm btn-primary" name="do" value="mark">Add the mark</button></form>
    <table class="data"><tbody>
    <?php foreach (array_reverse(AdminGrowth::adMarksAll()) as $m): ?>
        <tr><td class="num"><?= ui_e((string) $m['day']) ?></td><td><?= ui_e((string) ($m['note'] ?? '')) ?></td><td class="hint"><?= ui_e((string) ($m['by'] ?? '')) ?></td>
            <td><form method="POST" action="<?= ui_e($back) ?>" style="margin:0"><?= csrf_input() ?><input type="hidden" name="id" value="<?= ui_e((string) ($m['id'] ?? '')) ?>"><button class="btn btn-sm" name="do" value="unmark">Remove</button></form></td></tr>
    <?php endforeach; ?>
    <?php if (!AdminGrowth::adMarksAll()): ?><tr><td class="hint">No mark yet.</td></tr><?php endif; ?>
    </tbody></table>
</div>
<?php
echo '</div>';
admin_foot();
