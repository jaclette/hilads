<?php

declare(strict_types=1);

admin_require_login();

/**
 * Admin › Game › Settings (2026-12-06, Super admin only: area "system"): the "new photo" pushes
 * (NewPhotoPush). Saved in app_settings, applied within 5 seconds, every save in the audit log.
 */

if (!AdminAuth::isSuper()) {
    http_response_code(403);
    exit('Super admin only.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'new_players') {
    // The "new players" window (2026-12-07): the Hi bubbles row's NEW and People › Just landed.
    csrf_verify();
    $hours = (int) ($_POST['new_player_hours'] ?? 0);
    if ($hours < 1 || $hours > 720) {
        flash_set('error', 'Between 1 and 720 hours.');
    } else {
        $before = (string) AppConfig::newPlayerHours();
        AppConfig::saveSetting('new_player_hours', (string) $hours, admin_actor());
        if ($before !== (string) $hours) AdminAuth::log('new_player_hours', 'app_settings', 'new_player_hours', ['hours' => $before], ['hours' => (string) $hours]);
        flash_set('success', $before !== (string) $hours ? 'Saved. It applies within a minute.' : 'Nothing changed.');
    }
    header('Location: /admin/game-settings');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        [$before, $after] = NewPhotoPush::save($_POST, admin_actor());
        $b = NewPhotoPush::serialize($before);
        $a = NewPhotoPush::serialize($after);
        if ($b !== $a) {
            AdminAuth::log(NewPhotoPush::AUDIT_ACTION, 'app_settings', 'new_photo', $b, $a);
            flash_set('success', 'Saved. It applies within 5 seconds.');
        } else {
            flash_set('success', 'Nothing changed.');
        }
    } catch (\Throwable $e) {
        flash_set('error', $e->getMessage());
    }
    header('Location: /admin/game-settings');
    exit;
}

$err = null;
$s = NewPhotoPush::DEFAULTS;
$stats = null;
$changes = [];
try {
    $s = NewPhotoPush::settings();
    $stats = NewPhotoPush::stats(new DateTimeImmutable('now'));
    $changes = NewPhotoPush::recentChanges(10);
} catch (\Throwable $e) {
    $err = $e->getMessage();
}
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$labels = ['mode' => 'Mode', 'scope' => 'Scope', 'cap' => 'Cap', 'digest_times' => 'Digest times', 'quiet' => 'Quiet hours',
           'quiet_start' => 'Quiet from', 'quiet_end' => 'Quiet until', 'world_fallback' => 'World fallback'];
$show = function (string $k, ?string $v) use ($h): string {
    if ($v === null) return '<i class="faint">unset</i>';
    if ($k === 'mode') return $h(NewPhotoPush::MODES[$v] ?? $v);
    if ($k === 'scope') return $h(NewPhotoPush::SCOPES[$v] ?? $v);
    if ($k === 'quiet' || $k === 'world_fallback') return $v === '1' ? 'on' : 'off';
    return $h($v);
};

