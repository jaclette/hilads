<?php

declare(strict_types=1);

// Moderation › Comments (owner, 2026-12-21): what people write outside the chats, day by day. Two kinds:
// comments on Daily photos (photo_comments) and Hi answers (a city's question of the day: the chat messages
// replying to it). Same date range (Saigon days, UTC+7: the Dashboard's window) and Total / Per day switch as
// Messages; search by player or text; Delete (in the audit log). Counts: real people (no test, seed, review or
// @hilads accounts), deleted ones out, as on the Dashboard. Reported comments are under Reports.

admin_require_login();

// The daily report reads the photo comment lines (?format=report, plain text): AdminComments, the Dashboard tile's numbers.
if (($_GET['format'] ?? '') === 'report') {
    header('Content-Type: text/plain; charset=utf-8');
    echo implode("\n", AdminComments::reportLines()) . "\n";
    exit;
}

$pdo     = Database::pdo();
$self    = '/admin/comments';
$tz      = 'Asia/Ho_Chi_Minh';
$kind    = ($_GET['kind'] ?? '') === 'hi' ? 'hi' : 'photo';
$q       = trim((string) ($_GET['q'] ?? ''));
$view    = ($_GET['view'] ?? '') === 'daily' ? 'daily' : 'sum';
$page    = max(1, (int) ($_GET['page'] ?? 1));
$today   = (new DateTimeImmutable('now', new DateTimeZone($tz)))->format('Y-m-d');
$valid   = static fn ($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
$from    = $valid($_GET['from'] ?? '') ?: $today;
$to      = $valid($_GET['to'] ?? '') ?: $from;
if ($to < $from) $to = $from;
if ((strtotime($to) - strtotime($from)) / 86400 > 92) $to = (new DateTime($from))->modify('+92 days')->format('Y-m-d');
$ds      = $from . ' 00:00:00+07:00';
$de      = (new DateTime($to . ' 00:00:00', new DateTimeZone($tz)))->modify('+1 day')->format('Y-m-d H:i:s') . '+07:00';
$range   = $from === $to ? $from : "{$from} → {$to}";
$canEdit = admin_can_edit('moderation');
$team0   = ($_GET['team'] ?? '') === '1' ? '1' : null;   // the Stats block: without the team unless ?team=1
$pane    = ui_pane_stats() ? 'stats' : null;   // the page opens on the list; the tiles, charts and tables in Stats
$url     = fn (array $over = []): string => $self . '?' . http_build_query(array_filter($over + ['kind' => $kind, 'from' => $from, 'to' => $to, 'view' => $view, 'q' => $q, 'page' => $page, 'team' => $team0, 'pane' => $pane],
                                            fn ($v) => $v !== null && $v !== '' && $v !== 1));

if ($method === 'POST') {
    csrf_verify();
    $do = (string) ($_POST['do'] ?? '');
    try {
        if (!$canEdit) throw new InvalidArgumentException('Your role can only read this page.');
        if (preg_match('/^comment:(\d+)$/', $do, $m)) {
            $st = $pdo->prepare("SELECT c.id, c.body, c.photo_id, c.deleted_at, u.username FROM photo_comments c JOIN users u ON u.id = c.user_id WHERE c.id = ?");
            $st->execute([(int) $m[1]]);
            $c = $st->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('Comment not found.');
            if ($c['deleted_at'] !== null) throw new InvalidArgumentException('Already deleted.');
            $pdo->prepare("UPDATE photo_comments SET deleted_at = now() WHERE id = ? AND deleted_at IS NULL")->execute([$c['id']]);
            $pdo->prepare("UPDATE photo_comment_reports SET status = 'reviewed' WHERE comment_id = ? AND status = 'open'")->execute([$c['id']]);
            AdminAuth::log('comment.delete', 'photo_comment', (string) $c['id'], ['author' => $c['username'], 'photo' => $c['photo_id'], 'body' => $c['body']], ['deleted' => true]);
            flash_set('success', 'Comment deleted.');
        } elseif (preg_match('/^answer:([a-zA-Z0-9]+)$/', $do, $m)) {
            $st = $pdo->prepare("SELECT id, channel_id, nickname, content, deleted_at FROM messages WHERE id = ?");
            $st->execute([$m[1]]);
            $msg = $st->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('Answer not found.');
            if ($msg['deleted_at'] !== null) throw new InvalidArgumentException('Already deleted.');
            // As Messages › Delete: the app shows its "deleted" placeholder, replies keep their reference.
            $pdo->prepare("UPDATE messages SET content = '', image_url = NULL, deleted_at = now() WHERE id = ? AND deleted_at IS NULL")->execute([$msg['id']]);
            $pdo->prepare("UPDATE message_reports SET status = 'reviewed' WHERE message_id = ? AND status = 'open'")->execute([$msg['id']]);
            AdminAuth::log('message.delete', 'message', (string) $msg['id'], ['channel' => $msg['channel_id'], 'author' => $msg['nickname'], 'text' => $msg['content'], 'hi_answer' => true], ['deleted' => true]);
            flash_set('success', 'Hi answer deleted.');
        }
    } catch (InvalidArgumentException $e) {
        flash_set('error', $e->getMessage());
    }
    admin_badges_changed();
    admin_redirect($url());
}

// Opening the page clears its sidebar badge (new comments and Hi answers since the last visit).
$seenPrev = AdminSeen::markSeen('comments', admin_actor());
$seenTs   = AdminSeen::epoch($seenPrev);

$realU = "(%s IS NULL OR EXISTS (SELECT 1 FROM users ru WHERE ru.id = %s AND NOT coalesce(ru.is_fake, false) AND NOT coalesce(ru.is_demo, false)
          AND NOT coalesce(ru.is_review, false) AND ru.username IS DISTINCT FROM 'hilads'))";
