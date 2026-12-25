<?php

declare(strict_types=1);

// Moderation › Comments › Photo comments: the Stats block (owner, 2026-12-25), above the list. Numbers: AdminComments
// (one source with the Dashboard tile and the daily report). Uses the page's $from, $to, $view, $url.

$noTeam = ($_GET['team'] ?? '') === '0';
[$sFrom, $sTo] = AdminComments::statsRange($from, $to);
try {
    $S = AdminComments::stats($sFrom, $sTo, $noTeam);
    $team = AdminComments::team();
    $marks = AdminFirstSession::marks($sFrom);
} catch (\Throwable $e) {
    error_log('[comment stats] ' . $e->getMessage());
    echo '<div class="flash flash-error">Stats could not load: ' . ui_e($e->getMessage()) . '</div>';
    return;
}
$N  = fn ($v) => number_format((int) $v);
$P  = fn (int $p, int $w): string => $w > 0 ? round(100 * $p / $w) . '%' : '–';
$PR = fn (?float $r): string => $r === null ? '–' : round(100 * $r) . '%';
$W  = fn (?float $s): string => $s === null ? '–' : ($s < 3600 ? round($s / 60) . ' min' : ($s < 86400 ? round($s / 3600, 1) . ' h' : round($s / 86400, 1) . ' d'));
$T  = $S['total'];
$byDayMarks = [];
foreach ($marks as $m) if ($m['day'] >= $sFrom && $m['day'] <= $sTo) $byDayMarks[$m['day']][] = $m;

/**
 * A small chart: one line per series ([label => [day => value|null]]), values 0..$max ($max null = the series' top),
 * $unit '%' for shares (0..1). App updates (A) and Render deploys (R) as dashed rules.
 */
