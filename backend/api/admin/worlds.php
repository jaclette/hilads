<?php

declare(strict_types=1);

// "Different Worlds by Hilads" calendar: one topic per day (and, when one is planned, a second video that day: slot 2), by month, plus the
// brief to prepare packages from and the import of prepared packages.

admin_require_login();
require_once __DIR__ . '/worlds_common.php';

$today = DailyClock::currentDate();
$month = (string) ($_GET['month'] ?? substr($today, 0, 7));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = substr($today, 0, 7);
}
$self = '/admin/worlds?month=' . $month;

if (($_GET['brief'] ?? '') === '1') {
    $days = max(1, min(60, (int) ($_GET['days'] ?? 14)));
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="worlds-brief-' . $today . '.json"');
    echo json_encode(DwStudio::brief($days), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$report = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create') {
        worlds_action(function () {
            $id = DwStudio::createTopic($_POST);
            admin_redirect('/admin/worlds/' . $id);
        }, '', $self);
    }
    if ($action === 'import') {
        // One file, several files (each a request of its own when sent by the
        // page's script, so a month of packages never hits a time limit), or pasted JSON.
        $docs = [];
        $files = $_FILES['files'] ?? null;
        if ($files && is_array($files['tmp_name'] ?? null)) {
            foreach ($files['tmp_name'] as $i => $tmp) {
                if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($tmp)) {
                    $docs[] = [(string) $files['name'][$i], json_decode((string) file_get_contents($tmp), true)];
                }
            }
        }
        $json = trim((string) ($_POST['json'] ?? ''));
        if ($docs === [] && $json !== '') {
            $docs[] = ['pasted JSON', json_decode($json, true)];
        }
        set_time_limit(300);
        $report = [];
        foreach ($docs as [$name, $doc]) {
            $report = array_merge($report, is_array($doc) ? DwStudio::import($doc)
                : [['date' => $name, 'ok' => false, 'errors' => ['That is not valid JSON.'], 'warnings' => []]]);
        }
        if (($_POST['format'] ?? '') === 'json') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['report' => $report], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($report === []) {
            flash_set('error', 'Choose JSON files or paste JSON.');
            admin_redirect($self);
        }
    }
}

