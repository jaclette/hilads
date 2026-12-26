<?php

declare(strict_types=1);

// A "Different Worlds" topic in the where format (DwWhere, guess the place), included by worlds_topic.php: the version,
// the rendered video and its PNGs, a live preview of the two key frames (the question with its choices; the reveal),
// our own clip, and the texts (the choices as JSON), saved on change like the other formats. In scope: $topic, $pkg,
// $c, $self, $versions.

$clip = $c['clip'] ?? null;
$sound = !empty($c['keep_audio']);   // the video keeps the clip's original sound (a silent copy too)
$stills = ['still_url' => 'PNG 01 (the question)', 'still2_url' => 'PNG 02 (the reveal)'];
?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px" id="slides">
    <strong>Version <?= $pkg['version'] ?></strong>
    <span class="worlds-badge is-clip">📍 Guess the place<?= $sound ? " · with the clip's sound" : ' · silent' ?> · the clip full screen · choices from 0.5 s · 3, 2, 1 · the reveal as the clip ends · the reveal card · "<?= wh((string) ($c['closing_question'] ?? '')) ?>" the last 1.7 s · about <?= wh(number_format(DwWhere::videoSeconds(), 0)) ?> s with a 6 s clip</span>
    <span class="worlds-muted"><?= wh($pkg['model']) ?> · <?= wh(date('j M H:i', strtotime($pkg['created_at']))) ?></span>
    <?php if (count($versions) > 1): ?>
        <select onchange="location.href='<?= $self ?>?v='+this.value">
            <?php foreach ($versions as $v): ?><option value="<?= (int) $v['version'] ?>"<?= (int) $v['version'] === $pkg['version'] ? ' selected' : '' ?>>v<?= (int) $v['version'] ?><?= $v === $versions[0] ? ' (latest)' : '' ?></option><?php endforeach; ?>
        </select>
    <?php endif; ?>
</div>

<?php if ($clip === null): ?>
    <div class="worlds-warn" style="background:var(--bad-soft);border-color:var(--bad);color:var(--bad)">🚩 <strong>No clip yet.</strong> On the Mac: <code>cd tools/promo && npm run worlds -- <?= wh($topic['date']) ?> --clip &lt;file.mp4&gt;</code> (uploads our own clip, no credit on screen, then renders).</div>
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
                <?= $sound ? "With the clip's original sound (normalized, faded out). The silent copy is for a platform that mutes or blocks it." : 'Silent: add the music when you publish.' ?></p>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <?php if (!empty($pkg['video_url'])): ?><a class="btn btn-primary" href="<?= wh($pkg['video_url']) ?>" download>⬇ Video<?= $sound ? ' (with sound)' : '' ?></a><?php endif; ?>
                <?php if ($sound && !empty($c['silent_video_url'])): ?><a class="btn btn-secondary" href="<?= wh($c['silent_video_url']) ?>" download>⬇ Video (silent)</a><?php endif; ?>
                <?php foreach ($stills as $col => $label): if (!empty($pkg[$col])): ?><a class="btn btn-secondary" href="<?= wh($pkg[$col]) ?>" download>⬇ <?= wh($label) ?></a><?php endif; endforeach; ?>
            </div>
            <p class="worlds-muted" style="margin-top:8px">After an edit, render it again on the Mac: <code>cd tools/promo && npm run worlds -- <?= wh($topic['date']) ?></code></p>
        </div>
    </div>
<?php elseif ($clip !== null): ?>
    <p class="worlds-muted" style="margin-bottom:12px">No video yet. On the Mac: <code>cd tools/promo && npm run worlds -- <?= wh($topic['date']) ?></code> (renders the video and its two PNGs, and uploads them here).</p>
<?php endif; ?>

