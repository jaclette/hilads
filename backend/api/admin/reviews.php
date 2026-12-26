<?php

declare(strict_types=1);

// Admin › Growth › Reviews (owner, 2026-12-26): Rate Hilads. No card of ours: at a happy moment the app opens the
// store's own review window (StoreReview), and every check is recorded in review_events from the 26 Dec update on.
// Settings › Send feedback (app_feedback) is separate from rating. Store ratings typed by hand (store_ratings).

admin_require_login();
require_once __DIR__ . '/_chart.php';

$pdo  = Database::pdo();
$self = '/admin/reviews';
$e    = fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$N    = fn ($v): string => number_format((float) $v);
$pc   = fn ($a, $b): string => $b > 0 ? (round(100 * $a / $b) >= 10 ? (string) round(100 * $a / $b) : number_format(100 * $a / $b, 1)) . '%' : '–';
$ready = StoreReview::tracked();
$hasRatings = (bool) $pdo->query("SELECT to_regclass('public.store_ratings') IS NOT NULL")->fetchColumn();
$STORES = ['app_store' => 'App Store', 'play' => 'Google Play'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        if (!$hasRatings) throw new RuntimeException('Run migrate.php first.');
        $store = (string) ($_POST['store'] ?? '');
        $day   = (string) ($_POST['day'] ?? '');
        if (!isset($STORES[$store])) throw new InvalidArgumentException('Choose a store.');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day > gmdate('Y-m-d')) throw new InvalidArgumentException('Choose a date, today or before.');
        if (($_POST['do'] ?? '') === 'delete') {
            $pdo->prepare("DELETE FROM store_ratings WHERE store = ? AND day = ?")->execute([$store, $day]);
            AdminAuth::log('store_ratings.delete', 'store_ratings', $store . ':' . $day, null, null);
            flash_set('success', 'Entry deleted.');
        } else {
            $ratings = filter_var($_POST['ratings'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $avgRaw  = str_replace(',', '.', trim((string) ($_POST['average'] ?? '')));
            $avg     = $avgRaw === '' ? null : filter_var($avgRaw, FILTER_VALIDATE_FLOAT);
            if ($ratings === false) throw new InvalidArgumentException('The number of ratings is a whole number.');
            if ($avg === false || ($avg !== null && ($avg < 1 || $avg > 5))) throw new InvalidArgumentException('The average is between 1 and 5.');
            $pdo->prepare("INSERT INTO store_ratings (store, day, ratings, average, entered_by) VALUES (?, ?, ?, ?, ?)
                           ON CONFLICT (store, day) DO UPDATE SET ratings = EXCLUDED.ratings, average = EXCLUDED.average, entered_by = EXCLUDED.entered_by, updated_at = now()")
                ->execute([$store, $day, $ratings, $avg, admin_actor()]);
            AdminAuth::log('store_ratings.save', 'store_ratings', $store . ':' . $day, null, ['ratings' => $ratings, 'average' => $avg]);
            flash_set('success', $STORES[$store] . ' on ' . $day . ' saved.');
        }
    } catch (\Throwable $ex) {
        flash_set('error', $ex->getMessage());
    }
    admin_redirect($self . '#ratings');
}

$range = in_array($_GET['range'] ?? '', ['7', '28', '90'], true) ? (int) $_GET['range'] : 28;
$to    = gmdate('Y-m-d');
$from  = gmdate('Y-m-d', strtotime($to . ' 12:00:00 UTC') - ($range - 1) * 86400);
$dates = []; for ($t = strtotime($from . ' 12:00:00 UTC'); gmdate('Y-m-d', $t) <= $to; $t += 86400) $dates[] = gmdate('Y-m-d', $t);
$real  = "(ev.user_id IS NULL OR EXISTS (SELECT 1 FROM users u WHERE u.id = ev.user_id AND " . StoreReview::realVoter() . "))";
$fromTs = $from . ' 00:00:00+00';

$REASONS = [
    'requested' => 'Store window requested', 'not_real' => 'Test or team account', 'new_account' => 'Account under a day old',
    'few_photos' => 'Fewer than 2 photos', 'cooldown' => 'Asked in the last 60 days', 'max_asks' => 'Asked 3 times already',
    'few_likes' => 'Fewer than 3 likes on the photo', 'no_window' => 'Old app version (no store window)',
    'store_unavailable' => 'The store said it can\'t show it', 'blocked_error' => 'Something failed in this session',
    'blocked_removed_photo' => 'A photo was removed in this session', 'blocked_refusal' => 'Camera refused in this session',
    'blocked_report' => 'Reported something in this session', 'push_opened' => 'A push was just opened',
    'screen_busy' => 'A sheet or the camera was open', 'not_called' => 'The app did not call it',
];
$why = fn (?string $o): string => $REASONS[(string) $o] ?? (string) $o;

$error = null;
$feedback = $events = $splits = $never = $ratings = [];
try {
    if ($ready) {
        $feedback = $pdo->query("SELECT f.id, f.text, f.platform, f.app_version, f.country, f.created_at, f.user_id, u.username
                                   FROM app_feedback f LEFT JOIN users u ON u.id = f.user_id ORDER BY f.created_at DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
        // Per day: checks, eligible checks, requests, Settings taps; players.
        $st = $pdo->prepare("SELECT to_char(ev.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') AS d, ev.kind, coalesce(ev.eligible, false) AS el,
                                    ev.outcome, count(*) AS n, count(DISTINCT ev.user_id) AS p
                               FROM review_events ev WHERE ev.created_at >= :f AND coalesce(ev.outcome, '') <> 'not_real' AND $real
                              GROUP BY 1, 2, 3, 4");
        $st->execute(['f' => $fromTs]);
        $events = $st->fetchAll(PDO::FETCH_ASSOC);
        // Totals in players (distinct), and the splits.
        $tot = $pdo->prepare("SELECT count(*) FILTER (WHERE kind = 'check') AS checks, count(DISTINCT user_id) FILTER (WHERE kind = 'check') AS check_p,
                                     count(*) FILTER (WHERE kind = 'check' AND eligible) AS el, count(DISTINCT user_id) FILTER (WHERE kind = 'check' AND eligible) AS el_p,
                                     count(*) FILTER (WHERE outcome = 'requested') AS req, count(DISTINCT user_id) FILTER (WHERE outcome = 'requested') AS req_p,
                                     count(*) FILTER (WHERE kind = 'settings') AS settings, count(DISTINCT user_id) FILTER (WHERE kind = 'settings') AS settings_p
                                FROM review_events ev WHERE ev.created_at >= :f AND coalesce(ev.outcome, '') <> 'not_real' AND $real");
        $tot->execute(['f' => $fromTs]);
        $T = $tot->fetch(PDO::FETCH_ASSOC);
        $fb = $pdo->prepare("SELECT count(*) FROM app_feedback WHERE created_at >= ?");
        $fb->execute([$fromTs]);
        $T['feedback'] = (int) $fb->fetchColumn();
        foreach (['platform' => 'ev.platform', 'version' => "coalesce(ev.app_version, '?')", 'country' => "coalesce(ev.country, '?')", 'moment' => 'ev.moment', 'outcome' => 'ev.outcome'] as $k => $col) {
            $st = $pdo->prepare("SELECT $col AS k, count(*) AS checks, count(*) FILTER (WHERE ev.eligible) AS el, count(*) FILTER (WHERE ev.outcome = 'requested') AS req,
                                        count(DISTINCT ev.user_id) AS players
                                   FROM review_events ev WHERE ev.kind = 'check' AND ev.created_at >= :f AND coalesce(ev.outcome, '') <> 'not_real' AND $real
                                  GROUP BY 1 ORDER BY checks DESC LIMIT 30");
            $st->execute(['f' => $fromTs]);
            $splits[$k] = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        $st = $pdo->prepare("SELECT ev.platform AS k, count(*) AS n, count(DISTINCT ev.user_id) AS players FROM review_events ev
                              WHERE ev.kind = 'settings' AND ev.created_at >= :f AND $real GROUP BY 1 ORDER BY 2 DESC");
        $st->execute(['f' => $fromTs]);
        $splits['settings'] = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    // Accounts that meet the lasting rules (a day old, 2 photos, a real account) and were not asked in the range, with why.
    $st = $pdo->prepare("
        WITH base AS (
            SELECT u.id, u.username FROM users u
             WHERE " . StoreReview::realVoter() . " AND to_timestamp(u.created_at) < now() - interval '1 day'
               AND (SELECT count(*) FROM daily_proofs p WHERE p.user_id = u.id AND NOT coalesce(p.is_seed, false)
                     AND p.moderation_status NOT IN ('removed', 'rejected')) >= :photos)
        SELECT b.id, b.username,
               (SELECT count(*) FROM review_requests r WHERE r.user_id = b.id) AS asks,
               (SELECT max(r.created_at) FROM review_requests r WHERE r.user_id = b.id)::date::text AS last_ask
               " . ($ready ? ", (SELECT ev.outcome || '|' || coalesce(ev.app_version, '') || '|' || ev.platform FROM review_events ev WHERE ev.user_id = b.id AND ev.kind = 'check' ORDER BY ev.created_at DESC LIMIT 1) AS last_check" : ", NULL AS last_check") . "
          FROM base b
         WHERE NOT EXISTS (SELECT 1 FROM review_requests r WHERE r.user_id = b.id AND r.created_at >= :f)
         LIMIT 2000");
    $st->execute(['photos' => StoreReview::MIN_PHOTOS, 'f' => $fromTs]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        [$o, $v, $plat] = array_pad(explode('|', (string) $r['last_check']), 3, '');
        if ((int) $r['asks'] >= StoreReview::MAX_ASKS) $reason = 'Asked 3 times already';
        elseif ($r['last_ask'] !== null && $r['last_ask'] > gmdate('Y-m-d', time() - StoreReview::GAP_DAYS * 86400)) $reason = 'Cooldown (asked ' . $r['last_ask'] . ')';
        elseif ($o !== '') $reason = $why($o);
        else $reason = $ready ? 'No happy moment reached since the update' : 'Not tracked before the update';
        $never[] = $r + ['reason' => $reason, 'version' => $v, 'platform' => $plat];
    }
    if ($hasRatings) $ratings = $pdo->query("SELECT store, day::text AS day, ratings, average, entered_by FROM store_ratings ORDER BY day DESC, store")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $ex) {
    error_log('[admin/reviews] ' . $ex->getMessage());
    $error = 'Could not load: ' . $ex->getMessage();
}

admin_head('Reviews');
admin_nav($self);
$splitTable = function (string $title, array $rows, callable $label) use ($e, $N, $pc): string {
    $h = '<div class="card"><h3 style="margin:0 0 6px">' . $e($title) . '</h3><div class="table-wrapper"><table class="data"><thead><tr><th></th><th class="num">Moments</th><th class="num">Players</th><th class="num">Eligible</th><th class="num">Requests</th><th class="num">Requests ÷ eligible</th></tr></thead><tbody>';
    foreach ($rows as $r) $h .= '<tr><td>' . $e($label($r['k'])) . '</td><td class="num">' . $N($r['checks']) . '</td><td class="num">' . $N($r['players']) . '</td><td class="num">' . $N($r['el']) . '</td><td class="num">' . $N($r['req']) . '</td><td class="num">' . $pc($r['req'], $r['el']) . '</td></tr>';
    if (!$rows) $h .= '<tr><td colspan="6" class="hint">Nothing yet.</td></tr>';
    return $h . '</tbody></table></div></div>';
};
$MOMENTS = ['likes_card' => 'Likes card (3+ likes)', 'won_day' => 'Won the day', 'friend_streak' => 'Friend streak'];
?>
<div class="admin-main">
    <div class="page-head"><h1>Reviews</h1>
        <p class="hint" style="margin:4px 0 0">Rate Hilads: the store's review window, the Settings row and the feedback players send.</p></div>
    <?= flash_html() ?>
    <?php if ($error): ?><div class="flash flash-error"><?= $e($error) ?></div><?php endif; ?>
    <?php if (!$ready): ?><div class="callout" style="margin-bottom:16px">Run <b>migrate.php</b>: the tracking tables (review_events, app_feedback, store_ratings) don't exist yet.</div><?php endif; ?>

    <div class="card" style="margin-bottom:16px" id="feedback">
        <h3 style="margin:0 0 6px">Feedback (<?= count($feedback) ?><?= count($feedback) >= 300 ? '+' : '' ?>)</h3>
        <p class="hint" style="margin:0 0 8px">Settings › Send feedback, newest first. Always in Settings, separate from rating: it is never shown just before or after the store window, and sending feedback never decides who is asked to rate.</p>
        <div class="table-wrapper"><table class="data"><tbody>
        <?php foreach ($feedback as $f): ?>
            <tr><td style="white-space:nowrap;vertical-align:top"><?= $f['user_id'] ? '<a href="/admin/users/' . rawurlencode((string) $f['user_id']) . '/edit">@' . $e($f['username'] ?? '?') . '</a>' : '<span class="hint">a guest</span>' ?>
                    <br><span class="hint"><?= $e(gmdate('j M H:i', strtotime((string) $f['created_at']))) ?> UTC</span>
                    <br><span class="hint"><?= $e(trim(($f['platform'] === 'ios' ? 'iPhone' : ($f['platform'] === 'android' ? 'Android' : $f['platform'])) . ' ' . ($f['app_version'] ?? '') . ' · ' . ($f['country'] ?? '?'))) ?></span></td>
                <td style="white-space:pre-wrap;min-width:220px"><?= $e($f['text']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$feedback): ?><tr><td class="hint">No feedback yet.</td></tr><?php endif; ?>
        </tbody></table></div>
    </div>

    <div class="card" style="margin-bottom:16px">
        <h3 style="margin:0 0 6px">The rules in force</h3>
        <ul style="margin:0;padding-left:18px;line-height:1.6">
            <li><b>No card, no question first.</b> At a happy moment the app opens the store's own review window directly: after a likes card with 3 likes or more on the photo, after closing a "won the day" celebration, after a friend streak. Never over a sheet, the camera, the sign-up or a push just opened, and not after something went wrong in the session (an error, a removed photo, a refused camera, a report).</li>
            <li><b>Who is eligible:</b> a real account (not a test, team, banned or deleted one), signed up at least a day ago (and not today, UTC), with <?= StoreReview::MIN_PHOTOS ?> Daily photos or more not removed.</li>
            <li><b>How often:</b> at most once per app session, at most <?= StoreReview::MAX_ASKS ?> times in all, and never twice within <?= StoreReview::GAP_DAYS ?> days (the cooldown). The stores add their own limits (iPhone: 3 windows a year at most).</li>
            <li><b>The window exists from version 2.3.0 only</b> (store builds with the native module). Older versions skip it and say so ("old app version").</li>
            <li><b>Settings › Rate Hilads</b> opens the store page (the App Store's write-a-review page, the Play listing), never the in-app window, so it always works, also for a player whose quota is used up.</li>
            <li><b>A review is never rewarded</b>: no points, no badge, nothing.</li>
            <li><b>What we can't know:</b> the app only knows it called the store's window. Neither store says whether the window actually appeared, nor whether the player rated or what they gave. A "request" below is that call, nothing more. The real ratings are the ones you type at the bottom.</li>
        </ul>
    </div>

    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
        <?php foreach ([7, 28, 90] as $r): ?><a class="btn btn-sm<?= $range === $r ? ' btn-primary' : '' ?>" href="<?= $e($self . '?range=' . $r) ?>">Last <?= $r ?> days</a><?php endforeach; ?>
        <span class="hint" style="align-self:center"><?= $e($from . ' to ' . $to) ?> (UTC days). Tracked from the 26 Dec update on; test and team accounts left out.</span>
    </div>

<?php if ($ready && isset($T)): ?>
    <div class="grid kpis kpis-4" style="margin-bottom:16px">
        <div class="card kpi"><div class="label">Happy moments</div><div class="value num"><?= $N($T['checks']) ?></div><div class="tile-note"><?= $N($T['check_p']) ?> players reached one</div></div>
        <div class="card kpi"><div class="label">Eligible players</div><div class="value num"><?= $N($T['el_p']) ?></div><div class="tile-note">the rules held at <?= $N($T['el']) ?> moments</div></div>
        <div class="card kpi"><div class="label">Store requests</div><div class="value num"><?= $N($T['req']) ?></div><div class="tile-note"><?= $N($T['req_p']) ?> players · <?= $pc($T['req'], $T['el']) ?> of eligible moments. Not a rating: see the rules.</div></div>
        <div class="card kpi"><div class="label">Settings taps · feedback</div><div class="value num"><?= $N($T['settings']) ?> · <?= $N($T['feedback']) ?></div><div class="tile-note">Rate Hilads in Settings (<?= $N($T['settings_p']) ?> players) · feedback messages</div></div>
    </div>
    <p class="hint" style="margin:-8px 0 16px">No card of ours, so there is nothing "shown", positive, negative or closed to count: the first thing a player sees is the store's window.</p>

    <div class="card" style="margin-bottom:16px">
        <h3 style="margin:0 0 8px">Happy moment → eligible → store request</h3>
        <?php $steps = [['Happy moments', (int) $T['checks']], ['Eligible', (int) $T['el']], ['Store request', (int) $T['req']]]; $top = max(1, $steps[0][1]);
        foreach ($steps as $i => [$l, $v]): ?>
            <div style="display:flex;align-items:center;gap:8px;margin:4px 0"><span style="width:120px"><?= $e($l) ?></span>
                <span style="flex:1;background:var(--line);border-radius:4px;height:14px;position:relative"><i style="position:absolute;inset:0 auto 0 0;width:<?= round(100 * $v / $top, 1) ?>%;background:var(--brand);border-radius:4px"></i></span>
                <span class="num" style="width:120px;text-align:right"><?= $N($v) ?><?= $i ? ' · ' . $pc($v, $steps[$i - 1][1]) : '' ?></span></div>
        <?php endforeach; ?>
        <p class="hint" style="margin:6px 0 0">Each step as a share of the one before. Moments, not players: one player can reach several.</p>
    </div>

    <?php $s = fn (callable $f) => array_combine($dates, array_map(fn ($d) => array_sum(array_map(fn ($r) => $f($r) ? (int) $r['n'] : 0, array_filter($events, fn ($r) => $r['d'] === $d))), $dates)); ?>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr));gap:12px;margin-bottom:16px">
        <?= admin_chart('Per day', $dates, [
            'Happy moments' => $s(fn ($r) => $r['kind'] === 'check'),
            'Eligible' => $s(fn ($r) => $r['kind'] === 'check' && DailyProofRepository::bool($r['el'])),
            'Store requests' => $s(fn ($r) => $r['outcome'] === 'requested'),
            'Settings taps' => $s(fn ($r) => $r['kind'] === 'settings'),
        ], ['height' => 190, 'bars' => ['Store requests'], 'marks' => admin_chart_marks($from)]) ?>
    </div>

    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(460px,100%),1fr));gap:16px;margin-bottom:16px">
        <?= $splitTable('By moment', $splits['moment'], fn ($k) => $MOMENTS[$k] ?? $k) ?>
        <?= $splitTable('By platform', $splits['platform'], fn ($k) => ['ios' => 'iPhone', 'android' => 'Android'][$k] ?? $k) ?>
        <?= $splitTable('By app version', $splits['version'], fn ($k) => $k) ?>
        <?= $splitTable('By country', $splits['country'], fn ($k) => $k) ?>
        <div class="card"><h3 style="margin:0 0 6px">Why a moment ended as it did</h3><div class="table-wrapper"><table class="data"><thead><tr><th></th><th class="num">Moments</th><th class="num">Players</th></tr></thead><tbody>
            <?php foreach ($splits['outcome'] as $r): ?><tr><td><?= $e($why($r['k'])) ?></td><td class="num"><?= $N($r['checks']) ?></td><td class="num"><?= $N($r['players']) ?></td></tr><?php endforeach; ?>
            <?php if (!$splits['outcome']): ?><tr><td colspan="3" class="hint">Nothing yet.</td></tr><?php endif; ?>
        </tbody></table></div></div>
        <div class="card"><h3 style="margin:0 0 6px">Settings › Rate Hilads by platform</h3><div class="table-wrapper"><table class="data"><thead><tr><th></th><th class="num">Taps</th><th class="num">Players</th></tr></thead><tbody>
            <?php foreach ($splits['settings'] as $r): ?><tr><td><?= $e(['ios' => 'iPhone', 'android' => 'Android'][$r['k']] ?? $r['k']) ?></td><td class="num"><?= $N($r['n']) ?></td><td class="num"><?= $N($r['players']) ?></td></tr><?php endforeach; ?>
            <?php if (!$splits['settings']): ?><tr><td colspan="3" class="hint">No tap yet.</td></tr><?php endif; ?>
        </tbody></table></div></div>
    </div>
<?php endif; ?>

    <div class="card" style="margin-bottom:16px">
        <h3 style="margin:0 0 6px">Players meeting the rules, not asked in this range (<?= count($never) ?><?= count($never) >= 2000 ? '+' : '' ?>)</h3>
        <p class="hint" style="margin:0 0 8px">Real accounts a day old or more with <?= StoreReview::MIN_PHOTOS ?> photos or more and no store request since <?= $e($from) ?>. The reason is their last happy moment's outcome, or the cooldown or the quota.</p>
        <?php $byReason = array_count_values(array_map(fn ($r) => preg_replace('/ \(asked .*\)$/', '', $r['reason']), $never)); arsort($byReason); ?>
        <p style="margin:0 0 8px"><?php foreach ($byReason as $k => $v): ?><span class="badge b-mute" style="margin:0 4px 4px 0"><?= $e($k) ?>: <?= $N($v) ?></span><?php endforeach; ?></p>
        <details><summary class="btn btn-sm" style="display:inline-flex">Show the players</summary>
            <div class="table-wrapper" style="margin-top:8px"><table class="data"><thead><tr><th>Player</th><th>Reason</th><th>Last version seen</th><th class="num">Asked</th></tr></thead><tbody>
            <?php foreach (array_slice($never, 0, 500) as $r): ?><tr><td><a href="/admin/users/<?= rawurlencode((string) $r['id']) ?>/edit">@<?= $e($r['username'] ?? '?') ?></a></td><td><?= $e($r['reason']) ?></td>
                <td class="hint"><?= $e(trim(($r['platform'] === 'ios' ? 'iPhone ' : ($r['platform'] === 'android' ? 'Android ' : '')) . $r['version'])) ?: '–' ?></td><td class="num"><?= (int) $r['asks'] ?></td></tr><?php endforeach; ?>
            </tbody></table></div><?php if (count($never) > 500): ?><p class="hint">First 500 shown.</p><?php endif; ?></details>
    </div>

    <div class="card" style="margin-bottom:16px" id="ratings">
        <h3 style="margin:0 0 6px">Real ratings, typed from the stores</h3>
        <p class="hint" style="margin:0 0 8px">Copy the number of ratings and the average from App Store Connect (Ratings and Reviews) and Play Console (Ratings), for a date. Same store and date again replaces the entry. Shown against the store requests over time.</p>
        <?php if ($hasRatings): ?>
        <form method="POST" action="<?= $e($self) ?>" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin-bottom:12px"><?= csrf_input() ?>
            <label>Store<br><select name="store" required><?php foreach ($STORES as $k => $l): ?><option value="<?= $k ?>"><?= $e($l) ?></option><?php endforeach; ?></select></label>
            <label>Date<br><input type="date" name="day" value="<?= $e(gmdate('Y-m-d')) ?>" max="<?= $e(gmdate('Y-m-d')) ?>" required></label>
            <label>Ratings<br><input type="number" name="ratings" min="0" step="1" inputmode="numeric" required style="width:110px"></label>
            <label>Average<br><input type="text" name="average" inputmode="decimal" placeholder="4.6" style="width:80px"></label>
            <button class="btn btn-primary" type="submit">Save</button>
        </form>
        <?php
        // Requests so far per platform (cumulative) against the typed ratings (carried forward from each entry).
        $reqCum = ['ios' => [], 'android' => []];
        try {
            $st = $pdo->prepare("SELECT platform, created_at::date::text AS d, count(*) AS n FROM review_requests GROUP BY 1, 2");
            $st->execute();
            $perDay = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $perDay[$r['platform']][$r['d']] = (int) $r['n'];
            foreach (['ios', 'android'] as $pl) {
                $sum = array_sum(array_filter($perDay[$pl] ?? [], fn ($k) => $k < $from, ARRAY_FILTER_USE_KEY));
                foreach ($dates as $d) { $sum += $perDay[$pl][$d] ?? 0; $reqCum[$pl][$d] = $sum; }
            }
        } catch (\Throwable) {}
        $carry = function (string $store, string $field) use ($ratings, $dates) {
            $byDay = []; foreach ($ratings as $r) if ($r['store'] === $store) $byDay[$r['day']] = $r[$field] === null ? null : (float) $r[$field];
            ksort($byDay); $out = []; $last = null;
            foreach ($byDay as $d => $v) if ($d < $dates[0]) $last = $v;
            foreach ($dates as $d) { if (array_key_exists($d, $byDay)) $last = $byDay[$d]; $out[$d] = $last; }
            return $out;
        }; ?>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr));gap:12px;margin-bottom:12px">
            <?= admin_chart('iPhone: App Store ratings and requests', $dates, ['App Store ratings' => $carry('app_store', 'ratings'), 'Store requests (total)' => $reqCum['ios']], ['height' => 170, 'dashed' => ['Store requests (total)'], 'note' => 'Ratings: the last number you typed, carried until the next one.']) ?>
            <?= admin_chart('Android: Google Play ratings and requests', $dates, ['Google Play ratings' => $carry('play', 'ratings'), 'Store requests (total)' => $reqCum['android']], ['height' => 170, 'dashed' => ['Store requests (total)'], 'note' => 'Ratings: the last number you typed, carried until the next one.']) ?>
        </div>
        <div class="table-wrapper"><table class="data"><thead><tr><th>Date</th><th>Store</th><th class="num">Ratings</th><th class="num">Average</th><th>By</th><th></th></tr></thead><tbody>
        <?php foreach ($ratings as $r): ?><tr><td class="td-mono"><?= $e($r['day']) ?></td><td><?= $e($STORES[$r['store']]) ?></td><td class="num"><?= $N($r['ratings']) ?></td><td class="num"><?= $r['average'] === null ? '–' : $e(number_format((float) $r['average'], 2)) ?></td><td class="hint"><?= $e($r['entered_by']) ?></td>
            <td><form method="POST" action="<?= $e($self) ?>"><?= csrf_input() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="store" value="<?= $e($r['store']) ?>"><input type="hidden" name="day" value="<?= $e($r['day']) ?>"><button class="btn btn-sm" type="submit">Delete</button></form></td></tr><?php endforeach; ?>
        <?php if (!$ratings): ?><tr><td colspan="6" class="hint">Nothing typed yet.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php else: ?><p class="hint">Run migrate.php first.</p><?php endif; ?>
    </div>
</div>
<?php admin_foot();
