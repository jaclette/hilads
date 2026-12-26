<?php

declare(strict_types=1);

// Moderation › Photos: every photo people publish (Daily photos and selfies, chat photos, profile
// photos), live at once and checked here afterwards (PhotoWatch). Tabs: to check (not seen yet),
// reported, removed, all. Remove takes a photo out of the app; Keep dismisses its reports and puts
// it back if the reports had hidden it. Every action is in the audit log.

admin_require_login();

$pdo    = Database::pdo();
$self   = '/admin/photos';
$tab    = in_array($_GET['tab'] ?? '', PhotoWatch::TABS, true) ? (string) $_GET['tab'] : (($_GET['view'] ?? '') === 'all' ? 'all' : 'check');
$source = isset(PhotoWatch::SOURCES[$_GET['source'] ?? '']) ? (string) $_GET['source'] : null;
$q      = trim((string) ($_GET['q'] ?? ''));
$page   = max(1, (int) ($_GET['page'] ?? 1));
$url    = fn (array $over = []): string => $self . '?' . http_build_query(array_filter($over + ['tab' => $tab, 'source' => $source, 'q' => $q, 'page' => $page],
                                            fn ($v) => $v !== null && $v !== '' && $v !== 1));
$canEdit = admin_can_edit('moderation');

/** Take one photo out of the app (by its source), mark it seen and removed. A Daily photo's player is told why. */
$remove = function (array $row, string $reasonKey) use ($pdo): void {
    if ($row['removed_at'] !== null) return;
    // Hidden, never deleted (2026-12-21): the file leaves public storage and is kept privately (RemovedPhotos).
    $caption = null;
    if ($row['source'] === 'daily') {
        if (DailyProofRepository::findById($row['ref_id']) !== null) {
            DailyAdminService::removeProof($row['ref_id'], null, $reasonKey);   // the photo and its selfie
        }
    } elseif ($row['source'] === 'chat') {
        $c = $pdo->prepare('SELECT content FROM messages WHERE id = ?');
        $c->execute([$row['ref_id']]);
        $caption = ($v = $c->fetchColumn()) !== false && trim((string) $v) !== '' ? (string) $v : null;
        // Same as Messages › Delete: the app shows its "deleted" placeholder.
        $pdo->prepare("UPDATE messages SET content = '', image_url = NULL, deleted_at = now() WHERE id = ? AND deleted_at IS NULL")->execute([$row['ref_id']]);
        $pdo->prepare("UPDATE message_reports SET status = 'reviewed' WHERE message_id = ? AND status = 'open'")->execute([$row['ref_id']]);
    } elseif ($row['source'] === 'avatar') {
        // Only while it is still their photo.
        $pdo->prepare('UPDATE users SET profile_photo_url = NULL, profile_thumb_photo_url = NULL, updated_at = ? WHERE id = ? AND profile_photo_url = ?')
            ->execute([time(), $row['ref_id'], $row['url']]);
    }
    $pdo->prepare('UPDATE photo_watch SET removed_at = coalesce(removed_at, now()), seen_at = coalesce(seen_at, now()) WHERE id = ?')->execute([$row['id']]);
    if (RemovedPhotos::find((int) $row['id']) === null) {   // a Daily photo's rows were kept by removeProof
        RemovedPhotos::onRemoved($row, $reasonKey, admin_actor(), $caption);
    }
    AdminAuth::log('photo.remove', 'photo', (string) $row['id'],
        ['source' => $row['source'], 'ref' => $row['ref_id'], 'author' => $row['author'], 'reports' => (int) $row['report_count'], 'url' => $row['url']],
        ['removed' => true, 'reason' => $reasonKey]);
};

