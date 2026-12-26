<?php
// Today › Hi questions › Stats (owner, 2026-12-26): tiles for a date range against the range before, the charts per day
// (a mark on 26 Dec, the new format), the tables, and the per-day line. AdminHiStats. Expects $today, $esc from
// hi_questions.php. Layout of the numbers only: what each counts is said under it.
declare(strict_types=1);

require_once __DIR__ . '/_chart.php';
$valid = static fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
$hFrom = $valid($_GET['from'] ?? '') ?: gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - 13 * 86400);
$hTo   = $valid($_GET['to'] ?? '') ?: $today;
if ($hTo > $today) $hTo = $today;
if ($hTo < $hFrom) $hTo = $hFrom;
if ((strtotime($hTo) - strtotime($hFrom)) / 86400 > 92) $hFrom = gmdate('Y-m-d', strtotime("{$hTo} 12:00:00 UTC") - 92 * 86400);
$withTeam = ($_GET['team'] ?? '') === '1';
$hUrl = fn (array $o = []): string => '/admin/hi-questions?' . http_build_query(array_filter($o + ['pane' => 'stats', 'from' => $hFrom, 'to' => $hTo, 'team' => $withTeam ? '1' : null], static fn ($v) => $v !== null));
$back = static fn (int $n): string => gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - $n * 86400);
$short = static fn (string $d): string => gmdate('j M', strtotime("{$d} 12:00:00 UTC"));

$S = null;
try { $S = AdminHiStats::stats($hFrom, $hTo, $withTeam); }
catch (\Throwable $e) { error_log('[admin/hi-questions] stats: ' . $e->getMessage()); }
?>
<form method="GET" action="/admin/hi-questions" class="toolbar" style="margin:0 0 12px;flex-wrap:wrap;gap:8px">
    <input type="hidden" name="pane" value="stats"><?php if ($withTeam): ?><input type="hidden" name="team" value="1"><?php endif; ?>
    <input class="input" type="date" name="from" value="<?= $esc($hFrom) ?>" max="<?= $esc($today) ?>" data-autosubmit>
    <span class="hint" style="margin:0">→</span>
    <input class="input" type="date" name="to" value="<?= $esc($hTo) ?>" max="<?= $esc($today) ?>" data-autosubmit>
    <a class="btn btn-sm" href="<?= $esc($hUrl(['from' => $back(6), 'to' => $today])) ?>">7 days</a>
    <a class="btn btn-sm" href="<?= $esc($hUrl(['from' => $back(13), 'to' => $today])) ?>">14 days</a>
    <a class="btn btn-sm" href="<?= $esc($hUrl(['from' => $back(29), 'to' => $today])) ?>">30 days</a>
    <a class="btn btn-sm <?= !$withTeam ? 'btn-primary' : '' ?>" href="<?= $esc($hUrl(['team' => null])) ?>">Without the team</a>
    <a class="btn btn-sm <?= $withTeam ? 'btn-primary' : '' ?>" href="<?= $esc($hUrl(['team' => '1'])) ?>">With the team</a>
