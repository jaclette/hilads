<?php

declare(strict_types=1);

// One "Different Worlds" topic: its details and status, the package (latest
// version or ?v=N) with its slides, every text field editable inline (an
// on-screen text redraws its slide), copy buttons, ZIP of the slides.

admin_require_login();
require_once __DIR__ . '/worlds_common.php';

$topic = DwStudio::topic((int) $worldsTopicId);
if ($topic === null) {
    http_response_code(404);
    admin_die('Topic not found.');
}
$id   = $topic['id'];
$self = '/admin/worlds/' . $id;
$ver  = isset($_GET['v']) ? max(1, (int) $_GET['v']) : null;
$pkg  = DwStudio::package($id, $ver);
$back = $self . ($ver !== null ? '?v=' . $ver : '');

if (isset($_GET['zip']) && $pkg !== null) {
    try {
        $path = DwStudio::zip($pkg['id']);
    } catch (RuntimeException $e) {
        flash_set('error', $e->getMessage());
        admin_redirect($back);
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="different-worlds-' . $topic['date'] . '-v' . $pkg['version'] . '.zip"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    @unlink($path);
    exit;
}

$report = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'update') {
        worlds_action(fn() => DwStudio::updateTopic($id, $_POST), 'Topic saved.', $back);
    }
    if ($action === 'delete') {
        worlds_action(function () use ($id, $topic) {
            DwStudio::deleteTopic($id);
            flash_set('success', 'Topic deleted.');
            admin_redirect('/admin/worlds?month=' . substr($topic['date'], 0, 7));
        }, '', $back);
    }
    if ($action === 'status') {
        $status = (string) ($_POST['status'] ?? '');
        worlds_action(fn() => DwStudio::setStatus($id, $status, $status === 'published' ? (array) ($_POST['links'] ?? []) : null),
            'Marked ' . $status . '.', $back);
    }
    if ($action === 'art' && $pkg !== null) {
        $file  = $_FILES['photo_file'] ?? null;
        $bytes = $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])
            ? (string) file_get_contents($file['tmp_name']) : null;
        $pos = (int) ($_POST['position'] ?? 0);
        worlds_action(fn() => DwStudio::replaceArt($pkg['id'], $pos, (string) ($_POST['photo_url'] ?? ''), $bytes,
            (string) ($_POST['svg'] ?? ''), (string) ($_POST['credit'] ?? '')) ?? "Slide {$pos} redrawn.", '', $back . '#slides');
    }
    // Video mode: a slide's clip (a Commons video file, its start, its credit), or its photo (empty URL).
    if ($action === 'clip' && $pkg !== null) {
        $pos = (int) ($_POST['position'] ?? 0);
        $url = isset($_POST['use_photo']) ? '' : (string) ($_POST['clip_url'] ?? '');
        worlds_action(fn() => DwStudio::replaceClip($pkg['id'], $pos, $url, (float) ($_POST['clip_start'] ?? 0), (string) ($_POST['clip_credit'] ?? '')),
            '', $back . '#slides');
    }
    if ($action === 'import') {
        $json = (string) ($_POST['json'] ?? '');
        $file = $_FILES['file'] ?? null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])) {
            $json = (string) file_get_contents($file['tmp_name']);
        }
        $doc = json_decode($json, true);
        if (!is_array($doc)) {
            flash_set('error', 'That is not valid JSON.');
            admin_redirect($self);
        }
        set_time_limit(300);
        $report = DwStudio::import($doc, $id)[0] ?? null;
        if ($report !== null && $report['ok']) {
            $_SESSION['dw_import_warnings'] = $report['warnings'];
            flash_set('success', 'Version ' . $report['version'] . ' imported, slides rendered.');
            admin_redirect($self);
        }
    }
}
$importWarnings = $_SESSION['dw_import_warnings'] ?? [];
unset($_SESSION['dw_import_warnings']);

$topic    = DwStudio::topic($id);
$versions = DwStudio::versions($id);
$slides   = $pkg !== null ? DwStudio::slides($pkg['id']) : [];
$plan     = $pkg !== null ? DwStudio::slidePlan($pkg['content']) : [];
$c        = $pkg['content'] ?? [];
$video    = $topic['visual_mode'] === 'video';
$clipCount = count(array_filter($plan, fn($p) => $p['clip'] !== null));
// Video mode: which slides play a clip and which show their photo.
$clipSlides = array_column(array_filter($plan, fn($p) => $p['clip'] !== null), 'position');
$photoSlides = array_column(array_filter($plan, fn($p) => $p['clip'] === null), 'position');
$links    = $topic['published_links'];

