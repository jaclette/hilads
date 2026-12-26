<?php

declare(strict_types=1);

// Daily challenges › Stats (owner, 2026-12-26): how each challenge did, to decide what to run next. Numbers:
// AdminDailyStats (the database, and PostHog for opens, the funnel, the push opens and shares). Read only, except the
// tags (kind of ask, setting).

admin_require_login();
require_once __DIR__ . '/daily_common.php';
require_once __DIR__ . '/_chart.php';

$self = '/admin/daily/stats';
$team = ($_GET['team'] ?? '') === '1';
$p    = AdminDailyStats::period((string) ($_GET['range'] ?? '28'), (string) ($_GET['from'] ?? ''), (string) ($_GET['to'] ?? ''));
$sort = isset(AdminDailyStats::COLUMNS[$_GET['sort'] ?? '']) ? (string) $_GET['sort'] : 'date';
$dir  = ($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$day  = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['day'] ?? '')) ? (string) $_GET['day'] : '';
$q    = fn (array $over = []): string => $self . '?' . http_build_query(array_filter(array_merge(
    ['range' => $p['key'] !== '28' ? $p['key'] : null, 'from' => $p['key'] === 'custom' ? $p['from'] : null, 'to' => $p['key'] === 'custom' ? $p['to'] : null,
     'team' => $team ? '1' : null, 'sort' => $sort !== 'date' ? $sort : null, 'dir' => $dir !== 'desc' ? $dir : null, 'day' => $day ?: null], $over),
    fn ($v) => $v !== null && $v !== ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $back = (string) ($_POST['back'] ?? $self);
    if (!str_starts_with($back, $self)) $back = $self;
    $tags = (array) ($_POST['tags'] ?? []);
    daily_action(function () use ($tags): string {
        $n = 0;
        foreach ($tags as $id => $t) {
            $id = preg_replace('/[^a-f0-9]/', '', (string) $id);
            if ($id === '' || !is_array($t)) continue;
            $ask = (string) ($t['ask'] ?? ''); $setting = (string) ($t['setting'] ?? '');
            if (($t['was'] ?? '') === $ask . '|' . $setting) continue;   // unchanged
            AdminDailyStats::setTags($id, $ask, $setting, admin_actor());
            $n++;
        }
        return $n === 0 ? 'Nothing changed.' : "Tags saved ({$n}).";
    }, 'Tags saved.', $back);
}

$n   = fn ($v) => $v === null ? '–' : number_format((float) $v, (float) $v != floor((float) $v) && abs((float) $v) < 100 ? 1 : 0);
$pc  = fn (?float $r): string => $r === null ? '–' : (round($r * 100) >= 10 || $r == 0 ? (string) round($r * 100) : number_format($r * 100, 1)) . '%';
$dec = fn (?float $v, int $d = 1): string => $v === null ? '–' : number_format($v, $d);

$error = null;
try {
    $db   = AdminDailyStats::dbDays($p['from'], $p['to'], $team);
    $ph   = AdminDailyStats::posthog($p['from'], $p['to'], $team);
    $rows = AdminDailyStats::rows($db, $ph);
    $prev = AdminDailyStats::rows(AdminDailyStats::dbDays($p['prevFrom'], $p['prevTo'], $team), AdminDailyStats::posthog($p['prevFrom'], $p['prevTo'], $team));
    $T    = AdminDailyStats::totals($rows);
    $P    = AdminDailyStats::totals($prev);
    $byCountry = AdminDailyStats::countries($p['from'], $p['to'], $team);
} catch (\Throwable $e) {
    error_log('[daily-stats] ' . $e->getMessage());
    $error = 'Could not load: ' . $e->getMessage();
}

// A change against the previous range: arrow and percent (rates: points).
$change = function (?float $now, ?float $before, bool $rate = false): string {
    if ($now === null || $before === null) return '';
    if ($rate) {
        $pts = (int) round(($now - $before) * 100);
        return $pts === 0 ? '<span class="hint">= before</span>' : '<span class="' . ($pts > 0 ? 'updown-up' : 'updown-down') . '">' . ($pts > 0 ? '▲ +' : '▼ ') . $pts . ' pts</span>';
    }
    if ($before == 0) return $now > 0 ? '<span class="hint">new</span>' : '';
    $pct = (int) round(($now - $before) / $before * 100);
    return $pct === 0 ? '<span class="hint">= before</span>' : '<span class="' . ($pct > 0 ? 'updown-up' : 'updown-down') . '">' . ($pct > 0 ? '▲ +' : '▼ ') . $pct . '%</span>';
};
// A small bar against the range's average (the tick in the middle = the average).
$bar = function (?float $v, ?float $avg, string $text): string {
    if ($v === null) return '<span class="hint">–</span>';
    if (!$avg) return $text;
    $w = max(2, min(100, $v / (2 * $avg) * 100));
    $cls = $v >= $avg ? 'good' : ($v < 0.8 * $avg ? 'bad' : 'mid');
    return '<span class="vsavg"><span class="vsavg-bar"><i class="' . $cls . '" style="width:' . round($w, 1) . '%"></i></span>' . $text . '</span>';
};
$who = fn (array $r): string => match ($r['who']) {
    'winner' => '<span class="badge b-brand">' . dh($r['whoLabel']) . '</span>',
    'player' => '<span class="badge b-info">' . dh($r['whoLabel']) . '</span>',
    'special' => '<span class="badge b-warn">Special day</span>',
    default => '<span class="hint">Hilads</span>',
};

admin_head('Daily stats');
admin_nav('/admin/daily');
daily_styles();
?>
<style>
.vsavg { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
.vsavg-bar { position: relative; display: inline-block; width: 46px; height: 6px; border-radius: 3px; background: var(--line); }
.vsavg-bar::after { content: ''; position: absolute; left: 50%; top: -2px; bottom: -2px; width: 1px; background: var(--muted); }
.vsavg-bar i { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 3px; }
.vsavg-bar i.good { background: var(--ok); } .vsavg-bar i.mid { background: var(--warn); } .vsavg-bar i.bad { background: var(--bad); }
.updown-up { color: var(--ok); } .updown-down { color: var(--bad); }
.ds-photos { display: grid; grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); gap: 8px; }
.ds-photos figure { margin: 0; font-size: var(--fs-xs); }
.ds-photos img { width: 100%; aspect-ratio: 1; object-fit: cover; border-radius: 8px; display: block; background: var(--surface-2); }
.ds-photos figcaption { margin-top: 3px; color: var(--muted); line-height: 1.3; }
.ds-photos .removed img, .ds-photos .offtopic img { opacity: .45; }
</style>
<div class="admin-main">
    <?php daily_head($self, 'Daily stats', 'How each challenge did, to decide what to run next. A challenge\'s day runs from its drop to the next one.'); ?>
    <?= flash_html() ?>
    <div class="card" style="margin-bottom:16px">
        <form method="get" action="<?= dh($self) ?>" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
            <?php foreach (['7' => 'Last 7 days', '28' => 'Last 28 days', '90' => 'Last 90 days'] as $k => $label): ?>
                <a class="btn<?= $p['key'] === $k ? ' btn-primary' : '' ?>" href="<?= dh($q(['range' => $k, 'from' => null, 'to' => null, 'day' => null])) ?>"><?= dh($label) ?></a>
            <?php endforeach; ?>
            <input type="hidden" name="range" value="custom"><?php if ($team): ?><input type="hidden" name="team" value="1"><?php endif; ?>
            <input type="date" name="from" value="<?= dh($p['from']) ?>" aria-label="From"> – <input type="date" name="to" value="<?= dh($p['to']) ?>" aria-label="To">
            <button class="btn btn-primary" type="submit">Show</button>
        </form>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
            <a class="btn btn-sm<?= !$team ? ' btn-primary' : '' ?>" href="<?= dh($q(['team' => null])) ?>">Without the team</a>
            <a class="btn btn-sm<?= $team ? ' btn-primary' : '' ?>" href="<?= dh($q(['team' => '1'])) ?>">With the team</a>
        </div>
        <p class="hint" style="margin:8px 0 0"><?= dh($p['from'] . ' to ' . $p['to']) ?> (<?= (int) $p['days'] ?> days) · compared with <?= dh($p['prevFrom'] . ' to ' . $p['prevTo']) ?>.
            The presets end yesterday: today's challenge is still live.
            <?= $ph === null ? '<b>PostHog is not configured: opens, the funnel, participation, push opens and shares are missing.</b>' : (isset($ph['error']) ? '<b>PostHog did not answer (' . dh($ph['error']) . '): opens, the funnel, participation, push opens and shares are missing.</b>' : 'Opens, the funnel, participation, push opens and shares come from PostHog app events (read at ' . dh(gmdate('H:i', (int) $ph['at'])) . ' UTC, kept 5 minutes); the rest from the database.') ?></p>
    </div>
<?php if ($error): ?><div class="flash flash-error"><?= dh($error) ?></div></div><?php admin_foot(); return; endif; ?>

<?php // ── One day ─────────────────────────────────────────────────────────────────────────────────────────────
$D = null; foreach ($rows as $r) if ($r['date'] === $day) $D = $r;
if ($day !== '' && $D === null): ?>
    <div class="callout" style="margin-bottom:16px">No published challenge on <?= dh($day) ?> in this range. <a href="<?= dh($q(['day' => null])) ?>">Back</a></div>
<?php elseif ($D !== null):
    $photos = AdminDailyStats::dayPhotos($D['id'], $team);
    $ok = array_values(array_filter($photos, fn ($x) => $x['moderation_status'] === 'approved'));
    $answers = [];
    foreach ($ok as $x) if (($a = AdminDailyStats::answer($x)) !== null) $answers[(string) $x['city']][] = $a; ksort($answers); ?>
    <div class="card" style="margin-bottom:16px" id="day">
        <p style="margin:0 0 6px"><a href="<?= dh($q(['day' => null])) ?>">← Every challenge</a> · <a href="/admin/daily/<?= dh($D['id']) ?>">Open the challenge</a></p>
        <h3 style="margin:0 0 4px"><?= dh($D['date'] . ' · ' . $D['weekday']) ?> · <?= dh($D['text']) ?></h3>
        <p class="hint" style="margin:0 0 10px"><?= dh(daily_theme_label($D['theme'], $D['date'], $D['special'])) ?> · <?= $who($D) ?>
            · <?= $D['ask'] ? dh(AdminDailyStats::ASKS[$D['ask']] . ' · ' . AdminDailyStats::SETTINGS[$D['setting']]) . ($D['taggedBy'] === 'claude' ? ' (tagged by Claude)' : '') : 'no tags' ?></p>
        <div class="grid kpis kpis-4" style="margin-bottom:12px">
            <div class="card kpi"><div class="label">Photos</div><div class="value num"><?= $n($D['photos']) ?></div><div class="tile-note"><?= $n($D['players']) ?> players · <?= $n($D['cities']) ?> cities · <?= $n($D['countries']) ?> countries</div></div>
            <div class="card kpi"><div class="label">Participation</div><div class="value num"><?= $pc($D['participation']) ?></div><div class="tile-note"><?= $n($D['posted']) ?> posted of <?= $n($D['active']) ?> active · opened <?= $pc($D['openRate']) ?> · photo screen <?= $pc($D['startRate']) ?> · posted <?= $pc($D['postRate']) ?></div></div>
            <div class="card kpi"><div class="label">Likes / comments per photo</div><div class="value num"><?= $dec($D['likesPer']) ?> / <?= $dec($D['commentsPer']) ?></div><div class="tile-note"><?= $pc($D['commentedRate']) ?> with a comment · answered <?= $pc($D['answerRate']) ?> · <?= $n($D['shares']) ?> shares</div></div>
            <div class="card kpi"><div class="label">Push of the day</div><div class="value num"><?= $n($D['pushSent']) ?></div><div class="tile-note">sent · <?= $n($D['pushOpened']) ?> opened · <?= $n($D['pushPosted']) ?> then posted · <?= $n($D['firsts']) ?> first photos · <?= $n($D['removed']) ?> removed · <?= $n($D['offTopic']) ?> off-topic</div></div>
        </div>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(300px,100%),1fr));gap:16px;margin-bottom:12px">
            <div><h4 style="margin:0 0 6px">Top 5 by likes</h4><table class="data"><tbody>
                <?php foreach (array_slice($ok, 0, 5) as $i => $x): ?><tr><td><?= $i + 1 ?>.</td><td>@<?= dh($x['username']) ?> <span class="hint"><?= dh($x['city']) ?></span><?= $x['caption'] ? '<br><span class="hint">' . dh(mb_strimwidth((string) $x['caption'], 0, 70, '…')) . '</span>' : '' ?></td><td class="num"><?= (int) $x['vote_count'] ?> ♥</td><td class="num hint"><?= (int) $x['comment_count'] ?> 💬</td></tr><?php endforeach; ?>
                <?php if (!$ok): ?><tr><td class="hint">No photo.</td></tr><?php endif; ?>
            </tbody></table></div>
            <div><h4 style="margin:0 0 6px">Comparison answers by city</h4>
                <?php if (!$D['hasQuestion']): ?><p class="hint">No comparison question that day.</p>
                <?php else: ?><table class="data"><tbody>
                    <?php foreach ($answers as $city => $as): ?><tr><td><?= dh($city) ?></td><td><?= dh(implode(' · ', array_slice($as, 0, 12))) ?><?= count($as) > 12 ? ' <span class="hint">+' . (count($as) - 12) . '</span>' : '' ?></td></tr><?php endforeach; ?>
                    <?php if (!$answers): ?><tr><td class="hint">No answer.</td></tr><?php endif; ?>
                </tbody></table><?php endif; ?></div>
        </div>
        <h4 style="margin:0 0 6px">Its photos (<?= count($photos) ?>)</h4>
        <div class="ds-photos">
            <?php foreach ($photos as $x): $removed = $x['moderation_status'] !== 'approved'; $off = DailyProofRepository::bool($x['off_topic']); ?>
                <figure class="<?= $removed ? 'removed' : ($off ? 'offtopic' : '') ?>"><a href="<?= dh($x['photo_url']) ?>" target="_blank" rel="noopener"><img src="<?= dh(R2Uploader::thumbProxy($x['photo_url']) ?? $x['photo_url']) ?>" alt="" loading="lazy"></a>
                    <figcaption>@<?= dh($x['username']) ?> · <?= dh($x['city']) ?> · <?= (int) $x['vote_count'] ?> ♥<?= $removed ? ' · <b>removed</b>' : ($off ? ' · <b>off-topic</b>' : '') ?></figcaption></figure>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php // ── 1. Tiles ─────────────────────────────────────────────────────────────────────────────────────────── ?>
    <div class="grid kpis kpis-4" style="margin-bottom:16px">
        <div class="card kpi"><div class="label">Photos a day</div><div class="value num"><?= $dec($T['photosPerDay']) ?></div><div class="tile-note"><?= $change($T['photosPerDay'], $P['photosPerDay']) ?> · <?= $n($T['photos']) ?> photos · <?= $dec($T['playersPerDay']) ?> players, <?= $dec($T['citiesPerDay']) ?> cities, <?= $dec($T['countriesPerDay']) ?> countries a day</div></div>
        <div class="card kpi"><div class="label">Participation</div><div class="value num"><?= $pc($T['participation']) ?></div><div class="tile-note"><?= $change($T['participation'], $P['participation'], true) ?> · players who posted ÷ players active that day</div></div>
        <div class="card kpi"><div class="label">Opened → photo screen → posted</div><div class="value num" style="font-size:var(--fs-lg)"><?= $pc($T['openRate']) ?> → <?= $pc($T['startRate']) ?> → <?= $pc($T['postRate']) ?></div><div class="tile-note">opened ÷ active <?= $change($T['openRate'], $P['openRate'], true) ?> · photo screen ÷ opened <?= $change($T['startRate'], $P['startRate'], true) ?> · posted ÷ photo screen <?= $change($T['postRate'], $P['postRate'], true) ?></div></div>
        <div class="card kpi"><div class="label">First photos of new accounts</div><div class="value num"><?= $n($T['firsts']) ?></div><div class="tile-note"><?= $change((float) $T['firsts'], (float) $P['firsts']) ?> · a player's first Daily photo, account at most 7 days old</div></div>
        <div class="card kpi"><div class="label">Likes per photo</div><div class="value num"><?= $dec($T['likesPer']) ?></div><div class="tile-note"><?= $change($T['likesPer'], $P['likesPer']) ?></div></div>
        <div class="card kpi"><div class="label">Comments per photo</div><div class="value num"><?= $dec($T['commentsPer'], 2) ?></div><div class="tile-note"><?= $change($T['commentsPer'], $P['commentsPer']) ?> · <?= $pc($T['commentedRate']) ?> of photos with a comment <?= $change($T['commentedRate'], $P['commentedRate'], true) ?></div></div>
        <div class="card kpi"><div class="label">Answered the question</div><div class="value num"><?= $pc($T['answerRate']) ?></div><div class="tile-note"><?= $change($T['answerRate'], $P['answerRate'], true) ?> · of photos, days with a comparison question</div></div>
        <div class="card kpi"><div class="label">Shares per photo</div><div class="value num"><?= $dec($T['sharesPer'], 2) ?></div><div class="tile-note"><?= $change($T['sharesPer'], $P['sharesPer']) ?> · shares of a photo or the day ÷ photos</div></div>
    </div>