</form>
<?php if ($S === null): ?><?= ui_empty('The stats could not load.', 'See the server log.') ?><?php return; endif; ?>
<?php
$N = $S['now']; $P = $S['prev'];
$n = static fn ($v): string => number_format((int) $v);
$ratio = static fn (int $a, int $b): ?float => $b > 0 ? $a / $b : null;
$pc = static fn (?float $r): string => $r === null ? '–' : round(100 * $r) . '%';
// The change against the range before, in points: "▲ 6 pts vs 12–18 Dec".
$prevLabel = $short($S['prevFrom']) . ($S['prevFrom'] === $S['prevTo'] ? '' : '–' . $short($S['prevTo']));
$delta = static function (?float $now, ?float $before) use ($prevLabel): string {
    if ($now === null || $before === null) return '<div class="tile-note">vs ' . $prevLabel . ': –</div>';
    $d = (int) round(100 * ($now - $before));
    $s = $d === 0 ? '= same' : ($d > 0 ? '▲ ' . $d . ' pts' : '▼ ' . abs($d) . ' pts');
    return '<div class="tile-note">' . $s . ' vs ' . $prevLabel . ' (' . round(100 * $before) . '%)</div>';
};
$tile = static function (string $label, ?float $now, string $box, string $deltaHtml, string $title = '') use ($pc): string {
    return '<div class="card kpi"' . ($title !== '' ? ' title="' . htmlspecialchars($title, ENT_QUOTES) . '"' : '') . '><div class="label">' . htmlspecialchars($label, ENT_QUOTES) . '</div><div class="value num">' . $pc($now) . '</div>'
         . '<div class="tile-note">' . $box . '</div>' . $deltaHtml . '</div>';
};
$r = [
    'reach'  => [$ratio($N['activeSaw'], $N['active']), $ratio($P['activeSaw'], $P['active'])],
    'rate'   => [$ratio($N['answered'], $N['saw']), $ratio($P['answered'], $P['saw'])],
    'reacted'=> [$ratio($N['answersReacted'], $N['answers']), $ratio($P['answersReacted'], $P['answers'])],
    'react'  => [$ratio($N['reactors'], $N['shown']), $ratio($P['reactors'], $P['shown'])],
    'board'  => [$ratio($N['board'], $N['saw']), $ratio($P['board'], $P['saw'])],
    'backA'  => [$ratio($N['backAns'], $N['backAnsN']), $ratio($P['backAns'], $P['backAnsN'])],
    'backN'  => [$ratio($N['backNo'], $N['backNoN']), $ratio($P['backNo'], $P['backNoN'])],
    'first'  => [$ratio($N['firstTime'], $N['answers']), $ratio($P['firstTime'], $P['answers'])],
];
$rangeLabel = $short($hFrom) . ($hFrom === $hTo ? '' : ' → ' . $short($hTo));
?>
<p class="hint" style="margin:0 0 8px"><?= $esc($rangeLabel) ?> · challenge days (UTC+7, from the 09:00 drop) · accounts <?= $withTeam ? 'including the team' : 'without the team' ?> · against <?= $esc($prevLabel) ?> (the same number of days just before) · "saw" is recorded from 23 Dec, so the rates that need it count those days only.</p>
<div class="grid kpis" style="margin-bottom:12px">
    <?= $tile('Reach', $r['reach'][0], $n($N['activeSaw']) . ' of ' . $n($N['active']) . ' active players saw it (player-days)', $delta(...$r['reach']), 'Players who saw the question, as a share of players who opened Hilads that day') ?>
    <?= $tile('Answer rate', $r['rate'][0], $n($N['answered']) . ' answered / ' . $n($N['saw']) . ' saw', $delta(...$r['rate'])) ?>
    <?= $tile('Answers with a reaction', $r['reacted'][0], $n($N['answersReacted']) . ' of ' . $n($N['answers']) . ' answers got at least one (reaction or like)', $delta(...$r['reacted'])) ?>
    <?= $tile('Players who reacted', $r['react'][0], $N['shownDays'] ? $n($N['reactors']) . ' of ' . $n($N['shown']) . ' shown answers to react to (' . $N['shownDays'] . ' day' . ($N['shownDays'] === 1 ? '' : 's') . ', new format)' : 'new format only (from 26 Dec)', $delta(...$r['react'])) ?>
    <?= $tile('World board', $r['board'][0], $n($N['board']) . ' opened / ' . $n($N['saw']) . ' saw', $delta(...$r['board'])) ?>
    <div class="card kpi" title="Opened Hilads the next day (Saigon day). Days already over only."><div class="label">Came back the next day</div>
        <div class="value num"><?= $pc($r['backA'][0]) ?> <span class="hint" style="font-size:var(--fs-sm)">vs <?= $pc($r['backN'][0]) ?></span></div>
        <div class="tile-note">answered: <?= $n($N['backAns']) ?> of <?= $n($N['backAnsN']) ?> · saw, didn't answer: <?= $n($N['backNo']) ?> of <?= $n($N['backNoN']) ?></div>
        <div class="tile-note">before: <?= $pc($r['backA'][1]) ?> vs <?= $pc($r['backN'][1]) ?> (<?= $esc($prevLabel) ?>)</div></div>
    <?= $tile('First-time answerers', $r['first'][0], $n($N['firstTime']) . ' of ' . $n($N['answers']) . ' answers by someone answering for the first time', $delta(...$r['first'])) ?>
