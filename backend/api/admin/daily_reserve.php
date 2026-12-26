<?php

declare(strict_types=1);

// Daily Challenge reserve: evergreen challenges the drop publishes (oldest
// unused first) on a day with nothing scheduled.

admin_require_login();
require_once __DIR__ . '/daily_common.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    daily_action(
        fn() => DailyAdminService::createReserve((string) ($_POST['text'] ?? ''), (string) ($_POST['context'] ?? ''), (string) ($_POST['theme'] ?? '')),
        'Reserve challenge added.',
        '/admin/daily/reserve'
    );
}

$rows   = DailyAdminService::listReserve();
$unused = array_values(array_filter($rows, fn($r) => !DailyProofRepository::bool($r['used'])));
$used   = array_values(array_filter($rows, fn($r) => DailyProofRepository::bool($r['used'])));

// Ran before (Stats, 2026-12-26): a published challenge with the same English text, and how it did.
$ranBefore = [];
try {
    $first = (string) (Database::pdo()->query("SELECT min(challenge_date)::text FROM daily_challenges WHERE status = 'published'")->fetchColumn() ?: DailyClock::currentDate());
    $results = AdminDailyStats::results($first, DailyClock::currentDate());
    if ($results !== []) {
        $st = Database::pdo()->prepare("SELECT id, text_i18n->>'en' FROM daily_challenges WHERE id = ANY (string_to_array(?, ','))");
        $st->execute([implode(',', array_keys($results))]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $text]) $ranBefore[AdminDailyStats::key((string) $text)][] = $results[$id] + ['id' => $id];
    }
} catch (\Throwable $e) {
    error_log('[daily-reserve] results: ' . $e->getMessage());
}
$ran = function (array $r) use ($ranBefore): string {
    $hits = array_filter($ranBefore[AdminDailyStats::key(daily_text($r['text_i18n']))] ?? [], fn ($x) => $x['id'] !== $r['id']);
    $own = array_filter($ranBefore[AdminDailyStats::key(daily_text($r['text_i18n']))] ?? [], fn ($x) => $x['id'] === $r['id']);
    $out = [];
    foreach (array_merge($own, $hits) as $x) {
        $out[] = '<a class="badge b-info" href="/admin/daily/stats?day=' . dh($x['date']) . '#day" title="Photos · players who posted ÷ players active that day">'
            . ($x['id'] === $r['id'] ? 'Ran ' : 'Ran before ') . dh($x['date']) . ' · ' . (int) $x['photos'] . ' photos'
            . ($x['participation'] !== null ? ' · ' . round($x['participation'] * 100) . '%' : '') . '</a>';
    }
    return $out ? '<br>' . implode(' ', $out) : '';
};

admin_head('Daily reserve');
admin_nav('/admin/daily');
daily_styles();
?>
<div class="admin-main">
    <?php daily_head('/admin/daily/reserve', 'Reserve', 'Undated challenges. On a day with nothing scheduled, the drop publishes the oldest unused one.', '<a class="btn btn-primary" href="/admin/daily/new?reserve=1">New reserve challenge</a>'); ?>
    <?= flash_html() ?>

    <form method="POST" action="/admin/daily/reserve" class="form-card">
        <?= csrf_input() ?>
        <div class="form-group"><label>New reserve challenge (English)</label><textarea name="text" rows="2" required></textarea></div>
        <div class="form-group"><label>Context (optional)</label><textarea name="context" rows="2"></textarea></div>
        <div class="form-group"><label>Theme</label><?= daily_theme_select(null, null) ?>
            <div class="hint">Weekday default: the theme of the day it is used.</div></div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Add to reserve</button></div>
    </form>

    <h3 style="margin:18px 0 8px">Unused (<?= count($unused) ?>) - next to be used first</h3>
    <div class="table-wrapper"><table>
        <thead><tr><th>#</th><th>Theme</th><th>Challenge</th><th>Added</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($unused as $i => $r): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td class="daily-muted"><?= $r['theme'] ? dh(DailyThemes::name($r['theme'])) : 'weekday default' ?></td>
                <td><?= dh(daily_text($r['text_i18n'])) ?><?= $ran($r) ?></td>
                <td class="daily-muted"><?= dh(date('j M Y', strtotime($r['created_at']))) ?></td>
                <td class="td-actions"><a class="btn btn-secondary btn-sm" href="/admin/daily/<?= dh($r['id']) ?>">Edit</a></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($unused === []): ?><tr><td colspan="5" class="no-results">The reserve is empty.</td></tr><?php endif; ?>
        </tbody>
    </table></div>

    <h3 style="margin:18px 0 8px">Used (<?= count($used) ?>)</h3>
    <div class="table-wrapper"><table>
        <thead><tr><th>Went live</th><th>Theme</th><th>Challenge</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($used as $r): ?>
            <tr>
                <td class="td-mono"><?= dh($r['challenge_date']) ?></td>
                <td class="daily-muted"><?= dh(daily_theme_label($r['theme'], $r['challenge_date'])) ?></td>
                <td><?= dh(daily_text($r['text_i18n'])) ?><?= $ran($r) ?></td>
                <td class="td-actions"><a class="btn btn-secondary btn-sm" href="/admin/daily/<?= dh($r['id']) ?>">Open</a></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($used === []): ?><tr><td colspan="4" class="no-results">No reserve challenge used yet.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
<?php admin_foot();