<?php // ── 2. Charts ──────────────────────────────────────────────────────────────────────────────────────────
$dates = []; for ($d = $p['from']; $d <= $p['to']; $d = AdminSignups::shift($d, 1)) $dates[] = $d;
$byDate = []; foreach ($rows as $r) $byDate[$r['date']] = $r;
$s = fn (string $k, float $mul = 1, int $round = 1) => array_combine($dates, array_map(fn ($d) => isset($byDate[$d]) && $byDate[$d][$k] !== null ? round($byDate[$d][$k] * $mul, $round) : null, $dates));
$marks = admin_chart_marks($p['from']);
$C = fn (string $t, array $sr, array $o = []) => admin_chart($t, $dates, $sr, $o + ['height' => 170, 'marks' => $marks]);
// Photos by country, stacked: the 8 with the most photos and the rest.
$ctot = []; foreach ($byCountry as $m) foreach ($m as $cc => $k) $ctot[$cc] = ($ctot[$cc] ?? 0) + $k; arsort($ctot);
$top = array_slice(array_keys($ctot), 0, 8); $stack = [];
foreach ($top as $cc) $stack[$cc] = array_combine($dates, array_map(fn ($d) => $byCountry[$d][$cc] ?? 0, $dates));
if (count($ctot) > 8) $stack['Other'] = array_combine($dates, array_map(fn ($d) => array_sum(array_diff_key($byCountry[$d] ?? [], array_flip($top))), $dates));
$H = AdminDailyStats::hours($ph['times'] ?? []); ?>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr));gap:12px;margin-bottom:16px">
        <?= $C('Photos, players and cities', ['Photos' => $s('photos', 1, 0), 'Players' => $s('players', 1, 0), 'Cities' => $s('cities', 1, 0)], ['bars' => ['Photos']]) ?>
        <?= $C('The funnel', ['Opened ÷ active' => $s('openRate', 1, 3), 'Photo screen ÷ opened' => $s('startRate', 1, 3), 'Posted ÷ photo screen' => $s('postRate', 1, 3), 'Participation' => $s('participation', 1, 3)], ['unit' => '%', 'max' => 1, 'note' => 'Each step counts a player once. Participation = posted ÷ active.']) ?>
        <?= $C('Likes and comments per photo', ['Likes' => $s('likesPer', 1, 2), 'Comments' => $s('commentsPer', 1, 2)]) ?>
        <?= $C('First photos of new accounts', ['First photos' => $s('firsts', 1, 0)], ['bars' => ['First photos'], 'solid' => true]) ?>
        <?= $C('Photos by country', $stack, ['stack' => array_keys($stack), 'note' => 'The 8 countries with the most photos in the range, the rest as Other.']) ?>
        <div class="card card-pad"><h3 style="margin:0 0 8px">When photos come in</h3>
            <?php foreach (['since' => ['Hours after the drop', 'h'], 'local' => ["The player's local time", ' h']] as $k => [$title, $suffix]): $hs = $H[$k]; $mx = max(1, ...$hs); ?>
                <h4 style="margin:6px 0 4px;font-size:var(--fs-sm)"><?= dh($title) ?></h4>
                <div style="display:flex;align-items:flex-end;gap:3px;height:80px" role="img" aria-label="<?= dh($title . ': ' . implode(', ', $hs)) ?>">
                    <?php foreach ($hs as $h => $v): ?><div title="<?= $k === 'since' ? '+' . $h . ' h' : sprintf('%02d:00', $h) ?> · <?= (int) $v ?> photos" style="flex:1;background:var(--brand);border-radius:3px 3px 0 0;height:<?= max(1, (int) round(74 * $v / $mx)) ?>px"></div><?php endforeach; ?>
                </div>
                <div style="display:flex;justify-content:space-between" class="hint"><span><?= $k === 'since' ? '+0' : '0' ?><?= $suffix ?></span><span><?= $k === 'since' ? '+12' : '12' ?><?= $suffix ?></span><span><?= $k === 'since' ? '+23' : '23' ?><?= $suffix ?></span></div>
            <?php endforeach; ?>
            <p class="hint" style="margin:6px 0 0"><?= array_sum($H['since']) ?> new photos (PostHog's daily_proof_posted; edits out). Local time: the phone's time zone.</p></div>
    </div>

<?php // ── 3. Every challenge ──────────────────────────────────────────────────────────────────────────────────
$sorted = $rows;
usort($sorted, function ($a, $b) use ($sort, $dir) {
    $x = $a[$sort] ?? null; $y = $b[$sort] ?? null;
    if ($x === $y) $c = strcmp($b['date'], $a['date']);
    elseif ($x === null) return 1; elseif ($y === null) return -1;
    else $c = $x <=> $y;
    return $dir === 'asc' ? $c : -$c;
});
$th = function (string $col, string $label, bool $num = true) use ($q, $sort, $dir): string {
    $next = $sort === $col && $dir === 'desc' ? 'asc' : 'desc';
    return '<th' . ($num ? ' class="num"' : '') . '><a href="' . dh($q(['sort' => $col, 'dir' => $next])) . '#table">' . dh($label) . ($sort === $col ? ($dir === 'desc' ? ' ↓' : ' ↑') : '') . '</a></th>';
};
$avg = fn (string $k) => ($xs = array_values(array_filter(array_column($rows, $k), fn ($v) => $v !== null))) ? array_sum($xs) / count($xs) : null; ?>
    <div class="card" style="margin-bottom:16px" id="table">
        <h3 style="margin:0 0 6px">Every challenge</h3>
        <p class="hint" style="margin:0 0 10px">Click a row for that day: its numbers, its photos, the top 5 and the answers by city. The small bars put a day against the range's average (the tick): green at or above, orange a little under, red under 80%. Opened, photo screen and posted are players (PostHog); participation = posted ÷ active. Push = the morning push: sent, opened, opened then posted. Removed = by moderation; off-topic = marked in Admin › Photos.</p>
        <div class="table-wrapper"><table class="data">
            <thead><tr><?= $th('date', 'Date', false) ?><th>Theme</th><th>Challenge</th><th>Set by</th><th>Tags</th><?= $th('active', 'Active') ?><?= $th('opened', 'Opened') ?><?= $th('posted', 'Posted') ?><?= $th('participation', 'Participation') ?><?= $th('photos', 'Photos') ?><?= $th('cities', 'Cities') ?><?= $th('countries', 'Countries') ?><?= $th('firsts', 'First photos') ?><?= $th('likesPer', 'Likes / photo') ?><?= $th('commentsPer', 'Comments / photo') ?><?= $th('answerRate', 'Answered') ?><?= $th('shares', 'Shares') ?><?= $th('pushSent', 'Push sent') ?><?= $th('pushOpened', 'Opened') ?><?= $th('pushPosted', 'Then posted') ?><?= $th('removed', 'Removed') ?><?= $th('offTopic', 'Off-topic') ?></tr></thead>
            <tbody>
            <?php foreach ($sorted as $r): $link = dh($q(['day' => $r['date']])) . '#day'; ?>
                <tr<?= $r['date'] === $day ? ' style="background:var(--brand-soft)"' : '' ?>>
                    <td class="td-mono" style="white-space:nowrap"><a href="<?= $link ?>"><?= dh($r['date']) ?></a> <span class="hint"><?= dh($r['weekday']) ?></span></td>
                    <td class="daily-muted"><?= dh(daily_theme_label($r['theme'], $r['date'], $r['special'])) ?></td>
                    <td style="min-width:200px;max-width:320px"><a href="<?= $link ?>" style="color:var(--text)"><?= dh(mb_strimwidth($r['text'], 0, 90, '…')) ?></a></td>
                    <td><?= $who($r) ?></td>
                    <td class="hint" style="white-space:nowrap"><?= $r['ask'] ? dh(AdminDailyStats::ASKS[$r['ask']]) . '<br>' . dh(AdminDailyStats::SETTINGS[$r['setting']]) : '–' ?></td>
                    <td class="num"><?= $n($r['active']) ?></td><td class="num"><?= $bar($r['openRate'], $avg('openRate'), $n($r['opened'])) ?></td><td class="num"><?= $n($r['posted']) ?></td>
                    <td class="num"><?= $bar($r['participation'], $avg('participation'), '<b>' . $pc($r['participation']) . '</b>') ?></td>
                    <td class="num"><?= $bar((float) $r['photos'], $avg('photos'), $n($r['photos'])) ?></td><td class="num"><?= $n($r['cities']) ?></td><td class="num"><?= $n($r['countries']) ?></td>
                    <td class="num"><?= $n($r['firsts']) ?></td>
                    <td class="num"><?= $bar($r['likesPer'], $avg('likesPer'), $dec($r['likesPer'])) ?></td>
                    <td class="num"><?= $bar($r['commentsPer'], $avg('commentsPer'), $dec($r['commentsPer'], 2)) ?></td>
                    <td class="num"><?= $bar($r['answerRate'], $avg('answerRate'), $pc($r['answerRate'])) ?></td>
                    <td class="num"><?= $n($r['shares']) ?></td><td class="num"><?= $n($r['pushSent']) ?></td><td class="num"><?= $n($r['pushOpened']) ?></td><td class="num"><?= $n($r['pushPosted']) ?></td>
                    <td class="num"><?= $r['removed'] ? $n($r['removed']) : '<span class="hint">0</span>' ?></td><td class="num"><?= $r['offTopic'] ? $n($r['offTopic']) . ' <span class="hint">' . $pc($r['offTopicRate']) . '</span>' : '<span class="hint">0</span>' ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="22" class="hint">No published challenge in this range.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>

<?php // ── 4. Comparisons ──────────────────────────────────────────────────────────────────────────────────────
$cmp = [
    'By theme' => [AdminDailyStats::groups($rows, fn ($r) => daily_theme_label($r['theme'], $r['date'], $r['special'])), ''],
    'By weekday' => [(function () use ($rows) { $g = AdminDailyStats::groups($rows, 'weekday'); $o = []; foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $w) if (isset($g[$w])) $o[$w] = $g[$w]; return $o; })(), ''],
    'Set by' => [AdminDailyStats::groups($rows, fn ($r) => ['winner' => 'A winner', 'player' => 'A player (proposal)', 'special' => 'Special day', 'hilads' => 'Hilads'][$r['who']]), ''],
    'By kind of ask' => [AdminDailyStats::groups($rows, fn ($r) => $r['ask'] ? AdminDailyStats::ASKS[$r['ask']] : null), 'Tags: outside = something to find out there; at home = something at home or on you; food & drink; people = talking to or watching people.'],
    'Indoor or outdoor' => [AdminDailyStats::groups($rows, fn ($r) => $r['setting'] ? AdminDailyStats::SETTINGS[$r['setting']] : null), 'Either = can be done inside or out (a drink, the sky from a window).'],
]; ?>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(460px,100%),1fr));gap:16px;margin-bottom:16px">
    <?php foreach ($cmp as $title => [$g, $hint]): ?>
        <div class="card"><h3 style="margin:0 0 6px"><?= dh($title) ?></h3><?php if ($hint): ?><p class="hint" style="margin:0 0 6px"><?= dh($hint) ?></p><?php endif; ?>
            <div class="table-wrapper"><table class="data"><thead><tr><th></th><th class="num">Days</th><th class="num">Participation</th><th class="num">Photos a day</th><th class="num">Likes / photo</th><th class="num">Comments / photo</th><th class="num">Answered</th></tr></thead><tbody>
            <?php foreach ($g as $k => $x): ?><tr><td><?= dh($k) ?></td><td class="num"><?= (int) $x['days'] ?><?= $x['days'] < 3 ? ' <span class="hint" title="Under 3 days: too few to mean much">few</span>' : '' ?></td>
                <td class="num"><?= $bar($x['participation'], $T['participation'], $pc($x['participation'])) ?></td><td class="num"><?= $bar($x['photosPerDay'], $T['photosPerDay'], $dec($x['photosPerDay'])) ?></td>
                <td class="num"><?= $bar($x['likesPer'], $T['likesPer'], $dec($x['likesPer'])) ?></td><td class="num"><?= $dec($x['commentsPer'], 2) ?></td><td class="num"><?= $pc($x['answerRate']) ?></td></tr><?php endforeach; ?>
            <?php if (!$g): ?><tr><td colspan="7" class="hint">Nothing.</td></tr><?php endif; ?>
            </tbody></table></div></div>
    <?php endforeach; ?>
    </div>