$topics = DwStudio::topicsInMonth($month);
$prev = (new DateTimeImmutable($month . '-01'))->modify('-1 month')->format('Y-m');
$next = (new DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m');

admin_head('Different Worlds');
admin_nav('/admin/worlds');
worlds_styles();
?>
<div class="admin-main">
    <?= ui_page_head('Growth', 'Worlds studio', 'The Different Worlds video series: plan topics by month, import the packages prepared in Claude Code, render and publish.') ?>
    <?php worlds_subnav('/admin/worlds'); ?>
    <?= flash_html() ?>

    <?php if ($report !== null): ?>
        <div class="form-card" style="max-width:none;margin-bottom:18px">
            <h3 style="margin-bottom:8px">Import</h3>
            <?php foreach ($report as $r): ?>
                <p><strong><?= wh($r['date']) ?></strong>
                    <?= $r['ok'] ? (!empty($r['text']) ? '<span style="color:var(--ok)">✓ text only: version ' . (int) $r['version'] . ' updated, slides redrawn</span>'
                                                         : '<span style="color:var(--ok)">✓ version ' . (int) $r['version'] . ' saved, slides rendered</span>')
                                 : (!empty($r['skipped']) ? '<span style="color:var(--warn)">skipped</span>' : '<span style="color:var(--bad)">not imported</span>') ?>
                    <?php $t = DwStudio::parseDayKey((string) $r['date']) !== null ? DwStudio::topicByDate((string) $r['date']) : null; if ($t): ?>
                        · <a href="/admin/worlds/<?= $t['id'] ?>">open</a><?php endif; ?></p>
                <ul class="worlds-report">
                    <?php foreach ($r['errors'] as $e): ?><li style="color:var(--bad)"><?= wh($e) ?></li><?php endforeach; ?>
                    <?php foreach ($r['warnings'] as $w): ?><li style="color:var(--warn)"><?= wh($w) ?></li><?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div style="display:flex;align-items:center;gap:12px;margin-bottom:12px">
        <a class="btn btn-secondary btn-sm" href="/admin/worlds?month=<?= $prev ?>">←</a>
        <h2 style="font-size:18px"><?= wh((new DateTimeImmutable($month . '-01'))->format('F Y')) ?></h2>
        <a class="btn btn-secondary btn-sm" href="/admin/worlds?month=<?= $next ?>">→</a>
        <a class="btn btn-secondary btn-sm" href="/admin/worlds">Today</a>
    </div>

    <div class="table-wrapper" style="margin-bottom:22px"><table>
        <thead><tr><th>Date</th><th>Topic</th><th>Type</th><th>Status</th><th>Versions</th></tr></thead>
        <tbody>
        <?php if ($topics === []): ?><tr><td colspan="5" class="worlds-muted">No topic this month.</td></tr><?php endif; ?>
        <?php foreach ($topics as $t): ?>
            <tr class="<?= $t['date'] === $today ? 'worlds-today' : '' ?>">
                <td style="white-space:nowrap"><?php if ($t['slot'] === 2): ?><span class="worlds-muted" title="A second video on <?= wh($t['date']) ?> (its day key: <?= wh($t['day']) ?>)">↳ 2nd video</span><?php else: ?><?= wh((new DateTimeImmutable($t['date']))->format('D j M')) ?><?= $t['date'] === $today ? ' <span class="badge badge-live">today</span>' : '' ?><?php endif; ?></td>
                <td><a href="/admin/worlds/<?= $t['id'] ?>"><?= wh($t['title']) ?></a>
                    <?= $t['needs_date_check'] ? ' <span title="Check the date of this event">⚠️</span>' : '' ?>
                    <?= $t['format'] === 'reaction' ? ' <span title="Reaction + ranking format">📊</span>' : ($t['format'] === 'race' ? ' <span title="Race format">🏁</span>' : ($t['format'] === 'where' ? ' <span title="Where format (guess the place)">📍</span>' : ($t['format'] === 'moment' ? ' <span title="Moment format (our clip, captions, a freeze)">🎞️</span>' : ''))) ?>
                    <?php if ($t['format'] === 'slides' && $t['visual_mode'] === 'video'): ?> <span title="Video clips">🎬</span><?php if (isset($t['clip_count'])): ?>
                        <span class="worlds-muted" title="Slides with a clip (the others show their photo)"><?= (int) $t['clip_count'] ?>/<?= (int) $t['slide_count'] ?> clips</span><?php endif; endif; ?></td>
                <td class="worlds-muted"><?= wh($t['type']) ?></td>
                <td><?= worlds_status_badge($t['status']) ?></td>
                <td class="worlds-muted"><?= (int) $t['versions'] ?: '-' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>

    <div class="worlds-grid">
        <div class="form-card">
            <h3 style="margin-bottom:8px">Prepare packages</h3>
            <p class="worlds-muted" style="margin-bottom:10px">The brief has the settings (prompts, style, phase, countries) and the next days' topics. Packages are prepared from it in Claude Code, then imported here: the slides are rendered on import.</p>
            <a class="btn btn-primary" href="/admin/worlds?brief=1&days=14">Download brief (14 days)</a>
        </div>

        <form method="POST" action="<?= wh($self) ?>" enctype="multipart/form-data" class="form-card" id="worlds-import">
            <?= csrf_input() ?>
            <input type="hidden" name="action" value="import">
            <h3 style="margin-bottom:8px">Import packages</h3>
            <div class="form-group"><label>JSON files (select as many days as you like)</label><input type="file" name="files[]" multiple accept="application/json,.json"></div>
            <div class="form-group"><label>…or paste JSON</label><textarea name="json" rows="4" style="font-family:monospace;width:100%"></textarea>
                <div class="hint">{"packages": [{"date", "content"}]} ("date": "YYYY-MM-DD.2", or "slot": 2, for the second video of a day): each package becomes a new version of its day's topic; the older versions are deleted (slides and video) once it is rendered. With "mode": "text", only the headlines and details change, in the latest version, pictures and clips kept (not for a published topic, nor one whose title or notes changed since).</div></div>
            <button class="btn btn-primary" type="submit">Import and render</button>
            <ul class="worlds-report" id="worlds-import-progress" style="margin-top:10px"></ul>
        </form>

        <form method="POST" action="<?= wh($self) ?>" class="form-card">
            <?= csrf_input() ?>
            <input type="hidden" name="action" value="create">
            <h3 style="margin-bottom:8px">Add a topic</h3>
            <div class="form-group"><label>Date</label><input type="date" name="date" required value="<?= wh($today) ?>"></div>
            <div class="form-group"><label>Slot</label>
                <select name="slot"><option value="1">the day's topic</option><option value="2">a second video that day (the day's topic stays as it is)</option></select></div>
            <div class="form-group"><label>Title</label><input type="text" name="title" required maxlength="200"></div>
            <div class="form-group"><label>Notes (optional)</label><textarea name="notes" rows="2"></textarea></div>
            <div class="form-group"><label>Type</label>
                <select name="type"><option value="evergreen">evergreen</option><option value="dated">dated (holiday / event)</option></select></div>
            <div class="form-group"><label><input type="checkbox" name="needs_date_check" value="1"> The event date needs checking</label></div>
            <div class="form-group"><label>Format</label>
                <select name="format"><option value="slides">slides (hook, 5 to 6 countries, outro)</option><option value="reaction">reaction + ranking (one 8 s screen)</option><option value="moment">moment (our own short clip, timed captions, a freeze)</option></select></div>
            <div class="form-group"><label>Visual mode <span class="worlds-muted">(slides format)</span></label>
                <select name="visual_mode"><option value="image">image (photos)</option><option value="video">video (clips in the photo square)</option></select></div>
            <button class="btn btn-primary" type="submit">Add</button>
        </form>
    </div>