/** Dismiss its reports; a photo the reports had hidden comes back. */
$keep = function (array $row) use ($pdo): void {
    if ($row['source'] === 'daily') {
        DailyModerationService::resolveReports($row['ref_id'], 'dismissed');
        $proof = DailyProofRepository::findById($row['ref_id']);
        if ($proof !== null && $proof['moderation_status'] === 'pending') {
            DailyModerationService::approveProof($row['ref_id']);
        }
    } elseif ($row['source'] === 'chat') {
        $pdo->prepare("UPDATE message_reports SET status = 'dismissed' WHERE message_id = ? AND status = 'open'")->execute([$row['ref_id']]);
        if ($row['hidden_at'] !== null) {
            $pdo->prepare('UPDATE messages SET image_url = ?, deleted_at = NULL WHERE id = ? AND image_url IS NULL')->execute([$row['url'], $row['ref_id']]);
        }
    }
    $pdo->prepare('UPDATE photo_watch SET report_count = 0, hidden_at = NULL, seen_at = now() WHERE id = ?')->execute([$row['id']]);
    AdminAuth::log('photo.keep', 'photo', (string) $row['id'],
        ['source' => $row['source'], 'ref' => $row['ref_id'], 'author' => $row['author'], 'reports' => (int) $row['report_count'], 'hidden' => $row['hidden_at'] !== null],
        ['reports' => 0, 'hidden' => false]);
};

