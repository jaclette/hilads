<?php

declare(strict_types=1);

// A "Different Worlds" topic in the moment format (DwMoment), included by worlds_topic.php: the version, the rendered
// video (with sound and silent) and its PNGs, a live preview that plays our clip with its captions at their times,
// freezes, punches in and shows the freeze texts one after the other (the same timeline as tools/promo/src/Moment.jsx,
// simplified drawing), and every text and timing editable, saved on change like the other formats. In scope: $topic,
// $pkg, $c, $self, $versions.

$clip = $c['clip'] ?? null;
$sound = ($c['keep_audio'] ?? true) !== false;
$stills = ['still_url' => 'PNG 01 (the first caption)', 'still2_url' => 'PNG 02 (the last frame, with the mark)'];
$day = $topic['day'];
$captions = $c['captions'] ?? [];
$freeze = $c['freeze'] ?? [];
$texts = $freeze['texts'] ?? [];
$zoom = $freeze['zoom'] ?? [];
$num = static fn($v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px" id="slides">
    <strong>Version <?= $pkg['version'] ?></strong>
    <span class="worlds-badge is-clip">🎞️ Moment<?= $sound ? " · with the clip's sound" : ' · silent' ?> · the clip full screen · <?= count($captions) ?> caption<?= count($captions) > 1 ? 's' : '' ?> · freeze at <?= wh($num($freeze['at'] ?? 0)) ?> s<?= isset($zoom['scale']) && (float) $zoom['scale'] > 1 ? ' · zoom ×' . wh($num($zoom['scale'])) : '' ?> · <?= count($texts) ?> freeze text<?= count($texts) > 1 ? 's' : '' ?> · <?= wh(number_format(DwMoment::videoSeconds($c), 1)) ?> s</span>
    <span class="worlds-muted"><?= wh($pkg['model']) ?> · <?= wh(date('j M H:i', strtotime($pkg['created_at']))) ?></span>
    <?php if (count($versions) > 1): ?>
        <select onchange="location.href='<?= $self ?>?v='+this.value">
            <?php foreach ($versions as $v): ?><option value="<?= (int) $v['version'] ?>"<?= (int) $v['version'] === $pkg['version'] ? ' selected' : '' ?>>v<?= (int) $v['version'] ?><?= $v === $versions[0] ? ' (latest)' : '' ?></option><?php endforeach; ?>
        </select>
    <?php endif; ?>
</div>

<?php if ($clip === null): ?>
    <div class="worlds-warn" style="background:var(--bad-soft);border-color:var(--bad);color:var(--bad)">🚩 <strong>No clip yet.</strong> On the Mac: <code>cd tools/promo && npm run worlds -- <?= wh($day) ?> --clip &lt;file.mp4&gt;</code> (uploads our own clip, no credit on screen, then renders).</div>
<?php elseif (!empty($clip['ai_generated'])): ?>
    <div class="worlds-warn">🤖 <strong>AI-generated clip:</strong> turn on the AI label when you publish.</div>
<?php endif; ?>

<?php if (!empty($pkg['video_url']) || !empty($pkg['still_url'])): ?>
    <div class="worlds-video">
        <?php if (!empty($pkg['video_url'])): ?><video src="<?= wh($pkg['video_url']) ?>" controls playsinline preload="metadata"></video><?php endif; ?>
        <?php foreach (array_filter(array_map(fn($col) => $pkg[$col] ?? null, array_keys($stills))) as $still): ?><a href="<?= wh($still) ?>" target="_blank" rel="noopener"><img src="<?= wh($still) ?>" alt="" style="width:160px;aspect-ratio:9/16;border-radius:8px;background:#000"></a><?php endforeach; ?>
        <div>
            <strong>Video and PNGs</strong>
            <p class="worlds-muted">Rendered <?= wh(date('j M H:i', strtotime((string) ($pkg['video_at'] ?? 'now')))) ?> from version <?= $pkg['version'] ?>.
                <?= $sound ? "With the clip's original sound (normalized to -14 LUFS, faded out at the end). The silent copy is for library music or a platform that mutes it." : 'Silent: add the music when you publish.' ?></p>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <?php if (!empty($pkg['video_url'])): ?><a class="btn btn-primary" href="<?= wh($pkg['video_url']) ?>" download>⬇ Video<?= $sound ? ' (with sound)' : '' ?></a><?php endif; ?>
                <?php if ($sound && !empty($c['silent_video_url'])): ?><a class="btn btn-secondary" href="<?= wh($c['silent_video_url']) ?>" download>⬇ Video (silent)</a><?php endif; ?>
                <?php foreach ($stills as $col => $label): if (!empty($pkg[$col])): ?><a class="btn btn-secondary" href="<?= wh($pkg[$col]) ?>" download>⬇ <?= wh($label) ?></a><?php endif; endforeach; ?>
            </div>
            <p class="worlds-muted" style="margin-top:8px">After an edit, render it again on the Mac: <code>cd tools/promo && npm run worlds -- <?= wh($day) ?></code></p>
        </div>
    </div>
<?php elseif ($clip !== null): ?>
    <p class="worlds-muted" style="margin-bottom:12px">No video yet. On the Mac: <code>cd tools/promo && npm run worlds -- <?= wh($day) ?></code> (renders the video with sound and silent, and its PNGs, and uploads them here).</p>
<?php endif; ?>

<?php if (!empty($c['warnings'])): ?>
    <div class="worlds-warn"><strong>Warnings</strong><ul class="worlds-report"><?php foreach ($c['warnings'] as $w): ?><li><?= wh($w) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:16px" id="mo-preview">
    <div>
        <div class="worlds-muted" style="margin-bottom:6px">Preview (plays on a loop; <span id="mo-clock">0.0</span> s)</div>
        <div class="mo-frame">
            <?php if ($clip !== null): ?><video src="<?= wh($clip['url']) ?>" muted playsinline preload="auto"></video><?php else: ?><div class="mo-noclip">🚩 No clip yet</div><?php endif; ?>
            <div class="mo-shade"></div>
            <div class="mo-layer"></div>
        </div>
    </div>
    <div style="max-width:320px">
        <h3 style="margin-bottom:8px">Our clip</h3>
        <?php if ($clip !== null): ?>
            <p class="worlds-muted">Own footage (uploaded from the Mac)<?= trim((string) ($clip['credit'] ?? '')) !== '' ? ' · ' . wh($clip['credit']) : '' ?> · <?= !empty($clip['ai_generated']) ? 'AI-generated' : 'not AI-generated' ?> · no credit on screen.</p>
        <?php else: ?>
            <p style="color:var(--bad)">No clip.</p>
        <?php endif; ?>
        <p class="worlds-muted">Timings are seconds into the clip. One caption at a time, none past the freeze; the last caption stays through the punch-in. The freeze texts follow one another (never together), the first <?= wh(number_format(0.2, 1)) ?> s after the freeze; the mark comes under the last one.</p>
        <p class="worlds-muted">Zoom: x, y = the subject's point (fractions of the frame), scale 1 to <?= wh((string) DwMoment::MAX_ZOOM) ?> (phone footage stays sharp up to about ×2), target y = where the subject ends on the screen.</p>
        <p class="worlds-muted">The preview is simplified (the freeze is the video paused, not the sharpened still): the layout, sizes and timing come from the Mac's render (tools/promo/src/Moment.jsx).</p>
    </div>
</div>

<div class="worlds-grid" data-package="<?= $pkg['id'] ?>">
    <div class="form-card">
        <h3>Captions (during the clip)</h3>
        <?php foreach ($captions as $i => $cap): $t = (string) ($cap['text'] ?? ''); ?>
            <?php worlds_field("captions.{$i}.text", 'Caption ' . ($i + 1), $t, false, DwStudio::screenWords($t) . ' / ' . DwMoment::CAPTION_WORDS . ' words'); ?>
            <?php worlds_field("captions.{$i}.accent", 'Caption ' . ($i + 1) . ': words in yellow (optional, exactly as written)', (string) ($cap['accent'] ?? '')); ?>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
                <?php worlds_field("captions.{$i}.from", 'From (s)', $num($cap['from'] ?? 0)); ?>
                <?php worlds_field("captions.{$i}.to", 'To (s)', $num($cap['to'] ?? 0)); ?>
            </div>
        <?php endforeach; ?>
        <h3 style="margin-top:14px">Freeze</h3>
        <?php worlds_field('freeze.at', 'Freeze at (s into the clip)', $num($freeze['at'] ?? 0)); ?>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
            <?php worlds_field('freeze.zoom.scale', 'Zoom scale', $num($zoom['scale'] ?? 1)); ?>
            <?php worlds_field('freeze.zoom.target_y', 'Subject ends at (height)', $num($zoom['target_y'] ?? '')); ?>
            <?php worlds_field('freeze.zoom.x', 'Subject x (0 to 1)', $num($zoom['x'] ?? 0.5)); ?>
            <?php worlds_field('freeze.zoom.y', 'Subject y (0 to 1)', $num($zoom['y'] ?? 0.5)); ?>
        </div>
        <?php foreach ($texts as $i => $ft): $t = (string) ($ft['text'] ?? ''); ?>
            <?php worlds_field("freeze.texts.{$i}.text", 'Freeze text ' . ($i + 1) . ($i === count($texts) - 1 ? ' (with the mark)' : ''), $t, false, DwStudio::screenWords($t) . ' / ' . DwMoment::FREEZE_WORDS . ' words'); ?>
            <div style="display:grid;grid-template-columns:2fr 1fr;gap:8px">
                <?php worlds_field("freeze.texts.{$i}.accent", 'Words in yellow (optional)', (string) ($ft['accent'] ?? '')); ?>
                <?php worlds_field("freeze.texts.{$i}.seconds", 'Seconds', $num($ft['seconds'] ?? 1.5)); ?>
            </div>
        <?php endforeach; ?>
        <?php worlds_field('keep_audio', "Keep the clip's audio (true: its original sound, normalized and faded out, plus a silent copy; false: silent)", $sound ? 'true' : 'false'); ?>
        <?php worlds_field('topic', 'Topic', (string) ($c['topic'] ?? '')); ?>
    </div>
    <div class="form-card">
        <h3>Post</h3>
        <?php worlds_field('caption', 'Caption (kept as written)', (string) ($c['caption'] ?? ''), true, DwStudio::words((string) ($c['caption'] ?? '')) . ' words'); ?>
        <?php worlds_field('pinned_comment', 'Pinned comment', (string) ($c['pinned_comment'] ?? '')); ?>
        <?php worlds_field('hashtags', 'Hashtags (' . DwMoment::MIN_HASHTAGS . ' to ' . DwMoment::MAX_HASHTAGS . ', with ' . DwMoment::BRAND_TAG . ')', implode(' ', $c['hashtags'] ?? [])); ?>
    </div>
</div>

<style>
.mo-frame { position:relative; width:270px; height:480px; border-radius:12px; overflow:hidden; background:#111; font-family:system-ui, sans-serif; }
.mo-frame video { position:absolute; left:0; top:0; width:270px; height:480px; object-fit:cover; transform-origin:0 0; }
.mo-noclip { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; color:#f87171; font-weight:800; background:#2a0f0f; }
.mo-shade { position:absolute; inset:0; background:linear-gradient(to bottom, rgba(0,0,0,.62) 0px, rgba(0,0,0,.35) 105px, rgba(0,0,0,0) 170px); }
.mo-layer { position:absolute; inset:0; }
.mo-bubble { position:absolute; left:12px; right:35px; top:52px; display:flex; flex-direction:column; align-items:center; }
.mo-bubble b { background:#C24E1C; color:#fff; border-radius:12px; padding:7px 12px; font-weight:800; font-size:17px; line-height:1.2; text-align:center; }
.mo-mark { margin-top:16px; text-align:center; color:#fff; font-size:8px; font-weight:700; text-shadow:0 1px 4px rgba(0,0,0,.6); }
.mo-mark i { display:inline-block; width:22px; height:22px; line-height:22px; border-radius:6px; background:#C24E1C; color:#fff; font-style:normal; font-size:11px; font-weight:900; margin-bottom:3px; }
.mo-mark em { font-style:normal; color:#FFC93C; letter-spacing:1px; }
</style>
<script>
(function () {
  // The same timeline as tools/promo/src/momentTiming.js (ZOOM_SECONDS 0.35, the first text 0.2 s after the freeze,
  // the mark 0.35 s after the last text starts); the frame is the video at a quarter size (270 × 480).
  const ZOOM = 0.35, FIRST = 0.2, MARK = 0.35, VW = 270, VH = 480;
  const frame = document.querySelector('#mo-preview .mo-frame');
  const video = frame.querySelector('video');
  const layer = frame.querySelector('.mo-layer');
  const clock = document.getElementById('mo-clock');
  const val = p => ((document.querySelector('textarea[data-path="' + p + '"]') || {}).value || '').trim();
  const n = (p, d) => { const x = parseFloat(val(p)); return Number.isFinite(x) ? x : d; };
  const esc = s => String(s).replace(/[&<>"]/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]));
  const accent = (text, a) => {
    const at = a ? text.toLowerCase().indexOf(a.toLowerCase()) : -1;
    return at < 0 ? esc(text) : esc(text.slice(0, at)) + `<span style="color:#FFC93C;font-size:1.15em">${esc(text.slice(at, at + a.length))}</span>` + esc(text.slice(at + a.length));  // theme-fixed: the slide's gold highlight, as the video shows it
  };
  function model() {
    const caps = [];
    for (let i = 0; document.querySelector(`textarea[data-path="captions.${i}.text"]`); i++) {
      caps.push({ text: val(`captions.${i}.text`), accent: val(`captions.${i}.accent`), from: n(`captions.${i}.from`, 0), to: n(`captions.${i}.to`, 0) });
    }
    const at = Math.max(0.2, n('freeze.at', 0));
    const texts = [];
    let t = at;
    for (let i = 0; document.querySelector(`textarea[data-path="freeze.texts.${i}.text"]`); i++) {
      const sec = Math.max(0.6, n(`freeze.texts.${i}.seconds`, 1.5));
      texts.push({ text: val(`freeze.texts.${i}.text`), accent: val(`freeze.texts.${i}.accent`), from: i === 0 ? at + Math.min(FIRST, sec / 2) : t, to: t + sec });
      t += sec;
    }
    const zoom = { x: n('freeze.zoom.x', 0.5), y: n('freeze.zoom.y', 0.5), scale: Math.max(1, n('freeze.zoom.scale', 1)), ty: n('freeze.zoom.target_y', 0.5) };
    return { caps, at, texts, zoom, total: t };
  }
  function drawAt(m, t) {
    clock.textContent = t.toFixed(1);
    // The punch-in (Moment.jsx's math, ease-out cubic).
    const e = t < m.at ? 0 : 1 - Math.pow(1 - Math.min(1, (t - m.at) / ZOOM), 3);
    const s = 1 + (m.zoom.scale - 1) * e;
    const P = { x: m.zoom.x * VW, y: m.zoom.y * VH }, C = { x: VW / 2, y: m.zoom.ty * VH };
    const V = { x: VW / 2 + (P.x - VW / 2) * e, y: VH / 2 + (P.y - VH / 2) * e };
    const Cs = { x: VW / 2 + (C.x - VW / 2) * e, y: VH / 2 + (C.y - VH / 2) * e };
    if (video) video.style.transform = `translate(${Cs.x - s * V.x}px, ${Cs.y - s * V.y}px) scale(${s})`;
    // One bubble at a time: a caption running up to the freeze stays until the first freeze text.
    const firstText = m.texts.length ? m.texts[0].from : m.total;
    let html = '';
    m.caps.forEach(c => {
      const to = c.to >= m.at - 0.001 ? firstText : c.to;
      if (t >= c.from && t < to) html = `<div class="mo-bubble"><b>${accent(c.text, c.accent)}</b></div>`;
    });
    m.texts.forEach((x, i) => {
      const last = i === m.texts.length - 1;
      if (t >= x.from && (last || t < x.to)) {
        html = `<div class="mo-bubble"><b>${accent(x.text, x.accent)}</b>`
          + (last && t >= x.from + MARK ? '<div class="mo-mark"><i>Hi</i><br><em>DIFFERENT WORLDS</em> by Hilads<br>hilads.live</div>' : '') + '</div>';
      }
    });
    layer.innerHTML = html;
  }
  // The loop: the clip plays up to the freeze, then a clock runs the freeze (the video paused on its frame), then again.
  let frozenAt = null;
  function tick() {
    const m = model();
    let t;
    if (!video) {
      t = ((performance.now() / 1000) % (m.total + 1));
    } else if (frozenAt === null) {
      t = video.currentTime;
      if (t >= m.at || video.ended) {
        video.pause();
        video.currentTime = m.at;
        frozenAt = performance.now() - (t - m.at) * 1000;
        t = m.at;
      }
    } else {
      t = m.at + (performance.now() - frozenAt) / 1000;
      if (t > m.total + 0.8) {
        frozenAt = null;
        video.currentTime = 0;
        video.play().catch(() => {});
        t = 0;
      }
    }
    drawAt(m, Math.min(t, m.total));
    requestAnimationFrame(tick);
  }
  if (video) video.play().catch(() => {});
  requestAnimationFrame(tick);
})();
</script>
