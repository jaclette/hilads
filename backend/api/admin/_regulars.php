<?php

declare(strict_types=1);

// Community › Users › Most regular players + Slipping away (owner, 2026-12-26). Numbers: AdminRegulars.
// Its own query parameters (rp, rfrom, rto, rteam, rsort, rdir) so the Users page's sign-up range and filters stay as they are.

require_once __DIR__ . '/_chart.php';
require_once __DIR__ . '/_people.php';

/** The period and switches of the block, from $_GET. */
function regulars_params(): array
{
    $today = AdminSignups::today();
    $valid = static fn ($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
    $period = (string) ($_GET['rp'] ?? '7');
    $from = $valid($_GET['rfrom'] ?? '');
    $to = $valid($_GET['rto'] ?? '');
    if ($period === 'custom' && $from !== '') {
        if ($to === '' || $to > $today) $to = $today;
        if ($to < $from) [$from, $to] = [$to, $from];
        if (AdminRegulars::span($from, $to) > 120) $from = AdminSignups::shift($to, -119);
    } else {
        if (!in_array($period, ['7', '30', 'since'], true)) $period = '7';
        $to = $today;
        $from = $period === 'since' ? AdminRegulars::CAMPAIGN_START : AdminSignups::shift($today, -((int) $period - 1));
    }
    $sorts = ['active', 'share', 'photoDays', 'streak', 'longest', 'likes', 'comments', 'waves', 'friends', 'signup', 'seen'];
    $sort = in_array($_GET['rsort'] ?? '', $sorts, true) ? (string) $_GET['rsort'] : 'active';
    return ['period' => $period, 'from' => $from, 'to' => $to, 'noTeam' => ($_GET['rteam'] ?? '') !== '1',
            'sort' => $sort, 'asc' => ($_GET['rdir'] ?? '') === 'asc'];
}

/** The top rows for a sort (the top 30 by that column; ties: active days, then photo days). */
function regulars_top(array $rows, string $sort, bool $asc): array
{
    uasort($rows, function ($a, $b) use ($sort, $asc) {
        $x = $a[$sort] ?? 0; $y = $b[$sort] ?? 0;
        $r = $asc ? ($x <=> $y) : ($y <=> $x);
        return $r !== 0 ? $r : ([$b['active'], $b['photoDays']] <=> [$a['active'], $a['photoDays']]);
    });
    return array_slice($rows, 0, AdminRegulars::TOP, true);
}

/**
 * One part of the block, for its tab of Users (owner, 2026-12-26: the accounts come first, the rest in tabs):
 * 'top' (Regulars), 'slipping' (Slipping away) or 'charts'. Each shows the period and the team switch.
 */
function regulars_block(string $part = 'top'): string
{
    $P = regulars_params();
    $e = fn ($s) => ui_e((string) $s);
    $tab = ['top' => 'regulars', 'slipping' => 'slipping', 'charts' => 'charts'][$part] ?? 'regulars';
    $base = ['tab' => $tab, 'rp' => $P['period'], 'rfrom' => $P['period'] === 'custom' ? $P['from'] : null, 'rto' => $P['period'] === 'custom' ? $P['to'] : null,
             'rteam' => $P['noTeam'] ? null : '1', 'rsort' => $P['sort'] === 'active' ? null : $P['sort'], 'rdir' => $P['asc'] ? 'asc' : null];
    $url = fn (array $over = [], string $path = '/admin/users') => $path . '?' . http_build_query(array_filter($over + $base, fn ($v) => $v !== null && $v !== ''));
    try {
        $R = AdminRegulars::stats($P['from'], $P['to'], $P['noTeam']);
        if (isset($R['error'])) throw new \RuntimeException($R['error']);
        $marks = admin_chart_marks(AdminSignups::shift($R['days'][0], -7));
    } catch (\Throwable $ex) {
        error_log('[admin] regulars: ' . $ex->getMessage());
        return '<div class="card" id="regulars" style="margin-bottom:16px"><div class="card-body"><p class="muted">Most regular players could not be loaded.</p></div></div>';
    }
    $day = fn (string $d) => date('D j M', strtotime($d . ' 12:00:00 UTC'));
    $seen = fn (?int $t) => $t ? '<span title="' . $e(ui_when($t)) . '">' . $e(ui_ago($t)) . '</span>' : '<span class="faint">–</span>';
    $who = fn (array $r) => '<a href="/admin/users/' . $e(urlencode($r['id'])) . '/edit" style="color:var(--text)"><b>' . $e($r['name'] !== '' ? $r['name'] : '–') . '</b>'
        . ($r['username'] !== '' ? ' <span class="faint">@' . $e($r['username']) . '</span>' : '') . '</a>';

    $h = '<div id="regulars">';
    // The period and the team switch.
    $h .= '<form method="GET" action="/admin/users" class="toolbar" style="margin-bottom:8px"><input type="hidden" name="tab" value="' . $e($tab) . '">';
    $h .= ui_tabs([
        ['7 days', $url(['rp' => '7', 'rfrom' => null, 'rto' => null]), null, $P['period'] === '7'],
        ['30 days', $url(['rp' => '30', 'rfrom' => null, 'rto' => null]), null, $P['period'] === '30'],
        ['Since 17 Dec', $url(['rp' => 'since', 'rfrom' => null, 'rto' => null]), null, $P['period'] === 'since'],
    ], 'Period');
    $h .= '<input type="hidden" name="rp" value="custom"><input type="date" name="rfrom" value="' . $e($P['from']) . '" aria-label="From">'
        . '<input type="date" name="rto" value="' . $e($P['to']) . '" aria-label="To">'
        . ($P['noTeam'] ? '' : '<input type="hidden" name="rteam" value="1">') . '<button class="btn btn-sm" type="submit">Custom</button>';
    $h .= ui_tabs([
        ['Without the team', $url(['rteam' => null]), null, $P['noTeam']],
        ['With the team', $url(['rteam' => '1']), null, !$P['noTeam']],
    ], 'Team');
    $h .= '</form>';

    // Most regular players.
    $th = function (string $key, string $label, string $title = '') use ($P, $url, $e): string {
        $on = $P['sort'] === $key;
        return '<th' . ($title !== '' ? ' title="' . $e($title) . '"' : '') . '><a style="color:inherit" href="' . $e($url(['rsort' => $key === 'active' ? null : $key, 'rdir' => $on && !$P['asc'] ? 'asc' : null])) . '">'
            . $e($label) . ($on ? ($P['asc'] ? ' ↑' : ' ↓') : '') . '</a></th>';
    };
    $top = regulars_top($R['rows'], $P['sort'], $P['asc']);
    if ($part === 'top') {
    $h .= '<div class="card" style="margin-bottom:16px"><div class="card-head" style="display:flex;align-items:baseline;gap:8px;flex-wrap:wrap"><h3 style="margin:0">Most regular players</h3>'
        . '<span class="hint">' . $e($day($R['from'])) . ' to ' . $e($day($R['to'])) . ' · ' . number_format($R['activeInPeriod']) . ' of ' . number_format($R['players'])
        . ' players active in the period · top ' . AdminRegulars::TOP . ' · computed ' . $e(date('H:i', (int) $R['at'])) . '</span>'
        . '<a class="btn btn-sm" style="margin-left:auto" href="' . $e($url(['list' => 'top'], '/admin/users/regulars.csv')) . '">Export CSV</a></div>';
    $h .= '<div class="table-wrap"><table class="table"><thead><tr><th>#</th><th>Player</th>'
        . $th('active', 'Days active', 'Days with an app open or something done, in the period')
        . $th('share', 'Share', 'Days active of the days since sign-up (or since the period started)')
        . $th('photoDays', 'Photo days') . $th('streak', 'Streak', 'Photo days in a row, to today or yesterday') . $th('longest', 'Longest')
        . $th('likes', 'Likes') . $th('comments', 'Comments') . $th('waves', 'Waves') . $th('friends', 'Friends', 'Friends now')
        . $th('signup', 'Signed up') . '<th>Country</th><th>Platform</th><th>Ad source</th>' . $th('seen', 'Last seen') . '</tr></thead><tbody>';
    $i = 0;
    foreach ($top as $r) {
        $i++;
        $h .= '<tr><td class="num faint">' . $i . '</td><td>' . $who($r) . '</td>'
            . '<td class="num"><b>' . $r['active'] . '</b> <span class="faint">of ' . $r['possible'] . '</span></td>'
            . '<td class="num">' . ($r['share'] !== null ? round(100 * $r['share']) . '%' : '–') . '</td>'
            . '<td class="num">' . $r['photoDays'] . '</td><td class="num">' . $r['streak'] . '</td><td class="num">' . $r['longest'] . '</td>'
            . '<td class="num">' . $r['likes'] . '</td><td class="num">' . $r['comments'] . '</td><td class="num">' . $r['waves'] . '</td><td class="num">' . $r['friends'] . '</td>'
            . '<td style="white-space:nowrap">' . $e(date('j M', strtotime($r['signup'] . ' 12:00 UTC'))) . '</td>'
            . '<td>' . ($r['country'] !== '' ? people_flag($r['country']) . ' ' . $e($r['country']) : '<span class="faint">–</span>') . '</td>'
            . '<td>' . ($r['platform'] !== '' ? people_platform($r['platform']) : '<span class="faint">–</span>') . '</td>'
            . '<td class="td-clip">' . $e($r['source']) . '</td><td style="white-space:nowrap">' . $seen($r['seen']) . '</td></tr>';
    }
    if (!$top) $h .= '<tr><td colspan="16" class="muted">No player active in this period.</td></tr>';
    $h .= '</tbody></table></div></div>';
    }

    if ($part === 'charts') {
    // The charts: every player of the same rules, at least the 28 days ending the period's last day.
    $days = $R['days'];
    $series = fn (callable $f) => array_combine($days, array_map($f, $days));
    $names = ['1 day', '2 days', '3–4 days', '5–6 days', 'Every day'];
    $b = [];
    foreach ($names as $nm) $b[$nm] = $series(fn ($d) => $R['daily'][$d]['buckets'][$nm]);
    $mix = ['New' => $series(fn ($d) => $R['daily'][$d]['new']), 'Returning' => $series(fn ($d) => $R['daily'][$d]['returning']),
            'Reactivated' => $series(fn ($d) => $R['daily'][$d]['reactivated'])];
    $weeks = $R['weeks'];
    $thisWeek = AdminGrowth::weekOf($R['today']);
    $lostS = ['Lost' => array_combine($weeks, array_map(fn ($w) => $R['lost'][$w][0], $weeks))];
    $lostShare = ['Share lost' => array_combine($weeks, array_map(fn ($w) => $R['lost'][$w][1] > 0 ? $R['lost'][$w][0] / $R['lost'][$w][1] : null, $weeks))];
    $lostCounts = ['Share lost' => array_combine($weeks, array_map(fn ($w) => $R['lost'][$w], $weeks))];
    $weekMarks = array_map(fn ($m) => ['day' => AdminGrowth::weekOf($m['day'])] + $m, $marks);
    $grey = isset($R['lost'][$thisWeek]) ? [$thisWeek => true] : [];
    $link = [$url(['tab' => 'regulars', 'rp' => 'custom', 'rfrom' => $days[0], 'rto' => end($days)]), 'The players behind it'];
    $h .= '<div class="grid-2" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:16px;margin-bottom:16px">';
    $h .= admin_chart('Active days out of the last 7', $days, $b, ['stack' => $names, 'bars' => $names, 'marks' => $marks, 'height' => 220, 'link' => $link,
        'note' => 'Each day: the players active in the 7 days ending that day, by how many of those 7 days they were active.']);
    $h .= admin_chart('New, returning and reactivated players', $days, $mix, ['stack' => array_keys($mix), 'bars' => array_keys($mix), 'marks' => $marks, 'height' => 220, 'link' => $link,
        'note' => 'Active that day. New: signed up that day. Returning: also active in the 7 days before. Reactivated: not active in the 7 days before.']);
    $h .= admin_chart('Players lost per week', $weeks, $lostS + $lostShare, ['bars' => ['Lost'], 'week' => true, 'units' => ['Share lost' => '%'], 'hidden' => ['Share lost'],
        'counts' => $lostCounts, 'marks' => $weekMarks, 'grey' => $grey, 'greyNote' => 'this week is not over', 'height' => 220,
        'link' => [$url(['tab' => 'slipping']), 'Slipping away'], 'note' => 'Active the week before (Monday to Sunday) and not that week. The hover box: of the players active the week before.']);
    $h .= '</div>';
    }

    if ($part === 'slipping') {
    // Slipping away.
    $h .= '<div class="card" id="regulars-slipping" style="margin-bottom:16px"><div class="card-head" style="display:flex;align-items:baseline;gap:8px;flex-wrap:wrap"><h3 style="margin:0">Slipping away</h3>'
        . '<span class="hint">Active on at least 3 days from ' . $e($day(AdminSignups::shift($R['today'], -20))) . ' to ' . $e($day(AdminSignups::shift($R['today'], -14)))
        . ', and on none since · ' . count($R['slipping']) . ' player' . (count($R['slipping']) === 1 ? '' : 's') . '</span>'
        . '<a class="btn btn-sm" style="margin-left:auto" href="' . $e($url(['list' => 'slipping'], '/admin/users/regulars.csv')) . '">Export CSV</a></div>';
    $h .= '<div class="table-wrap"><table class="table" data-sortable><thead><tr><th data-sort>Player</th><th data-sort="num">Days active then</th><th data-sort>Last day</th><th data-sort>What they did last</th>'
        . '<th data-sort="num">Photo days, all time</th><th data-sort>Signed up</th><th data-sort>Country</th><th data-sort>Platform</th><th data-sort>Ad source</th><th data-sort="num">Last seen</th></tr></thead><tbody>';
    foreach ($R['slipping'] as $r) {
        $h .= '<tr><td>' . $who($r) . '</td><td class="num">' . $r['daysThen'] . '</td><td data-v="' . $e($r['last']) . '">' . $e($day($r['last'])) . '</td><td>' . $e($r['did']) . '</td>'
            . '<td class="num">' . $r['photoDays'] . '</td><td data-v="' . $e($r['signup']) . '">' . $e(date('j M', strtotime($r['signup'] . ' 12:00 UTC'))) . '</td>'
            . '<td>' . ($r['country'] !== '' ? people_flag($r['country']) . ' ' . $e($r['country']) : '–') . '</td>'
            . '<td>' . ($r['platform'] !== '' ? people_platform($r['platform']) : '–') . '</td><td class="td-clip">' . $e($r['source']) . '</td>'
            . '<td data-v="' . (int) $r['seen'] . '">' . $seen($r['seen']) . '</td></tr>';
    }
    if (!$R['slipping']) $h .= '<tr><td colspan="10" class="muted">Nobody: every player active then came back since.</td></tr>';
    $h .= '</tbody></table></div></div>';
    }
    return $h . '</div>';
}

/** The CSV of one list (top or slipping), without emails. */
function regulars_csv(string $list): void
{
    $P = regulars_params();
    $R = AdminRegulars::stats($P['from'], $P['to'], $P['noTeam']);
    if (isset($R['error'])) { http_response_code(503); echo $R['error']; return; }
    $slip = $list === 'slipping';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ($slip ? 'slipping-away-' . $R['today'] : 'regular-players-' . $R['from'] . '-' . $R['to']) . '.csv"');
    $out = fopen('php://output', 'w');
    $seen = fn (?int $t) => $t ? gmdate('Y-m-d H:i', $t) . ' UTC' : '';
    if ($slip) {
        fputcsv($out, ['user_id', 'username', 'name', 'days_active_then', 'last_day', 'did_last', 'photo_days_all_time', 'signed_up', 'country', 'platform', 'ad_source', 'last_seen']);
        foreach ($R['slipping'] as $r) fputcsv($out, [$r['id'], $r['username'], $r['name'], $r['daysThen'], $r['last'], $r['did'], $r['photoDays'], $r['signup'], $r['country'], $r['platform'], $r['source'], $seen($r['seen'])]);
    } else {
        fputcsv($out, ['rank', 'user_id', 'username', 'name', 'days_active', 'days_possible', 'share', 'photo_days', 'streak', 'longest_streak', 'likes', 'comments', 'waves', 'friends', 'signed_up', 'country', 'platform', 'ad_source', 'last_seen']);
        $i = 0;
        foreach (regulars_top($R['rows'], $P['sort'], $P['asc']) as $r) fputcsv($out, [++$i, $r['id'], $r['username'], $r['name'], $r['active'], $r['possible'],
            $r['share'] !== null ? round($r['share'], 3) : '', $r['photoDays'], $r['streak'], $r['longest'], $r['likes'], $r['comments'], $r['waves'], $r['friends'],
            $r['signup'], $r['country'], $r['platform'], $r['source'], $seen($r['seen'])]);
    }
    fclose($out);
}

