<?php

declare(strict_types=1);

// Growth › Screens (owner, 2026-12-25): where players go in the app, without asking for a report.
// Numbers: AdminScreens (PostHog app events, real players only, cached a few minutes). Nothing here changes the app.

admin_require_login();

$self   = '/admin/screens';
$period = (string) ($_GET['period'] ?? 'week');
$who    = isset(AdminScreens::WHO[$_GET['who'] ?? '']) ? (string) $_GET['who'] : 'all';
$plat   = isset(AdminScreens::PLATFORMS[$_GET['platform'] ?? '']) ? (string) $_GET['platform'] : 'all';
$cmp    = !empty($_GET['compare']);
$sort   = (string) ($_GET['sort'] ?? 'players');
$dir    = ($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$screen = preg_replace('/[^A-Za-z0-9_\-\[\]\/]/', '', (string) ($_GET['screen'] ?? ''));
$p      = AdminScreens::period($period, (string) ($_GET['from'] ?? ''), (string) ($_GET['to'] ?? ''));
$n      = fn ($v) => number_format((int) $v);
$pc     = fn (?float $r): string => $r === null ? '–' : (round($r * 100) >= 10 || $r == 0 ? (string) round($r * 100) : number_format($r * 100, 1)) . '%';
$secs   = fn ($s): string => $s === null ? '–' : ((float) $s >= 60 ? floor((float) $s / 60) . ' min ' . ((int) $s % 60) . ' s' : round((float) $s) . ' s');
$q      = fn (array $over = []): string => $self . '?' . http_build_query(array_filter(array_merge(
    ['period' => $period, 'from' => $period === 'custom' ? $p['from'] : null, 'to' => $period === 'custom' ? $p['to'] : null,
     'who' => $who !== 'all' ? $who : null, 'platform' => $plat !== 'all' ? $plat : null, 'compare' => $cmp ? 1 : null,
     'sort' => $sort !== 'players' ? $sort : null, 'dir' => $dir !== 'desc' ? $dir : null, 'screen' => $screen ?: null], $over), fn ($v) => $v !== null && $v !== ''));
$few    = fn (int $players): string => $players < AdminScreens::FEW ? ' <span class="hint" title="Under ' . AdminScreens::FEW . ' players: too few to mean anything">few</span>' : '';

$error = null;
$data = $prev = $detail = null;
try {
    if (!AdminDashboard::posthogConfigured()) throw new RuntimeException('PostHog is not configured (POSTHOG_PERSONAL_API_KEY, POSTHOG_PROJECT_ID).');
    $data = AdminScreens::overview($p['from'], $p['to'], $who, $plat);
    if ($cmp) {
        $prev = AdminScreens::overview($p['prevFrom'], $p['prevTo'], $who, $plat);
        $data['rank'] = AdminScreens::compare($data['rank'], $prev['rank']);
    }
    if ($screen !== '') $detail = AdminScreens::screen($screen, $p['from'], $p['to'], $who, $plat);
} catch (\Throwable $e) {
    error_log('[screens] ' . $e->getMessage());
    $error = 'Could not load: ' . $e->getMessage();
}
$rows = $data ? AdminScreens::sortRows($data['rank'], $sort, $dir) : [];

// CSV of the table on show (same period, filters and sort).
if (($_GET['format'] ?? '') === 'csv' && $data) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="screens-' . $p['from'] . '-' . $p['to'] . '-' . $who . '-' . $plat . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_merge(['screen', 'route', 'players', 'visits', 'visits_per_player', 'median_seconds', 'share_of_active', 'exit_rate'], $cmp ? ['players_before', 'change'] : []));
    foreach ($rows as $r) {
        fputcsv($out, array_merge([AdminScreens::label($r['screen']), $r['screen'], $r['players'], $r['visits'], round($r['perPlayer'], 2), $r['med'], round($r['share'], 4), round($r['exitRate'], 4)],
            $cmp ? [$r['prev'], $r['change'] === null ? '' : round($r['change'], 4)] : []));
    }
    exit;
}