</div>
<?php if ($N['answers'] < 30): ?><p class="hint" style="margin:0 0 12px"><b>Small numbers:</b> <?= $n($N['answers']) ?> answers in this range; a few players change these rates by many points.</p><?php endif; ?>

<?php
$rows = $S['rows'];
$days = $S['days'];
$col = static fn (callable $f): array => array_combine($days, array_map($f, array_values($rows)));
$mark = [['day' => AdminHiStats::NEW_FORMAT, 'kind' => 'app', 'label' => 'New format', 'detail' => 'Question screen, quick answers, reactions, World board']];
$C = fn (string $t, array $sr, array $o = []) => admin_chart($t, $days, $sr, $o + ['height' => 170, 'marks' => $mark]);
$ev = static fn ($r, $v) => $r['events'] ? $v : null;
?>
<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:12px">
    <?= $C('The funnel, players per day', [
        'Saw' => $col(fn ($r) => $ev($r, $r['saw'])), 'Started' => $col(fn ($r) => $ev($r, $r['started'])), 'Answered' => $col(fn ($r) => $r['answered']),
        'Reacted' => $col(fn ($r) => $r['reactors']), 'Opened the board' => $col(fn ($r) => $ev($r, $r['board'])),
    ], ['note' => 'Started = opened the reply box, or answered (a quick answer never opens it). Reacted = gave a reaction or a like. Saw, started and board: from 23 Dec.']) ?>
    <?= $C('Answer rate per day', [
        'Answer rate' => $col(fn ($r) => $r['events'] && $r['saw'] > 0 ? $r['answered'] / $r['saw'] : null),
        '7-day average' => $S['rate7'],
    ], ['unit' => '%', 'dashed' => ['7-day average'], 'counts' => ['Answer rate' => $col(fn ($r) => $r['events'] ? $r['answered'] . ' / ' . $r['saw'] : null)], 'note' => 'Answered / saw. The 7-day average adds up the 7 days to each day (days with "saw" only).']) ?>
    <?= $C('Answers by how they were given', [
        'Quick answer' => $col(fn ($r) => $r['how']['quick']), 'Typed text' => $col(fn ($r) => $r['how']['text']), 'Both' => $col(fn ($r) => $r['how']['both']),
    ], ['bars' => ['Quick answer', 'Typed text', 'Both'], 'stack' => ['Quick answer', 'Typed text', 'Both'], 'note' => 'Before 26 Dec every answer was typed (a photo answer counts as typed).']) ?>
    <?= $C('Reactions per day, by type', [
        'Same here' => $col(fn ($r) => $r['kinds']['same']), 'No way!' => $col(fn ($r) => $r['kinds']['noway']), 'I want that' => $col(fn ($r) => $r['kinds']['want']),
        'Likes (old)' => $col(fn ($r) => $r['kinds']['like']), 'Replies' => $col(fn ($r) => $r['kinds']['reply']),
    ], ['bars' => ['Same here', 'No way!', 'I want that', 'Likes (old)', 'Replies'], 'stack' => ['Same here', 'No way!', 'I want that', 'Likes (old)', 'Replies'], 'note' => 'On the day\'s answers, from someone other than the author, whenever given.']) ?>
    <?= $C('Answers with no reaction at all', [
        'No reaction' => $col(fn ($r) => $r['answers'] > 0 ? $r['unreacted'] / $r['answers'] : null),
    ], ['unit' => '%', 'max' => 1, 'counts' => ['No reaction' => $col(fn ($r) => $r['unreacted'] . ' of ' . $r['answers'])], 'note' => 'No reaction and no like (replies not counted).']) ?>
    <?= $C('New against returning answerers', [
        'First answer ever' => $col(fn ($r) => $r['firstTime']), 'Answered before' => $col(fn ($r) => $r['returning']),
    ], ['bars' => ['First answer ever', 'Answered before'], 'stack' => ['First answer ever', 'Answered before']]) ?>
