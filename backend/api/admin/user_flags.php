<?php

declare(strict_types=1);

// POST /admin/users/{id}/flags: turn one account flag on or off (AccountFlags), logged. Owner, 2026-12-26.
admin_require_login();
csrf_verify();
if (!admin_can_edit('community')) admin_forbidden('community', 'POST');
$flag = (string) ($_POST['flag'] ?? '');
$on   = ($_POST['on'] ?? '') === '1';
try {
    $changed = AccountFlags::set((string) $userId, $flag, $on);
    flash_set('success', $changed ? (AccountFlags::LABELS[$flag] ?? $flag) . ($on ? ' turned on.' : ' turned off.') : 'Nothing changed.');
} catch (\Throwable $e) {
    error_log('[admin] user flag: ' . $e->getMessage());
    flash_set('error', 'The flag could not be changed.');
}
admin_redirect('/admin/users/' . urlencode((string) $userId) . '/edit#flags');
