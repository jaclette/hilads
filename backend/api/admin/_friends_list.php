<?php
// Community › Friends › the list (owner, 2026-12-26), the page's first view: New friendships · Pending requests ·
// Declined or cancelled, newest first, "new" since my last visit. Expects from friends.php: $fs, $rq, $from, $to,
// $today, $tab, $withJac, $fCc, $fNew, $fS, $limit, $url, $seenTs, $flag, $n.
declare(strict_types=1);

$isNewAcct = fn (array $p, int $at): bool => !empty($p['since']) && (int) $p['since'] >= $at - AdminFriends::NEW_DAYS * 86400;
$match = function (array $a, array $b, int $at) use ($fCc, $fNew, $fS, $isNewAcct): bool {
    if ($fCc !== '' && $a['country'] !== $fCc && $b['country'] !== $fCc) return false;
    if ($fNew && !$isNewAcct($a, $at) && !$isNewAcct($b, $at)) return false;
    if ($fS !== '' && stripos((string) $a['username'], $fS) === false && stripos((string) $b['username'], $fS) === false) return false;
    return true;
};
$keepKind = fn (string $k): bool => $k === 'real' || ($withJac && $k === 'jaclette');
$made = array_values(array_filter($fs, fn ($f) => $keepKind($f['kind']) && $match($f['a'], $f['b'], $f['ts'])));
$sent = array_values(array_filter($rq, fn ($r) => $r['sent_in'] && $keepKind($r['kind']) && $match($r['a'], $r['b'], $r['ts'])));
$pending  = array_values(array_filter($sent, fn ($r) => $r['status'] === 'pending'));
$declined = array_values(array_filter($sent, fn ($r) => in_array($r['status'], ['declined', 'cancelled'], true)));
$list = ['made' => $made, 'pending' => $pending, 'declined' => $declined][$tab];

// Today: who posted, and the streaks (one read each).
$postedToday = [];
$streakNow = [];
try {
    $st = Database::pdo()->prepare("SELECT p.user_id FROM daily_proofs p JOIN daily_challenges dc ON dc.id = p.challenge_id WHERE dc.challenge_date = ?::date");
    $st->execute([DailyClock::currentDate()]);
    $postedToday = array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
    if ($tab === 'made') foreach (FriendStreaks::allPairs(DailyClock::currentDate()) as $uid => $p) $streakNow[(string) $uid] = $p['streaks'];
} catch (\Throwable $e) {
    error_log('[admin/friends] list today: ' . $e->getMessage());
}
$countries = [];
foreach (array_merge($fs, $rq) as $x) foreach (['a', 'b'] as $k) if (!empty($x[$k]['country'])) $countries[$x[$k]['country']] = true;
ksort($countries);

