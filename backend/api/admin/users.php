<?php

declare(strict_types=1);

admin_require_login();
require_once __DIR__ . '/_people.php';

$pdo     = Database::pdo();
$perPage = 50;
$page    = max(1, (int)($_GET['page'] ?? 1));
$offset  = ($page - 1) * $perPage;
$search  = trim($_GET['q'] ?? '');
$filter  = in_array($_GET['filter'] ?? '', ['all', 'active', 'fake', 'deleted'], true) ? (string) $_GET['filter'] : 'active';
$city    = trim($_GET['city'] ?? '');
// Filters and sort (2026-11-28): platform (sign-up or last seen), sign-up country; sort by joined / last seen / country.
$platformF = in_array($_GET['platform'] ?? '', ['ios', 'android', 'web'], true) ? (string) $_GET['platform'] : '';
$countryF  = preg_match('/^[A-Za-z]{2}$/', (string) ($_GET['country'] ?? '')) ? strtoupper((string) $_GET['country']) : '';
$sort      = in_array($_GET['sort'] ?? '', ['joined', 'seen', 'country', 'points'], true) ? (string) $_GET['sort'] : 'joined';
$dir       = ($_GET['dir'] ?? '') === 'asc' ? 'ASC' : 'DESC';
// Tabs (owner, 2026-12-26): the accounts first, every time; Regulars, Slipping away and Charts each on their own tab.
$tab       = in_array($_GET['tab'] ?? '', ['regulars', 'slipping', 'charts'], true) ? (string) $_GET['tab'] : 'accounts';
// The email column: hidden unless switched on (the screen is safe to show or share).
$showEmail = ($_GET['email'] ?? '') === '1';