/** One editable field: a textarea (or input) saved on change, with a copy button. */
function worlds_field(string $path, string $label, string $value, bool $long = false, ?string $hint = null): void
{
    echo '<div class="worlds-field"><label><span>' . wh($label) . ($hint ? ' <span class="worlds-muted">· ' . wh($hint) . '</span>' : '')
        . '</span><span><span class="state"></span> <button type="button" class="btn btn-secondary btn-sm" data-copy>Copy</button></span></label>';
    echo '<textarea data-path="' . wh($path) . '" rows="' . ($long ? 3 : 1) . '">' . wh($value) . '</textarea></div>';
}

admin_head('Worlds · ' . $topic['title']);
admin_nav('/admin/worlds');
worlds_styles();
?>
<div class="admin-main">
    <?= ui_page_head('Growth › Worlds studio', (string) $topic['title']) ?>
    <?php worlds_subnav(''); ?>
    <p class="worlds-muted" style="margin-bottom:14px">
        <a href="/admin/worlds?month=<?= substr($topic['date'], 0, 7) ?>">← <?= wh((new DateTimeImmutable($topic['date']))->format('F Y')) ?></a> ·
        <?= wh((new DateTimeImmutable($topic['date']))->format('l j F Y')) ?><?= $topic['slot'] === 2 ? ' · <strong>second video that day</strong> (day key ' . wh($topic['day']) . ')' : '' ?> · <?= wh($topic['type']) ?> · <?= worlds_status_badge($topic['status']) ?>
        <?php foreach ($links as $p => $u): ?> · <a href="<?= wh($u) ?>" target="_blank" rel="noopener"><?= wh($p) ?></a><?php endforeach; ?>
    </p>
    <?php if ($topic['needs_date_check']): ?><div class="worlds-warn">⚠️ The date of this event must be checked before publishing.</div><?php endif; ?>
    <?= flash_html() ?>

    <?php if ($report !== null && !$report['ok']): ?>
        <div class="form-card" style="max-width:none;margin-bottom:18px"><h3 style="color:var(--bad);margin-bottom:6px">Not imported</h3>
            <ul class="worlds-report"><?php foreach (array_merge($report['errors'], $report['warnings']) as $e): ?><li><?= wh($e) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if ($importWarnings !== []): ?>
        <div class="worlds-warn"><strong>Import notes</strong><ul class="worlds-report"><?php foreach ($importWarnings as $w): ?><li><?= wh($w) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <?php if ($pkg === null): ?>
        <div class="form-card" style="max-width:none;margin-bottom:18px">
            <h3 style="margin-bottom:6px">No package yet</h3>
            <p class="worlds-muted">Prepare it from the <a href="/admin/worlds?brief=1&days=14">brief</a> in Claude Code<?= $topic['format'] === 'reaction' ? ' (its reaction_prompt: this topic is in the reaction + ranking format)' : '' ?>, then import it below.</p>
        </div>
    <?php elseif ($topic['format'] === 'reaction'): ?>
        <?php require __DIR__ . '/worlds_reaction.php'; ?>
    <?php elseif ($topic['format'] === 'race'): ?>
        <?php require __DIR__ . '/worlds_race.php'; ?>
    <?php elseif ($topic['format'] === 'where'): ?>
        <?php require __DIR__ . '/worlds_where.php'; ?>
    <?php elseif ($topic['format'] === 'moment'): ?>
        <?php require __DIR__ . '/worlds_moment.php'; ?>
    <?php else: ?>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px" id="slides">
            <strong>Version <?= $pkg['version'] ?></strong>
            <?php $secs = DwStudio::videoSeconds($pkg['content']); ?>
            <span class="worlds-muted" title="Hook 3.5 s, each country 4 to 5 s (from its text), outro 4 s"<?= $secs > DwStudio::MAX_VIDEO_SECONDS ? ' style="color:var(--bad);font-weight:700"' : '' ?>>
                ⏱ <?= wh(number_format($secs, 1)) ?> s<?= $secs > DwStudio::MAX_VIDEO_SECONDS ? ' · over ' . DwStudio::MAX_VIDEO_SECONDS . ' s' : '' ?></span>
            <span class="worlds-muted"><?= wh($pkg['model']) ?> · <?= wh(date('j M H:i', strtotime($pkg['created_at']))) ?></span>
            <?php if (count($versions) > 1): ?>
                <select onchange="location.href='<?= $self ?>?v='+this.value">
                    <?php foreach ($versions as $v): ?><option value="<?= (int) $v['version'] ?>"<?= (int) $v['version'] === $pkg['version'] ? ' selected' : '' ?>>v<?= (int) $v['version'] ?><?= $v === $versions[0] ? ' (latest)' : '' ?></option><?php endforeach; ?>
                </select>
            <?php endif; ?>
            <a class="btn btn-primary" href="<?= $self ?>?v=<?= $pkg['version'] ?>&zip=1">⬇ Download all slides (ZIP)</a>
            <button type="button" class="btn btn-secondary" data-full-caption data-cta="<?= wh(DwStudio::settings()['caption_cta']) ?>">Copy full caption</button>
            <?php if ($video): ?>
                <span class="worlds-muted">🎬 video mode · <?= $clipCount ?>/<?= count($plan) ?> clips ·
                    🎬 clip: <?= $clipSlides ? implode(', ', $clipSlides) : 'none' ?> · 📷 photo: <?= $photoSlides ? implode(', ', $photoSlides) : 'none' ?></span>
            <?php endif; ?>
        </div>

        <?php if (!empty($pkg['video_url'])): ?>
            <div class="worlds-video">
                <video src="<?= wh($pkg['video_url']) ?>" controls playsinline preload="metadata"></video>
                <div>
                    <strong>Video</strong>
                    <p class="worlds-muted">Rendered <?= wh(date('j M H:i', strtotime((string) $pkg['video_at']))) ?> from version <?= $pkg['version'] ?>. Silent: add the music when you publish.</p>
                    <a class="btn btn-primary" href="<?= wh($pkg['video_url']) ?>" download>⬇ Download the video</a>
                    <p class="worlds-muted" style="margin-top:8px">After an edit, render it again on the Mac: <code>cd tools/promo && npm run worlds -- <?= wh($topic['date']) ?></code></p>
                </div>
            </div>
        <?php else: ?>
            <p class="worlds-muted" style="margin-bottom:12px">No video yet. On the Mac: <code>cd tools/promo && npm run worlds -- <?= wh($topic['date']) ?></code> (renders the latest version and uploads it here).</p>
        <?php endif; ?>

        <div class="worlds-strip">
            <?php foreach ($plan as $p): $s = array_values(array_filter($slides, fn($r) => (int) $r['position'] === $p['position']))[0] ?? null; ?>
                <div class="worlds-slide">
                    <a href="<?= wh($s['png_url'] ?? '#') ?>" target="_blank" rel="noopener"><img data-pos="<?= $p['position'] ?>" src="<?= wh($s['png_url'] ?? '') ?>" alt="" loading="lazy"></a>
                    <?php if ($video): ?><span class="worlds-badge<?= $p['clip'] ? ' is-clip' : '' ?>"><?= $p['clip'] ? '🎬 Clip' : '📷 Photo' ?></span><?php endif; ?>
                    <div class="worlds-muted"><?= wh(DwSlides::fileName($p['position'], $p['kind'], $p['country'] ?? null)) ?>
                        <?= !empty($s['error']) ? '<br><span style="color:var(--bad)">' . wh($s['error']) . '</span>' : '' ?>
                        <?= ($s && filter_var($s['fallback'], FILTER_VALIDATE_BOOLEAN)) ? '<br><span style="color:var(--warn)">plain background</span>' : '' ?></div>
                    <?php if ($p['credit'] !== ''): ?><div class="worlds-muted" title="<?= wh($p['credit']) ?>"><?= wh(mb_strimwidth($p['credit'], 0, 60, '…')) ?></div><?php endif; ?>
                    <?php if ($video): $clip = $p['clip']; ?>
                        <div class="worlds-clip">
                            <?php if ($clip): ?>
                                <video src="<?= wh($clip['url']) ?>#t=<?= wh((string) $clip['start']) ?>" muted playsinline controls preload="none"></video>
                                <div class="worlds-muted" title="<?= wh($clip['credit']) ?>"><?= wh(mb_strimwidth($clip['credit'], 0, 60, '…')) ?> ·
                                    <a href="<?= wh($clip['page']) ?>" target="_blank" rel="noopener">source ↗</a> · from <?= wh((string) $clip['start']) ?> s</div>
                            <?php else: ?>
                                <div class="worlds-muted">No clip: the photo plays in the video</div>
                            <?php endif; ?>
                            <details><summary><?= $clip ? 'Replace clip' : 'Add a clip' ?></summary>
                                <form method="POST" action="<?= wh($back) ?>"><?= csrf_input() ?><input type="hidden" name="action" value="clip"><input type="hidden" name="position" value="<?= $p['position'] ?>">
                                    <input type="url" name="clip_url" placeholder="https://upload.wikimedia.org/….webm" value="<?= wh($clip['url'] ?? '') ?>" style="width:180px;font-size:11px">
                                    <input type="number" name="clip_start" step="0.1" min="0" placeholder="start (s)" value="<?= wh((string) ($clip['start'] ?? '0')) ?>" style="width:180px;font-size:11px">
                                    <input type="text" name="clip_credit" placeholder="Video: author, license, Wikimedia Commons" value="<?= wh($clip['credit'] ?? '') ?>" style="width:180px;font-size:11px">
                                    <div style="display:flex;gap:4px"><button class="btn btn-secondary btn-sm" type="submit">Save</button>
                                        <?php if ($clip): ?><button class="btn btn-secondary btn-sm" name="use_photo" value="1" type="submit">Use photo</button><?php endif; ?></div>
                                </form></details>
                        </div>
                    <?php endif; ?>
                    <details><summary>Replace photo</summary>
                        <p class="worlds-muted" title="<?= wh($p['brief']) ?>"><?= wh(mb_strimwidth($p['brief'], 0, 90, '…')) ?></p>
                        <form method="POST" action="<?= wh($back) ?>" enctype="multipart/form-data">
                            <?= csrf_input() ?><input type="hidden" name="action" value="art"><input type="hidden" name="position" value="<?= $p['position'] ?>">
                            <input type="url" name="photo_url" placeholder="https://upload.wikimedia.org/…" style="width:180px;font-size:11px">
                            <input type="file" name="photo_file" accept="image/jpeg,image/png,image/webp" style="width:180px;font-size:11px">
                            <input type="text" name="credit" placeholder="Photo: author, license" value="<?= wh($p['credit']) ?>" style="width:180px;font-size:11px">
                            <div class="worlds-muted">Empty = plain background.</div>
                            <button class="btn btn-secondary btn-sm" type="submit">Redraw</button>
                        </form></details>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($c['warnings'])): ?>
            <div class="worlds-warn"><strong>Warnings</strong><ul class="worlds-report"><?php foreach ($c['warnings'] as $w): ?><li><?= wh($w) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>

        <div class="worlds-grid" data-package="<?= $pkg['id'] ?>">
            <div class="form-card">
                <h3>Video</h3>
                <?php $hh = DwStudio::headline($c['hook'] ?? []); $hd = DwStudio::detail($c['hook'] ?? []); ?>
                <?php worlds_field('hook.headline', 'Hook · headline (big, the promise)', $hh, false, DwStudio::screenWords($hh) . ' / 6 words'); ?>
                <?php worlds_field('hook.detail', 'Hook · detail (smaller, the kicker; optional)', $hd, false, DwStudio::screenWords($hd) . ' / 10 words'); ?>
                <?php worlds_field('hook.photo_credit', 'Hook · photo credit', (string) ($c['hook']['photo_credit'] ?? '')); ?>
                <?php worlds_field('outro.question', 'Outro · question', (string) ($c['outro']['question'] ?? ''), false); ?>
                <?php worlds_field('outro.photo_credit', 'Outro · photo credit', (string) ($c['outro']['photo_credit'] ?? '')); ?>
                <?php worlds_field('topic', 'Topic', (string) ($c['topic'] ?? '')); ?>
                <?php worlds_field('why_today', 'Why today', (string) ($c['why_today'] ?? ''), true); ?>
            </div>
            <div class="form-card">
                <h3>Post</h3>
                <?php worlds_field('caption', 'Caption', (string) ($c['caption'] ?? ''), true, DwStudio::words((string) ($c['caption'] ?? '')) . ' words'); ?>
                <?php worlds_field('hashtags', 'Hashtags', implode(' ', $c['hashtags'] ?? []), false, count($c['hashtags'] ?? []) . ''); ?>
                <?php worlds_field('ai_disclosure', 'AI disclosure', (string) ($c['ai_disclosure'] ?? ''), true); ?>
                <?php worlds_field('follow_up_idea', 'Follow-up idea', (string) ($c['follow_up_idea'] ?? ''), true); ?>
                <?php worlds_field('warnings', 'Warnings (one per line)', implode("\n", $c['warnings'] ?? []), true); ?>
            </div>
        </div>

        <h3 style="margin-bottom:10px">Countries</h3>
        <div class="worlds-grid" data-package="<?= $pkg['id'] ?>">
            <?php foreach (array_values($c['slides'] ?? []) as $i => $s): ?>
                <div class="worlds-country">
                    <h4><?= wh(($s['flag'] ?? '') . ' ' . ($s['country'] ?? '')) ?>
                        <?php if (!empty($s['source_url'])): ?><a class="worlds-muted" href="<?= wh($s['source_url']) ?>" target="_blank" rel="noopener">source ↗</a><?php endif; ?></h4>
                    <?php $sh = DwStudio::headline($s); $sd = DwStudio::detail($s); ?>
                    <?php worlds_field("slides.{$i}.headline", 'Headline (big, the fact)', $sh, false, DwStudio::screenWords($sh) . ' / 6 words'); ?>
                    <?php worlds_field("slides.{$i}.detail", 'Detail (smaller, the context or the twist; optional)', $sd, false, DwStudio::screenWords($sd) . ' / 10 words'); ?>
                    <?php worlds_field("slides.{$i}.caption_detail", 'Caption detail', (string) ($s['caption_detail'] ?? ''), true); ?>
                    <?php worlds_field("slides.{$i}.source_url", 'Source', (string) ($s['source_url'] ?? '')); ?>
                    <?php worlds_field("slides.{$i}.country", 'Country', (string) ($s['country'] ?? '')); ?>
                    <?php worlds_field("slides.{$i}.flag", 'Flag', (string) ($s['flag'] ?? '')); ?>
                    <?php worlds_field("slides.{$i}.photo_credit", 'Photo credit', (string) ($s['photo_credit'] ?? '')); ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="worlds-grid">
        <form method="POST" action="<?= wh($back) ?>" class="form-card">
            <?= csrf_input() ?><input type="hidden" name="action" value="status">
            <h3 style="margin-bottom:8px">Status</h3>
            <p class="worlds-muted" style="margin-bottom:10px">Now: <?= worlds_status_badge($topic['status']) ?></p>
            <?php foreach (DwStudio::PLATFORMS as $p): ?>
                <div class="form-group"><label><?= ucfirst($p) ?> link</label><input type="url" name="links[<?= $p ?>]" value="<?= wh($links[$p] ?? '') ?>" placeholder="https://"></div>
            <?php endforeach; ?>
            <div class="form-actions" style="display:flex;gap:8px;flex-wrap:wrap">
                <button class="btn btn-secondary" name="status" value="ready" type="submit">Mark ready</button>
                <button class="btn btn-primary" name="status" value="published" type="submit">Mark published (with links)</button>
                <?php if ($topic['status'] !== 'planned'): ?><button class="btn btn-secondary btn-sm" name="status" value="<?= $pkg ? 'generated' : 'planned' ?>" type="submit">Back to <?= $pkg ? 'generated' : 'planned' ?></button><?php endif; ?>
            </div>
        </form>

        <form method="POST" action="<?= wh($self) ?>" enctype="multipart/form-data" class="form-card" id="worlds-topic-import" data-topic="<?= $id ?>">
            <?= csrf_input() ?><input type="hidden" name="action" value="import">
            <h3 style="margin-bottom:8px"><?= $pkg ? 'Import a new version' : 'Import the package' ?></h3>
            <div class="form-group"><label>JSON file</label><input type="file" name="file" accept="application/json,.json"></div>
            <div class="form-group"><label>…or paste JSON</label><textarea name="json" rows="4" style="font-family:monospace;width:100%"></textarea>
                <?php if ($pkg): ?><div class="hint">Once the new version is rendered, the older ones are deleted (slides and video).</div><?php endif; ?></div>
            <button class="btn btn-primary" type="submit">Import and render</button>
            <div class="worlds-progress" hidden><div class="worlds-progress-bar"><span></span></div><div class="worlds-muted worlds-progress-label"></div></div>
            <ul class="worlds-report worlds-progress-errors"></ul>
        </form>

        <form method="POST" action="<?= wh($back) ?>" class="form-card">
            <?= csrf_input() ?><input type="hidden" name="action" value="update">
            <h3 style="margin-bottom:8px">Topic</h3>
            <div class="form-group"><label>Date</label><input type="date" name="date" required value="<?= wh($topic['date']) ?>"></div>
            <div class="form-group"><label>Slot</label><select name="slot">
                <option value="1"<?= $topic['slot'] === 1 ? ' selected' : '' ?>>the day's topic</option>
                <option value="2"<?= $topic['slot'] === 2 ? ' selected' : '' ?>>a second video that day</option></select></div>
            <div class="form-group"><label>Title</label><input type="text" name="title" required maxlength="200" value="<?= wh($topic['title']) ?>"></div>
            <div class="form-group"><label>Notes</label><textarea name="notes" rows="2"><?= wh($topic['notes']) ?></textarea></div>
            <div class="form-group"><label>Type</label><select name="type">
                <?php foreach (['evergreen', 'dated'] as $ty): ?><option value="<?= $ty ?>"<?= $topic['type'] === $ty ? ' selected' : '' ?>><?= $ty ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label><input type="checkbox" name="needs_date_check" value="1"<?= $topic['needs_date_check'] ? ' checked' : '' ?>> The event date needs checking</label></div>
            <div class="form-group"><label>Format</label><select name="format">
                <option value="slides"<?= $topic['format'] === 'slides' ? ' selected' : '' ?>>slides (hook, 5 to 6 countries, outro)</option>
                <option value="reaction"<?= $topic['format'] === 'reaction' ? ' selected' : '' ?>>reaction + ranking (one screen, a clip over a top 10)</option>
                <option value="race"<?= $topic['format'] === 'race' ? ' selected' : '' ?>>race (a bar chart race over the years, no clip)</option>
                <option value="where"<?= $topic['format'] === 'where' ? ' selected' : '' ?>>where (guess the place: our own clip, 2 to 4 choices, the reveal)</option>
                <option value="moment"<?= $topic['format'] === 'moment' ? ' selected' : '' ?>>moment (our own short clip, timed captions, a freeze with its texts)</option></select>
                <div class="worlds-muted">Reaction: a Pixabay reaction clip on top, the top 10 of a ranking from one source revealed under it. Race: the top 10 of each year from one source, racing year by year. Where: our own clip full screen, guess where it was filmed, then the reveal. Moment: our own short clip full screen, captions one at a time, then a freeze that punches in, one or two texts and the mark. A new format needs a new package.</div></div>
            <div class="form-group"><label>Visual mode <span class="worlds-muted">(slides format)</span></label><select name="visual_mode">
                <option value="image"<?= $video ? '' : ' selected' ?>>image (photos)</option>
                <option value="video"<?= $video ? ' selected' : '' ?>>video (clips in the photo square)</option></select>
                <div class="worlds-muted">Video: the package gives a Commons clip where one fits (see the brief); a slide's clip can be set below its slide.</div></div>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>
    </div>

    <form method="POST" action="<?= wh($self) ?>" onsubmit="return confirm('Delete this topic, its packages and slides?')" style="margin-top:8px">
        <?= csrf_input() ?><input type="hidden" name="action" value="delete">
        <button class="btn btn-danger btn-sm" type="submit">Delete topic</button>
    </form>