$like  = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], ltrim($q, '@')) . '%';
$perPage = 100;

if ($kind === 'photo') {
    $base = "FROM photo_comments c JOIN users u ON u.id = c.user_id JOIN daily_proofs p ON p.id = c.photo_id LEFT JOIN channels ch ON ch.id = p.city_id
             WHERE c.deleted_at IS NULL AND c.created_at >= :ds::timestamptz AND c.created_at < :de::timestamptz"
          . ($q !== '' ? " AND (u.username ILIKE :q OR u.display_name ILIKE :q OR c.body ILIKE :q)" : '');
    $real = sprintf($realU, 'c.user_id', 'c.user_id');
    $rowsSql = "SELECT c.id::text AS id, c.body AS text, EXTRACT(EPOCH FROM c.created_at)::BIGINT AS ts, (c.created_at AT TIME ZONE '{$tz}')::date::text AS day,
                       c.hidden_at, u.id AS user_id, u.username, u.display_name, NOT {$real} AS test, ch.name AS city,
                       p.id AS photo_id, p.photo_url, p.moderation_status, NULL AS question, (c.user_id = p.user_id) AS own
                {$base} ORDER BY c.created_at DESC, c.id DESC";
    $dayExpr = "(c.created_at AT TIME ZONE '{$tz}')::date::text";
} else {
    $base = "FROM messages m JOIN messages qm ON qm.id = m.reply_to_id AND qm.type = 'system' AND qm.event = 'hi_question'
             JOIN channels ch ON ch.id = m.channel_id LEFT JOIN users u ON u.id = m.user_id
             WHERE m.type = 'text' AND m.deleted_at IS NULL AND m.created_at >= :ds::timestamptz AND m.created_at < :de::timestamptz"
          . ($q !== '' ? " AND (u.username ILIKE :q OR u.display_name ILIKE :q OR m.nickname ILIKE :q OR m.content ILIKE :q)" : '');
    $real = sprintf($realU, 'm.user_id', 'm.user_id');
    $rowsSql = "SELECT m.id::text AS id, m.content AS text, EXTRACT(EPOCH FROM m.created_at)::BIGINT AS ts, (m.created_at AT TIME ZONE '{$tz}')::date::text AS day,
                       NULL AS hidden_at, m.user_id, coalesce(u.username, m.nickname) AS username, u.display_name, NOT {$real} AS test,
                       CASE WHEN ch.type = 'world' THEN 'World' ELSE ch.name END AS city,
                       NULL AS photo_id, NULL AS photo_url, NULL AS moderation_status, qm.content AS question, false AS own
                {$base} ORDER BY m.created_at DESC, m.id DESC";
    $dayExpr = "(m.created_at AT TIME ZONE '{$tz}')::date::text";
}
$args = [':ds' => $ds, ':de' => $de] + ($q !== '' ? [':q' => $like] : []);
$st = $pdo->prepare("SELECT {$dayExpr} AS d, count(*) FILTER (WHERE {$real}) AS n, count(*) AS all_n {$base} GROUP BY 1 ORDER BY 1");
$st->execute($args);
$byDay = [];
$total = $listed = 0;
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $byDay[$r['d']] = (int) $r['n']; $total += (int) $r['n']; $listed += (int) $r['all_n']; }
$st = $pdo->prepare($rowsSql . " LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage));
$st->execute($args);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

// Counts of the other kind, for its tab.
$otherCount = function (string $k) use ($pdo, $ds, $de, $realU): int {
    $sql = $k === 'photo'
        ? "SELECT count(*) FROM photo_comments c WHERE c.deleted_at IS NULL AND c.created_at >= ?::timestamptz AND c.created_at < ?::timestamptz AND " . sprintf($realU, 'c.user_id', 'c.user_id')
        : "SELECT count(*) FROM messages m JOIN messages qm ON qm.id = m.reply_to_id AND qm.type = 'system' AND qm.event = 'hi_question'
           WHERE m.type = 'text' AND m.deleted_at IS NULL AND m.created_at >= ?::timestamptz AND m.created_at < ?::timestamptz AND " . sprintf($realU, 'm.user_id', 'm.user_id');
    $s = $pdo->prepare($sql);
    $s->execute([$ds, $de]);
    return (int) $s->fetchColumn();
};
$tabCounts = ['photo' => $kind === 'photo' ? $total : $otherCount('photo'), 'hi' => $kind === 'hi' ? $total : $otherCount('hi')];

admin_head('Comments');
admin_nav($self);
echo '<div class="admin-main">';
echo ui_page_head('Moderation', 'Comments', 'Comments on Daily photos and Hi answers (each city\'s question of the day), day by day. Delete what breaks the rules. Reported ones are under <a href="/admin/reports?kind=comments">Reports</a>.');
echo flash_html();
echo ui_pane_tabs('Comments', $url(['pane' => null, 'page' => 1]), $url(['pane' => 'stats', 'page' => 1]));
?>
<div class="card">
    <form class="toolbar" method="GET" action="<?= $self ?>" style="flex-wrap:wrap">
        <input type="hidden" name="kind" value="<?= ui_e($kind) ?>"><input type="hidden" name="view" value="<?= ui_e($view) ?>">
        <?= ui_tabs([
            ['Photo comments', $url(['kind' => 'photo', 'page' => 1]), $tabCounts['photo'], $kind === 'photo'],
            ['Hi answers', $url(['kind' => 'hi', 'page' => 1]), $tabCounts['hi'], $kind === 'hi'],
        ], 'What to show') ?>
        <span class="hint" style="margin:0">From</span>
        <input class="input" type="date" name="from" value="<?= ui_e($from) ?>" max="<?= $today ?>" data-autosubmit>
        <span class="hint" style="margin:0">to</span>
        <input class="input" type="date" name="to" value="<?= ui_e($to) ?>" max="<?= $today ?>" data-autosubmit>
        <a class="btn btn-sm" href="<?= ui_e($url(['from' => $today, 'to' => $today, 'page' => 1])) ?>">Today</a>
        <input class="input" type="search" name="q" value="<?= ui_e($q) ?>" placeholder="Player or text" style="width:200px">
        <button class="btn btn-sm" type="submit">Search</button>
        <?php if ($q !== ''): ?><a class="btn btn-sm btn-ghost" href="<?= ui_e($url(['q' => null, 'page' => 1])) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($pane === 'stats'): ?>
    <div style="display:flex;gap:8px;align-items:center;margin:0 0 12px;flex-wrap:wrap">
        <a class="btn btn-sm <?= $view === 'sum' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['view' => 'sum', 'page' => 1])) ?>">Total</a>
        <a class="btn btn-sm <?= $view === 'daily' ? 'btn-primary' : '' ?>" href="<?= ui_e($url(['view' => 'daily', 'page' => 1])) ?>">Per day</a>
        <span class="hint" style="margin:0 0 0 8px"><b><?= number_format($total) ?></b> <?= $kind === 'photo' ? ($total === 1 ? 'comment' : 'comments') : ($total === 1 ? 'Hi answer' : 'Hi answers') ?> · <?= ui_e($range) ?> · Saigon days, midnight to midnight (UTC+7), the Dashboard's window · real people, deleted ones out<?= $listed > $total ? ' (' . number_format($listed - $total) . ' from test accounts listed, marked test, not counted)' : '' ?></span>
    </div>

    <?php if ($kind === 'photo') require __DIR__ . '/_comment_stats.php'; ?>

    <?php if ($view === 'daily' && $byDay !== []): $max = max(1, ...array_values($byDay)); ?>
    <div class="table-wrapper" style="margin-bottom:16px"><table class="data">
        <thead><tr><th style="width:130px">Day</th><th>Count</th></tr></thead><tbody>
        <?php for ($d = $from; $d <= $to; $d = gmdate('Y-m-d', strtotime("{$d} 12:00:00 UTC") + 86400)): $c = $byDay[$d] ?? 0; ?>
            <tr><td><?= ui_e($d) ?></td><td><div style="display:flex;align-items:center;gap:8px"><span style="display:inline-block;height:10px;border-radius:3px;background:var(--brand);width:<?= max(2, (int) round(240 * $c / $max)) ?>px"></span><b><?= number_format($c) ?></b></div></td></tr>
        <?php endfor; ?>
        </tbody></table></div>
    <?php endif; ?>

    <?php else: /* the list, newest first */ ?>
    <p class="hint" style="margin:0 0 10px"><b><?= number_format($total) ?></b> <?= $kind === 'photo' ? ($total === 1 ? 'comment' : 'comments') : ($total === 1 ? 'Hi answer' : 'Hi answers') ?> · <?= ui_e($range) ?> (Saigon days) · newest first<?= $kind === 'photo' ? ' · <span class="badge b-mute">by the photo\'s author</span> written on their own photo · <span class="badge b-mute">emoji only</span> no word in it' : '' ?></p>
    <?php if ($rows === []): ?>
        <?= ui_empty($kind === 'photo' ? 'No photo comment' : 'No Hi answer', $q !== '' ? 'Nothing matches this search.' : 'Nothing written in this range.') ?>
    <?php else: ?>
    <form method="POST" action="<?= ui_e($url()) ?>">
        <?= csrf_input() ?>
        <div class="table-wrapper"><table class="data">
            <thead><tr><?php if ($kind === 'photo'): ?><th class="thumb-cell">Photo</th><?php endif; ?><th>Player</th><th>City</th><th><?= $kind === 'photo' ? 'Comment' : 'Answer' ?></th><th>When</th><th></th></tr></thead>
            <tbody>
            <?php $lastDay = null; foreach ($rows as $r):
                if ($view === 'daily' && $r['day'] !== $lastDay): $lastDay = $r['day']; ?>
                <tr><td colspan="<?= $kind === 'photo' ? 6 : 5 ?>" style="background:var(--surface-2);font-weight:600"><?= ui_e($r['day']) ?> · <?= number_format($byDay[$r['day']] ?? 0) ?></td></tr>
            <?php endif;
                $isNew = $seenTs > 0 && (int) $r['ts'] > $seenTs; ?>
                <tr>
                    <?php if ($kind === 'photo'): ?>
                    <td class="thumb-cell"><?php if ($r['moderation_status'] === 'removed'): ?><div class="thumb" style="display:flex;align-items:center;justify-content:center;font-size:11px;text-align:center;color:var(--muted,#888)">Photo removed</div>
                        <?php else: ?><a href="<?= ui_e('/admin/photos?tab=all&source=daily&q=' . rawurlencode((string) $r['photo_id'])) ?>" title="The photo in Moderation › Photos"><img class="thumb" src="<?= ui_e(R2Uploader::thumbProxy($r['photo_url']) ?? (string) $r['photo_url']) ?>" alt="" loading="lazy"></a><?php endif; ?></td>
                    <?php endif; ?>
                    <td><div class="who"><b><?php if ($r['user_id']): ?><a href="/admin/users/<?= rawurlencode((string) $r['user_id']) ?>/edit" style="color:var(--text)">@<?= ui_e($r['username'] ?? '') ?></a><?php else: ?><?= ui_e($r['username'] ?? 'guest') ?><?php endif; ?></b>
                        <span><?= $r['user_id'] ? '' : 'guest' ?><?= DailyProofRepository::bool($r['test']) ? ' <span class="badge b-mute">test</span>' : '' ?><?= $isNew ? ' <span class="badge b-info">new</span>' : '' ?><?= DailyProofRepository::bool($r['own']) ? ' <span class="badge b-mute" title="Written by the photo\'s own author">by the author</span>' : '' ?><?= ui_emoji_only((string) $r['text']) ? ' <span class="badge b-mute" title="No word in it">emoji only</span>' : '' ?></span></div></td>
                    <td><?= ui_e((string) ($r['city'] ?? '–')) ?></td>
                    <td style="max-width:460px"><?= nl2br(ui_e((string) $r['text'])) ?>
                        <?php if ($r['hidden_at']): ?><div><span class="badge b-bad dot">Hidden by reports</span></div><?php endif; ?>
                        <?php if ($r['question']): ?><div class="hint" style="margin-top:3px">To: <?= ui_e(mb_strimwidth((string) $r['question'], 0, 120, '…')) ?></div><?php endif; ?></td>
                    <td title="<?= ui_e(ui_when((int) $r['ts'])) ?>" style="white-space:nowrap"><?= ui_e(ui_ago((int) $r['ts'])) ?></td>
                    <td><?php if ($canEdit): ?><button class="btn btn-sm btn-danger" name="do" value="<?= $kind === 'photo' ? 'comment' : 'answer' ?>:<?= ui_e($r['id']) ?>"
                            data-confirm="Delete this <?= $kind === 'photo' ? 'comment' : 'Hi answer' ?>?" data-confirm-text="It disappears from the app at once." data-confirm-button="Delete">Delete</button><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </form>
    <?= ui_pager($page, $perPage, $listed, fn (int $p) => $url(['page' => $p])) ?>
    <?php endif; ?>
    <?php endif; ?>
</div>
</div>
<?php
admin_foot();