</div>

<?php
$bar = static function (array $data, int $total) use ($n): string {
    $max = max(1, ...array_values($data ?: [0]));
    $h = '<table class="data" data-no-cards><tbody>';
    foreach ($data as $k => $v) {
        $h .= '<tr><td style="white-space:nowrap">' . htmlspecialchars((string) $k, ENT_QUOTES) . '</td><td style="width:60%"><div style="height:10px;border-radius:5px;background:var(--brand);opacity:.75;width:'
            . round(100 * $v / $max) . '%"></div></td><td class="num" style="white-space:nowrap">' . $n($v) . '</td><td class="num hint" style="white-space:nowrap">' . ($total > 0 ? round(100 * $v / $total) . '%' : '–') . '</td></tr>';
    }
    return $h . '</tbody></table>';
};
?>
<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:16px">
    <section class="card card-pad"><h3 style="margin:0 0 6px">Time from the drop to the answer</h3>
        <?= $S['totalAnswers'] ? $bar($S['afterDrop'], $S['totalAnswers']) : '<p class="muted">No answer in this range.</p>' ?>
        <p class="hint">Hours between the question's post in the city chat (09:00 UTC+7) and the answer.</p></section>
    <section class="card card-pad"><h3 style="margin:0 0 6px">Answers by the player's local hour</h3>
        <?php if (!$S['totalAnswers']): ?><p class="muted">No answer in this range.</p><?php else: $hm = max(1, ...$S['localHour']); ?>
        <div style="display:flex;align-items:flex-end;gap:2px;height:110px;margin-top:8px" role="img" aria-label="Answers by local hour">
            <?php foreach ($S['localHour'] as $h => $v): ?><div title="<?= sprintf('%02d:00', $h) ?> · <?= $n($v) ?> answer<?= $v === 1 ? '' : 's' ?>" style="flex:1;min-width:0;height:<?= max(2, round(100 * $v / $hm)) ?>%;border-radius:3px 3px 0 0;background:var(--brand);opacity:<?= $v ? '.8' : '.18' ?>"></div><?php endforeach; ?>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:var(--fs-xs);color:var(--muted);margin-top:4px"><span>0 h</span><span>6 h</span><span>12 h</span><span>18 h</span><span>23 h</span></div>
        <?php endif; ?>
        <p class="hint">The hour on the player's phone (their time zone)<?= $S['noTz'] ? ' · ' . $n($S['noTz']) . ' answer' . ($S['noTz'] === 1 ? '' : 's') . ' without a known time zone left out' : '' ?>.</p></section>
    <section class="card card-pad"><h3 style="margin:0 0 6px">Answers by city, top 10</h3>
        <?= $S['byCity'] ? $bar($S['byCity'], $S['totalAnswers']) : '<p class="muted">No answer in this range.</p>' ?>
        <p class="hint">The 3 biggest cities (<?= $esc(implode(', ', $S['top3Names'])) ?>): <b><?= $pc($ratio($S['top3'], $S['totalAnswers'])) ?></b> of the <?= $n($S['totalAnswers']) ?> answers.</p></section>
    <section class="card card-pad"><h3 style="margin:0 0 6px">Answers by country, top 10</h3>
        <?= $S['byCountry'] ? $bar($S['byCountry'], $S['totalAnswers']) : '<p class="muted">No answer in this range.</p>' ?></section>
</div>