if ($method === 'POST') {
    csrf_verify();
    $do  = (string) ($_POST['do'] ?? '');
    $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));
    if (preg_match('/^(maphide|mapshow):(\d+)$/', $do, $m)) {   // a Daily photo off / back on the Map tab (2026-12-19)
        $row = PhotoWatch::find((int) $m[2]);
        if ($row !== null && $row['source'] === 'daily' && Spots::hasMapFlags()) {
            $hide = $m[1] === 'maphide';
            $pdo->prepare('UPDATE daily_proofs SET map_hidden = ? WHERE id = ?')->execute([$hide ? 'true' : 'false', $row['ref_id']]);
            AdminAuth::log('photo.map_hidden', 'daily_proof', (string) $row['ref_id'], ['map_hidden' => !$hide], ['map_hidden' => $hide]);
            flash_set('success', $hide ? 'Hidden from the map. It stays on Today, World and Passport.' : 'Back on the map (if its challenge shows on the map).');
        }
        admin_redirect($url());
    }
    // Off-topic (Daily stats, 2026-12-26): a Daily photo that doesn't answer its challenge. Nothing changes in the app
    // and the player is not told; it only counts in Admin › Daily challenges › Stats.
    if ($canEdit && preg_match('/^(offtopic|ontopic):(\d+)$/', $do, $m)) {
        $row = PhotoWatch::find((int) $m[2]);
        if ($row !== null && $row['source'] === 'daily' && AdminDailyStats::has('daily_proofs', 'off_topic_at')) {
            $off = $m[1] === 'offtopic';
            $pdo->prepare($off ? 'UPDATE daily_proofs SET off_topic_at = coalesce(off_topic_at, now()), off_topic_by = ? WHERE id = ?'
                               : 'UPDATE daily_proofs SET off_topic_at = NULL, off_topic_by = ? WHERE id = ?')->execute([admin_actor(), $row['ref_id']]);
            AdminAuth::log('photo.off_topic', 'daily_proof', (string) $row['ref_id'], ['off_topic' => !$off], ['off_topic' => $off]);
            flash_set('success', $off ? 'Marked off-topic. It stays in the app; the player is not told.' : 'No longer off-topic.');
        }
        admin_redirect($url());
    }
    // Removed tab (2026-12-21): Restore, Delete for good, and how long removed files are kept.
    if ($canEdit && preg_match('/^(restore|erase):(\d+)$/', $do, $m)) {
        $id = (int) $m[2];
        $row = PhotoWatch::find($id);
        try {
            if ($row === null) throw new InvalidArgumentException('Photo not found.');
            if ($m[1] === 'restore') {
                $msg = RemovedPhotos::restore($id, admin_actor());
                AdminAuth::log('photo.restore', 'photo', (string) $id, ['source' => $row['source'], 'ref' => $row['ref_id'], 'author' => $row['author']], ['restored' => true]);
                flash_set('success', $msg);
            } else {
                $done = RemovedPhotos::erase($id);
                AdminAuth::log('photo.erase', 'photo', (string) $id, ['source' => $row['source'], 'ref' => $row['ref_id'], 'author' => $row['author']], ['erased' => $done]);
                flash_set('success', $done ? 'Deleted for good. The file is erased.' : 'Nothing to delete: no kept copy.');
            }
        } catch (InvalidArgumentException $e) {
            flash_set('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[admin/photos] ' . $m[1] . ' ' . $id . ': ' . $e->getMessage());
            flash_set('error', 'That failed: ' . $e->getMessage());
        }
        admin_redirect($url());
    }
    if ($canEdit && $do === 'keep_days') {
        $days = (int) ($_POST['days'] ?? 0);
        if ($days < 1 || $days > 3650) {
            flash_set('error', 'Keep removed files between 1 and 3650 days.');
        } else {
            AppConfig::saveSetting(RemovedPhotos::SETTING, (string) $days, admin_actor());
            AdminAuth::log('photo.keep_days', 'app_settings', RemovedPhotos::SETTING, null, ['days' => $days]);
            flash_set('success', "Removed files are now erased after {$days} days.");
        }
        admin_redirect($url());
    }
    if (preg_match('/^(remove|keep|seen):(\d+)$/', $do, $m)) {   // a row's own button
        $do = $m[1];
        $ids = [(int) $m[2]];
    }
    try {
        if ($do === 'alerts_on' || $do === 'alerts_off') {   // my "[Admin] New photo to check" pushes
            $on = $do === 'alerts_on';
            AppConfig::saveSetting('admin_photo_alerts', $on ? '1' : '0', admin_actor());
            AdminAuth::log('photo.alerts', 'app_settings', 'admin_photo_alerts', null, ['on' => $on]);
            flash_set('success', $on ? 'New photo pushes are on.' : 'New photo pushes are off. Photos still land here.');
            admin_redirect($url());
        }
        if ($do === 'seen_all') {
            $n = PhotoWatch::markSeen(null, (int) ($_POST['up_to'] ?? 0));
            AdminAuth::log('photo.seen_all', 'photo', null, null, ['marked' => $n]);
            flash_set('success', $n === 1 ? '1 photo marked as checked.' : "{$n} photos marked as checked.");
        } elseif ($ids === []) {
            flash_set('error', 'Select at least one photo.');
        } elseif ($do === 'seen') {
            $n = PhotoWatch::markSeen($ids);
            AdminAuth::log('photo.seen', 'photo', null, null, ['ids' => $ids, 'marked' => $n]);
            flash_set('success', $n === 1 ? '1 photo marked as checked.' : "{$n} photos marked as checked.");
        } elseif ($do === 'remove' && !PhotoRemovedNotify::isReason($_POST['reason'] ?? null)) {
            flash_set('error', 'Pick a reason for the removal first (above the list). The player is told.');
        } elseif ($do === 'remove' || $do === 'keep') {
            $reasonKey = (string) ($_POST['reason'] ?? '');
            $done = 0;
            foreach ($ids as $id) {
                $row = PhotoWatch::find($id);
                if ($row === null) continue;
                $do === 'remove' ? $remove($row, $reasonKey) : $keep($row);
                $done++;
            }
            flash_set('success', ($do === 'remove' ? 'Removed ' : 'Kept ') . ($done === 1 ? '1 photo.' : "{$done} photos.")
                . ($do === 'keep' ? ' Their reports are dismissed.' : ' Daily photo players are told why, and can post again while the challenge is open.'));
        }
    } catch (InvalidArgumentException $e) {
        flash_set('error', $e->getMessage());
    }
    admin_badges_changed();
    admin_redirect($url());
}