$dur = function (int $s): string {
    if ($s < 3600) return max(1, (int) round($s / 60)) . ' min';
    if ($s < 86400) return round($s / 3600, 1) . ' h';
    return round($s / 86400, 1) . ' days';
};
$player = function (array $p, int $at) use ($flag, $isNewAcct, $postedToday): string {
    $img = !empty($p['photo'])
        ? '<img src="' . ui_e(R2Uploader::thumbProxy((string) $p['photo']) ?? (string) $p['photo']) . '" alt="" loading="lazy" style="width:28px;height:28px;border-radius:50%;object-fit:cover;flex:none">'
        : '<span style="width:28px;height:28px;border-radius:50%;background:var(--surface-2);flex:none;display:inline-block"></span>';
    return '<div style="display:flex;gap:8px;align-items:center">' . $img . '<div><a href="/admin/users/' . rawurlencode((string) $p['id']) . '/edit" style="color:var(--text)"><b>@' . ui_e((string) $p['username']) . '</b></a>'
        . ($isNewAcct($p, $at) ? ' <span class="badge b-warn" title="Account under 7 days at the time">new account</span>' : '')
        . '<div class="hint" style="margin:0">' . ui_e($flag($p['country']) . ($p['city'] ? CityNames::short((string) $p['city']) : 'no city'))
        . (isset($postedToday[(string) $p['id']]) ? ' · <span title="Posted today\'s challenge">posted today ✓</span>' : ' · not posted today') . '</div></div></div>';
};
?>
<div class="card">
    <form class="toolbar" method="GET" action="/admin/friends" style="flex-wrap:wrap">
        <?php if ($tab !== 'made'): ?><input type="hidden" name="tab" value="<?= ui_e($tab) ?>"><?php endif; ?>
        <span class="hint" style="margin:0">From</span>
        <input class="input" type="date" name="from" value="<?= ui_e($from) ?>" max="<?= $today ?>" data-autosubmit>
        <span class="hint" style="margin:0">to</span>
        <input class="input" type="date" name="to" value="<?= ui_e($to) ?>" max="<?= $today ?>" data-autosubmit>
        <a class="btn btn-sm" href="<?= ui_e($url(['from' => $today, 'to' => $today, 'limit' => null])) ?>">Today</a>
        <a class="btn btn-sm" href="<?= ui_e($url(['from' => gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - 29 * 86400), 'to' => $today, 'limit' => null])) ?>">30 days</a>
        <select class="input" name="cc" data-autosubmit><option value="">Every country</option>
            <?php foreach (array_keys($countries) as $cc): ?><option value="<?= ui_e($cc) ?>"<?= $cc === $fCc ? ' selected' : '' ?>><?= ui_e($flag($cc) . (CountryNames::EN[$cc] ?? $cc)) ?></option><?php endforeach; ?></select>
        <label class="hint" style="margin:0;display:flex;gap:5px;align-items:center"><input type="checkbox" name="new" value="1"<?= $fNew ? ' checked' : '' ?> data-autosubmit> New accounts only</label>
        <label class="hint" style="margin:0;display:flex;gap:5px;align-items:center"><input type="checkbox" name="jac" value="1"<?= $withJac ? ' checked' : '' ?> data-autosubmit> With @jaclette</label>
        <input class="input" type="search" name="s" value="<?= ui_e($fS) ?>" placeholder="Player" style="width:150px">
        <button class="btn btn-sm" type="submit">Filter</button>
    </form>
    <div style="margin:0 0 8px"><?= ui_tabs([
        ['New friendships', $url(['tab' => null, 'limit' => null]), count($made), $tab === 'made'],
        ['Pending requests', $url(['tab' => 'pending', 'limit' => null]), count($pending), $tab === 'pending'],
        ['Declined or cancelled', $url(['tab' => 'declined', 'limit' => null]), count($declined), $tab === 'declined'],
    ], 'What to show') ?></div>
    <p class="hint" style="margin:0 0 10px"><?= ui_e($from === $to ? $from : "{$from} → {$to}") ?> (Saigon days) · newest first · real players only<?= $withJac ? ', @jaclette included' : ', without @jaclette' ?> · <?= $tab === 'made' ? 'a friendship: an accepted request, a mutual add or an invite' : 'requests sent in the range, as they stand now' ?></p>

    <?php if ($list === []): ?><?= ui_empty('Nothing here', 'Nothing in this range with these filters.') ?>
    <?php elseif ($tab === 'made'): ?>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th style="width:110px">When</th><th>Player</th><th>Player</th><th>Who asked · from</th><th title="From the request to its acceptance">Request → friends</th><th title="Days in a row both posted, today">Streak together</th></tr></thead><tbody>
        <?php foreach (array_slice($list, 0, $limit) as $f):
            $isNew = $seenTs > 0 && $f['ts'] > $seenTs;
            $asker = $f['asker'] === $f['a']['id'] ? $f['a'] : ($f['asker'] === $f['b']['id'] ? $f['b'] : null);
            $streak = (int) ($streakNow[(string) $f['a']['id']][(string) $f['b']['id']] ?? 0); ?>
            <tr<?= $isNew ? ' class="row-on"' : '' ?>>
                <td title="<?= ui_e(ui_when($f['ts'])) ?>" style="white-space:nowrap"><?= ui_e($f['day']) ?><br><span class="hint"><?= ui_e(ui_ago($f['ts'])) ?></span><?= $isNew ? ' <span class="badge b-info">new</span>' : '' ?></td>
                <td><?= $player($f['a'], $f['ts']) ?></td><td><?= $player($f['b'], $f['ts']) ?></td>
                <td><?= $asker ? '@' . ui_e((string) $asker['username']) . ' asked' : ($f['source'] === 'invite' ? 'Invite link' : 'No request') ?>
                    <div class="hint" style="margin:0"><?= ui_e(AdminFriends::sourceLabel($f['source'])) ?></div></td>
                <td class="num"><?= $f['askedTs'] !== null ? ui_e($dur(max(0, $f['ts'] - $f['askedTs']))) : '–' ?></td>
                <td class="num"><?= $streak > 0 ? '🔥 ' . $streak . ($streak === 1 ? ' day' : ' days') : '–' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php else: ?>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th style="width:110px">Sent</th><th>From</th><th>To</th><th>From the screen</th><?= $tab === 'pending' ? '<th>Waiting</th><th title="The receiver opened the app after the request">Opened the app since</th><th>Push</th>' : '<th>Now</th>' ?></tr></thead><tbody>
        <?php foreach (array_slice($list, 0, $limit) as $r): $isNew = $seenTs > 0 && $r['ts'] > $seenTs; ?>
            <tr<?= $isNew ? ' class="row-on"' : '' ?>>
                <td title="<?= ui_e(ui_when($r['ts'])) ?>" style="white-space:nowrap"><?= ui_e($r['sent_day']) ?><br><span class="hint"><?= ui_e(ui_ago($r['ts'])) ?></span><?= $isNew ? ' <span class="badge b-info">new</span>' : '' ?></td>
                <td><?= $player($r['a'], $r['ts']) ?></td><td><?= $player($r['b'], $r['ts']) ?></td>
                <td><?= ui_e(AdminFriends::sourceLabel($r['source'])) ?></td>
                <?php if ($tab === 'pending'): ?>
                <td class="num"><?= ui_e($dur(max(0, time() - $r['ts']))) ?></td>
                <td><?= $r['r_seen_ts'] !== null && (int) $r['r_seen_ts'] > $r['ts'] ? 'Yes · ' . ui_e(ui_ago((int) $r['r_seen_ts'])) : 'No' ?></td>
                <td><?= !$r['r_notified'] ? 'Not notified' : ($r['r_token'] ? 'Sent to their phone' : 'In the app only (no phone for pushes)') ?></td>
                <?php else: ?>
                <td><?= ui_e(['declined' => 'Declined', 'cancelled' => 'Cancelled by the sender'][$r['status']] ?? $r['status']) ?> · <span class="hint"><?= ui_e(ui_ago((int) $r['updated_ts'])) ?></span></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
    <?php if (count($list) > $limit): ?>
        <p style="margin:12px 0 0"><a class="btn" href="<?= ui_e($url(['limit' => $limit + 50])) ?>">Load more</a> <span class="hint"><?= $n($limit) ?> of <?= $n(count($list)) ?> shown</span></p>
    <?php endif; ?>
    <?php if ($tab === 'pending'): ?><p class="hint" style="margin:10px 0 0">Push: "Sent to their phone" means the request's notification was made and they have a phone registered for pushes (the push itself isn't logged one by one); a muted category still shows here as sent.</p><?php endif; ?>
</div>