<section class="card" style="margin-top:16px">
    <div class="card-head"><h2>Per question</h2><span class="hint">Tap a column to sort. A question asked on several days is one row. Rates on days with "saw" (from 23 Dec).</span></div>
    <div class="table-wrapper"><table class="data" data-sortable data-card-first="0,1,3,4"><thead><tr><th data-sort="text">Question</th><th data-sort="text">Type</th><th class="num" data-sort="num">Days</th><th class="num" data-sort="num">Saw</th><th class="num" data-sort="num">Answer rate</th><th class="num" data-sort="num">Reactions per answer</th><th class="num" data-sort="num">Board opens</th><th data-sort="text">Most used quick answer</th></tr></thead><tbody>
    <?php foreach ($S['perQ'] as $q): $rate = $ratio($q['answered'], $q['saw']); ?>
        <tr><td style="min-width:220px"><?= $esc($q['text']) ?></td>
            <td><?= $q['kind'] === 'comparable' ? 'Comparable' : ($q['kind'] === 'tip' ? 'Local tip' : 'Old') ?></td>
            <td class="num"><?= $n($q['days']) ?></td>
            <td class="num" data-v="<?= $q['eventDays'] ? (int) $q['saw'] : -1 ?>"><?= $q['eventDays'] ? $n($q['saw']) : '–' ?></td>
            <td class="num" data-v="<?= $rate === null ? -1 : round($rate, 4) ?>"><?= $pc($rate) ?><?= $q['eventDays'] ? ' <span class="hint">' . $n($q['answered']) . '/' . $n($q['saw']) . '</span>' : '' ?></td>
            <td class="num" data-v="<?= $q['answers'] ? round($q['reactions'] / $q['answers'], 3) : -1 ?>"><?= $q['answers'] ? number_format($q['reactions'] / $q['answers'], 1) : '–' ?></td>
            <td class="num"><?= $q['kind'] === 'old' ? '–' : $n($q['board']) ?></td>
            <td><?= $q['topChoice'] ? $esc($q['topChoice'][0]) . ' <span class="hint">' . $n($q['topChoice'][1]) . ' of ' . $n($q['topChoice'][2]) . '</span>' : '<span class="faint">–</span>' ?></td></tr>
    <?php endforeach; ?>
    <?php if ($S['perQ'] === []): ?><tr><td colspan="8" class="muted">No question in this range.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<section class="card" style="margin-top:16px">
    <div class="card-head"><h2>Per type</h2><span class="hint">The per-day rates, averaged. "Days" = the days behind each average.</span></div>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Type</th><th class="num">Days</th><th class="num">Answers</th><th class="num">Answer rate</th><th class="num">Reactions per answer</th><th class="num">Board opens / saw</th></tr></thead><tbody>
    <?php $avg = static fn (array $a): ?float => $a ? array_sum($a) / count($a) : null;
          foreach (['comparable' => 'Comparable', 'tip' => 'Local tip', 'old' => 'Old'] as $k => $label): $t = $S['perType'][$k] ?? null; ?>
        <tr><td><?= $label ?></td>
        <?php if ($t === null): ?><td class="num">0</td><td class="num">–</td><td class="num">–</td><td class="num">–</td><td class="num">–</td>
        <?php else: ?>
            <td class="num"><?= $n($t['days']) ?></td><td class="num"><?= $n($t['answers']) ?></td>
            <td class="num"><?= $pc($avg($t['rate'])) ?> <span class="hint"><?= count($t['rate']) ?> d</span></td>
            <td class="num"><?= $t['rpa'] ? number_format($avg($t['rpa']), 1) : '–' ?> <span class="hint"><?= count($t['rpa']) ?> d</span></td>
            <td class="num"><?= $k === 'old' ? '–' : $pc($avg($t['board'])) . ' <span class="hint">' . count($t['board']) . ' d</span>' ?></td>
        <?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:16px;margin-top:16px">
    <section class="card">
        <div class="card-head"><h2>Top 20 answerers</h2><span class="hint">In this range. Reactions received and given: Same here / No way! / I want that and likes. Photos: Daily photos posted in the range.</span></div>
        <div class="table-wrapper"><table class="data" data-sortable data-card-first="0,1,2,4"><thead><tr><th data-sort="text">Player</th><th class="num" data-sort="num">Answers</th><th class="num" data-sort="num">Reactions received</th><th class="num" data-sort="num">Reactions given</th><th class="num" data-sort="num">Daily photos</th></tr></thead><tbody>
        <?php foreach ($S['top'] as $uid => $t): ?>
            <tr><td><a href="/admin/users/<?= $esc(rawurlencode((string) $uid)) ?>/edit">@<?= $esc($t['username'] ?? '?') ?></a></td>
                <td class="num"><?= $n($t['answers']) ?></td><td class="num"><?= $n($t['received']) ?></td><td class="num"><?= $n($t['given']) ?></td>
                <td class="num"><?= $t['photos'] ? $n($t['photos']) : '<span class="faint">none</span>' ?></td></tr>
        <?php endforeach; ?>
        <?php if ($S['top'] === []): ?><tr><td colspan="5" class="muted">No answer in this range.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
    <section class="card">
        <div class="card-head"><h2>Saw it on 3 days or more, never answered</h2><span class="hint">In this range (<?= count($S['silent']) ?>). Last = the last day they saw it.</span></div>
        <div class="table-wrapper"><table class="data" data-sortable><thead><tr><th data-sort="text">Player</th><th class="num" data-sort="num">Days saw</th><th data-sort="text">Last</th><th data-sort="text">Country</th></tr></thead><tbody>
        <?php foreach ($S['silent'] as $uid => $t): ?>
            <tr><td><a href="/admin/users/<?= $esc(rawurlencode((string) $uid)) ?>/edit">@<?= $esc($t['username'] ?? '?') ?></a></td><td class="num"><?= $n($t['days']) ?></td>
                <td><?= $esc($short($t['last'])) ?></td><td><?= $esc(strtoupper((string) ($t['country'] ?? ''))) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($S['silent'] === []): ?><tr><td colspan="4" class="muted">Nobody in this range.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
