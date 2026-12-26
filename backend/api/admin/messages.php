<?php

declare(strict_types=1);

admin_require_login();

$pdo = Database::pdo();

// Channel-type vocabulary. channels.type is one of these four; channels.name
// holds the human label (city name / event title / hangout title / challenge
// title) and channels.id === messages.channel_id for every type (city =
// "city_<n>", the rest = hex), so one query spans them all.
$TYPE_LABELS = [
    'city'      => 'City',
    'world'     => 'World',
    'event'     => 'Hi plan',
    'topic'     => 'Hi now',
    'challenge' => 'Challenge',
];
$TYPE_BADGE = [
    'city'      => 'b-info',
    'world'     => 'b-ok',
    'event'     => 'b-warn',
    'topic'     => 'b-violet',
    'challenge' => 'b-mute',
];
$TYPE_LABELS['challenge'] = 'Old challenge';

$search  = trim($_GET['q'] ?? '');
$typeF   = $_GET['type'] ?? 'all';
$channel = trim($_GET['channel'] ?? '');

// ── Date range: Saigon days (UTC+7), the Dashboard's window. Back-compat: legacy ?date= → from=to=date. ──
// "Today" is the Saigon date (was the server's UTC date: from 00:00 to 07:00 Saigon it opened on the day before).
$today  = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
$valid  = static fn($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
$legacy = $valid($_GET['date'] ?? '');
$fromRaw = $valid($_GET['from'] ?? '');
$toRaw   = $valid($_GET['to']   ?? '');
$rangeExplicit = ($fromRaw !== '' || $toRaw !== '' || $legacy !== '');
$from = $fromRaw ?: ($legacy ?: $today);
$to   = $toRaw   ?: ($legacy ?: $from);
if ($to < $from) { $to = $from; }
if ((strtotime($to) - strtotime($from)) / 86400 > 92) {
    $to = (new DateTime($from))->modify('+92 days')->format('Y-m-d');
}
$view = (($_GET['view'] ?? '') === 'daily') ? 'daily' : 'sum';
$ds = $from . ' 00:00:00+07:00';
$de = (new DateTime($to . ' 00:00:00', new DateTimeZone('Asia/Ho_Chi_Minh')))
          ->modify('+1 day')->format('Y-m-d H:i:s') . '+07:00';
$rangeLabel = $from === $to ? $from : "$from → $to";

$PALETTE = ['#FF7A3C','#3b82f6','#22c55e','#a855f7','#eab308','#ec4899',
            '#14b8a6','#f97316','#8b5cf6','#06b6d4','#ef4444','#84cc16'];

// The sidebar badge (new city and World messages since my last visit) resets when the page opens.
$seenTs = AdminSeen::epoch(AdminSeen::markSeen('messages', admin_actor()));
// The counts below are the Dashboard's: real people only (no test, seed, review or @hilads accounts), deleted messages out.
$REAL = AdminDashboard::REAL_PERSON . ' AND m.deleted_at IS NULL';

admin_head('Messages');
admin_nav('/admin/messages');
?>
<div class="admin-main">
<?php if ($channel !== ''):
    // ── Channel mode: list a single channel's messages ──────────────────────
    $chStmt = $pdo->prepare("SELECT id, type, name, status FROM channels WHERE id = :id");
    $chStmt->execute([':id' => $channel]);
    $ch = $chStmt->fetch();

    if (!$ch) {
        echo '<h1 class="page-title">Channel not found</h1>';
        echo flash_html();
        echo '<p style="margin-top:12px"><a href="/admin/messages" class="btn btn-secondary btn-sm">← Back</a></p>';
        echo '</div>';
        admin_foot();
        return;
    }

    $typeLabel = $TYPE_LABELS[$ch['type']] ?? $ch['type'];
    $badgeCol  = $TYPE_BADGE[$ch['type']] ?? 'b-mute';

    // Date scoping applied only when a range was explicitly passed (opened from
    // the city-activity view). Search → channel keeps the full history.
    $dateFilter = '';
    $dateBinds  = [];
    if ($rangeExplicit) {
        $dateFilter = " AND created_at >= :ds::timestamptz AND created_at < :de::timestamptz";
        $dateBinds  = [':ds' => $ds, ':de' => $de];
    }

    $perPage = 200;
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $offset  = ($page - 1) * $perPage;

    $cntStmt = $pdo->prepare("
        SELECT COUNT(*) FROM messages
        WHERE channel_id = :cid AND type IN ('text', 'image')$dateFilter
    ");
    $cntStmt->execute([':cid' => $channel] + $dateBinds);
    $total = (int) $cntStmt->fetchColumn();
    $pages = (int) ceil($total / $perPage);

    $mStmt = $pdo->prepare("
        SELECT id, nickname, user_id, guest_id, content, image_url,
               EXTRACT(EPOCH FROM created_at)::INTEGER AS created_ts,
               deleted_at, to_jsonb(messages.*)->>'world_thread' AS world_thread
        FROM messages
        WHERE channel_id = :cid AND type IN ('text', 'image')$dateFilter
        ORDER BY created_at DESC
        LIMIT :lim OFFSET :off
    ");
    $mStmt->bindValue(':cid', $channel);
    foreach ($dateBinds as $k => $v) { $mStmt->bindValue($k, $v); }
    $mStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $mStmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $mStmt->execute();
    $messages = $mStmt->fetchAll();

    $backHref = $rangeExplicit
        ? '/admin/messages?from=' . urlencode($from) . '&to=' . urlencode($to) . '&view=' . urlencode($view)
        : '/admin/messages?q=' . urlencode($search) . '&type=' . urlencode($typeF);
    ?>
    <?= ui_page_head('Moderation › Messages', (string) ($ch['name'] ?? '(untitled)'),
        '<span class="badge ' . $badgeCol . '">' . ui_e($typeLabel) . '</span> ' . number_format($total) . ' messages'
        . ($rangeExplicit ? ' · ' . ui_e($rangeLabel) : '') . ' · <span class="mono faint">' . ui_e($ch['id']) . '</span>',
        '<a href="' . ui_e($backHref) . '" class="btn">Back</a>') ?>
    <?= flash_html() ?>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th style="width:120px">When</th>
                    <th style="width:200px">From</th>
                    <th>Message</th>
                    <th style="width:220px"></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($messages)): ?>
                <tr><td colspan="4" class="no-results">No messages<?php if ($rangeExplicit): ?> in this range<?php endif; ?>.</td></tr>
            <?php else: foreach ($messages as $msg):
                $isDeleted = !empty($msg['deleted_at']);
                $who = $msg['nickname'] ?: '(no name)';
                if ($msg['user_id'] !== null) {
                    $idBadge = '<span class="badge b-info" title="' . htmlspecialchars($msg['user_id'], ENT_QUOTES) . '">Player</span>';
                } elseif ($msg['guest_id'] !== null) {
                    $idBadge = '<span class="badge b-warn" title="' . htmlspecialchars($msg['guest_id'], ENT_QUOTES) . '">Guest</span>';
                } else {
                    $idBadge = '';
                }
                ?>
                <tr<?= $isDeleted ? ' style="opacity:0.45"' : '' ?>>
                    <td style="color:var(--muted);white-space:nowrap" title="<?= ui_e(ui_when((int) $msg['created_ts'])) ?>"><?= ui_e(ui_ago((int) $msg['created_ts'])) ?></td>
                    <td class="td-clip"><?= $idBadge ?> <span style="color:var(--muted)"><?= htmlspecialchars($who, ENT_QUOTES) ?></span></td>
                    <td>
                        <?php if ($isDeleted): ?>
                            <span class="faint" style="font-style:italic">Deleted</span>
                        <?php else: ?>
                            <?php if (!empty($msg['content'])): ?>
                                <span style="color:var(--text);white-space:pre-wrap"><?= htmlspecialchars($msg['content'], ENT_QUOTES) ?></span>
                                <?php if (!empty($msg['world_thread'])): ?><span class="badge b-mute" title="A Hi answer (or a reply under one): the same message also shows in the World chat">Also in World</span><?php endif; ?>
                            <?php endif; ?>
                            <?php if (!empty($msg['image_url'])): ?>
                                <a href="<?= htmlspecialchars($msg['image_url'], ENT_QUOTES) ?>" target="_blank" rel="noopener" style="margin-left:6px">Photo</a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php
                        // Shared context inputs (CSRF + where-to-return) for both
                        // the soft and hard delete forms on this row.
                        $ctx = csrf_input()
                            . '<input type="hidden" name="channel" value="' . htmlspecialchars($channel, ENT_QUOTES) . '">'
                            . '<input type="hidden" name="q" value="' . htmlspecialchars($search, ENT_QUOTES) . '">'
                            . '<input type="hidden" name="type" value="' . htmlspecialchars($typeF, ENT_QUOTES) . '">'
                            . '<input type="hidden" name="from" value="' . htmlspecialchars($rangeExplicit ? $from : '', ENT_QUOTES) . '">'
                            . '<input type="hidden" name="to" value="' . htmlspecialchars($rangeExplicit ? $to : '', ENT_QUOTES) . '">'
                            . '<input type="hidden" name="view" value="' . htmlspecialchars($view, ENT_QUOTES) . '">'
                            . '<input type="hidden" name="page" value="' . (int) $page . '">';
                        ?>
                        <div class="td-actions">
                            <?php if (!$isDeleted): ?>
                                <form method="POST" action="/admin/messages/<?= urlencode($msg['id']) ?>/delete"
                                      data-confirm="Delete this message?" data-confirm-text="The chat shows it as deleted for everyone. Replies to it stay readable." data-confirm-button="Delete">
                                    <?= $ctx ?>
                                    <button type="submit" class="btn btn-sm">Delete</button>
                                </form>
                            <?php endif; ?>
                            <form method="POST" action="/admin/messages/<?= urlencode($msg['id']) ?>/hard-delete"
                                  data-confirm="Erase this message for good?" data-confirm-text="The message and its reactions are removed from the database, with no trace in the chat. Can't be undone. Use Delete unless you must erase it (for example personal data)." data-confirm-button="Erase for good">
                                <?= $ctx ?>
                                <button type="submit" class="btn btn-danger btn-sm" title="Remove it from the database">Erase</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($pages > 1): ?>
        <div class="pagination">
            <?php $qs = 'channel=' . urlencode($channel) . '&q=' . urlencode($search) . '&type=' . urlencode($typeF)
                      . '&from=' . urlencode($rangeExplicit ? $from : '') . '&to=' . urlencode($rangeExplicit ? $to : '') . '&view=' . urlencode($view); ?>
            <?php if ($page > 1): ?>
                <a href="?<?= $qs ?>&page=<?= $page - 1 ?>">← Prev</a>
                <span class="sep">|</span>
            <?php endif; ?>
            <span>Page <span class="current"><?= $page ?></span> of <?= $pages ?></span>
            <?php if ($page < $pages): ?>
                <span class="sep">|</span>
                <a href="?<?= $qs ?>&page=<?= $page + 1 ?>">Next →</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

<?php elseif ($search !== ''):
    // ── Search mode: find channels by name across all four types ────────────
    $where  = ["c.type IN ('city','world','event','topic','challenge')"];
    $params = [];
    $where[]          = '(c.name ILIKE :q OR c.id = :exact)';
    $params[':q']     = '%' . $search . '%';
    $params[':exact'] = $search;
    if (isset($TYPE_LABELS[$typeF])) {
        $where[]       = 'c.type = :tf';
        $params[':tf'] = $typeF;
    }
    $whereClause = 'WHERE ' . implode(' AND ', $where);

    $stmt = $pdo->prepare("
        SELECT c.id, c.type, c.name, c.status, c.updated_at
        FROM channels c
        $whereClause
        ORDER BY c.updated_at DESC NULLS LAST
        LIMIT 80
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    ?>
    <?= ui_page_head('Moderation', 'Messages', 'Find a chat by its name, open it and delete any message. Reported messages are under <a href="/admin/reports?kind=messages">Reports</a>.') ?>
    <?php $hiladsNew = class_exists('AdminHiladsInbox') ? AdminHiladsInbox::unreadCount() : 0; ?>
    <div class="card card-pad" style="margin-bottom:14px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <strong>Private messages to @hilads</strong>
        <?= $hiladsNew > 0 ? '<span class="badge b-info">' . $hiladsNew . ' new</span>' : '<span class="daily-muted">nothing new</span>' ?>
        <a class="btn btn-sm" href="/admin/messages/hilads">Open and answer as @hilads</a>
    </div>

    <?= flash_html() ?>

    <?php include __DIR__ . '/_messages_search_form.php'; ?>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th style="width:110px">Type</th>
                    <th>Name</th>
                    <th style="width:90px">Status</th>
                    <th style="width:130px">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($rows)): ?>
                <tr><td colspan="4" class="no-results">No channels match “<?= htmlspecialchars($search, ENT_QUOTES) ?>”.</td></tr>
            <?php else: foreach ($rows as $r):
                $typeLabel = $TYPE_LABELS[$r['type']] ?? $r['type'];
                $badgeCol  = $TYPE_BADGE[$r['type']] ?? 'b-mute';
                ?>
                <tr>
                    <td><span class="badge <?= $badgeCol ?>"><?= htmlspecialchars($typeLabel, ENT_QUOTES) ?></span></td>
                    <td class="td-clip" title="<?= htmlspecialchars($r['name'] ?? '', ENT_QUOTES) ?>">
                        <strong><?= htmlspecialchars($r['name'] ?? '(untitled)', ENT_QUOTES) ?></strong>
                        <span class="td-mono" style="color:var(--faint);display:block;font-size:11px"><?= htmlspecialchars($r['id'], ENT_QUOTES) ?></span>
                    </td>
                    <td>
                        <?php if ($r['status'] === 'deleted'): ?>
                            <span class="badge badge-deleted">Deleted</span>
                        <?php else: ?>
                            <span class="badge badge-active">Active</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a href="/admin/messages?channel=<?= urlencode($r['id']) ?>&q=<?= urlencode($search) ?>&type=<?= urlencode($typeF) ?>" class="btn btn-sm">Open</a>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

<?php else:
    // ── Default (owner, 2026-12-26): the feed of the latest public messages first; the numbers in the Stats tab. ──
    $hiladsNew = class_exists('AdminHiladsInbox') ? AdminHiladsInbox::unreadCount() : 0;
    $paneQs = fn (?string $pane) => '/admin/messages?' . http_build_query(array_filter(['pane' => $pane, 'from' => $from, 'to' => $to]));
    ?>
    <?= ui_page_head('Moderation', 'Messages', 'The latest public messages in every chat. Delete what breaks the rules. Reported ones are under <a href="/admin/reports?kind=messages">Reports</a> · <a href="/admin/messages/hilads">Private messages to @hilads</a>' . ($hiladsNew > 0 ? ' <span class="badge b-info">' . $hiladsNew . ' new</span>' : '')) ?>
    <?= flash_html() ?>
    <?= ui_pane_tabs('Feed', $paneQs(null), $paneQs('stats')) ?>
    <?php if (!ui_pane_stats()): include __DIR__ . '/_messages_feed.php'; else: ?>

    <?php include __DIR__ . '/_messages_stats.php'; ?>

    <h2 style="margin:20px 0 8px">Find a chat</h2>
    <?php include __DIR__ . '/_messages_search_form.php'; ?>

    <!-- Range + view controls -->
    <form method="GET" action="/admin/messages" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px">
        <span style="color:var(--faint);font-size:13px;font-weight:600">From</span>
        <input type="date" name="from" value="<?= htmlspecialchars($from, ENT_QUOTES) ?>" max="<?= $today ?>"
               onchange="this.form.submit()" onclick="if(this.showPicker)this.showPicker()"
               style="background:var(--surface);border:1px solid var(--line);color:var(--text);border-radius:6px;padding:6px 8px;font-size:13px">
        <span style="color:var(--faint);font-size:13px;font-weight:600">to</span>
        <input type="date" name="to" value="<?= htmlspecialchars($to, ENT_QUOTES) ?>" max="<?= $today ?>"
               onchange="this.form.submit()" onclick="if(this.showPicker)this.showPicker()"
               style="background:var(--surface);border:1px solid var(--line);color:var(--text);border-radius:6px;padding:6px 8px;font-size:13px">
        <input type="hidden" name="view" value="<?= htmlspecialchars($view, ENT_QUOTES) ?>"><input type="hidden" name="pane" value="stats">
        <a href="/admin/messages?pane=stats&from=<?= $today ?>&to=<?= $today ?>&view=<?= htmlspecialchars($view, ENT_QUOTES) ?>" class="btn btn-secondary btn-sm">Today</a>
    </form>

    <div style="display:flex;gap:8px;margin-bottom:16px">
        <?php
        $viewOpts = ['sum' => 'Total', 'daily' => 'Per day'];
        foreach ($viewOpts as $vk => $vlabel):
            $active = $view === $vk;
            $href = '/admin/messages?pane=stats&from=' . urlencode($from) . '&to=' . urlencode($to) . '&view=' . $vk;
        ?>
            <a href="<?= $href ?>" class="btn btn-sm <?= $active ? 'btn-primary' : '' ?>"><?= $vlabel ?></a>
        <?php endforeach; ?>
    </div>

    <?php
    // What people wrote in the range, as tiles (owner, 2026-12-21): the same counts as the Dashboard's "Messages"
    // (real people, deleted messages out), split so the four add up to it. Hi answers are city chat messages, counted
    // once, in their own tile; "City and World chats" are every other chat message (with Hi plans and Hi now).
    // Private messages: a count only, their text is never shown in Admin.
    $realU = "(%s IS NULL OR EXISTS (SELECT 1 FROM users u WHERE u.id = %s AND NOT coalesce(u.is_fake, false) AND NOT coalesce(u.is_demo, false)
              AND NOT coalesce(u.is_review, false) AND u.username IS DISTINCT FROM 'hilads'))";
    $tiles = ['chats' => 0, 'comments' => 0, 'hi' => 0, 'private' => 0];
    try {
        $st = $pdo->prepare("SELECT count(*) AS n, count(*) FILTER (WHERE EXISTS (SELECT 1 FROM messages qm WHERE qm.id = m.reply_to_id AND qm.type = 'system' AND qm.event = 'hi_question')) AS hi
                             FROM messages m JOIN channels ch ON ch.id = m.channel_id
                             WHERE m.type IN ('text', 'image') AND {$REAL} AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz");
        $st->execute([':ds' => $ds, ':de' => $de]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        $tiles['hi']    = (int) $c['hi'];
        $tiles['chats'] = (int) $c['n'] - $tiles['hi'];
        $st = $pdo->prepare("SELECT count(*) FROM conversation_messages cm WHERE cm.deleted_at IS NULL AND cm.created_at >= :ds::timestamptz AND cm.created_at < :de::timestamptz AND "
                            . sprintf($realU, 'cm.sender_id', 'cm.sender_id'));
        $st->execute([':ds' => $ds, ':de' => $de]);
        $tiles['private'] = (int) $st->fetchColumn();
        $st = $pdo->prepare("SELECT count(*) FROM photo_comments c WHERE c.deleted_at IS NULL AND c.hidden_at IS NULL AND c.created_at >= :ds::timestamptz AND c.created_at < :de::timestamptz AND "
                            . sprintf($realU, 'c.user_id', 'c.user_id'));
        $st->execute([':ds' => $ds, ':de' => $de]);
        $tiles['comments'] = (int) $st->fetchColumn();
    } catch (\Throwable) { /* older schema */ }
    $commentsHref = '/admin/comments?from=' . urlencode($from) . '&to=' . urlencode($to);
    $nf = static fn (int $v): string => number_format($v);
    ?>
    <h2 style="margin:20px 0 4px">Everything written, as on the Dashboard</h2>
    <p class="hint" style="margin:0 0 8px">These five add up to the Dashboard's "Messages" (real people, the team included, @hilads out). Each message is in one tile only: a Hi answer is counted in "Hi answers", not again in its chat.</p>
    <div class="grid kpis kpis-5" style="margin-bottom:6px">
        <div class="card kpi kpi-total" title="Chats + photo comments + Hi answers + private messages: the Dashboard's Messages for the same days">
            <div class="label">Total, as on the Dashboard</div><div class="value num"><?= $nf(array_sum($tiles)) ?></div></div>
        <div class="card kpi" title="Messages and photos in the World chat, city chats, Hi plans and Hi now, Hi answers left out (they have their own tile)">
            <div class="label">Chat messages (World, cities, Hi plans, Hi now)</div><div class="value num"><?= $nf($tiles['chats']) ?></div><div class="tile-note">Hi answers not in it</div></div>
        <div class="card kpi">
            <div class="label">Photo comments</div><div class="value num"><?= $nf($tiles['comments']) ?></div><div class="tile-note"><a href="<?= htmlspecialchars($commentsHref, ENT_QUOTES) ?>">Open Comments</a></div></div>
        <div class="card kpi" title="Replies to a city's question of the day">
            <div class="label">Hi answers</div><div class="value num"><?= $nf($tiles['hi']) ?></div><div class="tile-note">in their city chats · <a href="<?= htmlspecialchars($commentsHref . '&kind=hi', ENT_QUOTES) ?>">Open Comments</a></div></div>
        <div class="card kpi">
            <div class="label">Private messages</div><div class="value num"><?= $nf($tiles['private']) ?></div><div class="tile-note">count only, text never shown</div></div>
    </div>
    <p style="color:var(--faint);font-size:13px;margin:0 0 16px">Days are Saigon days, midnight to midnight (UTC+7). Real people only, deleted messages left out.</p>

    <?php
    // 🌍 World channel card - a single global channel (type='world'), not a city,
    // so it never appears in the per-city breakdown below. Surface it here so the
    // admin can open and moderate World messages.
    $wStmt = $pdo->prepare("
        SELECT COUNT(*) AS cnt, MAX(m.created_at) AS last_at
        FROM messages m
        WHERE m.channel_id = 'world' AND m.type IN ('text', 'image') AND {$REAL}
          AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz
    ");
    $wStmt->execute([':ds' => $ds, ':de' => $de]);
    $world     = $wStmt->fetch();
    $worldLast = !empty($world['last_at']) ? strtotime($world['last_at']) : 0;
    $worldHref = '/admin/messages?channel=world&from=' . urlencode($from) . '&to=' . urlencode($to);
    ?>
    <div class="table-wrapper" style="margin-bottom:16px">
        <table><tbody>
            <tr>
                <td>
                    <span class="badge b-ok">World</span>
                    <strong style="margin-left:4px">World channel</strong>
                    <span style="color:var(--faint);font-size:12px;margin-left:6px">everyone, all cities</span>
                </td>
                <td style="width:180px"><strong style="color:var(--text);font-size:15px"><?= number_format((int) ($world['cnt'] ?? 0)) ?></strong> <span style="color:var(--faint);font-size:12px">messages in the World chat</span></td>
                <td style="width:150px;color:var(--faint);white-space:nowrap"><?= $worldLast ? date('M d, H:i', $worldLast) : '-' ?></td>
                <td style="width:130px"><a href="<?= $worldHref ?>" class="btn btn-sm">Open</a></td>
            </tr>
        </tbody></table>
    </div>

    <?php
    if ($view === 'daily'):
        $stmt = $pdo->prepare("
            SELECT c.id, c.name,
                   (m.created_at AT TIME ZONE 'Asia/Ho_Chi_Minh')::date AS day,
                   COUNT(m.id) AS cnt
            FROM channels c
            JOIN messages m ON m.channel_id = c.id
            WHERE c.type = 'city'
              AND m.type IN ('text', 'image') AND {$REAL}
              AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz
            GROUP BY c.id, c.name, day
        ");
        $stmt->execute([':ds' => $ds, ':de' => $de]);
        $rows = $stmt->fetchAll();

        $daily = []; $dayTotals = []; $cityTotals = []; $cityName = [];
        foreach ($rows as $r) {
            $cid = $r['id']; $day = $r['day']; $cnt = (int) $r['cnt'];
            $daily[$day][$cid] = $cnt;
            $dayTotals[$day]   = ($dayTotals[$day] ?? 0) + $cnt;
            $cityTotals[$cid]  = ($cityTotals[$cid] ?? 0) + $cnt;
            $cityName[$cid]    = $r['name'];
        }
        arsort($cityTotals);
        $cityColor = [];
        $i = 0;
        foreach ($cityTotals as $cid => $t) { $cityColor[$cid] = $PALETTE[$i % count($PALETTE)]; $i++; }
        $maxDayTotal = $dayTotals ? max($dayTotals) : 0;
        $grandTotal  = array_sum($cityTotals);
        ?>
        <h2 style="margin:20px 0 4px">City chats, per day</h2>
        <p style="color:var(--faint);font-size:13px;margin:0 0 12px"><?= count($cityTotals) ?> cities · <?= number_format($grandTotal) ?> messages in city chats, Hi answers included (they are written in a city chat), the World chat apart · <?= htmlspecialchars($rangeLabel, ENT_QUOTES) ?> (UTC+7)</p>

        <?php if (empty($cityTotals)): ?>
            <p class="no-results" style="padding:30px 0">No city messages in this range.</p>
        <?php else:
            $legendHref = static fn(string $id): string =>
                '/admin/messages?channel=' . urlencode($id) . '&from=' . urlencode($from) . '&to=' . urlencode($to);
            $segHref = static fn(string $id, string $day): string =>
                '/admin/messages?channel=' . urlencode($id) . '&from=' . urlencode($day) . '&to=' . urlencode($day);
            include __DIR__ . '/_daily_stacked_chart.php';
        endif; ?>

    <?php else:
        $cityStmt = $pdo->prepare("
            SELECT c.id, c.name,
                   COUNT(m.id)        AS cnt,
                   MAX(m.created_at)  AS last_at
            FROM channels c
            JOIN messages m ON m.channel_id = c.id
            WHERE c.type = 'city'
              AND m.type IN ('text', 'image') AND {$REAL}
              AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz
            GROUP BY c.id, c.name
            ORDER BY cnt DESC, c.name ASC
        ");
        $cityStmt->execute([':ds' => $ds, ':de' => $de]);
        $cities = $cityStmt->fetchAll();
        $totalMsgs = 0;
        foreach ($cities as $r) { $totalMsgs += (int) $r['cnt']; }
        $barColors = [];
        $i = 0;
        foreach ($cities as $r) { $barColors[$r['id']] = $PALETTE[$i % count($PALETTE)]; $i++; }
        ?>
        <h2 style="margin:20px 0 4px">City chats</h2>
        <p style="color:var(--faint);font-size:13px;margin:0 0 12px"><?= count($cities) ?> cities · <?= number_format($totalMsgs) ?> messages in city chats, Hi answers included (they are written in a city chat), the World chat apart · <?= htmlspecialchars($rangeLabel, ENT_QUOTES) ?> (UTC+7)</p>

        <?php
        $chartLink = static fn(string $id): string =>
            '/admin/messages?channel=' . urlencode($id) . '&from=' . urlencode($from) . '&to=' . urlencode($to);
        include __DIR__ . '/_city_bar_chart.php';
        ?>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr><th>City</th><th style="width:120px">Messages</th><th style="width:150px">Last activity</th><th style="width:130px">Actions</th></tr>
                </thead>
                <tbody>
                <?php if (empty($cities)): ?>
                    <tr><td colspan="4" class="no-results">No city had messages in this range.</td></tr>
                <?php else: foreach ($cities as $c):
                    $lastTs = $c['last_at'] ? strtotime($c['last_at']) : 0;
                    ?>
                    <tr>
                        <td>
                            <span style="width:10px;height:10px;border-radius:3px;background:<?= $barColors[$c['id']] ?>;display:inline-block;margin-right:6px"></span>
                            <strong><?= htmlspecialchars($c['name'] ?? '(untitled)', ENT_QUOTES) ?></strong>
                        </td>
                        <td><strong style="color:var(--text);font-size:15px"><?= number_format((int) $c['cnt']) ?></strong></td>
                        <td style="color:var(--faint);white-space:nowrap"><?= $lastTs ? date('M d, H:i', $lastTs) : '-' ?></td>
                        <td><a href="/admin/messages?channel=<?= urlencode($c['id']) ?>&from=<?= urlencode($from) ?>&to=<?= urlencode($to) ?>" class="btn btn-sm">Open</a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php
    // ── Hi plan / Hi now / Challenge activity ───────────────────────────────
    // The per-city breakdown above only covers type='city'. Event (Hi plan),
    // topic (Hi now) and challenge channels are their OWN channels with their
    // own messages, so surface the ones active in this range here too - same
    // open-and-moderate flow (click "View messages" → single-channel view).
    $subStmt = $pdo->prepare("
        SELECT c.id, c.type, c.name,
               COUNT(m.id)       AS cnt,
               MAX(m.created_at) AS last_at
        FROM channels c
        JOIN messages m ON m.channel_id = c.id
        WHERE c.type IN ('event','topic','challenge')
          AND m.type IN ('text','image') AND {$REAL}
          AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz
        GROUP BY c.id, c.type, c.name
        ORDER BY cnt DESC, c.name ASC
        LIMIT 200
    ");
    $subStmt->execute([':ds' => $ds, ':de' => $de]);
    $subs     = $subStmt->fetchAll();
    $subTotal = 0;
    foreach ($subs as $r) { $subTotal += (int) $r['cnt']; }
    ?>
    <h2 style="margin:28px 0 4px">Hi plans, Hi now and old challenges</h2>
    <p style="color:var(--faint);font-size:13px;margin:0 0 12px"><?= count($subs) ?> channels · <?= number_format($subTotal) ?> messages · <?= htmlspecialchars($rangeLabel, ENT_QUOTES) ?> (UTC+7)</p>
    <div class="table-wrapper">
        <table>
            <thead>
                <tr><th style="width:110px">Type</th><th>Name</th><th style="width:120px">Messages</th><th style="width:150px">Last activity</th><th style="width:130px">Actions</th></tr>
            </thead>
            <tbody>
            <?php if (empty($subs)): ?>
                <tr><td colspan="5" class="no-results">No message in a Hi plan, Hi now or old challenge in this range.</td></tr>
            <?php else: foreach ($subs as $c):
                $lastTs = $c['last_at'] ? strtotime($c['last_at']) : 0;
                $tLabel = $TYPE_LABELS[$c['type']] ?? $c['type'];
                $tBadge = $TYPE_BADGE[$c['type']] ?? 'b-mute';
                ?>
                <tr>
                    <td><span class="badge <?= $tBadge ?>"><?= htmlspecialchars($tLabel, ENT_QUOTES) ?></span></td>
                    <td class="td-clip" title="<?= htmlspecialchars($c['name'] ?? '', ENT_QUOTES) ?>"><strong><?= htmlspecialchars($c['name'] ?? '(untitled)', ENT_QUOTES) ?></strong></td>
                    <td><strong style="color:var(--text);font-size:15px"><?= number_format((int) $c['cnt']) ?></strong></td>
                    <td style="color:var(--faint);white-space:nowrap"><?= $lastTs ? date('M d, H:i', $lastTs) : '-' ?></td>
                    <td><a href="/admin/messages?channel=<?= urlencode($c['id']) ?>&from=<?= urlencode($from) ?>&to=<?= urlencode($to) ?>" class="btn btn-sm">Open</a></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php endif; /* Stats pane */ ?>
<?php endif; ?>
</div>
<?php
admin_foot();