</div>
<script>
// Several files: one request per file, in order, so each day renders within
// its own time limit; then the page reloads on the calendar.
document.getElementById('worlds-import').addEventListener('submit', async (e) => {
    const form = e.currentTarget;
    const files = [...form.querySelector('input[type=file]').files];
    if (files.length < 2) return;
    e.preventDefault();
    const button = form.querySelector('button[type=submit]');
    const list = document.getElementById('worlds-import-progress');
    button.disabled = true;
    list.innerHTML = '';
    let failed = 0;
    for (const [i, file] of files.entries()) {
        const li = document.createElement('li');
        li.textContent = `${file.name}: importing (${i + 1}/${files.length})…`;
        list.appendChild(li);
        const body = new FormData();
        body.append('csrf_token', form.querySelector('[name=csrf_token]').value);
        body.append('action', 'import');
        body.append('format', 'json');
        body.append('files[]', file);
        try {
            const res = await fetch(form.getAttribute('action'), { method: 'POST', body, credentials: 'same-origin' });
            const { report } = await res.json();
            const bad = report.filter((r) => !r.ok && !r.skipped);
            failed += bad.length;
            li.style.color = bad.length ? 'var(--bad)' : report.some((r) => r.skipped) ? 'var(--warn)' : 'var(--ok)';
            li.textContent = report.map((r) => r.ok
                ? `${r.date}: ✓ ${r.text ? `text only (version ${r.version} updated, slides redrawn)` : `version ${r.version}`}`
                : r.skipped ? `${r.date}: skipped: ${r.errors.join(' ')}` : `${r.date}: not imported: ${r.errors.join(' ')}`).join(' · ') || `${file.name}: nothing in it`;
            // Each day's warnings under it (a text update lists what it did).
            const notes = report.flatMap((r) => r.warnings);
            if (notes.length) {
                const ul = document.createElement('ul');
                ul.style.cssText = 'color:var(--warn);margin:2px 0 6px 16px';
                for (const w of notes) { const n = document.createElement('li'); n.textContent = w; ul.appendChild(n); }
                li.appendChild(ul);
            }
        } catch (err) {
            failed++;
            li.style.color = 'var(--bad)';
            li.textContent = `${file.name}: failed (${err.message})`;
        }
    }
    button.disabled = false;
    const done = document.createElement('li');
    done.innerHTML = (failed ? `<strong>${failed} not imported</strong>: fix and import those again.` : '<strong>All imported.</strong>')
        + ' <a href="">Reload the calendar</a>';
    list.appendChild(done);
});
</script>
<?php admin_foot();
