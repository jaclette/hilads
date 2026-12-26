<?php
// Community › Friends › Stats: the charts (owner, 2026-12-26), below the tiles. AdminFriendsStats. Expects $statsX,
// $withJac, $url, $n from friends.php.
declare(strict_types=1);

if ($statsX === null) { echo ui_empty('The charts could not load.', 'See the server log.'); return; }
$X = $statsX;
$pct = fn (int $a, int $b): string => $b > 0 ? round(100 * $a / $b) . '%' : '–';
$C = fn (string $t, array $sr, array $o = []) => admin_chart($t, $X['days'], $sr, $o + ['height' => 170]);
?>
<div style="display:flex;gap:8px;align-items:center;margin:20px 0 10px;flex-wrap:wrap">
    <h2 style="margin:0">Charts</h2>
    <a class="btn btn-sm <?= !$withJac ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['jac' => null])) ?>">Without @jaclette</a>
    <a class="btn btn-sm <?= $withJac ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['jac' => '1'])) ?>">With @jaclette</a>
    <span class="hint" style="margin:0">Same dates as above. New = signed up in the 7 days before.</span>
</div>
<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:12px">
    <?= $C('Friendships per day, who with whom', $X['mix'], ['bars' => array_keys($X['mix']), 'stack' => array_keys($X['mix'])]) ?>
    <?= $C('Requests per day', $X['req'], ['bars' => ['Sent'], 'note' => 'Sent, still pending and declined: by the day sent. Accepted: by the day accepted.']) ?>
    <?= $C('Acceptance rate, by the day sent', ['Accepted' => $X['rate']], ['unit' => '%', 'max' => 1, 'counts' => ['Accepted' => $X['rateBox']]]) ?>
    <?= $C('Players with at least one friend', ['Players with a friend' => $X['withFriend']], ['note' => 'Running total: everyone whose first friendship is on or before the day.']) ?>
    <?= $C('Share of recent players with a friend', ['With a friend' => $X['shareRecent']], ['unit' => '%', 'max' => 1, 'counts' => ['With a friend' => $X['shareBox']], 'note' => 'Of the players who posted in the 7 days up to the day.']) ?>
    <?= $C('Active streaks per day', ['Pairs on a streak' => $X['active']], ['note' => 'Pairs of friends who both posted every challenge day since a missed one. The last 31 days of the range at most (from ' . ui_e($X['streakFrom']) . ').']) ?>
    <?= $C('Nudges per day', array_diff_key($X['nudges'], ['_total' => 1]), ['note' => 'Since it shipped (23 Dec): ' . $n($X['nudges']['_total']) . ' nudges sent in all.']) ?>
</div>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:16px">
    <div><h3 style="margin:0 0 6px">Requests by where they were sent from</h3>
        <?php if ($X['bySource'] === []): ?><p class="muted">No request in this range.</p><?php else: ?>
        <table class="data"><thead><tr><th>Screen</th><th class="num">Sent</th><th class="num">Accepted</th><th class="num">Rate</th></tr></thead><tbody>
        <?php foreach ($X['bySource'] as $s => $c): ?><tr><td><?= ui_e(AdminFriends::sourceLabel((string) $s)) ?></td><td class="num"><?= $n($c['sent']) ?></td><td class="num"><?= $n($c['accepted']) ?></td><td class="num"><?= $pct($c['accepted'], $c['sent']) ?></td></tr><?php endforeach; ?>
        </tbody></table><?php endif; ?>
        <p class="hint">The app records the screen from 22 Dec 2026. Invites make friends without a request, so they are not here.</p></div>
    <div><h3 style="margin:0 0 6px">Streaks today, by length</h3>
        <table class="data"><tbody><?php foreach ($X['lengths'] as $k => $v): ?><tr><td><?= ui_e($k) ?></td><td class="num"><?= $n($v) ?></td></tr><?php endforeach; ?></tbody></table></div>
    <div><h3 style="margin:0 0 6px">Does a friend help?</h3>
        <?php $H = $X['helps']; ?>
        <table class="data"><thead><tr><th>Players who posted at least once</th><th class="num">With a friend</th><th class="num">Without</th></tr></thead><tbody>
            <tr><td>Players</td><td class="num"><?= $n($H['with']['n']) ?></td><td class="num"><?= $n($H['without']['n']) ?></td></tr>
            <tr><td>Posted today</td><td class="num"><b><?= $pct($H['with']['today'], $H['with']['n']) ?></b> <span class="hint"><?= $n($H['with']['today']) ?> of <?= $n($H['with']['n']) ?></span></td>
                <td class="num"><b><?= $pct($H['without']['today'], $H['without']['n']) ?></b> <span class="hint"><?= $n($H['without']['today']) ?> of <?= $n($H['without']['n']) ?></span></td></tr>
            <tr><td>Still posting 7 days after sign-up <span class="hint">(accounts 8 days old or more)</span></td>
                <td class="num"><b><?= $pct($H['with']['week'], $H['with']['old']) ?></b> <span class="hint"><?= $n($H['with']['week']) ?> of <?= $n($H['with']['old']) ?></span></td>
                <td class="num"><b><?= $pct($H['without']['week'], $H['without']['old']) ?></b> <span class="hint"><?= $n($H['without']['week']) ?> of <?= $n($H['without']['old']) ?></span></td></tr>
        </tbody></table>
        <p class="hint">"With a friend": now. Players who post more meet more people, so this shows a link, not that friends cause it.</p></div>
    <div><h3 style="margin:0 0 6px">New accounts in the range</h3>
        <?php $NA = $X['newAccounts']; ?>
        <table class="data"><tbody>
            <tr><td>Accounts</td><td class="num"><?= $n($NA['n']) ?></td><td></td></tr>
            <tr><td>A friend within 24 h</td><td class="num"><b><?= $pct($NA['d1'], $NA['n']) ?></b></td><td class="num hint"><?= $n($NA['d1']) ?> of <?= $n($NA['n']) ?></td></tr>
            <tr><td>A friend within 7 days <span class="hint">(accounts 7 days old or more)</span></td><td class="num"><b><?= $pct($NA['d7'], $NA['n7']) ?></b></td><td class="num hint"><?= $n($NA['d7']) ?> of <?= $n($NA['n7']) ?></td></tr>
        </tbody></table></div>
</div>