admin_head('Screens');
admin_nav($self);
echo '<div class="admin-main">';
echo ui_page_head('Growth', 'Screens', 'Where players go in the app. Real players only: deleted, seeded, demo, store review, internal and test accounts, contest testers, @hilads and @jaclette left out (the same accounts as Admin › Users), and any PostHog person tied to one of them. Guests are counted by device. Saigon days (UTC+7).');
?>
<div class="card" style="margin-bottom:16px">
    <form method="get" action="<?= ui_e($self) ?>" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
        <?php foreach (['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'Last 7 days'] as $k => $label): ?>
            <a class="btn<?= $period === $k ? ' btn-primary' : '' ?>" href="<?= ui_e($q(['period' => $k, 'from' => null, 'to' => null])) ?>"><?= ui_e($label) ?></a>
        <?php endforeach; ?>
        <input type="hidden" name="period" value="custom">
        <input type="date" name="from" value="<?= ui_e($p['from']) ?>" aria-label="From"> – <input type="date" name="to" value="<?= ui_e($p['to']) ?>" aria-label="To">
        <select name="who" aria-label="Who"><?php foreach (AdminScreens::WHO as $k => $label): ?><option value="<?= $k ?>"<?= $who === $k ? ' selected' : '' ?>><?= ui_e($label) ?></option><?php endforeach; ?></select>
        <select name="platform" aria-label="Platform"><?php foreach (AdminScreens::PLATFORMS as $k => $label): ?><option value="<?= $k ?>"<?= $plat === $k ? ' selected' : '' ?>><?= ui_e($label) ?></option><?php endforeach; ?></select>
        <label style="display:flex;gap:4px;align-items:center"><input type="checkbox" name="compare" value="1"<?= $cmp ? ' checked' : '' ?>> Compare with the previous period</label>
        <button class="btn btn-primary" type="submit">Show</button>
        <?php if ($data): ?><a class="btn" href="<?= ui_e($q(['format' => 'csv'])) ?>">CSV</a><?php endif; ?>
    </form>
    <p class="hint" style="margin:8px 0 0"><?= ui_e($p['from'] === $p['to'] ? $p['from'] : $p['from'] . ' to ' . $p['to']) ?><?= $cmp ? ' · compared with ' . ui_e($p['prevFrom'] . ' to ' . $p['prevTo']) : '' ?>
        · Source: PostHog app events (the app sends one per screen change), read <?= $data ? 'at ' . ui_e((new DateTimeImmutable('@' . $data['at']))->setTimezone(new DateTimeZone(AdminScreens::TZ))->format('H:i')) . ' Saigon, kept 5 minutes' : '–' ?>; events reach PostHog within a minute or two.</p>
</div>
<?php if ($error): echo '<div class="flash flash-error">' . ui_e($error) . '</div></div>'; admin_foot(); return; endif; ?>

<?php if ($detail): $dr = null; foreach ($data['rank'] as $r) if ($r['screen'] === $screen) $dr = $r; ?>
<div class="card" style="margin-bottom:16px">
    <p style="margin:0 0 6px"><a href="<?= ui_e($q(['screen' => null])) ?>">← All screens</a></p>
    <h3 style="margin:0 0 4px"><?= ui_e(AdminScreens::label($screen)) ?> <span class="hint"><?= ui_e($screen) ?></span></h3>
    <p class="hint" style="margin:0 0 10px"><?= $dr ? $n($dr['players']) . ' players' . $few($dr['players']) . ' · ' . $n($dr['visits']) . ' visits · median ' . $secs($dr['med']) . ' · ' . $pc($dr['share']) . ' of active players' : 'No visit in this period.' ?></p>
    <?php $marks = AdminFirstSession::marks($p['from']); $byDay = []; foreach ($marks as $m) $byDay[$m['day']][] = $m;
          $days = []; for ($d = $p['from']; $d <= $p['to']; $d = AdminSignups::shift($d, 1)) $days[$d] = $detail['days'][$d] ?? ['players' => 0, 'visits' => 0];
          $mx = max(1, ...array_map(fn ($x) => $x['players'], array_values($days))); ?>
    <div style="display:flex;align-items:flex-end;gap:3px;height:140px;border-bottom:1px solid var(--line);padding-top:22px">
    <?php foreach ($days as $d => $x): $dm = $byDay[$d] ?? []; ?>
        <div style="flex:1;height:100%;position:relative;display:flex;flex-direction:column;justify-content:flex-end" title="<?= ui_e("{$d}: {$x['players']} players, {$x['visits']} visits" . ($dm ? "\n" . implode("\n", array_column($dm, 'label')) : '')) ?>">
            <?php foreach ($dm as $m): ?><div style="position:absolute;top:-18px;bottom:0;left:<?= $m['kind'] === 'app' ? '30' : '70' ?>%;border-left:2px dashed <?= $m['kind'] === 'app' ? 'var(--accent,#e86520)' : 'var(--muted,#888)' ?>"></div><?php endforeach; ?>
            <?php if ($dm): ?><div style="position:absolute;top:-20px;left:0;font-size:10px"><?= implode('', array_map(fn ($m) => $m['kind'] === 'app' ? 'A' : 'R', $dm)) ?></div><?php endif; ?>
            <div style="height:<?= max(2, round(100 * $x['players'] / $mx)) ?>%;background:var(--accent,#e86520);border-radius:3px 3px 0 0"></div>
        </div>
    <?php endforeach; ?>
    </div>
    <div class="hint" style="display:flex;justify-content:space-between"><span><?= ui_e($p['from']) ?></span><span>players per day · A = app update · R = Render deploy</span><span><?= ui_e($p['to']) ?></span></div>

    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;margin-top:14px">
        <?php foreach (['from' => 'Came from', 'next' => 'Went next'] as $k => $title): ?>
        <div><h4 style="margin:0 0 6px"><?= $title ?></h4><table class="data"><tbody>
            <?php foreach (array_slice($detail[$k], 0, 12) as $x): ?><tr><td><?= ui_e(str_starts_with($x['screen'], '(') ? $x['screen'] : AdminScreens::label($x['screen'])) ?></td><td class="num"><?= $n($x['visits']) ?></td><td class="num hint"><?= $n($x['players']) ?> pl.</td></tr><?php endforeach; ?>
            <?php if (!$detail[$k]): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php endforeach; ?>
        <div><h4 style="margin:0 0 6px">Shown, then acted on</h4>
            <p class="hint" style="margin:0 0 6px">Each "…_shown / _viewed / _seen" event and the most used event of the same name (tapped, opened…), by players. A guess from the names.</p>
            <table class="data"><tbody>
            <?php foreach ($detail['pairs'] as $x): ?><tr><td><?= ui_e($x['shown']) ?><br><span class="hint"><?= ui_e($x['acted'] ?? 'no follow-up event') ?></span></td><td class="num"><?= $n($x['actedBy']) ?>/<?= $n($x['players']) ?></td><td class="num"><b<?= $x['rate'] < 0.1 && $x['players'] >= AdminScreens::FEW ? ' style="color:var(--danger,#d33)"' : '' ?>><?= $pc($x['rate']) ?></b></td></tr><?php endforeach; ?>
            <?php if (!$detail['pairs']): ?><tr><td class="hint">No "shown" event on this screen.</td></tr><?php endif; ?>
            </tbody></table></div>
    </div>
    <h4 style="margin:14px 0 6px">What players do here</h4>
    <p class="hint" style="margin:0 0 6px">Events sent while this screen was on show, most players first. A tab's own "…_viewed" event can land on the screen just left (it is sent a moment before the screen change).</p>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Event</th><th class="num">Players</th><th class="num">Times</th></tr></thead><tbody>
    <?php foreach (array_slice($detail['events'], 0, 60, true) as $name => $x): ?><tr><td><?= ui_e($name) ?></td><td class="num"><?= $n($x['players']) ?></td><td class="num"><?= $n($x['n']) ?></td></tr><?php endforeach; ?>
    <?php if (!$detail['events']): ?><tr><td colspan="3" class="hint">No event.</td></tr><?php endif; ?>
    </tbody></table></div>
</div>
<?php endif; ?>

<div class="grid kpis" style="margin-bottom:16px">
    <div class="card kpi"><div class="label">Active players</div><div class="value num"><?= $n($data['active']['players']) ?></div><div class="tile-note">saw at least one screen<?= $prev ? ' · before: ' . $n($prev['active']['players']) : '' ?></div></div>
    <div class="card kpi"><div class="label">Sessions</div><div class="value num"><?= $n($data['active']['sessions']) ?></div><div class="tile-note">a session ends after 30 min without an event</div></div>
    <div class="card kpi"><div class="label">Visits</div><div class="value num"><?= $n($data['active']['visits']) ?></div><div class="tile-note"><?= $data['active']['players'] ? round($data['active']['visits'] / $data['active']['players'], 1) : 0 ?> per player · median <?= $secs($data['active']['med']) ?> on a screen</div></div>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Every screen</h3>
    <p class="hint" style="margin:0 0 10px">Click a screen for its detail. Players = distinct players who opened it; visits = times it was shown (the same screen twice in a row, a reload or the Today double mount, counts once; a session that starts on a screen counts it). Time = until the next screen or the session's last event, capped at 30 minutes; median. Exit = visits after which the session ended. Grey "few" = under <?= AdminScreens::FEW ?> players.</p>
    <?php $th = function (string $col, string $label, bool $num = true) use ($q, $sort, $dir): string {
        $next = $sort === $col && $dir === 'desc' ? 'asc' : 'desc';
        return '<th' . ($num ? ' class="num"' : '') . '><a href="' . ui_e($q(['sort' => $col, 'dir' => $next])) . '">' . ui_e($label) . ($sort === $col ? ($dir === 'desc' ? ' ↓' : ' ↑') : '') . '</a></th>';
    }; ?>
    <div class="table-wrapper"><table class="data">
        <thead><tr><?= $th('screen', 'Screen', false) ?><?= $th('players', 'Players') ?><?= $th('visits', 'Visits') ?><?= $th('perPlayer', 'Per player') ?><?= $th('med', 'Median time') ?><?= $th('share', 'Of active') ?><th class="num">Exit</th><?= $cmp ? $th('change', 'Change') : '' ?></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr><td><a href="<?= ui_e($q(['screen' => $r['screen']])) ?>"><?= ui_e(AdminScreens::label($r['screen'])) ?></a> <span class="hint"><?= ui_e($r['screen']) ?></span></td>
                <td class="num"><?= $n($r['players']) ?><?= $few($r['players']) ?></td><td class="num"><?= $n($r['visits']) ?></td>
                <td class="num"><?= number_format($r['perPlayer'], 1) ?></td><td class="num"><?= $secs($r['med']) ?></td>
                <td class="num"><?= $pc($r['share']) ?></td><td class="num"><?= $pc($r['exitRate']) ?></td>
                <?php if ($cmp): ?><td class="num"><?= $r['change'] === null ? '<span class="hint">new</span>' : ($r['change'] >= 0 ? '+' : '') . $pc($r['change']) ?> <span class="hint">(<?= $n($r['prev']) ?>)</span></td><?php endif; ?></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="8" class="hint">No visit in this period.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px;margin-bottom:16px">
    <?php foreach (['first' => ['Arrivals', 'The first screen of a session.'], 'last' => ['Exits', 'The last screen before leaving (the session ends 30 minutes later, without an event).']] as $k => [$title, $hint]): ?>
    <div class="card"><h3 style="margin:0 0 6px"><?= $title ?></h3><p class="hint" style="margin:0 0 6px"><?= $hint ?> Share = of all sessions.</p>
        <table class="data"><tbody>
        <?php foreach (array_slice($data[$k], 0, 15) as $x): ?><tr><td><a href="<?= ui_e($q(['screen' => $x['screen']])) ?>"><?= ui_e(AdminScreens::label($x['screen'])) ?></a></td><td class="num"><?= $n($x['sessions']) ?></td><td class="num"><b><?= $pc($x['ofSessions']) ?></b></td></tr><?php endforeach; ?>
        <?php if (!$data[$k]): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
    <?php endforeach; ?>
    <div class="card"><h3 style="margin:0 0 6px">Paths of 3 screens</h3><p class="hint" style="margin:0 0 6px">The 10 most common runs of 3 screens in a row in a session.</p>
        <table class="data"><tbody>
        <?php foreach ($data['paths'] as $x): ?><tr><td><?= ui_e(implode(' → ', array_map(AdminScreens::label(...), $x['path']))) ?></td><td class="num"><?= $n($x['n']) ?></td><td class="num hint"><?= $n($x['players']) ?> pl.</td></tr><?php endforeach; ?>
        <?php if (!$data['paths']): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin:0 0 8px">Quiet corners</h3>
    <?php $seen = array_column($data['rank'], 'screen'); $quiet = array_filter($rows, fn ($r) => $r['share'] < AdminScreens::QUIET); ?>
    <p class="hint" style="margin:0 0 6px">Screens opened by under <?= round(AdminScreens::QUIET * 100) ?>% of active players in this period (<?= count($quiet) ?>):</p>
    <p style="margin:0 0 12px"><?= $quiet ? implode(' · ', array_map(fn ($r) => '<a href="' . ui_e($q(['screen' => $r['screen']])) . '">' . ui_e(AdminScreens::label($r['screen'])) . '</a> <span class="hint">' . $n($r['players']) . '</span>', $quiet)) : '<span class="hint">None.</span>' ?></p>
    <p class="hint" style="margin:0 0 6px">Routes of the app with no visit in this period (old screens still reachable by a link or a push; a redirect lands on its target and sends no visit of its own):</p>
    <p style="margin:0 0 12px"><?= implode(' · ', array_map(fn ($s) => ui_e($s) . (isset(AdminScreens::REDIRECTS[$s]) ? ' <span class="hint">→ ' . ui_e(AdminScreens::REDIRECTS[$s]) . '</span>' : ''), array_values(array_diff(AdminScreens::ROUTES, $seen)))) ?></p>
    <p class="hint" style="margin:0 0 6px">Seen by players but not screens, so missing from the ranking (their own event, where they have one):</p>
    <ul style="margin:0 0 0 18px"><?php foreach (AdminScreens::NO_EVENT as $what => $ev): ?><li><?= ui_e($what) ?> <span class="hint"><?= ui_e($ev) ?></span></li><?php endforeach; ?></ul>
</div>
<?php
echo '</div>';
admin_foot();
