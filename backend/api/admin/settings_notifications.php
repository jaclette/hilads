<?php

declare(strict_types=1);

// System › Settings › Admin notifications (owner, 2026-12-26): one switch per push to the owner's phone
// (ADMIN_TEST_USER_ID), and quiet hours in the owner's time zone. AdminPushes.

admin_require_login();
$self = '/admin/settings/notifications';
$canEdit = admin_can_edit('/admin/settings');

if ($method === 'POST') {
    csrf_verify();
    if (!$canEdit) { flash_set('error', 'Super admins only.'); admin_redirect($self); }
    $before = array_map(fn ($k) => AdminPushes::on($k), array_combine(array_keys(AdminPushes::KEYS), array_keys(AdminPushes::KEYS)));
    AdminPushes::save((array) ($_POST['on'] ?? []), ($_POST['quiet'] ?? '') === '1', (int) ($_POST['from'] ?? 23), (int) ($_POST['to'] ?? 7),
                      (string) ($_POST['tz'] ?? ''), admin_actor());
    $after = array_map(fn ($k) => AdminPushes::on($k), array_combine(array_keys(AdminPushes::KEYS), array_keys(AdminPushes::KEYS)));
    AdminAuth::log('admin_pushes.save', 'app_settings', 'admin_push', $before, $after + ['quiet' => AdminPushes::quietHours()]);
    flash_set('success', 'Saved.');
    admin_redirect($self);
}

$q = AdminPushes::quietHours();
$hours = fn (string $name, int $sel) => '<select name="' . $name . '"' . ($canEdit ? '' : ' disabled') . '>'
    . implode('', array_map(fn ($h) => '<option value="' . $h . '"' . ($h === $sel ? ' selected' : '') . '>' . sprintf('%02d:00', $h) . '</option>', range(0, 23))) . '</select>';

admin_head('Settings');
admin_nav('/admin/settings');
?>
<div class="admin-main">
    <?= ui_page_head('System', 'Settings · Admin notifications', 'The pushes to your phone (the account in ADMIN_TEST_USER_ID). <a href="/admin/settings">Admins</a>') ?>
    <?= flash_html() ?>
    <form method="post" action="<?= $self ?>">
        <?= csrf_input() ?>
        <div class="card card-pad" style="margin-bottom:16px;max-width:900px">
            <h3 style="margin:0 0 8px">Pushes</h3>
            <div class="table-wrap"><table class="table"><thead><tr><th style="width:60px">On</th><th>Push</th><th>What it says</th></tr></thead><tbody>
            <?php foreach (AdminPushes::KEYS as $k => [$label, $what]): ?>
                <tr><td><input type="checkbox" name="on[<?= ui_e($k) ?>]" value="1"<?= AdminPushes::on($k) ? ' checked' : '' ?><?= $canEdit ? '' : ' disabled' ?> aria-label="<?= ui_e($label) ?>"></td>
                    <td><b><?= ui_e($label) ?></b></td><td class="muted" style="font-size:13px"><?= ui_e($what) ?></td></tr>
            <?php endforeach; ?>
                <tr class="muted"><td>–</td><td><s>Teaser · New guess</s></td><td style="font-size:13px">Removed on 26 Dec 2026, its digest too. The guesses stay in Launch Season › Teaser.</td></tr>
            </tbody></table></div>
            <p class="hint" style="margin:10px 0 0">Not pushes today, only a badge in the menu: <?= ui_e(implode(', ', AdminPushes::NOT_PUSHES)) ?>.</p>
        </div>
        <div class="card card-pad" style="margin-bottom:16px;max-width:900px">
            <h3 style="margin:0 0 8px">Quiet hours</h3>
            <label style="display:block;margin-bottom:8px"><input type="checkbox" name="quiet" value="1"<?= $q['on'] ? ' checked' : '' ?><?= $canEdit ? '' : ' disabled' ?>> Hold the pushes during quiet hours</label>
            <label>From <?= $hours('from', $q['from']) ?></label> <label>to <?= $hours('to', $q['to']) ?></label>
            <label> in <select name="tz"<?= $canEdit ? '' : ' disabled' ?>><?php foreach (AdminPushes::TIMEZONES as $tz): ?><option<?= $tz === $q['tz'] ? ' selected' : '' ?>><?= ui_e($tz) ?></option><?php endforeach; ?></select></label>
            <p class="hint" style="margin:8px 0 0">A push held during quiet hours is not sent later. "Daily challenge problems" always goes through.</p>
        </div>
        <?php if ($canEdit): ?><button class="btn btn-primary" type="submit">Save</button><?php endif; ?>
    </form>
</div>
<?php admin_foot();