admin_head('Game settings');
admin_nav('/admin/game-settings');
?>
<div class="admin-main">
    <?= ui_page_head('Game', 'Settings', 'Super admin only. Changes apply within 5 seconds, no deploy, and every save is logged.') ?>
    <?= flash_html() ?>
    <?php if ($err): ?><div class="flash flash-error"><?= $h($err) ?></div><?php endif; ?>

    <div class="card" style="max-width:760px;margin-bottom:18px">
        <div class="card-head"><h2 style="margin:0;font-size:18px">New players</h2></div>
        <div class="card-body">
            <p class="faint" style="margin-top:0">Who counts as "new": accounts created in the last N hours. Used by the Hi screen's bubbles row
                (NEW, from every city, 8 at most then "+N new") and People › Just landed. 168 = 7 days, 48 = 2 days.</p>
            <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                <?= csrf_input() ?><input type="hidden" name="do" value="new_players">
                <label>Window (hours)<input type="number" name="new_player_hours" min="1" max="720" value="<?= (int) AppConfig::newPlayerHours() ?>" style="width:120px"></label>
                <button type="submit" class="btn btn-primary">Save</button>
            </form>
        </div>
    </div>

    <div class="card" style="max-width:760px">
        <div class="card-head"><h2 style="margin:0;font-size:18px">"New photo" pushes</h2></div>
        <div class="card-body">
            <p class="faint" style="margin-top:0">"📸 Linh just played in Saigon!" when a photo goes live. Never to its author, nor to anyone who
                blocked them or turned off "Daily challenge pushes" in the app (one switch for every Daily push for now).
                Other notifications (daily drop, reminder, reactions, messages) are not affected.</p>

            <?php if ($stats !== null): $pace = $stats['pace']; ?>
            <div class="grid" style="grid-template-columns:repeat(3,minmax(0,1fr));margin:14px 0 6px">
                <div class="card kpi" title="New-photo pushes since 00:00 UTC: per photo, digests and world fallbacks; one per person each.">
                    <div class="label">Sent today (UTC)</div><div class="value num"><?= number_format($stats['sent']) ?></div>
                    <div class="delta"><?= number_format($stats['per_photo']) ?> per photo · <?= number_format($stats['digests']) ?> digests · <?= number_format($stats['world']) ?> fallback</div>
                </div>
                <div class="card kpi" title="Pushes today ÷ people who got at least one.">
                    <div class="label">Per person told</div><div class="value num"><?= $stats['per_person'] ?></div>
                    <div class="delta"><?= number_format($stats['people']) ?> people told</div>
                </div>
                <div class="card kpi" title="Pushes today ÷ people whose app registered its device today (opened the app).">
                    <div class="label">Per active user</div><div class="value num"><?= $stats['per_active'] ?? '–' ?></div>
                    <div class="delta"><?= number_format($stats['active']) ?> active today</div>
                </div>
            </div>
            <p style="margin:6px 0 18px;font-weight:700;<?= $pace > 8 ? 'color:var(--bad)' : '' ?>">At this rate: <?= $pace ?> pushes per person per day</p>
            <?php endif; ?>

            <form method="POST" action="/admin/game-settings">
                <?= csrf_input() ?>
                <div class="grid cols-1-1" style="gap:14px 18px">
                    <label>Mode<br>
                        <select name="mode"><?php foreach (NewPhotoPush::MODES as $k => $l): ?><option value="<?= $k ?>" <?= $s['mode'] === $k ? 'selected' : '' ?>><?= $h($l) ?></option><?php endforeach; ?></select>
                        <div class="faint" style="font-size:12px">Off: none at all, fallback included. Digest: no push per photo.</div>
                    </label>
                    <label>Scope (Every photo, Capped)<br>
                        <select name="scope"><?php foreach (NewPhotoPush::SCOPES as $k => $l): ?><option value="<?= $k ?>" <?= $s['scope'] === $k ? 'selected' : '' ?>><?= $h($l) ?></option><?php endforeach; ?></select>
                        <div class="faint" style="font-size:12px">City: an account's current city, a guest's last chat arrival. Friends: mutual friends (guests have none).</div>
                    </label>
                    <label>Cap per person per local day (Capped)<br>
                        <input type="number" name="cap" min="1" max="50" value="<?= (int) $s['cap'] ?>" style="max-width:110px">
                    </label>
                    <label>Digest times, local (Digest)<br>
                        <input type="text" name="digest_times" value="<?= $h(implode(', ', $s['digest_times'])) ?>" placeholder="12:00, 19:00" style="max-width:220px">
                        <div class="faint" style="font-size:12px">Sent when at least 3 new photos came in the person's city since their last digest.</div>
                    </label>
                    <label><input type="checkbox" name="quiet" value="1" <?= $s['quiet'] ? 'checked' : '' ?>> Quiet hours, local time<br>
                        <input type="text" name="quiet_start" value="<?= $h($s['quiet_start']) ?>" style="max-width:80px"> to
                        <input type="text" name="quiet_end" value="<?= $h($s['quiet_end']) ?>" style="max-width:80px">
                        <div class="faint" style="font-size:12px">A photo during them is not told later.</div>
                    </label>
                    <label><input type="checkbox" name="world_fallback" value="1" <?= $s['world_fallback'] ? 'checked' : '' ?>> World fallback
                        <div class="faint" style="font-size:12px">At 19:00 local, to anyone told nothing today, when at least 3 cities played: "5 cities played today's challenge". Once a day.</div>
                    </label>
                </div>
                <div style="margin-top:18px"><button type="submit" class="btn btn-primary">Save</button></div>
            </form>

            <h3 style="margin:26px 0 8px;font-size:15px">Last changes</h3>
            <?php if ($changes === []): ?>
                <p class="faint" style="margin:0">No change yet: the defaults are in force (every photo, to everyone, any hour).</p>
            <?php else: ?>
                <table style="width:100%;font-size:13px">
                    <thead><tr><th style="text-align:left">When (UTC)</th><th style="text-align:left">Who</th><th style="text-align:left">Change</th></tr></thead>
                    <tbody>
                    <?php foreach ($changes as $c): ?>
                        <tr>
                            <td style="padding:5px 10px 5px 0;white-space:nowrap"><?= $h($c['at']) ?></td>
                            <td style="padding:5px 10px 5px 0"><?= $h($c['who']) ?></td>
                            <td style="padding:5px 0"><?php
                                $parts = [];
                                foreach ($c['changes'] as $k => [$old, $new]) {
                                    $parts[] = '<b>' . $h($labels[$k] ?? $k) . '</b> ' . $show($k, $old) . ' → ' . $show($k, $new);
                                }
                                echo $parts ? implode('<br>', $parts) : '<i class="faint">no change</i>';
                            ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php admin_foot(); ?>
