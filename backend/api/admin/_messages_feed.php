<?php
// Admin › Messages › Feed (owner, 2026-12-26): the latest public messages across every chat, newest first, the page's
// first view. AdminMessages. Expects $from, $to, $today, $seenTs in scope. Private messages never appear here.
declare(strict_types=1);

$fKind  = isset(AdminMessages::KINDS[$_GET['kind'] ?? '']) ? (string) $_GET['kind'] : '';
$fCity  = trim((string) ($_GET['city'] ?? ''));
$fText  = trim((string) ($_GET['s'] ?? ''));
$fTeam  = ($_GET['team'] ?? '') === '1';           // "Without the team" is the default
$fLimit = max(AdminMessages::PER_PAGE, min(1000, (int) ($_GET['limit'] ?? AdminMessages::PER_PAGE)));
$feedUrl = fn (array $over = []): string => '/admin/messages?' . http_build_query(array_filter($over + [
    'from' => $from, 'to' => $to, 'kind' => $fKind, 'city' => $fCity, 's' => $fText, 'team' => $fTeam ? '1' : null, 'limit' => $fLimit,
], fn ($v) => $v !== null && $v !== '' && $v !== AdminMessages::PER_PAGE));

$feedError = null;
try {
    [$feed, $counts] = AdminMessages::feed(['from' => $from, 'to' => $to, 'kind' => $fKind, 'city' => $fCity, 'q' => $fText, 'noTeam' => !$fTeam], $fLimit);
} catch (\Throwable $e) {
    error_log('[admin messages feed] ' . $e->getMessage());
    [$feed, $counts, $feedError] = [[], ['all' => 0] + array_fill_keys(array_keys(AdminMessages::KINDS), 0), 'The feed could not load.'];
}
$team = AdminMessages::team();
$shown = $fKind === '' ? $counts['all'] : $counts[$fKind];
$tabs = [['All', $feedUrl(['kind' => null, 'limit' => null]), $counts['all'], $fKind === '']];
foreach (AdminMessages::KINDS as $k => $label) $tabs[] = [$label, $feedUrl(['kind' => $k, 'limit' => null]), $counts[$k], $fKind === $k];
$kindBadge = ['world' => 'b-ok', 'city' => 'b-info', 'hi' => 'b-violet', 'plan' => 'b-warn'];
$back = $feedUrl();
?>
<div class="card">
    <form class="toolbar" method="GET" action="/admin/messages" style="flex-wrap:wrap">
        <input type="hidden" name="kind" value="<?= ui_e($fKind) ?>">
        <span class="hint" style="margin:0">From</span>
        <input class="input" type="date" name="from" value="<?= ui_e($from) ?>" max="<?= $today ?>" data-autosubmit>
        <span class="hint" style="margin:0">to</span>
        <input class="input" type="date" name="to" value="<?= ui_e($to) ?>" max="<?= $today ?>" data-autosubmit>
        <a class="btn btn-sm" href="<?= ui_e($feedUrl(['from' => $today, 'to' => $today, 'limit' => null])) ?>">Today</a>
        <input class="input" type="search" name="city" value="<?= ui_e($fCity) ?>" placeholder="City" style="width:130px">
        <input class="input" type="search" name="s" value="<?= ui_e($fText) ?>" placeholder="Player or text" style="width:180px">
        <label class="hint" style="margin:0;display:flex;gap:5px;align-items:center"><input type="checkbox" name="team" value="1"<?= $fTeam ? ' checked' : '' ?> data-autosubmit> With the team and @hilads</label>
        <button class="btn btn-sm" type="submit">Filter</button>
        <?php if ($fCity !== '' || $fText !== '' || $fTeam): ?><a class="btn btn-sm btn-ghost" href="<?= ui_e($feedUrl(['city' => null, 's' => null, 'team' => null, 'limit' => null])) ?>">Clear</a><?php endif; ?>
    </form>
    <div style="margin:0 0 8px"><?= ui_tabs($tabs, 'Type') ?></div>
    <p class="hint" style="margin:0 0 10px"><b><?= number_format($shown) ?></b> public <?= $shown === 1 ? 'message' : 'messages' ?> · <?= ui_e($from === $to ? $from : "{$from} → {$to}") ?> (Saigon days) · newest first · <?= $fTeam ? 'team and @hilads included, marked' : 'without the team (' . ui_e(implode(', ', array_map(fn ($u) => '@' . $u, $team))) . ')' ?> · Photo comments are on <a href="/admin/comments?from=<?= ui_e($from) ?>&to=<?= ui_e($to) ?>">Comments</a> · private messages are never shown, only counted (Stats)</p>
    <?php if ($feedError): ?><?= ui_empty($feedError, 'See the server log.') ?>
    <?php elseif ($feed === []): ?><?= ui_empty('No message', ($fCity !== '' || $fText !== '') ? 'Nothing matches these filters.' : 'Nothing written in this range.') ?>
    <?php else: ?>
    <div class="table-wrapper"><table class="data">
        <thead><tr><th style="width:90px">When</th><th style="width:110px">Type</th><th style="width:150px">Chat</th><th style="width:190px">Player</th><th>Message</th><th style="width:90px" title="Reactions · replies">React. · rep.</th><th style="width:150px"></th></tr></thead>
        <tbody>
        <?php foreach ($feed as $r):
            $isNew = $seenTs > 0 && (int) $r['ts'] > $seenTs;
            $isHilads = ($r['username'] ?? '') === 'hilads';
            $isTeam = !$isHilads && $r['user_id'] !== null && isset($team[(string) $r['user_id']]);
            [$flag, $city] = AdminMessages::place($r['current_city_id'] ?? null);
            $chat = $r['ch_type'] === 'world' ? 'World' : (string) ($r['ch_name'] ?? '(untitled)');
            $text = (string) ($r['content'] ?? '');
            $isNewAccount = $r['user_created'] !== null && (int) $r['user_created'] > time() - 7 * 86400; ?>
            <tr>
                <td style="white-space:nowrap" title="<?= ui_e(ui_when((int) $r['ts'])) ?>"><?= ui_e(ui_ago((int) $r['ts'])) ?><?= $isNew ? '<br><span class="badge b-info">new</span>' : '' ?></td>
                <td><span class="badge <?= $kindBadge[$r['kind']] ?? 'b-mute' ?>"><?= ui_e(AdminMessages::KINDS[$r['kind']] ?? $r['kind']) ?></span></td>
                <td class="td-clip" title="<?= ui_e($chat) ?>"><?= ui_e($chat) ?></td>
                <td><div class="who"><b><?php if ($r['user_id']): ?><a href="/admin/users/<?= rawurlencode((string) $r['user_id']) ?>/edit" style="color:var(--text)">@<?= ui_e((string) ($r['username'] ?? $r['nickname'])) ?></a><?php else: ?><?= ui_e((string) ($r['nickname'] ?: 'guest')) ?><?php endif; ?></b>
                    <span><?= ui_e(trim($flag . ' ' . ($city ?? ''))) ?><?= $r['user_id'] ? '' : ' guest' ?><?= $isTeam ? ' <span class="badge b-mute">team</span>' : '' ?><?= $isHilads ? ' <span class="badge b-mute" title="An automatic message from @hilads">@hilads auto</span>' : '' ?><?= $isNewAccount ? ' <span class="badge b-mute" title="Account under 7 days">new account</span>' : '' ?></span></div></td>
                <td style="max-width:440px"><span style="white-space:pre-wrap"><?= ui_e($text) ?></span>
                    <?php if (!empty($r['image_url'])): ?> <a href="<?= ui_e((string) $r['image_url']) ?>" target="_blank" rel="noopener">Photo</a><?php endif; ?>
                    <?php if ($text !== '' && preg_match('/[\p{L}]/u', $text)): ?> <a class="hint" href="https://translate.google.com/?sl=auto&amp;tl=en&amp;op=translate&amp;text=<?= rawurlencode(mb_substr($text, 0, 1500)) ?>" target="_blank" rel="noopener noreferrer">Translate</a><?php endif; ?></td>
                <td class="num"><?= (int) $r['reactions'] ?> · <?= (int) $r['replies'] ?></td>
                <td><div class="td-actions">
                    <a class="btn btn-sm" href="/admin/messages?channel=<?= rawurlencode((string) $r['channel_id']) ?>">Open chat</a>
                    <form method="POST" action="/admin/messages/<?= rawurlencode((string) $r['id']) ?>/delete" data-confirm="Delete this message?" data-confirm-text="The chat shows it as deleted for everyone. Replies to it stay readable." data-confirm-button="Delete">
                        <?= csrf_input() ?><input type="hidden" name="back" value="<?= ui_e($back) ?>">
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form></div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (count($feed) < $shown): ?>
        <p style="margin:12px 0 0"><a class="btn" href="<?= ui_e($feedUrl(['limit' => $fLimit + AdminMessages::PER_PAGE])) ?>">Load more</a> <span class="hint"><?= number_format(count($feed)) ?> of <?= number_format($shown) ?> shown</span></p>
    <?php endif; ?>
    <?php endif; ?>
</div>
