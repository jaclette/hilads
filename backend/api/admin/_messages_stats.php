<?php
// Admin › Messages › Stats (owner, 2026-12-26): the public chats over the range, with or without the team, and the
// private messages as counts. AdminMessages::stats. Expects $from, $to in scope; the page's own tiles and per-city
// bars follow this block.
declare(strict_types=1);

require_once __DIR__ . '/_chart.php';
$sTeam = ($_GET['team'] ?? '') === '1';
$statsUrl = fn (array $over = []): string => '/admin/messages?' . http_build_query(array_filter($over + ['pane' => 'stats', 'from' => $from, 'to' => $to, 'team' => $sTeam ? '1' : null, 'view' => $_GET['view'] ?? null],
                                              fn ($v) => $v !== null && $v !== ''));
try {
    $S = AdminMessages::stats($from, $to, !$sTeam);
} catch (\Throwable $e) {
    error_log('[admin messages stats] ' . $e->getMessage());
    $S = null;
}
$N = fn ($v) => number_format((int) $v);
$pct = fn (int $a, int $b) => $b > 0 ? round(100 * $a / $b) . '%' : '–';
$wait = function (?int $s): string {
    if ($s === null) return '–';
    if ($s < 3600) return max(1, (int) round($s / 60)) . ' min';
    if ($s < 86400) return round($s / 3600, 1) . ' h';
    return round($s / 86400, 1) . ' days';
};
?>
<div class="card card-pad" style="margin-bottom:16px">
    <div style="display:flex;gap:8px;align-items:center;margin:0 0 10px;flex-wrap:wrap">
        <a class="btn btn-sm <?= !$sTeam ? 'btn-primary' : '' ?>" href="<?= ui_e($statsUrl(['team' => null])) ?>">Without the team</a>
        <a class="btn btn-sm <?= $sTeam ? 'btn-primary' : '' ?>" href="<?= ui_e($statsUrl(['team' => '1'])) ?>">With the team</a>
        <span class="hint" style="margin:0">Public messages: the World chat, city chats, Hi answers, Hi plans and Hi now (photo comments and private messages apart). Without the team also leaves out @hilads's automatic messages. Saigon days.</span>
    </div>
<?php if ($S === null): ?>
    <?= ui_empty('The stats could not load.', 'See the server log.') ?>