</div>
<script>
(function () {
  const csrf = <?= json_encode(csrf_token()) ?>;
  function copy(text, btn) {
    navigator.clipboard.writeText(text).then(() => { const t = btn.textContent; btn.textContent = 'Copied'; setTimeout(() => btn.textContent = t, 1200); });
  }
  // As DwStudio::fullCaption: the caption's text, the disclosure, the hilads.live line, the question, the hashtags.
  const val = p => ((document.querySelector('textarea[data-path="' + p + '"]') || {}).value || '').trim();
  document.querySelectorAll('[data-full-caption]').forEach(b => b.addEventListener('click', () => {
    const cta = b.dataset.cta.trim(), question = val(b.dataset.question || 'outro.question'), ending = cta + '\n' + question;
    let body = val('caption').replace(/\r\n/g, '\n');
    if (body.toLowerCase().endsWith(ending.toLowerCase())) body = body.slice(0, -ending.length).trim();
    copy([body, val('ai_disclosure'), ending, val('hashtags')].filter(Boolean).join('\n\n'), b);
  }));
  // Import step by step: the version, then each slide (the bar fills), then the page reloads with the result.
  const importForm = document.getElementById('worlds-topic-import');
  importForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = importForm.querySelector('button[type="submit"]');
    const box = importForm.querySelector('.worlds-progress');
    const bar = box.querySelector('.worlds-progress-bar span');
    const label = box.querySelector('.worlds-progress-label');
    const errors = importForm.querySelector('.worlds-progress-errors');
    const file = importForm.querySelector('input[type="file"]').files[0];
    const json = file ? await file.text() : importForm.querySelector('textarea[name="json"]').value;
    const show = (pct, text) => { box.hidden = false; bar.style.width = pct + '%'; label.textContent = text + ' · ' + Math.round(pct) + '%'; };
    const call = async (fields) => {
      const res = await fetch('/admin/worlds/api', { method: 'POST', body: new URLSearchParams({ csrf_token: csrf, ...fields }) });
      const out = await res.json().catch(() => ({ ok: false, error: 'HTTP ' + res.status }));
      if (!res.ok || !out.ok) throw new Error(out.error || res.status);
      return out;
    };
    errors.innerHTML = '';
    btn.disabled = true;
    show(2, 'Checking the package and creating the version');
    try {
      const { report } = await call({ action: 'import_start', topic_id: importForm.dataset.topic, json });
      if (!report.ok) {
        box.hidden = true;
        errors.innerHTML = '<li><strong style="color:var(--bad)">Not imported</strong></li>' + [...report.errors, ...report.warnings].map(m => `<li>${m.replace(/</g, '&lt;')}</li>`).join('');
        btn.disabled = false;
        return;
      }
      const warnings = [...report.warnings];
      for (let pos = 1; pos <= report.slides; pos++) {
        show(5 + 95 * (pos - 1) / report.slides, `Rendering slide ${pos}/${report.slides}`);
        try {
          warnings.push(...(await call({ action: 'import_slide', package_id: report.package_id, position: pos })).warnings);
        } catch (err) {
          warnings.push(`Slide ${pos}: not rendered (${err.message}): redraw it with "Replace photo".`);
        }
      }
      show(100, 'Done');
      await call({ action: 'import_done', version: report.version, package_id: report.package_id, warnings: JSON.stringify(warnings) });
      location.href = <?= json_encode($self) ?>;
    } catch (err) {
      box.hidden = true;
      errors.innerHTML = `<li style="color:var(--bad)">Import failed: ${err.message.replace(/</g, '&lt;')}</li>`;
      btn.disabled = false;
    }
  });
  document.querySelectorAll('.worlds-field').forEach(field => {
    const area = field.querySelector('textarea');
    const state = field.querySelector('.state');
    field.querySelector('[data-copy]').addEventListener('click', e => copy(area.value, e.target));
    const fit = () => { area.style.height = 'auto'; area.style.height = (area.scrollHeight + 2) + 'px'; };
    fit(); area.addEventListener('input', fit);
    let saved = area.value;
    area.addEventListener('change', async () => {
      if (area.value === saved) return;
      const pkg = area.closest('[data-package]').dataset.package;
      state.className = 'state'; state.textContent = 'saving…';
      const body = new URLSearchParams({ csrf_token: csrf, action: 'update_field', package_id: pkg, path: area.dataset.path, value: area.value });
      try {
        const res = await fetch('/admin/worlds/api', { method: 'POST', body });
        const out = await res.json();
        if (!res.ok || !out.ok) throw new Error(out.error || res.status);
        saved = area.value;
        if (out.caption !== undefined) {
          // The caption's ending follows the question (and is put back if it was edited away).
          const cap = document.querySelector('textarea[data-path="caption"]');
          if (cap) { cap.value = out.caption; cap.dispatchEvent(new Event('input')); }
          if (area.dataset.path === 'caption') saved = out.caption;
        }
        state.className = 'state saved'; state.textContent = out.slide ? 'saved · slide redrawn' : 'saved';
        if (out.warning) { state.className = 'state failed'; state.textContent = out.warning; }
        if (out.slide && out.slide.png_url) {
          document.querySelectorAll('img[data-pos="' + out.slide.position + '"]').forEach(img => { img.src = out.slide.png_url; img.parentElement.href = out.slide.png_url; });
        }
      } catch (e) { state.className = 'state failed'; state.textContent = 'not saved: ' + e.message; }
    });
  });
})();
</script>
<?php admin_foot();