$perPage = 50;
$missing = false;
try {
    $counts = PhotoWatch::counts($source, $q);
    $rows   = PhotoWatch::search($tab, $source, $q, $perPage, ($page - 1) * $perPage);
} catch (\Throwable $e) {
    $counts = array_fill_keys(PhotoWatch::TABS, 0);
    $rows = [];
    $missing = true;   // php migrate.php not run yet
}
$maxId = $rows !== [] ? max(array_map(static fn($r) => (int) $r['id'], $rows)) : 0;
// Removed tab: what was kept of each removed photo (RemovedPhotos), shown through short-lived signed links.
$kept = $tab === 'removed' || $tab === 'all'
    ? RemovedPhotos::forWatchIds(array_map(static fn($r) => (int) $r['id'], array_filter($rows, static fn($r) => $r['removed_at'] !== null)))
    : [];
// Daily photos with a position: whether they are hidden from the map, and whether their challenge shows on it.
$mapState = [];
$dailyIds = array_values(array_unique(array_map(static fn($r) => (string) $r['ref_id'], array_filter($rows, static fn($r) => $r['source'] === 'daily'))));
if ($dailyIds !== [] && Spots::hasMapFlags()) {
    $st = $pdo->prepare("SELECT p.id, p.map_hidden, dc.on_map FROM daily_proofs p JOIN daily_challenges dc ON dc.id = p.challenge_id
                         WHERE p.id = ANY (string_to_array(?, ',')) AND p.place_lat IS NOT NULL");
    $st->execute([implode(',', $dailyIds)]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $mapState[$m['id']] = ['hidden' => DailyProofRepository::bool($m['map_hidden']), 'challenge' => DailyProofRepository::bool($m['on_map'])];
    }
}
// Off-topic marks of the Daily photos on this page (Daily stats, 2026-12-26).
$offTopic = [];
if ($dailyIds !== [] && AdminDailyStats::has('daily_proofs', 'off_topic_at')) {
    $st = $pdo->prepare("SELECT id FROM daily_proofs WHERE id = ANY (string_to_array(?, ',')) AND off_topic_at IS NOT NULL");
    $st->execute([implode(',', $dailyIds)]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $offTopic[(string) $id] = true;
}
$sourceBadge = ['daily' => 'b-brand', 'chat' => 'b-info', 'avatar' => 'b-violet'];

$help = '<h3>What lands here</h3><p>Every photo people publish: Daily photos (and their selfie), photos in city chats, and profile photos. '
      . 'Private messages are never listed. Photos are live at once; this list is for checking them afterwards.</p>'
      . '<h3>To check</h3><p>Photos nobody has looked at yet. Reported ones come first. Select a page and mark it checked when it looks fine.</p>'
      . '<h3>Remove</h3><p>Takes the photo out of the app at once (a Daily photo also loses its points), for a reason the player is told. The photo is hidden, never deleted: its file leaves public storage and a private copy is kept under Removed, where you can open it, restore it, or delete it for good. Copies are erased after ' . RemovedPhotos::keepDays() . ' days, or with the player\'s account.</p>'
      . '<h3>Keep</h3><p>For a reported photo that is fine: its reports are dismissed, and if enough reports had hidden it, it comes back.</p>';

admin_head('Photos');
admin_nav($self);
echo '<div class="admin-main">';
// The list first (owner, 2026-12-26): the "New photo to check" push switch is in Settings › Admin notifications.
echo ui_page_head('Moderation', 'Photos', 'Everything people publish, live at once. Check new photos, remove what breaks the rules, keep what was reported for nothing. Push to your phone: ' . (AdminPushes::on('photo_check') ? 'on' : 'off') . ', in <a href="/admin/settings/notifications">Admin notifications</a>.',
    ui_help('How moderation works', $help));
echo flash_html();
$alertsOn = AppConfig::adminPhotoAlerts();
?>
<?php if ($tab === 'removed'): ?>
<div class="card" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:14px 20px">
    <div style="flex:1;min-width:260px">
        <strong>Removed photos are hidden, never deleted</strong>
        <div class="muted" style="font-size:13px">A removed photo leaves public storage (every size). A private copy stays here, opened only through links that expire after <?= (int) (RemovedPhotos::URL_TTL / 60) ?> minutes, until you delete it for good, its player deletes their account, or <?= RemovedPhotos::keepDays() ?> days pass.</div>
    </div>
    <?php if ($canEdit): ?>
    <form method="POST" action="<?= ui_e($url()) ?>" style="display:flex;align-items:center;gap:8px">
        <?= csrf_input() ?>
        <label for="keep-days" class="hint" style="margin:0">Erase after</label>
        <input id="keep-days" class="input" type="number" name="days" min="1" max="3650" value="<?= RemovedPhotos::keepDays() ?>" style="width:90px"> <span class="hint">days</span>
        <button class="btn btn-sm" type="submit" name="do" value="keep_days">Save</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>
<div class="card">
    <form class="toolbar" method="GET" action="<?= $self ?>">
        <input type="hidden" name="tab" value="<?= ui_e($tab) ?>">
        <?= ui_tabs([
            ['To check', $url(['tab' => 'check', 'page' => 1]), $counts['check'], $tab === 'check'],
            ['Reported', $url(['tab' => 'reported', 'page' => 1]), $counts['reported'], $tab === 'reported'],
            ['Removed', $url(['tab' => 'removed', 'page' => 1]), null, $tab === 'removed'],
            ['All', $url(['tab' => 'all', 'page' => 1]), null, $tab === 'all'],
        ], 'Photos to show') ?>
        <select class="select" name="source" data-autosubmit aria-label="Where">
            <option value="">Everywhere</option>
            <?php foreach (PhotoWatch::SOURCES as $k => $label): ?><option value="<?= $k ?>"<?= $source === $k ? ' selected' : '' ?>><?= ui_e($label) ?></option><?php endforeach; ?>
        </select>
        <input class="input" type="search" name="q" value="<?= ui_e($q) ?>" placeholder="Player or place" style="width:220px">
        <button class="btn btn-sm" type="submit">Search</button>
        <?php if ($source !== null || $q !== ''): ?><a class="btn btn-sm btn-ghost" href="<?= ui_e($self . '?tab=' . $tab) ?>">Clear</a><?php endif; ?>
    </form>

    <?php if ($missing): ?>
        <?= ui_empty('Not set up yet', 'Run php migrate.php to create the photo list.') ?>
    <?php elseif ($rows === []): ?>
        <?= $tab === 'check' ? ui_empty('All checked', 'No new photo since the last check.') : ui_empty('No photo here', $q !== '' || $source !== null ? 'Nothing matches these filters.' : '') ?>
    <?php else: ?>
    <form method="POST" action="<?= ui_e($url()) ?>" data-bulk>
        <?= csrf_input() ?>
        <?php if ($canEdit): ?>
        <div style="display:flex;align-items:center;gap:8px;margin:0 0 10px">
            <label for="remove-reason" class="hint" style="margin:0">Reason for Remove (required, the player is told)</label>
            <select id="remove-reason" name="reason" style="max-width:300px" required>
                <option value="">Pick a reason…</option>
                <?php foreach (PhotoRemovedNotify::REASONS as $k => $label): ?><option value="<?= ui_e($k) ?>"><?= ui_e($label) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="bulk" hidden>
            <span><span class="bulk-count">0</span> selected</span>
            <button formnovalidate class="btn btn-sm" name="do" value="seen">Mark checked</button>
            <?php if ($tab === 'reported' || $tab === 'check'): ?><button formnovalidate class="btn btn-sm" name="do" value="keep" data-confirm="Keep the selected photos?" data-confirm-text="Their reports are dismissed; hidden ones come back in the app." data-confirm-button="Keep" data-danger="0">Keep</button><?php endif; ?>
            <button class="btn btn-sm btn-danger" name="do" value="remove" data-confirm="Remove the selected photos?" data-confirm-text="They disappear from the app at once. Daily photos lose their points." data-confirm-button="Remove">Remove</button>
        </div>
        <?php endif; ?>
        <div class="table-wrapper">
        <table class="data" data-card-first="2,3,5,6">
            <thead><tr>
                <?php if ($canEdit): ?><th style="width:36px"><input type="checkbox" class="sel-all" aria-label="Select all on this page"></th><?php endif; ?>
                <th class="thumb-cell">Photo</th><th>Player</th><th>Where</th><th>Posted</th><th>Reports</th><th>Status</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $r):
                $removed  = $r['removed_at'] !== null;
                $reported = (int) $r['report_count'] > 0 && !$removed;
                $isNew    = $r['seen_at'] === null;
                $thumb    = R2Uploader::thumbProxy($r['url']) ?? $r['url'];
                $k        = $removed ? ($kept[(int) $r['id']] ?? null) : null;
                $keptFile = $k !== null && $k['state'] === 'kept';
                $open     = match ($r['source']) {
                    'avatar' => '/admin/users/' . rawurlencode((string) $r['ref_id']) . '/edit',
                    'daily'  => '/admin/daily/today#latest',
                    'chat'   => '/admin/messages?q=' . rawurlencode((string) $r['ref_id']),
                    default  => null,
                };
            ?>
                <tr>
                    <?php if ($canEdit): ?><td><input type="checkbox" class="sel-row" name="ids[]" value="<?= (int) $r['id'] ?>" aria-label="Select"></td><?php endif; ?>
                    <?php if ($removed): ?>
                    <td class="thumb-cell"><?php if ($keptFile): ?><a href="<?= ui_e(RemovedPhotos::signedUrl((int) $r['id'], 'full')) ?>" target="_blank" rel="noopener noreferrer" title="Open the full photo (private copy)">
                        <img class="thumb" src="<?= ui_e(RemovedPhotos::signedUrl((int) $r['id'], 'thumb')) ?>" alt="" loading="lazy"></a>
                        <?php else: ?><div class="thumb" style="display:flex;align-items:center;justify-content:center;text-align:center;font-size:11px;line-height:1.2;padding:4px;background:var(--surface-2);color:var(--muted)"><?= ui_e(match ($k['state'] ?? '') {
                            'missing' => 'File already gone', 'erased' => 'Deleted for good', 'pending' => 'Being moved…', 'external' => 'Not our file', default => 'Not kept' }) ?></div><?php endif; ?></td>
                    <?php else: ?>
                    <td class="thumb-cell"><a href="<?= ui_e($r['url']) ?>" target="_blank" rel="noopener" title="Open the full photo">
                        <img class="thumb" src="<?= ui_e($thumb) ?>" alt="" loading="lazy"
                             onerror="this.onerror=null;this.src=<?= ui_e(json_encode($r['url'])) ?>"></a></td>
                    <?php endif; ?>
                    <td><div class="who"><b><?php if ($r['user_id']): ?><a href="/admin/users/<?= rawurlencode((string) $r['user_id']) ?>/edit" style="color:var(--text)"><?= ui_e($r['author']) ?></a>
                        <?php else: ?><?= ui_e($r['author']) ?><?php endif; ?></b>
                        <span><?= $r['user_id'] ? '' : 'guest' ?></span></div></td>
                    <td><span class="badge <?= $sourceBadge[$r['source']] ?? '' ?>"><?= ui_e(PhotoWatch::SOURCES[$r['source']] ?? $r['source']) ?></span>
                        <?php if ($r['place']): ?><div class="hint" style="margin-top:3px"><?= ui_e($r['place']) ?></div><?php endif; ?>
                        <?php $ms = $r['source'] === 'daily' ? ($mapState[$r['ref_id']] ?? null) : null;
                              if ($ms !== null): ?><div class="hint" style="margin-top:3px"><?= $ms['hidden'] ? 'Hidden from the map' : ($ms['challenge'] ? 'On the map' : 'Not on the map (its challenge is off)') ?></div><?php endif; ?>
                        <?php $isOff = $r['source'] === 'daily' && isset($offTopic[(string) $r['ref_id']]);
                              if ($isOff): ?><div style="margin-top:3px"><span class="badge b-warn">Off-topic</span></div><?php endif; ?></td>
                    <td title="<?= ui_e(ui_when((int) $r['created_ts'])) ?>"><?= ui_e(ui_ago((int) $r['created_ts'])) ?></td>
                    <td><?php if ((int) $r['report_count'] > 0): ?><span class="badge b-bad dot"><?= (int) $r['report_count'] ?></span>
                        <div class="reasons"><?= ui_e(str_replace(['_', ','], [' ', ', '], (string) $r['report_reasons'])) ?></div>
                        <?php else: ?><span class="faint">–</span><?php endif; ?></td>
                    <td><?php if ($removed && $k !== null): ?>
                        <div style="max-width:300px;font-size:13px;line-height:1.4">
                            <div><b><?= ui_e(PhotoRemovedNotify::REASONS[$k['reason_key'] ?? ''] ?? 'No reason recorded') ?></b></div>
                            <div class="hint" title="<?= ui_e(ui_when((int) $k['removed_ts'])) ?>">Removed <?= ui_e(ui_when((int) $k['removed_ts'])) ?><?= $k['removed_by'] ? ' by ' . ui_e($k['removed_by']) : '' ?></div>
                            <?php if ($k['caption'] !== null && $k['caption'] !== ''): ?><div style="margin-top:4px"><?= $r['source'] === 'chat' ? 'Message' : 'Caption' ?>: <?= ui_e($k['caption']) ?></div><?php endif; ?>
                            <?php if ($k['answer'] !== null && $k['answer'] !== ''): ?><div>Answer: <?= ui_e($k['answer']) ?></div><?php endif; ?>
                            <?php if ($k['state'] === 'erased'): ?><div class="hint">The file was deleted for good.</div>
                            <?php elseif ($k['state'] === 'missing'): ?><div class="hint">Its file was already gone when it was removed.</div>
                            <?php elseif ((int) $k['public_left'] > 0): ?><div style="color:var(--bad)"><?= (int) $k['public_left'] ?> public cop<?= (int) $k['public_left'] === 1 ? 'y' : 'ies' ?> still answered at the last check.</div><?php endif; ?>
                            <?php // Its old public addresses (owner, 2026-12-21): each should answer "not found"; open them to check.
                            $oldName = RemovedPhotos::uploadName($r['url']);
                            if ($oldName !== null && $k['state'] !== 'pending'): ?>
                            <details style="margin-top:4px"><summary class="hint" style="cursor:pointer">Old public addresses (each should say not found)</summary>
                                <div style="display:flex;flex-wrap:wrap;gap:4px 10px;margin-top:4px;font-size:12px">
                                <?php foreach (R2Uploader::allSizeKeys($oldName) as $key): ?>
                                    <a href="<?= ui_e(R2Uploader::publicUrl($key)) ?>" target="_blank" rel="noopener noreferrer"><?= ui_e($key === $oldName ? 'original' : preg_replace('/_?' . preg_quote(pathinfo($oldName, PATHINFO_FILENAME), '/') . '/', '', $key)) ?></a>
                                <?php endforeach; ?>
                                </div></details>
                            <?php endif; ?>
                        </div>
                    <?php else: ?><?= $removed ? '<span class="badge b-mute">Removed</span>'
                        : ($reported && $r['hidden_at'] ? '<span class="badge b-bad dot">Hidden by reports</span>'
                        : ($reported ? '<span class="badge b-bad dot">Reported</span>'
                        : ($isNew ? '<span class="badge b-info dot">To check</span>' : '<span class="badge b-ok dot">Checked</span>'))) ?><?php endif; ?></td>
                    <td><div class="row-actions" style="display:flex;gap:6px;justify-content:flex-end">
                        <?php if ($removed): ?>
                            <?php if ($keptFile): ?><a class="btn btn-sm btn-ghost" href="<?= ui_e(RemovedPhotos::signedUrl((int) $r['id'], 'full')) ?>" target="_blank" rel="noopener noreferrer">Open</a><?php endif; ?>
                            <?php if ($canEdit && $keptFile): ?>
                                <button formnovalidate class="btn btn-sm" name="do" value="restore:<?= (int) $r['id'] ?>" data-confirm="Restore this photo?" data-danger="0"
                                        data-confirm-text="<?= ui_e($r['source'] === 'daily' ? 'It comes back where it was, with its points, and the player is told.' : 'It comes back where it was.') ?>" data-confirm-button="Restore">Restore</button>
                            <?php endif; ?>
                            <?php if ($canEdit && $k !== null && $k['state'] !== 'erased'): ?>
                                <button formnovalidate class="btn btn-sm btn-danger" name="do" value="erase:<?= (int) $r['id'] ?>" data-confirm="Delete this photo for good?"
                                        data-confirm-text="The kept file is erased. It can't be restored or opened again." data-confirm-button="Delete for good">Delete for good</button>
                            <?php endif; ?>
                        <?php elseif ($open): ?><a class="btn btn-sm btn-ghost" href="<?= ui_e($open) ?>">Open</a><?php endif; ?>
                        <?php if ($canEdit && !$removed): ?>
                            <?php if ($reported): ?>
                                <button formnovalidate class="btn btn-sm" name="do" value="keep:<?= (int) $r['id'] ?>" title="Dismiss the reports<?= $r['hidden_at'] ? ' and put the photo back' : '' ?>">Keep</button>
                            <?php elseif ($isNew): ?>
                                <button formnovalidate class="btn btn-sm" name="do" value="seen:<?= (int) $r['id'] ?>">Fine</button>
                            <?php endif; ?>
                            <?php if ($ms !== null): ?>
                                <button formnovalidate class="btn btn-sm" name="do" value="<?= $ms['hidden'] ? 'mapshow' : 'maphide' ?>:<?= (int) $r['id'] ?>"
                                        title="<?= $ms['hidden'] ? 'Show it on the Map tab again' : 'Take it off the Map tab (pins, counts, search). It stays on Today, World, Passport, votes and points.' ?>"><?= $ms['hidden'] ? 'Show on map' : 'Hide from map' ?></button>
                            <?php endif; ?>
                            <?php if ($r['source'] === 'daily' && AdminDailyStats::has('daily_proofs', 'off_topic_at')): ?>
                                <button formnovalidate class="btn btn-sm" name="do" value="<?= $isOff ? 'ontopic' : 'offtopic' ?>:<?= (int) $r['id'] ?>"
                                        title="<?= $isOff ? 'It answers the challenge after all' : 'Doesn\'t answer the challenge. It stays in the app, the player is not told; it only counts in Daily stats.' ?>"><?= $isOff ? 'On topic' : 'Off-topic' ?></button>
                            <?php endif; ?>
                            <button class="btn btn-sm btn-danger" name="do" value="remove:<?= (int) $r['id'] ?>"
                                    data-confirm="Remove this photo?" data-confirm-text="It disappears from the app at once<?= $r['source'] === 'daily' ? ' and loses its points' : '' ?>." data-confirm-button="Remove">Remove</button>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </form>
    <div style="display:flex;align-items:center">
        <?= ui_pager($page, $perPage, $counts[$tab], fn (int $p) => $url(['page' => $p])) ?>
        <?php if ($canEdit && $tab === 'check' && $counts['check'] > count($rows)): ?>
            <form method="POST" action="<?= ui_e($url()) ?>" style="margin:0 16px 0 auto" data-confirm="Mark all <?= $counts['check'] ?> photos as checked?" data-confirm-text="Including the ones on the next pages you haven't looked at." data-confirm-button="Mark all checked" data-danger="0">
                <?= csrf_input() ?><input type="hidden" name="do" value="seen_all"><input type="hidden" name="up_to" value="<?= $maxId ?>">
                <button class="btn btn-sm btn-ghost" type="submit">Mark all <?= number_format($counts['check']) ?> checked</button></form>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
</div>
<?php
admin_foot();