<?php else: $T = $S['tiles']; ?>
    <div class="grid kpis kpis-5" style="margin-bottom:12px">
        <div class="card kpi" title="Every public message of the range, each counted once (a Hi answer is not counted again in its city)"><div class="label">Public messages</div><div class="value num"><?= $N($T['msgs']) ?></div><div class="tile-note">all public chats, once each</div></div>
        <div class="card kpi" title="Accounts and guests who wrote at least one"><div class="label">Writers</div><div class="value num"><?= $N($T['writers']) ?></div><div class="tile-note">people who wrote</div></div>
        <div class="card kpi" title="World, city chats, Hi plans and Hi now with at least one message"><div class="label">Chats with a message</div><div class="value num"><?= $N($T['chats']) ?></div><div class="tile-note">at least one</div></div>
        <div class="card kpi" title="Messages that got a reply or at least one reaction"><div class="label">Got a reply or reaction</div><div class="value num"><?= $N($T['answered']) ?></div><div class="tile-note"><?= $pct($T['answered'], $T['msgs']) ?> of them</div></div>
        <div class="card kpi" title="The share written by the 3 people who wrote the most"><div class="label">By the 3 most active</div><div class="value num"><?= $pct($T['top3'], $T['msgs']) ?></div><div class="tile-note"><?= $N($T['top3']) ?> of <?= $N($T['msgs']) ?></div></div>
    </div>
    <?php $dl = $S['days']; $C = fn (string $t, array $sr, array $o = []) => admin_chart($t, $dl, $sr, $o + ['height' => 170]); ?>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:12px">
        <?= $C('Public messages per day, by type', $S['perKind'], ['bars' => array_keys($S['perKind']), 'stack' => array_keys($S['perKind'])]) ?>
        <?= $C('Writers per day', ['Writers' => $S['writers']]) ?>
        <?= $C('New writers per day', ['First public message ever' => $S['newWriters']], ['bars' => ['First public message ever'], 'note' => 'A person whose first public message, in any chat, is on that day.']) ?>
        <div class="card card-pad"><h3 style="margin:0 0 8px">Messages by hour of the day, the writer's local time</h3>
            <?php $hmax = max(1, ...$S['hours']); ?>
            <div style="display:flex;align-items:flex-end;gap:3px;height:120px">
            <?php foreach ($S['hours'] as $h => $n): ?><div title="<?= sprintf('%02d:00', $h) ?> · <?= $N($n) ?> messages" style="flex:1;background:var(--brand);border-radius:3px 3px 0 0;min-height:1px;height:<?= max(1, (int) round(110 * $n / $hmax)) ?>px"></div><?php endforeach; ?>
            </div>
            <div style="display:flex;justify-content:space-between" class="hint"><span>0 h</span><span>6 h</span><span>12 h</span><span>18 h</span><span>23 h</span></div>
            <p class="hint" style="margin:6px 0 0">The player's time zone, else their city's; guests: the chat's city. Busiest: <?= sprintf('%02d h', array_search(max($S['hours']), $S['hours'], true)) ?>.</p></div>
    </div>

    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:12px;margin-top:12px">
        <div>
            <h3 style="margin:8px 0">The 10 busiest chats</h3>
            <div class="table-wrapper"><table class="data"><thead><tr><th>Chat</th><th class="num">Messages</th><th class="num">Writers</th><th></th></tr></thead><tbody>
            <?php foreach ($S['busiest'] as $b): ?>
                <tr><td><?= ui_e($b['ch_type'] === 'world' ? 'World' : (string) $b['ch_name']) ?> <span class="hint"><?= ui_e(['city' => 'city', 'world' => '', 'event' => 'Hi plan', 'topic' => 'Hi now'][$b['ch_type']] ?? '') ?></span></td>
                    <td class="num"><?= $N($b['n']) ?></td><td class="num"><?= $N($b['writers']) ?></td>
                    <td><a class="btn btn-sm" href="/admin/messages?channel=<?= rawurlencode((string) $b['channel_id']) ?>&from=<?= ui_e($from) ?>&to=<?= ui_e($to) ?>">Open</a></td></tr>
            <?php endforeach; ?>
            <?php if ($S['busiest'] === []): ?><tr><td colspan="4" class="no-results">No message.</td></tr><?php endif; ?>
            </tbody></table></div>
        </div>
        <div>
            <h3 style="margin:8px 0">New players</h3>
            <?php $NP = $S['newPlayers']; ?>
            <p class="hint" style="margin:0 0 6px">Accounts created in the range<?= !$sTeam ? ', without the team' : '' ?>: <?= $N($NP['n']) ?>.</p>
            <div class="table-wrapper"><table class="data"><tbody>
                <tr><td>Wrote a public message within 24 h</td><td class="num"><b><?= $pct($NP['d1'], $NP['n']) ?></b></td><td class="num hint"><?= $N($NP['d1']) ?> of <?= $N($NP['n']) ?></td></tr>
                <tr><td>Within 7 days <span class="hint">(accounts at least 7 days old)</span></td><td class="num"><b><?= $pct($NP['d7'], $NP['n7']) ?></b></td><td class="num hint"><?= $N($NP['d7']) ?> of <?= $N($NP['n7']) ?></td></tr>
            </tbody></table></div>

            <h3 style="margin:16px 0 8px">Private messages <span class="hint">counts only, the text is never shown</span></h3>
            <?php $PV = $S['private']; $cw = $PV['conversations']['welcome']; $co = $PV['conversations']['other']; ?>
            <div class="table-wrapper"><table class="data"><thead><tr><th>Conversations started in the range</th><th class="num">Started</th><th class="num">Got an answer</th><th class="num">Median wait</th></tr></thead><tbody>
                <tr><td>By the automatic welcome message</td><td class="num"><?= $N($cw['n']) ?></td><td class="num"><?= $pct($cw['answered'], $cw['n']) ?> <span class="hint">(<?= $N($cw['answered']) ?>)</span></td><td class="num"><?= $wait($cw['median_s']) ?></td></tr>
                <tr><td>Every other (players, the team)</td><td class="num"><?= $N($co['n']) ?></td><td class="num"><?= $pct($co['answered'], $co['n']) ?> <span class="hint">(<?= $N($co['answered']) ?>)</span></td><td class="num"><?= $wait($co['median_s']) ?></td></tr>
            </tbody></table></div>
            <p class="hint" style="margin:6px 0 0">"Got an answer": the other person wrote after the first message. The wait: from the first message to that answer.</p>
        </div>
    </div>
    <div style="margin-top:12px"><?= $C('Private messages per day', $PV['perDay'], ['bars' => array_keys($PV['perDay']), 'stack' => array_keys($PV['perDay']), 'note' => 'Welcome message: the automatic one from @jaclette. Sent by the team: every other message from a team account or @hilads.']) ?></div>

    <?php try { $HW = HiWorldPhotos::ready() ? HiWorldPhotos::adminStats($from, $to, !$sTeam) : null; } catch (\Throwable $e) { error_log('[admin messages stats] hi world photos: ' . $e->getMessage()); $HW = null; } ?>
    <h3 style="margin:20px 0 8px">Photos shared in Hi World <span class="hint">the played card's "Share in Hi World", since 2026-12-26</span></h3>
    <?php if ($HW === null): ?>
        <?= ui_empty('Not available yet.', 'Run migrate.php (hi_world_photos, hi_world_readers).') ?>
    <?php else:
        $hs = array_sum($HW['shared']); $hp = array_sum($HW['played']);
        $hh = $HW['hour']; $per = fn (array $x) => $x['photos'] > 0 ? number_format($x['likes'] / $x['photos'], 1) : '–';
        $rd = fn (?float $v) => $v === null ? '–' : number_format($v, 0); ?>
    <div class="grid kpis kpis-4" style="margin-bottom:12px">
        <div class="card kpi" title="Players who shared their photo of the day in Hi World, over the range's challenges"><div class="label">Shares</div><div class="value num"><?= $N($hs) ?></div><div class="tile-note">one per player and day</div></div>
        <div class="card kpi" title="Of the players with an approved photo, the share who shared it"><div class="label">Played and shared</div><div class="value num"><?= $pct($hs, $hp) ?></div><div class="tile-note"><?= $N($hs) ?> of <?= $N($hp) ?> who played</div></div>
        <div class="card kpi" title="Likes in the hour after sharing, per shared photo; against photos not shared on the same days, over the same hour of their life"><div class="label">Likes in the hour after</div><div class="value num"><?= $per($hh['shared']) ?> <span class="hint" style="font-size:13px">vs <?= $per($hh['not']) ?></span></div><div class="tile-note">shared (<?= $N($hh['shared']['photos']) ?>) vs not (<?= $N($hh['not']['photos']) ?>)</div></div>
        <div class="card kpi" title="Accounts and guests who opened Hi World, per whole day, before the first share and since"><div class="label">Hi World readers a day</div><div class="value num"><?= $rd($HW['readersAfter']) ?> <span class="hint" style="font-size:13px">before <?= $rd($HW['readersBefore']) ?></span></div><div class="tile-note"><?= $HW['firstShare'] ? 'first share ' . ui_e($HW['firstShare']) : 'no share yet' ?></div></div>
    </div>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:12px">
        <?= admin_chart('Shares per day, and players who played', $HW['days'], ['Played' => $HW['played'], 'Shared in Hi World' => $HW['shared']], ['height' => 170, 'bars' => ['Shared in Hi World'], 'note' => 'By challenge date. Played: players with an approved photo that day.']) ?>
        <?= admin_chart('Hi World readers per day', $HW['days'], ['Readers' => $HW['readers']], ['height' => 170, 'note' => 'Accounts and guests who opened Hi World (its read mark), counted from ' . ($HW['readersSince'] ?? 'the deploy') . ' on; earlier days are 0 because nothing counted them. Before that, the app\'s world_channel_viewed event in PostHog.']) ?>
    </div>
    <p class="hint" style="margin:6px 0 0">Likes in the hour after: a shared photo's likes in the 60 minutes after it was shared; a photo not shared, of a day with at least one share, its likes in the 60 minutes starting as long after its approval as that day's shared photos were shared after theirs (the median). <?= ($hh['shared']['open'] + $hh['not']['open']) > 0 ? $N($hh['shared']['open'] + $hh['not']['open']) . ' photos are still inside their hour.' : '' ?> A small number of shares says little: read it once there are a few dozen.</p>
    <?php endif; ?>
<?php endif; ?>
</div>