<?php // ── Tags ─────────────────────────────────────────────────────────────────────────────────────────────── ?>
    <div class="card" style="margin-bottom:16px" id="tags">
        <h3 style="margin:0 0 6px">Tags</h3>
        <?php if (!AdminDailyStats::has('daily_challenge_tags')): ?><p class="hint">Run migrate.php to tag challenges.</p>
        <?php else: ?>
        <p class="hint" style="margin:0 0 8px">Claude tagged the challenges up to 27 December (marked "Claude"). Correct any of them here; a new challenge has no tags until you set them.</p>
        <details<?= isset($_GET['tags']) ? ' open' : '' ?>><summary class="btn btn-sm" style="display:inline-flex">Show the tags of this range (<?= count($rows) ?>)</summary>
        <form method="POST" action="<?= dh($self) ?>" style="margin-top:10px"><?= csrf_input() ?><input type="hidden" name="back" value="<?= dh($q(['tags' => '1'])) ?>#tags">
            <div class="table-wrapper"><table class="data"><thead><tr><th>Date</th><th>Challenge</th><th>Kind of ask</th><th>Setting</th><th>By</th></tr></thead><tbody>
            <?php foreach (array_reverse($rows) as $r): ?>
                <tr><td class="td-mono"><?= dh($r['date']) ?></td><td style="min-width:200px"><?= dh(mb_strimwidth($r['text'], 0, 100, '…')) ?></td>
                    <td><input type="hidden" name="tags[<?= dh($r['id']) ?>][was]" value="<?= dh(($r['ask'] ?? '') . '|' . ($r['setting'] ?? '')) ?>">
                        <select name="tags[<?= dh($r['id']) ?>][ask]" aria-label="Kind of ask"><option value="">–</option><?php foreach (AdminDailyStats::ASKS as $k => $l): ?><option value="<?= $k ?>"<?= $r['ask'] === $k ? ' selected' : '' ?>><?= dh($l) ?></option><?php endforeach; ?></select></td>
                    <td><select name="tags[<?= dh($r['id']) ?>][setting]" aria-label="Setting"><option value="">–</option><?php foreach (AdminDailyStats::SETTINGS as $k => $l): ?><option value="<?= $k ?>"<?= $r['setting'] === $k ? ' selected' : '' ?>><?= dh($l) ?></option><?php endforeach; ?></select></td>
                    <td class="hint"><?= dh($r['taggedBy'] === 'claude' ? 'Claude' : (string) $r['taggedBy']) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <div class="form-actions" style="margin-top:10px"><button class="btn btn-primary" type="submit">Save the tags</button></div>
        </form></details>
        <?php endif; ?>
    </div>
</div>
<?php admin_foot();