/** The player's page: a small calendar of the last 8 weeks, active days and photo days. */
function regulars_calendar(string $uid): string
{
    $today = AdminSignups::today();
    $start = AdminSignups::shift(AdminGrowth::weekOf($today), -49);
    try { $C = AdminRegulars::calendar($uid, $start); } catch (\Throwable $ex) { error_log('[admin] calendar: ' . $ex->getMessage()); return ''; }
    $nA = 0; $nP = 0;
    $h = '<div style="display:grid;grid-template-columns:auto repeat(7,16px);gap:3px;align-items:center;font-size:11px">';
    foreach (['', 'M', 'T', 'W', 'T', 'F', 'S', 'S'] as $l) $h .= '<span class="faint" style="text-align:center">' . $l . '</span>';
    for ($w = $start; $w <= $today; $w = AdminSignups::shift($w, 7)) {
        $h .= '<span class="faint" style="padding-right:6px;white-space:nowrap">' . ui_e(date('j M', strtotime($w . ' 12:00 UTC'))) . '</span>';
        for ($i = 0; $i < 7; $i++) {
            $d = AdminSignups::shift($w, $i);
            $a = isset($C['active'][$d]); $p = isset($C['photo'][$d]);
            if ($a) $nA++;
            if ($p) $nP++;
            $bg = $d > $today ? 'transparent' : ($p ? 'var(--brand)' : ($a ? 'color-mix(in srgb, var(--brand) 30%, transparent)' : 'var(--surface-2)'));
            $title = date('D j M', strtotime($d . ' 12:00 UTC')) . ($p ? ': a photo' : ($a ? ': active' : ($d > $today ? '' : ': not seen')));
            $h .= '<span title="' . ui_e($title) . '" style="width:16px;height:16px;border-radius:4px;background:' . $bg . ($d === $today ? ';outline:1.5px solid var(--text)' : '') . '"></span>';
        }
    }
    $h .= '</div>';
    return '<div class="card" style="margin-bottom:16px;max-width:600px"><div class="card-body"><h3 style="margin:0 0 4px;font-size:14px;font-weight:700">Active days and photo days</h3>'
        . '<p class="hint" style="margin:0 0 10px">The last 8 weeks, Saigon days: <b>' . $nA . '</b> active (an app open or something done), <b>' . $nP . '</b> with a photo. '
        . '<span style="display:inline-block;width:10px;height:10px;border-radius:3px;background:var(--brand)"></span> photo '
        . '<span style="display:inline-block;width:10px;height:10px;border-radius:3px;background:color-mix(in srgb, var(--brand) 30%, transparent)"></span> active</p>' . $h . '</div></div>';
}