<?php if (!empty($c['warnings'])): ?>
    <div class="worlds-warn"><strong>Warnings</strong><ul class="worlds-report"><?php foreach ($c['warnings'] as $w): ?><li><?= wh($w) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:16px" id="wh-preview">
    <?php foreach (['question' => 'The question (before the countdown)', 'reveal' => 'The reveal'] as $kind => $label): ?>
        <div>
            <div class="worlds-muted" style="margin-bottom:6px"><?= wh($label) ?></div>
            <div class="wh-frame" data-kind="<?= $kind ?>">
                <?php if ($clip !== null): ?><video src="<?= wh($clip['url']) ?>" muted loop autoplay playsinline></video><?php else: ?><div class="wh-noclip">🚩 No clip yet</div><?php endif; ?>
                <div class="wh-shade"></div>
                <div class="wh-layer"></div>
            </div>
        </div>
    <?php endforeach; ?>
    <div style="max-width:320px">
        <h3 style="margin-bottom:8px">Our clip</h3>
        <?php if ($clip !== null): ?>
            <p class="worlds-muted">Own footage (uploaded from the Mac)<?= trim((string) ($clip['credit'] ?? '')) !== '' ? ' · ' . wh($clip['credit']) : '' ?> · <?= !empty($clip['ai_generated']) ? 'AI-generated' : 'not AI-generated' ?> · no credit on screen · silent.</p>
        <?php else: ?>
            <p style="color:var(--bad)">No clip.</p>
        <?php endif; ?>
        <p class="worlds-muted">The preview is simplified: the video's layout, sizes and timing come from the Mac's render (tools/promo/src/Where.jsx).</p>
    </div>
</div>

