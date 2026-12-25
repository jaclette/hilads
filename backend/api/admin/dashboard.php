<?php

declare(strict_types=1);

// Today › Dashboard: how today is going (photos, players, cities, sign-ups, arrivals, messages, who comes back),
// what needs a person (photos to check, reports, proposals, new cities), today's challenge and
// the week ahead (gaps in red), the season's top 5, photos over 14 days, recent errors.
// Every tile links to the page where it is handled. Numbers: AdminDashboard (cached briefly).

admin_require_login();
require_once __DIR__ . '/daily_common.php';

// The guest welcome's switch (owner, 2026-12-24): on by default; off = no app shows the screen (GET /guest-welcome says so).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'guest_welcome_switch') {
    csrf_verify();
    GuestWelcome::setEnabled(($_POST['on'] ?? '') === '1', admin_actor());
    header('Location: /admin/dashboard#guest-welcome', true, 303);
    exit;
}

$e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
$n = fn ($v) => number_format((int) $v);

$k       = AdminDashboard::kpis();
// Retention from our own database (2026-12-21): PostHog's "people first seen" were anonymous web visitors, not accounts.
$back    = AdminDashboard::cameBack();
$att     = AdminDashboard::attention();
$today   = AdminDashboard::today();
$week    = AdminDashboard::week(7);
$top     = AdminDashboard::seasonTop(5);
$bars    = AdminDashboard::photosByDay(14);
$errors  = AdminDashboard::errors(5);
$arr     = AdminDashboard::arrivals();
$conv    = AdminDashboard::conversations();
$frd     = AdminFriends::dashboard();
// Sign-ups (2026-12-23): one source with Admin › Users (AdminSignups), for the tile and the block next to Arrivals.
$sgn     = AdminSignups::dashboard();
// New players who post on day one (2026-12-25): AdminFirstSession, one source with Growth › First session and the daily report.
try { $fs = AdminFirstSession::tile(); } catch (\Throwable $ex) { $fs = ['error' => 'First session: ' . $ex->getMessage()]; }
// Players who commented today (2026-12-25): AdminComments, one source with Moderation › Comments › Stats and the daily report.
try { $ct = AdminComments::tile(); } catch (\Throwable $ex) { $ct = ['error' => 'Comments: ' . $ex->getMessage()]; }
// Waves returned today (2026-12-25): AdminWaves, one source with Community › Waves and the daily report.
try { $wt = AdminWaves::tile(); } catch (\Throwable $ex) { $wt = ['error' => 'Waves: ' . $ex->getMessage()]; }
require_once __DIR__ . '/_signups.php';

/** "+3 vs yesterday" in green / red / grey. */
$delta = function (int $now, int $before, string $what = 'yesterday') use ($n): string {
    $d = $now - $before;
    $cls = $d > 0 ? 'up' : ($d < 0 ? 'down' : '');
    return '<div class="delta ' . $cls . '">' . ($d === 0 ? 'same as ' . $what : ($d > 0 ? '+' : '−') . $n(abs($d)) . ' vs ' . $what) . '</div>';
};
/** A 7-day line (today last), for the Arrivals and Conversations cards: the shared ui_spark (admin/ui.php). */
$spark = fn (array $values, string $label): string => ui_spark($values, $label);
$pct = fn (int $part, int $whole): string => $whole > 0 ? round(100 * $part / $whole) . ' %' : '–';
$flag = static function (?string $cc): string {
    if (!$cc || !preg_match('/^[A-Za-z]{2}$/', $cc)) return '';
    $cc = strtoupper($cc);
    return mb_chr(127397 + ord($cc[0])) . mb_chr(127397 + ord($cc[1])) . ' ';
};
$ago = function (?string $ts): string {
    if (!$ts) return '';
    $s = time() - strtotime($ts);
    return $s < 3600 ? max(1, intdiv($s, 60)) . ' min' : ($s < 86400 ? intdiv($s, 3600) . ' h' : intdiv($s, 86400) . ' d');
};
$hour = (int) date('G');
$hello = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$name = explode(' ', (string) AdminAuth::name())[0];