// Per-city "new users" diagram + city drill-in range. users.created_at is an
// INTEGER epoch (not timestamptz), so bounds are epoch ints.
$today  = date('Y-m-d');
$dvalid = static fn($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
$from   = $dvalid($_GET['from'] ?? '') ?: $today;
$to     = $dvalid($_GET['to']   ?? '') ?: $from;
if ($to < $from) { $to = $from; }
if ((strtotime($to) - strtotime($from)) / 86400 > 92) { $to = (new DateTime($from))->modify('+92 days')->format('Y-m-d'); }
$view = (($_GET['view'] ?? '') === 'daily') ? 'daily' : 'sum';
$ds = strtotime($from . ' 00:00:00');             // epoch, inclusive
$de = strtotime($to   . ' 00:00:00') + 86400;     // epoch, to + 1 day
$rangeLabel = $from === $to ? $from : "$from → $to";
$PALETTE = ['#FF7A3C','#3b82f6','#22c55e','#a855f7','#eab308','#ec4899','#14b8a6','#f97316','#8b5cf6','#06b6d4','#ef4444','#84cc16'];

// ── Build WHERE clause ────────────────────────────────────────────────────────

$where  = [];
$params = [];

if ($search !== '') {
    $where[]       = '(u.display_name ILIKE :s1 OR u.email ILIKE :s2 OR u.id = :s3 OR u.username ILIKE :s4)';
    $params[':s1'] = '%' . $search . '%';
    $params[':s2'] = '%' . $search . '%';
    $params[':s3'] = $search;
    $params[':s4'] = ltrim($search, '@') . '%';
}

// City drill-in (from the diagram): users in this city, registered in the range.
if ($city !== '') {
    $where[]         = 'u.current_city_id = :city AND u.created_at >= :ds AND u.created_at < :de';
    $params[':city'] = $city;
    $params[':ds']   = $ds;
    $params[':de']   = $de;
}

switch ($filter) {
    case 'active':
        $where[] = 'u.deleted_at IS NULL';
        break;
    case 'fake':
        $where[] = 'u.is_fake = true';
        $where[] = 'u.deleted_at IS NULL';
        break;
    case 'deleted':
        $where[] = 'u.deleted_at IS NOT NULL';
        break;
    // 'all' - no extra filter
}

if ($platformF !== '') {
    $where[] = '(s.platform = :pf OR u.last_seen_platform = :pf2)';
    $params[':pf'] = $platformF; $params[':pf2'] = $platformF;
}
if ($countryF !== '') {
    $where[] = 's.country = :cc';
    $params[':cc'] = $countryF;
}

$whereClause = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$baseQuery   = "FROM users u LEFT JOIN user_signups s ON s.user_id = u.id $whereClause";
// Opening Users clears this admin's "new sign-ups" badge; the accounts created since their last visit come first, tagged New.
$seenBefore = $page === 1 && $tab === 'accounts' ? admin_mark_users_seen() : null;
// "Accounts N": the accounts created since my last visit (the menu badge's rule).
if ($tab === 'accounts' && $seenBefore !== null) {
    $nst = $pdo->prepare("SELECT count(*) FROM users u WHERE u.created_at > ? AND u.deleted_at IS NULL AND NOT u.is_review AND NOT u.is_demo AND NOT u.is_fake");
    $nst->execute([$seenBefore]);
    $newCount = (int) $nst->fetchColumn();
} else {
    $newCount = $tab === 'accounts' ? 0 : admin_new_signups();
}
$isNew = static fn(array $u): bool => $seenBefore !== null && (int) $u['created_at'] > $seenBefore && $u['deleted_at'] === null
    && !($u['is_review'] ?? false) && !($u['is_demo'] ?? false) && !($u['is_fake'] ?? false);
$orderBy = match ($sort) {
    'seen'    => "u.last_seen_at $dir NULLS LAST, u.created_at DESC",
    'country' => "s.country $dir NULLS LAST, u.created_at DESC",
    'points'  => "u.score_alltime $dir, u.created_at DESC",
    default   => "u.created_at $dir",
};

// ── Count ─────────────────────────────────────────────────────────────────────

$countStmt = $pdo->prepare("SELECT COUNT(*) $baseQuery");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = (int)ceil($total / $perPage);

// ── Fetch page ────────────────────────────────────────────────────────────────

$params[':lim'] = $perPage;
$params[':off'] = $offset;

$stmt = $pdo->prepare("
    SELECT u.id, u.display_name, u.username, u.email, u.google_id, u.profile_photo_url, u.profile_thumb_photo_url,
           u.home_city, u.guest_id, u.created_at, u.is_fake, u.is_demo, u.is_review, u.hidden_from_rankings, u.deleted_at, u.vibe, u.score_alltime,
           s.country AS su_country, s.city AS su_city, s.platform AS su_platform, s.app_version AS su_version, s.utm::text AS su_utm,
           (SELECT min(extract(epoch FROM fp.created_at))::bigint FROM daily_proofs fp WHERE fp.user_id = u.id AND NOT fp.is_seed AND NOT fp.is_demo) AS first_photo_at,
           u.last_seen_at, u.last_seen_platform, u.last_seen_app_version, u.last_seen_city_id, u.current_city_id,
           (SELECT count(*) FROM daily_proofs rp WHERE rp.user_id = u.id AND rp.moderation_status = 'removed' AND NOT rp.is_seed) AS removed_photos
    $baseQuery
    ORDER BY " . ($seenBefore !== null ? "(u.created_at > {$seenBefore} AND u.deleted_at IS NULL AND NOT u.is_review AND NOT u.is_demo AND NOT u.is_fake) DESC, " : '') . "$orderBy
    LIMIT :lim OFFSET :off
");
$stmt->execute($params);
$users = $stmt->fetchAll();

// ── Batch-load roles ──────────────────────────────────────────────────────────

$rolesByUser = [];
if (!empty($users)) {
    $ids      = array_column($users, 'id');
    $in       = implode(',', array_fill(0, count($ids), '?'));
    $roleStmt = $pdo->prepare("
        SELECT ucr.user_id, ucr.role, c.name AS city_name
        FROM user_city_roles ucr
        JOIN channels c ON c.id = ucr.city_id
        WHERE ucr.user_id IN ($in)
        ORDER BY c.name
    ");
    $roleStmt->execute($ids);
    foreach ($roleStmt->fetchAll() as $row) {
        $rolesByUser[$row['user_id']][] = $row;
    }
}

// Flags kept outside users (AccountFlags): tester, test sign-up.
try { $flagsByUser = AccountFlags::forIds(array_column($users, 'id')); } catch (\Throwable) { $flagsByUser = []; }
// The welcome message of these accounts (Welcome): sent, opened, replied, or not in the test group.
$welcomeByUser = [];
if (!empty($users)) {
    try {
        $ids = array_column($users, 'id');
        $wst = $pdo->prepare("SELECT user_id, grp, skipped, sent_at, opened_at, tapped_at, " . (Welcome::hasButtonCols() ? 'done_at, button_backfilled_at' : 'NULL AS done_at, NULL AS button_backfilled_at') . ", replied_at, due_at FROM welcome_messages
                              WHERE user_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $wst->execute($ids);
        foreach ($wst->fetchAll() as $w) $welcomeByUser[$w['user_id']] = $w;
    } catch (\Throwable $ex) {
        error_log('[admin] users welcome: ' . $ex->getMessage());
    }
}
/** "2 h", "3 days": how long from $a to $b. */
$after = static function (int $a, int $b): string {
    $s = max(0, $b - $a);
    if ($s < 3600) return max(1, intdiv($s, 60)) . ' min';
    if ($s < 172800) return intdiv($s, 3600) . ' h';
    return intdiv($s, 86400) . ' days';
};
$welcomeCell = static function (?array $w): string {
    if ($w === null) return '<span class="faint" title="No welcome message for this account">–</span>';
    if ($w['grp'] === 'hold') return '<span class="badge b-mute" title="The test group that got no message">Not in the test group</span>';
    $act = $w['done_at'] ? ' <span class="faint" style="font-size:12px" title="' . ui_e(ui_when(strtotime((string) $w['done_at']))) . '">tapped · done</span>'
         : ($w['tapped_at'] ? ' <span class="faint" style="font-size:12px" title="' . ui_e(ui_when(strtotime((string) $w['tapped_at']))) . '">tapped</span>' : '');
    if ($act !== '' && !empty($w['button_backfilled_at'])) $act .= ' <span class="faint" style="font-size:11px" title="The button was added after the message was sent">(backfilled)</span>';
    if ($w['replied_at']) return '<span class="badge b-ok" title="' . ui_e(ui_when(strtotime((string) $w['replied_at']))) . '">Replied</span>' . $act;
    if ($w['opened_at']) return '<span class="badge b-info" title="' . ui_e(ui_when(strtotime((string) $w['opened_at']))) . '">Opened</span>' . $act;
    if ($w['sent_at']) return '<span class="badge b-mute" title="' . ui_e(ui_when(strtotime((string) $w['sent_at']))) . '">Sent</span>';
    if ($w['skipped'] || $w['grp'] === 'skip') return '<span class="faint" title="' . ui_e((string) ($w['skipped'] ?? '')) . '">Not sent</span>';
    return '<span class="faint" title="' . ui_e(ui_when(strtotime((string) $w['due_at']))) . '">Due</span>';
};

// ── Render ────────────────────────────────────────────────────────────────────

admin_head('Users');
admin_nav('/admin/users');
?>
<div class="admin-main">
    <?php
    $uq = fn (array $over) => '/admin/users?' . http_build_query(array_filter($over + ['q' => $search, 'filter' => $filter, 'city' => $city,
        'platform' => $platformF, 'country' => $countryF, 'sort' => $sort === 'joined' ? '' : $sort, 'dir' => $dir === 'DESC' ? '' : 'asc', 'email' => $showEmail ? '1' : ''], fn ($v) => $v !== '' && $v !== 'active'));
    // A sortable header: a link that sorts the whole list on the server (clicking again flips the order).
    $sortTh = fn (string $key, string $label) => '<th><a href="' . ui_e($uq(['sort' => $key, 'dir' => ($sort === $key && $dir === 'DESC') ? 'asc' : '', 'page' => ''])) . '" style="color:inherit">'
        . $label . ($sort === $key ? ($dir === 'DESC' ? ' ↓' : ' ↑') : '') . '</a></th>';
    echo ui_page_head('Community', 'Users', number_format($total) . ' ' . (['active' => 'active accounts', 'all' => 'accounts', 'fake' => 'seeded accounts', 'deleted' => 'deleted accounts'][$filter] ?? 'accounts'),
        admin_can_edit('community') ? '<a href="/admin/users/create" class="btn btn-primary">Create an account</a>' : '');
    echo flash_html();
    // The page's tabs: Accounts (default, with the accounts new since my last visit), Regulars, Slipping away, Charts.
    echo '<div style="margin-bottom:16px">' . ui_tabs([
        ['Accounts', '/admin/users', $newCount > 0 ? $newCount : null, $tab === 'accounts'],
        ['Regulars', '/admin/users?tab=regulars', null, $tab === 'regulars'],
        ['Slipping away', '/admin/users?tab=slipping', null, $tab === 'slipping'],
        ['Stats', '/admin/users?tab=charts', null, $tab === 'charts'],
    ], 'Page') . '</div>';
    ?>
    <?php
    ob_start();
    // Sign-ups (2026-12-23): the Dashboard's orange line, one source with the "N users" below (AdminSignups).
    // A period of several days: the line follows it. One day: the 14 days ending that day, the day ringed.
    require_once __DIR__ . '/_signups.php';
    try {
        $suDay   = static fn (string $d): string => date('D j M', strtotime($d . ' 12:00:00 UTC'));
        $suLine  = $from === $to ? AdminSignups::byDay(AdminSignups::shift($to, -13), $to, $platformF, $countryF)
                                 : AdminSignups::byDay($from, $to, $platformF, $countryF);
        $suSum   = AdminSignups::summary($platformF, $countryF);
        $suTotal = $from === $to ? (int) ($suLine[$from] ?? 0) : array_sum($suLine);
        $suWhat  = $platformF !== '' || $countryF !== '' ? ' (filtered)' : '';
        $suPeriod = $from === $to
            ? ($from === AdminSignups::today() ? '' : '<b class="num" style="color:var(--text)">' . number_format($suTotal) . '</b> on ' . ui_e($suDay($from)) . $suWhat)
            : '<b class="num" style="color:var(--text)">' . number_format($suTotal) . '</b> from ' . ui_e($suDay($from)) . ' to ' . ui_e($suDay($to)) . $suWhat;
        echo '<div style="margin-bottom:16px">' . signups_block($suLine, $suSum, $from === $to ? $from : null, $suPeriod) . '</div>';
    } catch (\Throwable $ex) {
        error_log('[admin] users sign-ups: ' . $ex->getMessage());
        $suTotal = null;
        echo '<div class="card" style="margin-bottom:16px"><div class="card-body"><p class="muted">Sign-ups could not be loaded.</p></div></div>';
    }
    $signupsHtml = ob_get_clean();
    // The list first (owner, 2026-12-26): the sign-ups chart is in Stats with the other charts.
    if ($tab === 'charts') echo $signupsHtml;
    if ($tab !== 'accounts') {
        // Most regular players, Slipping away, the charts (2026-12-26): their own period and team switch (AdminRegulars).
        require_once __DIR__ . '/_regulars.php';
        echo regulars_block(['regulars' => 'top', 'slipping' => 'slipping', 'charts' => 'charts'][$tab]);
    }
    ?>
    <?php if ($tab === 'accounts'): ?>
    <form method="GET" action="/admin/users" class="toolbar">
        <?= ui_tabs([
            ['Active', $uq(['filter' => 'active']), null, $filter === 'active'],
            ['Seeded', $uq(['filter' => 'fake']), null, $filter === 'fake'],
            ['Deleted', $uq(['filter' => 'deleted']), null, $filter === 'deleted'],
            ['All', $uq(['filter' => 'all']), null, $filter === 'all'],
        ], 'Accounts') ?>
        <input type="hidden" name="filter" value="<?= ui_e($filter) ?>">
        <input type="search" name="q" value="<?= ui_e($search) ?>" placeholder="Name, @username, email or id">
        <select name="platform" onchange="this.form.submit()" aria-label="Platform">
            <option value="">All platforms</option>
            <?php foreach (['ios' => 'iOS', 'android' => 'Android', 'web' => 'Web'] as $pk => $pl): ?><option value="<?= $pk ?>"<?= $platformF === $pk ? ' selected' : '' ?>><?= $pl ?></option><?php endforeach; ?>
        </select>
        <input type="text" name="country" value="<?= ui_e($countryF) ?>" placeholder="Country (VN)" maxlength="2" style="width:110px" aria-label="Sign-up country">
        <input type="hidden" name="sort" value="<?= ui_e($sort) ?>"><input type="hidden" name="dir" value="<?= ui_e(strtolower($dir)) ?>">
        <?php if ($from !== $today || $to !== $today): ?><input type="hidden" name="from" value="<?= ui_e($from) ?>"><input type="hidden" name="to" value="<?= ui_e($to) ?>"><?php endif; ?>
        <?php if ($showEmail): ?><input type="hidden" name="email" value="1"><?php endif; ?>
        <button type="submit" class="btn btn-sm">Search</button>
        <?php if ($search !== '' || $filter !== 'active' || $city !== '' || $platformF !== '' || $countryF !== ''): ?>
            <a href="/admin/users" class="btn btn-sm btn-ghost">Clear</a>
        <?php endif; ?>
        <a href="<?= ui_e($uq(['email' => $showEmail ? '' : '1', 'page' => $page > 1 ? $page : ''])) ?>" class="btn btn-sm btn-ghost" style="margin-left:auto"
           role="switch" aria-checked="<?= $showEmail ? 'true' : 'false' ?>"><?= $showEmail ? '✓ Emails shown' : 'Show emails' ?></a>
    </form>
    <?php endif; ?>

    <?php if ($search === '' && $tab === 'charts'):
        // Per-city "new users" diagram (real, non-deleted registrations by
        // current_city_id). Chart-only - the user list below is the detail.
        // Click a bar/legend → the list filtered to that city + range.
        $pageBase    = '/admin/users';
        $cityParam   = 'city';
        $noun        = 'users';
        $actionLabel = 'View users';
        $chartOnly   = true;
        // The accounts of the Sign-ups line (AdminSignups), with the platform and country filters; its total
        // (accounts without a city included) is the "N users" figure.
        [$suWhere, $extraParams] = AdminSignups::where($platformF, $countryF);
        $totalOverride = $suTotal ?? null;
        $keepParams = ['tab' => 'charts', 'platform' => $platformF, 'country' => $countryF, 'filter' => $filter === 'active' ? '' : $filter];
        $sumSql = "
            SELECT u.current_city_id AS id, p.name AS name, COUNT(*) AS cnt, MAX(u.created_at) AS last_at
            FROM users u
            JOIN channels p ON p.id = u.current_city_id AND p.type = 'city'
            WHERE u.created_at >= :ds AND u.created_at < :de AND {$suWhere}
            GROUP BY u.current_city_id, p.name
            ORDER BY cnt DESC, p.name ASC
        ";
        $dailySql = "
            SELECT u.current_city_id AS id, p.name AS name,
                   (to_timestamp(u.created_at) AT TIME ZONE 'Asia/Ho_Chi_Minh')::date AS day, COUNT(*) AS cnt
            FROM users u
            JOIN channels p ON p.id = u.current_city_id AND p.type = 'city'
            WHERE u.created_at >= :ds AND u.created_at < :de AND {$suWhere}
            GROUP BY u.current_city_id, p.name, day
        ";
        echo '<div class="card" style="margin-bottom:16px"><div class="card-body"><h3 style="margin:0 0 8px">New accounts by city</h3>';
        include __DIR__ . '/_city_activity.php';
        echo '</div></div>';
    endif; ?>

    <?php if ($tab === 'accounts'): ?>
    <?php if ($city !== ''): ?><p style="color:var(--faint);font-size:13px;margin:0 0 4px">Users in this city, registered <?= htmlspecialchars($rangeLabel, ENT_QUOTES) ?>:</p><?php endif; ?>
    <div class="card">
    <div class="table-wrapper">
        <table class="data" data-sortable data-card-first="<?= $showEmail ? '0,1,5,6,12' : '0,4,5,11' ?>">
            <thead><tr><th>Player</th><?= $showEmail ? '<th>Email</th>' : '' ?><th>Signs in with</th><?= $sortTh('country', 'Signed up from') ?><th>Platform</th><?= $sortTh('seen', 'Last seen') ?><th title="The first Daily photo, and how long after sign-up">First photo</th><th title="The welcome message from @jaclette">Welcome</th><th>Ad source</th><th>Home city</th><th>Roles</th><?= $sortTh('points', 'Points') ?><?= $sortTh('joined', 'Joined') ?><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php if (empty($users)): ?>
                <tr><td colspan="<?= $showEmail ? 15 : 14 ?>"><?= ui_empty('No player found', $search !== '' ? 'Nothing matches this search.' : '') ?></td></tr>
            <?php else: foreach ($users as $u):
                $isDeleted = $u['deleted_at'] !== null;
                $thumb = $u['profile_thumb_photo_url'] ?: $u['profile_photo_url'];
                $ts = is_numeric($u['created_at']) ? (int) $u['created_at'] : strtotime((string) $u['created_at']);
                $userRoles = $rolesByUser[$u['id']] ?? []; ?>
                <tr<?= $isDeleted ? ' style="opacity:.55"' : '' ?>>
                    <td><a href="/admin/users/<?= ui_e(urlencode($u['id'])) ?>/edit" style="display:flex;gap:10px;align-items:center;color:var(--text)">
                        <?php if ($thumb): ?><img src="<?= ui_e($thumb) ?>" alt="" loading="lazy" style="width:36px;height:36px;border-radius:50%;object-fit:cover;background:var(--surface-2)" onerror="this.style.visibility='hidden'"><?php else: ?><span class="avatar" style="width:36px;height:36px"><?= ui_e(mb_strtoupper(mb_substr((string) ($u['display_name'] ?? '?'), 0, 1))) ?></span><?php endif; ?>
                        <span class="who"><b><?= ui_e($u['display_name'] ?? '–') ?><?php if ($isNew($u)): ?> <span class="badge b-info" title="Signed up since you last opened Users">New</span><?php endif; ?></b><span><?= $u['username'] ? '@' . ui_e($u['username']) : '<span class="mono">' . ui_e($u['id']) . '</span>' ?></span></span></a></td>
                    <?php if ($showEmail): ?><td class="td-clip"><?= ui_e($u['email'] ?? '') ?: '<span class="faint">–</span>' ?></td><?php endif; ?>
                    <td><?= $u['google_id'] !== null ? '<span class="badge b-info">Google</span>' : ($u['email'] !== null ? '<span class="badge b-info">Email</span>' : '<span class="badge b-warn">Guest</span>') ?></td>
                    <td style="white-space:nowrap"><?= $u['su_country'] || $u['su_city'] ? people_flag($u['su_country']) . ' ' . ui_e($u['su_city'] ?: strtoupper((string) $u['su_country'])) : '<span class="faint">–</span>' ?></td>
                    <td style="white-space:nowrap"><?= people_platform($u['su_platform'] ?: $u['last_seen_platform'], $u['last_seen_app_version'] ?: $u['su_version']) ?></td>
                    <td style="white-space:nowrap"><?php if ($u['last_seen_at']): $seen = strtotime((string) $u['last_seen_at']); [$lsCity] = people_city_by_id($u['last_seen_city_id'] ?: $u['current_city_id']); ?>
                        <span title="<?= ui_e(ui_when($seen)) ?>"><?= ui_e(ui_ago($seen)) ?></span><?= $lsCity ? '<div class="faint" style="font-size:12px">' . ui_e($lsCity) . '</div>' : '' ?>
                    <?php else: ?><span class="faint">–</span><?php endif; ?></td>
                    <td style="white-space:nowrap" data-v="<?= (int) ($u['first_photo_at'] ?? 0) ?>"><?php if ($u['first_photo_at'] !== null): $fp = (int) $u['first_photo_at']; ?>
                        <span class="badge b-ok" title="<?= ui_e(ui_when($fp)) ?>">Posted</span> <span class="faint" style="font-size:12px"><?= ui_e($after($ts, $fp)) ?> after</span>
                    <?php else: ?><span class="faint">Not yet</span><?php endif; ?></td>
                    <td style="white-space:nowrap"><?= $welcomeCell($welcomeByUser[$u['id']] ?? null) ?></td>
                    <td class="td-clip"><?php $utm = $u['su_utm'] ? json_decode((string) $u['su_utm'], true) : null; echo ui_e(AdminGrowth::adSource(is_array($utm) ? $utm : null)); ?></td>
                    <td><?= ui_e($u['home_city'] ?? '') ?: '<span class="faint" title="Home city is an optional profile field: this player never set it">not set</span>' ?></td>
                    <td><?php if ($userRoles === []): ?><span class="faint">–</span><?php else: foreach ($userRoles as $r): ?>
                        <span class="badge b-brand" title="<?= ui_e($r['role']) ?>">Host · <?= ui_e($r['city_name']) ?></span>
                    <?php endforeach; endif; ?></td>
                    <td class="num" data-v="<?= (int) $u['score_alltime'] ?>"><?= number_format((int) $u['score_alltime']) ?></td>
                    <td data-v="<?= (int) $ts ?>" title="<?= ui_e(ui_when($ts)) ?>" style="white-space:nowrap"><?= $ts > 0 ? ui_e(ui_ago($ts)) : '–' ?></td>
                    <td><?php
                        $tags = [];
                        if ($isDeleted) $tags[] = '<span class="badge b-bad">Deleted</span>';
                        if ($u['is_fake']) $tags[] = '<span class="badge b-violet">Seeded</span>';
                        if ($u['is_demo'] ?? false) $tags[] = '<span class="badge b-violet">Demo</span>';
                        if ($u['is_review'] ?? false) $tags[] = '<span class="badge b-mute">Store review</span>';
                        if ($u['hidden_from_rankings'] ?? false) $tags[] = '<span class="badge b-mute">Hidden from rankings</span>';
                        foreach ($flagsByUser[$u['id']] ?? [] as $fl) $tags[] = '<span class="badge b-warn">' . ui_e(AccountFlags::LABELS[$fl]) . '</span>';
                        // Daily photos a moderator removed (2026-12-21): shown, never an automatic ban.
                        if ((int) ($u['removed_photos'] ?? 0) > 0) $tags[] = '<span class="badge b-bad" title="Daily photos removed by a moderator">'
                            . (int) $u['removed_photos'] . ' removed photo' . ((int) $u['removed_photos'] === 1 ? '' : 's') . '</span>';
                        echo $tags ? implode(' ', $tags) : '<span class="badge b-ok">Active</span>'; ?></td>
                    <td><div class="row-actions" style="display:flex;gap:6px;justify-content:flex-end">
                        <?php if (!$isDeleted): ?>
                            <a href="/admin/users/<?= ui_e(urlencode($u['id'])) ?>/edit" class="btn btn-sm">Open</a>
                        <?php else: ?>
                            <span class="hint">deleted <?= ui_e(date('j M Y', strtotime((string) $u['deleted_at']))) ?></span>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?= ui_pager($page, $perPage, $total, fn (int $p) => $uq(['page' => $p]) . '&from=' . urlencode($from) . '&to=' . urlencode($to)) ?>
    </div>
    <?php endif; ?>
</div>
<?php
admin_foot();