<div class="worlds-grid" data-package="<?= $pkg['id'] ?>">
    <div class="form-card">
        <h3>Screen</h3>
        <?php $h = (string) ($c['hook'] ?? ''); worlds_field('hook', 'Hook (the bubble at the top, from the first frame)', $h, false, DwStudio::screenWords($h) . ' / ' . DwWhere::HOOK_WORDS . ' words'); ?>
        <?php worlds_field('hook_accent', 'Hook words in yellow, slightly larger (optional, exactly as in the hook)', (string) ($c['hook_accent'] ?? '')); ?>
        <?php worlds_field('choices', 'Choices (JSON: [{"label": "Bangkok"}, …, {"label": "Saigon", "correct": true}], ' . DwWhere::MIN_CHOICES . ' to ' . DwWhere::MAX_CHOICES . ', exactly one correct; shown as A), B), C))',
            json_encode($c['choices'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true); ?>
        <?php worlds_field('reveal.flag', 'Reveal: flag (emoji)', (string) ($c['reveal']['flag'] ?? '')); ?>
        <?php worlds_field('reveal.city', 'Reveal: city', (string) ($c['reveal']['city'] ?? '')); ?>
        <?php worlds_field('reveal.country', 'Reveal: country', (string) ($c['reveal']['country'] ?? '')); ?>
        <?php $rl = (string) ($c['reveal_line'] ?? ''); worlds_field('reveal_line', 'Reveal line (under the place)', $rl, false, DwStudio::screenWords($rl) . ' / ' . DwWhere::REVEAL_WORDS . ' words'); ?>
        <?php worlds_field('closing_question', 'Closing question (the last 1.7 s, with the mark)', (string) ($c['closing_question'] ?? '')); ?>
        <?php worlds_field('closing_accent', 'Closing words in yellow (optional, exactly as in the closing question)', (string) ($c['closing_accent'] ?? '')); ?>
        <?php worlds_field('keep_audio', "Keep the clip's audio (true: its original sound, normalized and faded out, plus a silent copy; empty: silent)", $sound ? 'true' : ''); ?>
        <?php worlds_field('topic', 'Topic', (string) ($c['topic'] ?? '')); ?>
    </div>
    <div class="form-card">
        <h3>Post</h3>
        <?php worlds_field('caption', 'Caption (kept as written)', (string) ($c['caption'] ?? ''), true, DwStudio::words((string) ($c['caption'] ?? '')) . ' words'); ?>
        <?php worlds_field('pinned_comment', 'Pinned comment', (string) ($c['pinned_comment'] ?? '')); ?>
        <?php worlds_field('hashtags', 'Hashtags (' . DwWhere::MIN_HASHTAGS . ' to ' . DwWhere::MAX_HASHTAGS . ', with ' . DwWhere::BRAND_TAG . ', never the place)', implode(' ', $c['hashtags'] ?? [])); ?>
    </div>
</div>

<style>
.wh-frame { position:relative; width:270px; height:480px; border-radius:12px; overflow:hidden; background:#111; font-family:system-ui, sans-serif; }
.wh-frame video { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; }
.wh-noclip { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; color:#f87171; font-weight:800; background:#2a0f0f; }
.wh-shade { position:absolute; inset:0; background:linear-gradient(to bottom, rgba(0,0,0,.55) 0%, rgba(0,0,0,0) 28%, rgba(0,0,0,0) 52%, rgba(0,0,0,.6) 100%); }
.wh-frame[data-kind="reveal"] .wh-shade { background:rgba(0,0,0,.62); }
.wh-layer { position:absolute; inset:0; }
.wh-bubble { position:absolute; left:14px; right:44px; top:52px; background:#C24E1C; color:#fff; border-radius:14px; padding:8px 12px; font-weight:800; font-size:17px; text-align:center; transform:rotate(-2deg); }
.wh-pills { position:absolute; left:14px; right:44px; top:300px; display:flex; flex-direction:column; gap:7px; }
.wh-pill { background:rgba(255,255,255,.94); color:#2B1A12; border-radius:999px; padding:6px 12px; font-weight:800; font-size:14px; }
.wh-pill.is-right { background:#FFC93C; transform:scale(1.08); transform-origin:left center; }
.wh-pill.is-dim { opacity:.4; }
.wh-card { position:absolute; left:20px; right:44px; top:150px; background:#FFF6E9; color:#2B1A12; border-radius:18px; padding:14px; text-align:center; }
.wh-card b { display:block; font-size:22px; line-height:1.15; }
.wh-card span { display:block; margin-top:6px; font-size:13px; font-weight:700; color:#8A6E5C; }
</style>
<script>
(function () {
  const val = p => ((document.querySelector('textarea[data-path="' + p + '"]') || {}).value || '').trim();
  const esc = s => String(s).replace(/[&<>"]/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]));
  // The accent words in the brand yellow, as Where.jsx draws them.
  const accent = (text, a) => {
    const at = a ? text.toLowerCase().indexOf(a.toLowerCase()) : -1;
    return at < 0 ? esc(text) : esc(text.slice(0, at)) + `<span style="color:#FFC93C;font-size:1.15em">${esc(text.slice(at, at + a.length))}</span>` + esc(text.slice(at + a.length));  // theme-fixed: the slide's gold highlight, as the video shows it
  };
  function draw() {
    let choices = [];
    try { choices = JSON.parse(val('choices') || '[]'); } catch (e) { /* mid-edit */ }
    const pills = (reveal) => '<div class="wh-pills">' + choices.map((ch, i) =>
      `<div class="wh-pill${reveal ? (ch.correct ? ' is-right' : ' is-dim') : ''}">${String.fromCharCode(65 + i)}) ${esc(ch.label || '')}</div>`).join('') + '</div>';
    document.querySelectorAll('#wh-preview .wh-frame').forEach(f => {
      const reveal = f.dataset.kind === 'reveal';
      f.querySelector('.wh-layer').innerHTML = reveal
        ? pills(true) + `<div class="wh-card"><b>${esc(val('reveal.flag'))} ${esc(val('reveal.city'))}, ${esc(val('reveal.country'))}</b><span>${esc(val('reveal_line'))}</span></div>`
        : `<div class="wh-bubble">${accent(val('hook'), val('hook_accent'))}</div>` + pills(false);
    });
  }
  document.querySelectorAll('textarea[data-path]').forEach(t => t.addEventListener('input', draw));
  draw();
})();
</script>