admin_head('Dashboard');
admin_nav('/admin');
?>
<div class="admin-main">
    <div class="page-head">
        <div>
            <h1 class="page-title"><?= $e($hello . ($name !== '' ? ", {$name}" : '')) ?></h1>
            <p class="sub"><?= $e(date('l j F')) ?> · today's challenge runs <?= $e(daily_window_label($today['date'] ?? DailyClock::currentDate())) ?> (Saigon)</p>
        </div>
        <div class="head-actions">
            <?php if (!empty($today['id'])): ?><a class="btn" href="/admin/daily/today">Today's photos</a><?php endif; ?>
            <a class="btn btn-primary" href="/admin/daily">Daily calendar</a>
        </div>
    </div>
    <?= flash_html() ?>

    <!-- Today vs yesterday -->
    <div class="grid kpis" style="margin-bottom:16px">
        <?php if (isset($fs['error'])): ?><div class="card kpi"><div class="label">New players who post on day one</div><div class="tile-note"><?= $e($fs['error']) ?></div></div>
        <?php else: $fpc = fn (?float $r): string => $r === null ? '–' : round($r * 100) . '%'; $fw = $fs['window']; $fcol = $fw['state'] === 'red' ? 'color:var(--bad)' : ($fw['state'] === 'grey' ? 'color:var(--muted)' : ''); ?>
        <a class="card kpi" href="/admin/first-session" title="Real accounts (as Admin › Users) that posted a photo within 24 hours of signing up. 7 days: accounts at least 24 h old. Saigon days (UTC+7). Red: the latest 20 accounts at least 3 h old posted within 3 hours at under half the rate of the other accounts of the 7 days (10 accounts or more on each side).">
            <div class="label">New players who post on day one</div><div class="value num"><?= $fpc($fs['week']['rate']) ?></div>
            <div class="tile-note">7 days · today so far <?= $fpc($fs['today']['rate']) ?> (<?= $n($fs['today']['posted']) ?>/<?= $n($fs['today']['n']) ?>) · yesterday <?= $fpc($fs['yesterday']['rate']) ?></div>
            <div class="tile-note">Averages: 3 days <?= $fpc($fs['avg3'] ?? null) ?> · 7 days <?= $fpc($fs['avg7'] ?? null) ?></div>
            <div class="tile-note" style="<?= $fcol ?>">Posted within 3 hours, latest <?= AdminFirstSession::WINDOW ?> accounts: <?= $fw['state'] === 'grey' ? 'too few to judge (' . $n($fw['n']) . ' accounts 3 h old)' : $fpc($fw['rate']) . ' (' . $n($fw['posted']) . '/' . $n($fw['n']) . ') vs ' . $fpc($fw['ref']) . ' for the rest of 7 days' ?></div></a>
        <?php endif; ?>
        <?php if (isset($ct['error'])): ?><div class="card kpi"><div class="label">Players who commented today</div><div class="tile-note"><?= $e($ct['error']) ?></div></div>
        <?php else: $ca = $ct['all']; $cb = $ct['noTeam']; ?>
        <a class="card kpi" href="/admin/comments?view=daily" title="Distinct real players who wrote at least one comment on a photo today (Saigon day), deleted comments out. 7-day average: the 7 days before today. Without the team: without @jaclette and the internal and tester accounts.">
            <div class="label">Players who commented today</div><div class="value num"><?= $n($ca['today']) ?></div>
            <?= $delta($ca['today'], $ca['yesterday']) ?>
            <div class="tile-note">7-day average <?= number_format($ca['avg7'], 1) ?><?= $ca['vsAvg'] !== null ? ' (' . ($ca['vsAvg'] >= 0 ? '+' : '−') . round(abs($ca['vsAvg']) * 100) . '%)' : '' ?></div>
            <div class="tile-note"><?= $n($ca['comments']) ?> comment<?= $ca['comments'] === 1 ? '' : 's' ?> today · <?= $ca['photos'] ? round(100 * $ca['commented'] / $ca['photos']) . '%' : '–' ?> of today's photos got one (<?= $n($ca['commented']) ?>/<?= $n($ca['photos']) ?>)</div>
            <div class="tile-note">Without the team: <b><?= $n($cb['today']) ?></b> · yesterday <?= $n($cb['yesterday']) ?> · 7-day average <?= number_format($cb['avg7'], 1) ?></div></a>
        <?php endif; ?>
        <?php if (isset($wt['error'])): ?><div class="card kpi"><div class="label">Waves returned today</div><div class="tile-note"><?= $e($wt['error']) ?></div></div>
        <?php else: $wa = $wt['noTeam']; $wb = $wt['all']; $wpc = fn (?float $r): string => $r === null ? '–' : round($r * 100) . '%'; ?>
        <a class="card kpi" href="/admin/waves?period=today" title="Mutual waves today (Saigon day): a player waved and the other waved back within 7 days; one per two players. Return rate: today's first waves already answered. Real players without the team (@jaclette, internal and tester accounts), as the Waves page's default.">
            <div class="label">Waves returned today</div><div class="value num"><?= $n($wa['today']) ?></div>
            <?= $delta($wa['today'], $wa['yesterday']) ?>
            <div class="tile-note">7-day average <?= number_format($wa['avg7'], 1) ?> · return rate <?= $wpc($wa['rate']) ?> (<?= $n($wa['returned']) ?>/<?= $n($wa['first']) ?>)</div>
            <div class="tile-note"><?= $n($wa['sent']) ?> wave<?= $wa['sent'] === 1 ? '' : 's' ?> sent today · <?= $n($wa['friends']) ?> of today's pairs are friends</div>
            <div class="tile-note">With the team: <?= $n($wb['today']) ?> pairs · <?= $n($wb['sent']) ?> waves sent</div></a>
        <?php endif; ?>
        <?php if (isset($k['error'])): ?>
            <div class="card kpi" style="grid-column:1/-1"><div class="label"><?= $e($k['error']) ?></div></div>
        <?php else: ?>
        <a class="card kpi" href="/admin/daily/today" title="Photos posted on today's challenge (seeds, demos and Hilads suggestions left out)">
            <div class="label">Photos today</div><div class="value num"><?= $n($k['photos']['today']) ?></div><?= $delta($k['photos']['today'], $k['photos']['yesterday']) ?></a>
        <a class="card kpi" href="/admin/daily/today" title="Different players with a photo on today's challenge">
            <div class="label">Players today</div><div class="value num"><?= $n($k['players']['today']) ?></div><?= $delta($k['players']['today'], $k['players']['yesterday']) ?></a>
        <a class="card kpi" href="/admin/cities" title="Cities with at least one photo on today's challenge">
            <div class="label">Cities that played</div><div class="value num"><?= $n($k['cities']['today']) ?></div><?= $delta($k['cities']['today'], $k['cities']['yesterday']) ?></a>
        <?php if (isset($sgn['error'])): ?><div class="card kpi"><div class="label">New sign-ups</div><div class="tile-note"><?= $e($sgn['error']) ?></div></div>
        <?php else: ?>
        <a class="card kpi" href="/admin/users" title="Accounts created today (Saigon day). Deleted, seeded, demo, store review, internal and test accounts left out: the same count as Admin › Users.">
            <div class="label">New sign-ups</div><div class="value num"><?= $n($sgn['today']) ?></div><?= $delta($sgn['today'], $sgn['yesterday']) ?>
            <div class="tile-note"><?= $n($sgn['week']) ?> in 7 days</div></a>
        <?php endif; ?>
        <?php endif; ?>
        <?php if (isset($arr['error'])): ?><div class="card kpi"><div class="label">Arrivals today</div><div class="tile-note"><?= $e($arr['error']) ?></div></div>
        <?php else: ?>
        <a class="card kpi" href="/admin/arrivals" title="Arrivals: different people (an account, else a guest) who opened Hilads in a city today, the Arrivals page's &quot;join&quot; lines. Saigon day (midnight to midnight, UTC+7). Test, seed and review accounts and the @hilads account left out (staff count). &quot;From abroad&quot;: connected from another country than the city's (browsing from elsewhere, travelling, or a VPN).">
            <div class="label">Arrivals today</div><div class="value num"><?= $n($arr['today']['people']) ?></div><?= $delta($arr['today']['people'], $arr['yesterday']) ?>
            <div class="tile-note"><?= $n($arr['today']['members']) ?> member<?= $arr['today']['members'] === 1 ? '' : 's' ?> · <?= $n($arr['today']['guests']) ?> guest<?= $arr['today']['guests'] === 1 ? '' : 's' ?><?php if (($arr['today']['remote'] ?? 0) > 0): ?> · <?= $n($arr['today']['remote']) ?> from abroad<?php endif; ?></div></a>
        <?php endif; ?>
        <?php if (isset($conv['error'])): ?><div class="card kpi"><div class="label">Messages today</div><div class="tile-note"><?= $e($conv['error']) ?></div></div>
        <?php else: ?>
        <a class="card kpi" href="/admin/messages" title="Messages written by real people today: city chats (Hi answers included), the World chat, plan chats, private messages (counted, never shown) and photo comments. Deleted messages, system lines (arrivals, new players, photos), waves and welcomes aren't counted. Saigon day: midnight to midnight UTC+7, the same window as the Messages and Comments pages. Test, seed and review accounts and the @hilads account left out (your own messages as a player count).">
            <div class="label">Messages today</div><div class="value num"><?= $n($conv['today']) ?></div><?= $delta($conv['today'], $conv['yesterday']) ?>
            <div class="tile-note"><?= $n($conv['writers']) ?> <?= $conv['writers'] === 1 ? 'person' : 'people' ?> wrote · Saigon day (UTC+7)</div>
            <div class="tile-note"><?= $e(implode(' · ', array_map(fn ($k, $label) => $n($conv['split'][$k] ?? 0) . ' ' . $label,
                ['city', 'world', 'plans', 'private', 'comments'], ['city', 'World', 'plans', 'private', 'comments']))) ?></div></a>
        <?php endif; ?>
        <?php if (isset($frd['error'])): ?><div class="card kpi"><div class="label">New friendships today</div><div class="tile-note"><?= $e($frd['error']) ?></div></div>
        <?php else: ?>
        <a class="card kpi" href="/admin/friends" title="Friendships made today between real players: an accepted request, a mutual add or an invite. Requests sent and accepted today, and the players who have at least one friend now. Saigon day (midnight to midnight, UTC+7). Test, internal, fake, demo and store-review accounts left out, and @jaclette's (counted apart on the Friends page).">
            <div class="label">New friendships today</div><div class="value num"><?= $n($frd['today']) ?></div><?= $delta($frd['today'], $frd['yesterday']) ?>
            <div class="tile-note"><?= $n($frd['sent']) ?> request<?= $frd['sent'] === 1 ? '' : 's' ?> sent · <?= $n($frd['accepted']) ?> accepted · <?= $n($frd['withFriend']) ?> player<?= $frd['withFriend'] === 1 ? '' : 's' ?> with a friend</div></a>
        <?php endif; ?>
        <?php // The definition, one line under each tile (owner, 2026-12-21).
        $defs = ['d1' => 'Back exactly the next Saigon day (sign-up day not counted): opened the app or did something',
                 'd7' => 'Back on any Saigon day from day 7 on: opened the app, did something, or last seen then'];
        foreach (['d1' => ['the day after sign-up', 'D1', 'sign-ups of the last 7 complete days'], 'd7' => ['on day 7 or later', 'D7', 'sign-ups 8 to 21 days ago']] as $key => [$when, $short, $cohort]): ?>
            <div class="card kpi" title="<?= $e('Real accounts (no guests; no test, internal, fake, demo or store-review accounts) that used Hilads ' . $when . ', of the ' . $cohort . '. Used Hilads = opened the app (recorded from 21 Dec 2026), or, before that, did something: arrived in a city, posted, liked, commented, wrote. Our own database, Saigon days.') ?>">
                <div class="label">Retention <?= $short ?></div>
                <div class="value num"><?= isset($back['error']) ? '–' : ($back[$key] === null ? '–' : $back[$key] . ' %') ?></div>
                <div class="tile-note"><?= isset($back['error']) ? $e($back['error'])
                    : $n($back[$key . 'Back'] ?? 0) . ' of ' . $n($back[$key . 'Base'] ?? 0) . ' account' . (($back[$key . 'Base'] ?? 0) === 1 ? '' : 's') . ' · our database' ?></div>
                <div class="tile-note"><?= $e($defs[$key]) ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Needs attention -->
    <section class="card" style="margin-bottom:16px">
        <div class="card-head"><h2>Needs attention</h2></div>
        <?php if (isset($att['error'])): ?><div class="card-body muted"><?= $e($att['error']) ?></div><?php else: ?>
        <div class="attention" style="border-top:1px solid var(--line)">
            <a href="/admin/photos" class="<?= $att['photos'] > 0 ? 'hot' : 'calm' ?>"><span class="big num"><?= $n($att['photos']) ?></span>
                <span class="what"><b>Photos to check</b><?= $att['photos'] > 0 ? 'oldest ' . $e($ago($att['photosOldest'])) . ' ago' : 'all checked' ?></span></a>
            <?php $openReports = $att['reports'] + $att['messageReports'] + $att['commentReports'];
                  $parts = array_filter([$att['reports'] ? $n($att['reports']) . ' on players' : '', $att['messageReports'] ? $n($att['messageReports']) . ' messages' : '',
                                         $att['commentReports'] ? $n($att['commentReports']) . ' comments' : '']); ?>
            <a href="/admin/reports<?= $att['reports'] === 0 ? ($att['messageReports'] > 0 ? '?kind=messages' : ($att['commentReports'] > 0 ? '?kind=comments' : '')) : '' ?>" class="<?= $openReports > 0 ? 'hot' : 'calm' ?>">
                <span class="big num"><?= $n($openReports) ?></span>
                <span class="what"><b>Open reports</b><?= $parts ? ui_e(implode(' · ', $parts)) : 'none open' ?></span></a>
            <a href="/admin/daily/proposals" class="<?= $att['proposals'] > 0 ? 'hot' : 'calm' ?>"><span class="big num"><?= $n($att['proposals']) ?></span>
                <span class="what"><b>Proposals to review</b>challenges and Local twists</span></a>
            <a href="/admin/cities?view=auto" class="<?= $att['cities'] > 0 ? 'hot' : 'calm' ?>"><span class="big num"><?= $n($att['cities']) ?></span>
                <span class="what"><b>New cities</b>created automatically, to check</span></a>
        </div>
        <?php endif; ?>
    </section>

    <div class="grid cols-1-1" style="margin-bottom:16px">
        <!-- Sign-ups, then Arrivals (one column), next to Conversations -->
        <div class="stack" style="display:flex;flex-direction:column;gap:16px;min-width:0">
        <?php if (isset($sgn['error'])): ?><section class="card"><div class="card-head"><h2>Sign-ups</h2><span class="hint">accounts created</span><a class="link" href="/admin/users">Open</a></div><div class="card-body"><p class="muted"><?= $e($sgn['error']) ?></p></div></section>
        <?php else: ?><?= signups_block($sgn['days'], $sgn, null, '', '/admin/users') ?><?php endif; ?>
        <!-- Arrivals -->
        <section class="card">
            <div class="card-head"><h2>Arrivals</h2><span class="hint" title="Saigon day (UTC+7)">people who opened Hilads in a city</span><a class="link" href="/admin/arrivals">Open</a></div>
            <div class="card-body">
            <?php if (isset($arr['error'])): ?><p class="muted"><?= $e($arr['error']) ?></p><?php else: ?>
                <div class="spark-row" title="Arrivals per day, the last 7 Saigon days (today last)">
                    <?= $spark(array_column($arr['days'], 'people'), 'Arrivals per day over 7 days') ?>
                    <span class="hint"><span title="The 7 days added up: a person who arrived on 3 days counts 3 times (the funnel below counts each person once)"><?= $n(array_sum(array_column($arr['days'], 'people'))) ?> in 7 days</span> · <span title="Cities whose very first arrival ever was in the last 7 days"><?= $n($arr['newCities']) ?> new <?= $arr['newCities'] === 1 ? 'city' : 'cities' ?> this week</span></span>
                </div>
                <h3 class="mini-title" title="Different people who arrived in each city today (Saigon day)">Top cities today</h3>
                <?php if ($arr['top'] === []): ?><p class="muted">No arrivals yet today.</p><?php else: ?>
                <table class="mini"><tbody>
                <?php foreach ($arr['top'] as $c): ?>
                    <tr><td><a href="/admin/arrivals?channel=<?= $e(rawurlencode($c['id'])) ?>" style="color:var(--text)"><?= $e($flag($c['country']) . $c['name']) ?></a></td><td class="r num"><?= $n($c['people']) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php endif; ?>
                <h3 class="mini-title" title="A cohort: the people who arrived in the period → those of them with an account created in the period (a guest's later account counts) → those of them who posted a photo on a challenge of the period. Saigon days; test, seed and review accounts and the @hilads account left out.">Visitors who become players</h3>
                <table class="mini funnel"><thead><tr><th></th><th class="r">Arrived</th><th class="r">Signed up</th><th class="r">Played</th></tr></thead><tbody>
                <?php foreach (['today' => 'Today', 'week' => 'Last 7 days'] as $key => $label): $f = $arr['funnel'][$key]; ?>
                    <tr><td><?= $e($label) ?></td><td class="r num"><?= $n($f['arrivals']) ?></td>
                        <td class="r num"><?= $n($f['signups']) ?> <span class="faint" title="Signed up ÷ arrived"><?= $pct($f['signups'], $f['arrivals']) ?></span></td>
                        <td class="r num"><b><?= $n($f['played']) ?></b> <span class="faint" title="Played ÷ arrived: visitors who became players"><?= $pct($f['played'], $f['arrivals']) ?></span></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
            </div>
        </section>
        </div>

        <!-- Conversations -->
        <section class="card">
            <div class="card-head"><h2>Conversations</h2><span class="hint" title="Saigon day (UTC+7)">messages written by real people today</span><a class="link" href="/admin/messages">Open</a></div>
            <div class="card-body">
            <?php if (isset($conv['error'])): ?><p class="muted"><?= $e($conv['error']) ?></p><?php else: $sp = $conv['split']; $sp7 = $conv['split7'] ?? []; ?>
                <div class="spark-row" title="Messages per day, the last 7 Saigon days (today last), every kind">
                    <?= $spark(array_column($conv['days'], 'messages'), 'Messages per day over 7 days') ?>
                    <span class="hint"><?= $n(array_sum(array_column($conv['days'], 'messages'))) ?> in 7 days</span>
                </div>
                <table class="mini"><tbody>
                    <tr title="Messages in the city chats"><td>City chats</td><td class="r num"><?= $n($sp['city']) ?> <span class="faint">today · <?= $n($sp7['city'] ?? 0) ?> in 7 days</span></td></tr>
                    <tr title="Messages in the World chat"><td>World chat</td><td class="r num"><?= $n($sp['world']) ?> <span class="faint">today · <?= $n($sp7['world'] ?? 0) ?> in 7 days</span></td></tr>
                    <?php if ($sp['plans'] > 0 || ($sp7['plans'] ?? 0) > 0): ?><tr title="Messages in the chats of Hi plans"><td>Plan chats</td><td class="r num"><?= $n($sp['plans']) ?> <span class="faint">today · <?= $n($sp7['plans'] ?? 0) ?> in 7 days</span></td></tr><?php endif; ?>
                    <tr title="Private messages: a count only, never their text or who writes to whom"><td>Private messages</td><td class="r num"><?= $n($sp['private']) ?> <span class="faint">today · <?= $n($sp7['private'] ?? 0) ?> in 7 days</span></td></tr>
                    <tr title="Comments on any Daily photo written today, whatever the photo’s day (hidden or deleted ones left out)"><td>Photo comments</td><td class="r num"><?= $n($sp['comments']) ?> <span class="faint">today · <?= $n($sp7['comments'] ?? 0) ?> in 7 days</span></td></tr>
                </tbody></table>
                <h3 class="mini-title" title="Messages in each city chat today (Saigon day)">Most active city chats today</h3>
                <?php if ($conv['top'] === []): ?><p class="muted">No city chat messages yet today.</p><?php else: ?>
                <table class="mini"><tbody>
                <?php foreach ($conv['top'] as $c): ?>
                    <tr><td><?= $e($flag($c['country']) . $c['name']) ?></td><td class="r num"><?= $n($c['messages']) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php endif; ?>
                <?php $q = $conv['question']; $g = $conv['engaged']; ?>
                <ul class="checks" style="margin-top:10px">
                    <li title="Replies to today's question of the day (Admin › Hi questions), and the share of the chats that got the question where someone answered"><span class="st st-ok">?</span>
                        Question of the day <span class="meta"><?= $n($q['answers']) ?> answers · <?= $pct($q['answered'], $q['asked']) ?> of <?= $n($q['asked']) ?> chats answered</span></li>
                    <li title="Of today's messages in the city chats and the World chat, the share that got at least one reply or one reaction"><span class="st st-ok">↩</span>
                        Got a reply or a reaction <span class="meta"><?= $pct($g['engaged'], $g['messages']) ?> of <?= $n($g['messages']) ?> chat messages</span></li>
                </ul>
            <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="grid cols-2-1" style="margin-bottom:16px">
        <!-- Today's challenge -->
        <section class="card">
            <div class="card-head"><h2>Today's challenge</h2>
                <?php if (!empty($today['id'])): ?><a class="link" href="/admin/daily/<?= $e($today['id']) ?>">Open</a><?php endif; ?></div>
            <div class="card-body">
            <?php if (isset($today['error'])): ?><p class="muted"><?= $e($today['error']) ?></p>
            <?php elseif (!$today['exists']): ?>
                <div class="callout bad">No challenge for today. <a href="/admin/daily">Open the calendar</a>.</div>
            <?php else:
                $published = $today['state'] === 'published';
                $run = $today['run'];
                $push = $today['push']; ?>
                <p class="muted" style="font-size:var(--fs-sm)"><?= $e(daily_theme_label($today['theme'], $today['date'], $today['specialId'])) ?></p>
                <p class="today-q"><?= $e($today['text']) ?></p>
                <ul class="checks">
                    <li><span class="st <?= $published ? 'st-ok' : 'st-bad' ?>"><?= $published ? '✓' : '!' ?></span>
                        <?= $published ? 'Published at the drop' : 'Not published (' . $e($today['state']) . ')' ?>
                        <span class="meta"><?= $today['publishedAt'] ? $e(date('H:i', strtotime((string) $today['publishedAt']))) : '' ?>
                            <?= $run && $run['status'] !== 'done' ? ' · drop ' . $e($run['status']) . ($run['error'] ? ': ' . $e(mb_strimwidth((string) $run['error'], 0, 60, '…')) : '') : '' ?></span></li>
                    <li><span class="st <?= $today['langs'] >= 19 ? 'st-ok' : ($today['langs'] > 1 ? 'st-warn' : 'st-bad') ?>"><?= $today['langs'] >= 19 ? '✓' : '!' ?></span>
                        Translated <span class="meta"><a href="/admin/daily/translations"><?= (int) $today['langs'] ?> / 19 languages</a></span></li>
                    <li><span class="st <?= $today['cover'] === 'own' ? 'st-ok' : ($today['cover'] ? 'st-warn' : 'st-bad') ?>"><?= $today['cover'] === 'own' ? '✓' : '!' ?></span>
                        Cover <span class="meta"><?= $today['cover'] === 'own' ? 'its own photo' : ($today['cover'] ? 'the ' . $e($today['cover']) . ' default' : 'none: the app\'s built-in image') ?></span></li>
                    <li><span class="st <?= $today['question'] ? 'st-ok' : 'st-warn' ?>"><?= $today['question'] ? '✓' : '!' ?></span>
                        Comparison question <span class="meta"><?= $today['question'] ? 'set' : 'none' ?></span></li>
                    <li><span class="st <?= $push['sent'] > 0 ? 'st-ok' : ($push['total'] > 0 ? 'st-warn' : 'st-bad') ?>"><?= $push['sent'] > 0 ? '✓' : '!' ?></span>
                        Morning push <span class="meta"><?= $push['total'] === 0 ? 'not queued' : $n($push['sent']) . ' sent' . ($push['waiting'] > 0 ? ' · ' . $n($push['waiting']) . ' waiting for their local morning' : '') ?></span></li>
                </ul>
            <?php endif; ?>
            </div>
        </section>

        <!-- Season top 5 -->
        <section class="card">
            <div class="card-head"><h2><?= $e($top['title'] ?? 'Season') ?></h2><?php if (!empty($top['link'])): ?><a class="link" href="<?= $e($top['link']) ?>">Open</a><?php endif; ?></div>
            <div class="card-body">
            <?php if (isset($top['error'])): ?><p class="muted"><?= $e($top['error']) ?></p>
            <?php elseif (($top['rows'] ?? []) === []): ?><div class="empty" style="padding:20px 0"><b>No points yet</b>The top 5 appears with the first points.</div>
            <?php else: ?>
                <table class="mini"><tbody>
                <?php foreach ($top['rows'] as $r): ?>
                    <tr><td><span class="rank<?= (int) $r['rank'] === 1 ? ' g' : '' ?>"><?= (int) $r['rank'] ?></span>
                        <a href="/admin/users/<?= $e(rawurlencode((string) $r['userId'])) ?>/edit" style="color:var(--text)"><?= $e($r['name']) ?></a>
                        <?= $r['username'] ? '<span class="faint">@' . $e($r['username']) . '</span>' : '' ?></td>
                        <td class="r num"><?= $n($r['points']) ?> pts</td></tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
            </div>
        </section>
    </div>

    <!-- The week ahead -->
    <section class="card" style="margin-bottom:16px">
        <div class="card-head"><h2>Next 7 days</h2>
            <?php if (!isset($week['error'])):
                $gaps = count(array_filter($week['days'], fn ($d) => $d['gap'])); ?>
                <?= $gaps > 0 ? '<span class="badge b-bad">' . $gaps . ' gap' . ($gaps > 1 ? 's' : '') . '</span>' : '<span class="badge b-ok">All planned</span>' ?>
                <span class="badge <?= $week['reserve'] === 0 ? 'b-bad' : ($week['reserve'] < 3 ? 'b-warn' : 'b-mute') ?>"><?= (int) $week['reserve'] ?> in reserve</span>
            <?php endif; ?>
            <a class="link" href="/admin/daily">Calendar</a></div>
        <div class="card-body">
        <?php if (isset($week['error'])): ?><p class="muted"><?= $e($week['error']) ?></p><?php else: ?>
            <div class="week">
            <?php foreach ($week['days'] as $d):
                $label = date('D j M', strtotime($d['date'])); ?>
                <a class="day<?= $d['gap'] ? ' gap' : '' ?>" href="<?= $d['id'] ? '/admin/daily/' . $e($d['id']) : '/admin/daily/new?date=' . $e($d['date']) ?>">
                    <span class="d"><?= $e($label) ?></span>
                    <span class="q"><?= $d['gap'] ? ($d['exists'] ? 'Draft, not scheduled' : 'Nothing planned') : $e($d['text']) ?></span>
                    <span class="t">
                    <?php if ($d['gap']): ?><span class="badge b-bad"><?= $d['exists'] ? 'Schedule it' : 'Plan it' ?></span>
                    <?php else: ?>
                        <?= $d['langs'] >= 19 ? '<span class="badge b-ok">19 lang.</span>' : '<span class="badge b-warn">' . (int) $d['langs'] . '/19</span>' ?>
                        <?= $d['cover'] === null ? '<span class="badge b-warn">no cover</span>' : '' ?>
                        <?= $d['state'] === 'reserve_used' ? '<span class="badge b-mute">reserve</span>' : '' ?>
                    <?php endif; ?>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php if ($week['reserve'] === 0): ?><div class="callout bad" style="margin-top:12px">The reserve is empty: a day with nothing planned will publish nothing. <a href="/admin/daily/reserve">Add reserve challenges</a>.</div><?php endif; ?>
        <?php endif; ?>
        </div>
    </section>

    <?php
    // The guest welcome (owner, 2026-12-24): per Saigon day, guests who saw the screen, tapped "I'm in", made an account from it.
    $gwOn = GuestWelcome::enabled();
    try { $gw = GuestWelcome::adminDays(14); } catch (\Throwable $ex) { $gw = ['error' => $ex->getMessage()]; }
    ?>
    <section class="card" id="guest-welcome">
        <div class="card-head"><h2>Guest welcome</h2><span class="hint" title="The full screen a returning guest sees (from the second launch, once a day, never after three closes). Distinct guests per Saigon day.">returning guests → sign-up</span></div>
        <div class="card-body">
            <form method="POST" action="/admin/dashboard" style="margin:0 0 12px">
                <?= csrf_input() ?><input type="hidden" name="action" value="guest_welcome_switch"><input type="hidden" name="on" value="<?= $gwOn ? '0' : '1' ?>">
                <span style="margin-right:10px"><?= $gwOn ? '<strong>On</strong>: guests see it.' : '<strong>Off</strong>: no guest sees it.' ?></span>
                <button type="submit" class="btn btn-secondary"><?= $gwOn ? 'Turn off' : 'Turn on' ?></button>
            </form>
        <?php if (isset($gw['error'])): ?><p class="muted"><?= $e($gw['error']) ?></p>
        <?php elseif (!$gw): ?><p class="muted">Nobody has seen it yet.</p>
        <?php else: ?>
            <table class="admin-table" style="width:100%">
                <thead><tr><th>Day</th><th style="text-align:right">Saw it</th><th style="text-align:right">Tapped “I'm in”</th><th style="text-align:right">Made an account</th></tr></thead>
                <tbody><?php foreach ($gw as $r): ?><tr><td><?= $e($r['day']) ?></td><td style="text-align:right"><?= $n($r['shown']) ?></td><td style="text-align:right"><?= $n($r['tapped']) ?></td><td style="text-align:right"><?= $n($r['created']) ?></td></tr><?php endforeach; ?></tbody>
            </table>
        <?php endif; ?>
        </div>
    </section>

    <?php
    // Rate Hilads (owner, 2026-12-24): the store review window asked for, per Saigon day and moment.
    try { $rv = StoreReview::adminDays(14); } catch (\Throwable $ex) { $rv = ['error' => $ex->getMessage()]; }
    ?>
    <section class="card" id="store-review">
        <div class="card-head"><h2>Store review requests</h2><span class="hint" title="Each time the app called the App Store's or Google Play's own review window. Real accounts signed up at least a day ago, 2 photos or more, at most once in 60 days and 3 times in all.">rate Hilads</span></div>
        <div class="card-body">
            <p class="muted" style="margin:0 0 12px">These are requests only. The stores never tell us whether their window appeared (Apple shows it at most 3 times a year per person and may skip it; Google has its own quota) nor whether or what someone rated. Read the reviews themselves in App Store Connect and the Play Console. A review never gives points or anything else.</p>
        <?php if (isset($rv['error'])): ?><p class="muted"><?= $e($rv['error']) ?></p>
        <?php elseif (!$rv): ?><p class="muted">No request yet. They start with the app store build that carries the review window (the app update already counts the likes card).</p>
        <?php else: ?>
            <table class="admin-table" style="width:100%">
                <thead><tr><th>Day</th><th style="text-align:right">Likes card</th><th style="text-align:right">Won the day</th><th style="text-align:right">3-day friend streak</th><th style="text-align:right">iPhone</th><th style="text-align:right">Android</th></tr></thead>
                <tbody><?php foreach ($rv as $r): ?><tr><td><?= $e($r['day']) ?></td><td style="text-align:right"><?= $n($r['likes_card']) ?></td><td style="text-align:right"><?= $n($r['won_day']) ?></td><td style="text-align:right"><?= $n($r['friend_streak']) ?></td><td style="text-align:right"><?= $n($r['ios']) ?></td><td style="text-align:right"><?= $n($r['android']) ?></td></tr><?php endforeach; ?></tbody>
            </table>
        <?php endif; ?>
        </div>
    </section>

    <?php
    // "Your next step" (owner, 2026-12-24): real accounts by their next step, and the steps finished from the card per day.
    try { $ns = NextSteps::adminSummary(14); } catch (\Throwable $ex) { $ns = ['error' => $ex->getMessage()]; }
    $nsLabels = [1 => '1 · First photo', 2 => '2 · Profile', 3 => '3 · Invite', 4 => 'All done'];
    ?>
    <section class="card" id="next-step">
        <div class="card-head"><h2>Your next step</h2><span class="hint" title="Real accounts only (no test, internal, fake, demo, review or deleted accounts). Saigon days.">the Today card's three steps</span></div>
        <div class="card-body">
        <?php if (isset($ns['error'])): ?><p class="muted"><?= $e($ns['error']) ?></p><?php else: ?>
            <table class="admin-table" style="width:100%;margin-bottom:12px">
                <thead><tr><th>Accounts at each step</th><?php foreach ($nsLabels as $l): ?><th style="text-align:right"><?= $e($l) ?></th><?php endforeach; ?></tr></thead>
                <tbody><tr><td>Now</td><?php foreach (array_keys($nsLabels) as $k): ?><td style="text-align:right"><?= $n($ns['at'][$k] ?? 0) ?></td><?php endforeach; ?></tr></tbody>
            </table>
            <table class="admin-table" style="width:100%">
                <thead><tr><th>Completed from the card</th><th style="text-align:right">1 · First photo</th><th style="text-align:right">2 · Profile</th><th style="text-align:right">3 · Invite</th></tr></thead>
                <tbody>
                <?php if ($ns['perDay'] === []): ?>
                    <tr><td colspan="4" class="muted">None yet in the last 14 days.</td></tr>
                <?php else: foreach ($ns['perDay'] as $day => $c): ?>
                    <tr><td><?= $e((string) $day) ?></td><?php foreach ([1, 2, 3] as $k): ?><td style="text-align:right"><?= $n($c[$k] ?? 0) ?></td><?php endforeach; ?></tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        <?php endif; ?>
        </div>
    </section>

    <div class="grid cols-2-1">
        <!-- Photos, 14 days -->
        <section class="card">
            <div class="card-head"><h2>Photos per day</h2><span class="hint">last 14 challenges</span></div>
            <div class="card-body">
            <?php if (isset($bars['error'])): ?><p class="muted"><?= $e($bars['error']) ?></p><?php else:
                $max = max(1, ...array_column($bars['days'], 'photos')); ?>
                <div class="bars" role="img" aria-label="Photos per day over the last 14 days">
                <?php foreach ($bars['days'] as $i => $b): ?>
                    <span class="<?= $i === count($bars['days']) - 1 ? 'now' : '' ?>" style="height:<?= max(2, (int) round(100 * $b['photos'] / $max)) ?>%"
                          title="<?= $e(date('D j M', strtotime($b['date']))) ?>: <?= (int) $b['photos'] ?> photos"></span>
                <?php endforeach; ?>
                </div>
                <div class="bars-x"><?php foreach ($bars['days'] as $i => $b): ?><span><?= $i % 2 === (count($bars['days']) - 1) % 2 ? $e(date('j', strtotime($b['date']))) : '' ?></span><?php endforeach; ?></div>
                <p class="hint" style="margin-top:8px">Peak <?= $n($max) ?> · total <?= $n(array_sum(array_column($bars['days'], 'photos'))) ?> photos in 14 days</p>
            <?php endif; ?>
            </div>
        </section>

        <!-- Recent errors -->
        <section class="card">
            <div class="card-head"><h2>Recent errors</h2><span class="hint">last 24 h</span></div>
            <div class="card-body">
            <?php if ($errors === null): ?>
                <p class="muted" style="font-size:var(--fs-sm)">Connect Sentry to see the latest errors here: add <code>SENTRY_API_TOKEN</code> (scope <code>event:read</code> only),
                    <code>SENTRY_ORG</code> and <code>SENTRY_PROJECT_ID</code> on Render. See docs/admin-guide.md.</p>
            <?php elseif (isset($errors['error'])): ?>
                <div class="callout warn">Sentry didn't answer: <?= $e($errors['error']) ?></div>
            <?php elseif ($errors['issues'] === []): ?>
                <div class="empty" style="padding:20px 0"><b>No new errors</b>Nothing unresolved in the last 24 hours.</div>
            <?php else: foreach ($errors['issues'] as $i): ?>
                <a class="err-row" href="<?= $e($i['link']) ?>" target="_blank" rel="noopener">
                    <b><?= $e($i['title']) ?></b>
                    <span><?= $e($i['project']) ?> · <?= $n($i['count']) ?> events<?= $i['users'] > 0 ? ' · ' . $n($i['users']) . ' users' : '' ?> · last <?= $e($ago($i['lastSeen'])) ?> ago</span>
                </a>
            <?php endforeach; endif; ?>
            </div>
        </section>
    </div>
</div>
<?php
admin_foot();