</div>

<section class="card" style="margin:16px 0">
    <div class="card-head"><h2>Per day</h2>
        <span class="hint">Latest first. Active = accounts that opened Hilads that day · saw = the question on screen (Hi bar, a city chat, World, the question screen) · started = the reply box opened, or a quick answer given (the new question screen answers in one tap) · reactions and likes = Same here / No way! / I want that (from 26 Dec) plus the old ❤️ likes, so the days compare · back next day = answerers who opened Hilads the next day.</span></div>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Day</th><th>Type</th><th class="num">Active</th><th class="num">Saw</th><th class="num">Started</th><th class="num">Answered</th><th class="num">Rate</th><th class="num">Answers</th><th class="num">Reactions and likes</th><th class="num">No reaction</th><th class="num">Board opened</th><th class="num">Back next day</th><th class="num">Replies</th></tr></thead><tbody>
    <?php foreach (array_reverse($rows) as $d): $k = $d['kinds']; ?>
        <tr><td><?= $esc($d['day']) ?><?= $d['day'] === $today ? ' <span class="faint">today</span>' : '' ?></td>
            <td><?= $d['kind'] === 'comparable' ? 'Comparable' : ($d['kind'] === 'tip' ? 'Local tip' : ($d['kind'] === 'old' ? '<span class="faint">old</span>' : '–')) ?></td>
            <td class="num"><?= $n($d['active']) ?></td>
            <td class="num"><?= $d['events'] ? $n($d['saw']) : '<span class="faint">–</span>' ?></td>
            <td class="num" title="<?= $d['events'] ? $n($d['startedBox']) . ' opened the reply box' : '' ?>"><?= $d['events'] ? $n($d['started']) : '<span class="faint">–</span>' ?></td>
            <td class="num"><?= $n($d['answered']) ?></td>
            <td class="num"><?= $d['events'] && $d['saw'] ? round(100 * $d['answered'] / $d['saw']) . '%' : '<span class="faint">–</span>' ?></td>
            <td class="num"><?= $n($d['answers']) ?></td>
            <td class="num" title="Same here <?= $k['same'] ?> · No way! <?= $k['noway'] ?> · I want that <?= $k['want'] ?> · likes <?= $k['like'] ?>"><?= $n($k['same'] + $k['noway'] + $k['want'] + $k['like']) ?></td>
            <td class="num"><?= $n($d['unreacted']) ?></td>
            <td class="num"><?= $d['events'] && $d['kind'] !== 'old' ? $n($d['board']) : '<span class="faint">–</span>' ?></td>
            <td class="num"><?= $d['backAns'] === null ? '<span class="faint">–</span>' : $n($d['backAns']) . ' / ' . $n($d['backAnsN']) ?></td>
            <td class="num"><?= $n($k['reply']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