$chart = function (string $title, array $series, ?float $max = null, string $unit = '') use ($S, $byDayMarks, $sFrom, $sTo): string {
    $days = array_keys($S['days']);
    $n = count($days);
    $w = 640; $h = 150; $pad = 26;
    $top = $max ?? max(1, ...array_map(fn ($s) => max(0, ...array_map(fn ($v) => (float) ($v ?? 0), array_values($s))), array_values($series)));
    $x = fn (int $i) => $pad + ($n > 1 ? $i * ($w - 2 * $pad) / ($n - 1) : ($w - 2 * $pad) / 2);
    $y = fn (float $v) => $h - 18 - ($top > 0 ? $v / $top : 0) * ($h - 34);
    $colors = ['var(--accent,#e86520)', '#3b82f6', '#16a34a', '#a855f7'];
    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" style="width:100%;height:auto" role="img" aria-label="' . ui_e($title) . '">';
    $svg .= '<line x1="' . $pad . '" y1="' . ($h - 18) . '" x2="' . ($w - $pad) . '" y2="' . ($h - 18) . '" stroke="var(--line,#ddd)"/>';
    foreach ($days as $i => $d) {
        foreach ($byDayMarks[$d] ?? [] as $m) {
            $mx = $x($i) + ($m['kind'] === 'app' ? -2 : 2);
            $svg .= '<line x1="' . $mx . '" y1="10" x2="' . $mx . '" y2="' . ($h - 18) . '" stroke="' . ($m['kind'] === 'app' ? 'var(--accent,#e86520)' : 'var(--muted,#888)') . '" stroke-dasharray="3 3"><title>' . ui_e($d . ' · ' . $m['label']) . '</title></line>'
                  . '<text x="' . $mx . '" y="9" font-size="9" text-anchor="middle" fill="var(--muted,#888)">' . ($m['kind'] === 'app' ? 'A' : 'R') . '</text>';
        }
    }
    $k = 0;
    foreach ($series as $label => $vals) {
        $pts = [];
        $dots = '';
        foreach ($days as $i => $d) {
            $v = $vals[$d] ?? null;
            if ($v === null) { if ($pts) { $svg .= '<polyline fill="none" stroke="' . $colors[$k % 4] . '" stroke-width="2" points="' . implode(' ', $pts) . '"/>'; $pts = []; } continue; }
            $pts[] = round($x($i), 1) . ',' . round($y((float) $v), 1);
            $dots .= '<circle cx="' . round($x($i), 1) . '" cy="' . round($y((float) $v), 1) . '" r="2.5" fill="' . $colors[$k % 4] . '"><title>' . ui_e($d . ' · ' . $label . ': ' . ($unit === '%' ? round(100 * $v) . '%' : (is_float($v) && $unit !== '' ? round($v) . $unit : $v))) . '</title></circle>';
        }
        if ($pts) $svg .= '<polyline fill="none" stroke="' . $colors[$k % 4] . '" stroke-width="2" points="' . implode(' ', $pts) . '"/>';
        $svg .= $dots;
        $k++;
    }
    $svg .= '<text x="' . $pad . '" y="' . ($h - 4) . '" font-size="10" fill="var(--muted,#888)">' . ui_e($sFrom) . '</text><text x="' . ($w - $pad) . '" y="' . ($h - 4) . '" font-size="10" text-anchor="end" fill="var(--muted,#888)">' . ui_e($sTo) . '</text>'
          . '<text x="2" y="18" font-size="10" fill="var(--muted,#888)">' . ($unit === '%' ? round(100 * $top) . '%' : round($top) . $unit) . '</text></svg>';
    $legend = '';
    $k = 0;
    foreach (array_keys($series) as $label) $legend .= '<span style="margin-right:12px"><span style="display:inline-block;width:10px;height:3px;background:' . $colors[$k++ % 4] . ';vertical-align:middle"></span> ' . ui_e($label) . '</span>';
    return '<div class="card" style="padding:12px"><h4 style="margin:0 0 4px">' . ui_e($title) . '</h4><div class="hint" style="margin:0 0 4px">' . $legend . '</div>' . $svg . '</div>';
};
$col = fn (string $k) => array_map(fn ($x) => $x[$k], $S['days']);
$share = fn (string $part, string $whole) => array_map(fn ($x) => $x[$whole] > 0 ? $x[$part] / $x[$whole] : null, $S['days']);
?>
<div class="card" style="margin-bottom:16px">
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
        <h3 style="margin:0">Stats</h3>
        <a class="btn btn-sm <?= !$noTeam ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['team' => null, 'page' => 1])) ?>">With the team</a>
        <a class="btn btn-sm <?= $noTeam ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['team' => '0', 'page' => 1])) ?>">Without the team</a>
        <span class="hint" style="margin:0"><?= ui_e($sFrom === $sTo ? $sFrom : "{$sFrom} → {$sTo}") ?><?= $from === $to ? ' (the 30 days ending on the day chosen)' : '' ?> · Saigon days (UTC+7) · real players, deleted comments out</span>
    </div>
    <p class="hint" style="margin:0 0 10px">The team: <?= $team ? implode(', ', array_map(fn ($u) => '@' . ui_e($u), $team)) : 'nobody' ?> (@jaclette, the internal and tester lists, test_e2e sign-ups). A reply = an answer to another comment or a comment naming someone. Likers: players who liked a photo; opened a photo: first opening of a photo by a player. A comment "got a reply" when someone else answered it or named its author after it.</p>

    <div class="grid kpis" style="margin-bottom:12px">
        <div class="card kpi"><div class="label">Comments</div><div class="value num"><?= $N($T['comments']) ?></div><div class="tile-note"><?= $N($T['first']) ?> first · <?= $N($T['replies']) ?> replies</div></div>
        <div class="card kpi"><div class="label">Commenters</div><div class="value num"><?= $N($T['commenters']) ?></div><div class="tile-note">likers <?= $N($T['likers']) ?> · opened a photo <?= $N($T['openers']) ?></div></div>
        <div class="card kpi"><div class="label">Photos with a comment</div><div class="value num"><?= $P($T['commented'], $T['photos']) ?></div><div class="tile-note"><?= $N($T['commented']) ?> of <?= $N($T['photos']) ?> · from someone else: <?= $P($T['byOthers'], $T['photos']) ?></div></div>
        <div class="card kpi"><div class="label">Comments that got a reply</div><div class="value num"><?= $P($T['gotReply'], $T['comments']) ?></div><div class="tile-note">median wait for the first reply: <?= $W($T['medReply']) ?></div></div>
        <div class="card kpi"><div class="label">By the 3 most active</div><div class="value num"><?= $PR($T['top3']) ?></div><div class="tile-note">of all comments in the range</div></div>
    </div>

    <?php if ($view === 'daily'): ?>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:12px;margin-bottom:12px">
        <?= $chart('a. Comments per day', ['First comments' => $col('first'), 'Replies' => $col('replies')]) ?>
        <?= $chart('b. Players per day', ['Commenters' => $col('commenters'), 'Likers' => $col('likers'), 'Opened a photo' => $col('openers')]) ?>
        <?= $chart("c. The day's photos with a comment", ['Any comment' => $share('commented', 'photos'), 'From someone else' => $share('byOthers', 'photos')], 1.0, '%') ?>
        <?= $chart('d. Comments that got a reply', ['Got a reply' => $share('gotReply', 'comments')], 1.0, '%') ?>
        <?= $chart('d. Median wait for the first reply (minutes)', ['Minutes' => array_map(fn ($x) => $x['medReply'] === null ? null : $x['medReply'] / 60, $S['days'])], null, ' min') ?>
        <?= $chart('e. Share written by the 3 most active commenters', ['Top 3' => $col('top3')], 1.0, '%') ?>
    </div>
    <p class="hint" style="margin:-4px 0 12px">Dashed: A = app update (first day 3 phones or more ran it), R = Render deploy. A day without comments or photos leaves a gap in a share's line.</p>
    <?php else: ?>
    <p class="hint" style="margin:0 0 12px">Per day: the charts (a. comments, b. commenters next to likers and photo openers, c. photos with a comment, d. replies and the wait, e. the 3 most active).</p>
    <?php endif; ?>

    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px">
        <div><h4 style="margin:0 0 6px">Top commenters</h4><table class="data"><thead><tr><th>Player</th><th class="num">Comments</th><th class="num">Photos</th><th class="num">Replies received</th></tr></thead><tbody>
            <?php foreach ($S['top'] as $r): ?><tr><td><a href="/admin/users/<?= rawurlencode($r['id']) ?>/edit">@<?= ui_e($r['username']) ?></a><?= isset($team[$r['id']]) ? ' <span class="badge b-mute">team</span>' : '' ?></td><td class="num"><?= $N($r['comments']) ?></td><td class="num"><?= $N($r['photos']) ?></td><td class="num"><?= $N($r['replies']) ?></td></tr><?php endforeach; ?>
            <?php if (!$S['top']): ?><tr><td colspan="4" class="hint">No comment.</td></tr><?php endif; ?>
        </tbody></table></div>
        <div><h4 style="margin:0 0 6px">Who comments on whom</h4><p class="hint" style="margin:0 0 4px">Commenter's country → the photo author's, on others' photos. Top 10.</p><table class="data"><tbody>
            <?php foreach ($S['pairs'] as $k => $v): ?><tr><td><?= ui_e($k) ?></td><td class="num"><?= $N($v) ?></td></tr><?php endforeach; ?>
            <?php if (!$S['pairs']): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
        <div><h4 style="margin:0 0 6px">By the commenter's language</h4><p class="hint" style="margin:0 0 4px">App language. "Other language": the share written on someone else's photo whose author uses another app language (where both are known).</p><table class="data"><thead><tr><th>Language</th><th class="num">Comments</th><th class="num">Other language</th></tr></thead><tbody>
            <?php foreach ($S['langs'] as $l => $v): ?><tr><td><?= ui_e($l) ?></td><td class="num"><?= $N($v['comments']) ?></td><td class="num"><?= $P($v['other'], $v['known']) ?> <span class="hint">(<?= $N($v['other']) ?>/<?= $N($v['known']) ?>)</span></td></tr><?php endforeach; ?>
            <?php if (!$S['langs']): ?><tr><td class="hint">Nothing.</td></tr><?php endif; ?>
        </tbody></table></div>
        <div><h4 style="margin:0 0 6px">New players</h4><?php $np = $S['newPlayers']; ?>
            <p class="hint" style="margin:0 0 4px">Accounts created in the range (<?= $N($np['accounts']) ?>).</p>
            <table class="data"><tbody>
                <tr><td>Wrote a comment on day one</td><td class="num"><b><?= $P($np['day1'], $np['old1']) ?></b> <span class="hint">(<?= $N($np['day1']) ?>/<?= $N($np['old1']) ?> at least 24 h old)</span></td></tr>
                <tr><td>Within 7 days</td><td class="num"><b><?= $P($np['day7'], $np['old7']) ?></b> <span class="hint">(<?= $N($np['day7']) ?>/<?= $N($np['old7']) ?> at least 7 days old)</span></td></tr>
            </tbody></table></div>
    </div>
</div>
