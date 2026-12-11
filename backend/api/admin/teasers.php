<?php

declare(strict_types=1);

// Teaser videos (Reels, TikTok, Shorts): rendered on a Mac by tools/promo (npm run teaser -- teaser/<name>.json),
// uploaded here with their captions and README. Read-only: a download per file, a copy per caption.

admin_require_login();

$teasers = Teasers::all();
$e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$mb = fn($b) => $b === null ? '' : number_format(((int) $b) / 1048576, 1) . ' MB';
$orderLabel = function (string $item): string {
    $names = ['vn' => 'Vietnam', 'jp' => 'Japan', 'mx' => 'Mexico'];
    if (!preg_match('/-((?:[a-z]{2}-){2,}[a-z]{2})-(silent|music)\.mp4$/', $item, $m)) return $item;
    $order = implode(', ', array_map(fn($c) => $names[$c] ?? strtoupper($c), explode('-', $m[1])));
    return $order . ($m[2] === 'music' ? ' · with music' : ' · silent');
};

admin_head('Teaser videos');
admin_nav('/admin/teasers');
?>
<style>
.teaser { border-top:1px solid var(--line); padding:18px 0 8px; }
.teaser-files { display:grid; grid-template-columns:repeat(auto-fill,minmax(210px,1fr)); gap:12px; margin:12px 0 18px; }
.teaser-file { background:var(--surface); border:1px solid var(--line); border-radius:10px; padding:12px; }
.teaser-file video, .teaser-file img { width:100%; aspect-ratio:9/16; object-fit:cover; background:#000; border-radius:8px; margin-bottom:8px; display:block; }
.teaser-file .meta { color:var(--muted); font-size:13px; margin:2px 0 8px; }
.teaser-captions { display:grid; grid-template-columns:repeat(auto-fit,minmax(280px,1fr)); gap:12px; margin-bottom:16px; }
.teaser-captions textarea { width:100%; min-height:220px; background:var(--surface-2); border:1px solid var(--line); color:var(--text); padding:8px; border-radius:6px; font:13px/1.45 inherit; }
.teaser pre { white-space:pre-wrap; background:var(--surface-2); border:1px solid var(--line); border-radius:8px; padding:12px; font-size:12.5px; max-height:420px; overflow:auto; }
</style>
<div class="admin-main">
    <h1 class="page-title">Teaser videos</h1>
    <p style="color:var(--muted);margin:-8px 0 16px">Short vertical ads for Reels, TikTok and Shorts, rendered on the Mac from one config file each:
        <code>cd tools/promo && npm run teaser -- teaser/&lt;name&gt;.json</code>. A run uploads its videos and captions here; a rerun replaces them.</p>

    <?php if ($teasers === []): ?>
        <p style="color:var(--muted)">No teaser uploaded yet.</p>
    <?php endif; ?>

    <?php foreach ($teasers as $t):
        $items = $t['items'];
        $videos = array_filter($items, fn($i) => $i['url'] !== null && str_ends_with($i['item'], '.mp4'));
        $images = array_filter($items, fn($i) => $i['url'] !== null && preg_match('/\.(jpe?g|png)$/', $i['item']));
        $captions = isset($items['captions']) ? (json_decode((string) $items['captions']['content'], true) ?: []) : [];
        $slug = preg_replace('/[^a-z0-9-]/', '', $t['name']); ?>
        <section class="teaser">
            <h2 style="margin:0"><?= $e($t['name']) ?></h2>
            <div style="color:var(--muted);font-size:13px">Rendered <?= $e(date('j M Y H:i', strtotime($t['rendered_at']))) ?> · <?= count($videos) ?> video<?= count($videos) === 1 ? '' : 's' ?></div>

            <div class="teaser-files">
                <?php foreach ($videos as $v): ?>
                    <div class="teaser-file">
                        <video src="<?= $e($v['url']) ?>" controls preload="metadata" playsinline></video>
                        <strong><?= $e($orderLabel($v['item'])) ?></strong>
                        <div class="meta"><?= $e($v['item']) ?> · <?= $mb($v['bytes']) ?></div>
                        <a class="btn btn-primary btn-sm" href="<?= $e($v['url']) ?>" download="<?= $e($v['item']) ?>">Download</a>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($images as $i): ?>
                    <div class="teaser-file">
                        <a href="<?= $e($i['url']) ?>" target="_blank" rel="noopener"><img src="<?= $e($i['url']) ?>" alt="<?= $e($i['item']) ?>" style="object-fit:contain"></a>
                        <strong><?= $e($i['item']) ?></strong>
                        <div class="meta"><?= $mb($i['bytes']) ?></div>
                        <a class="btn btn-secondary btn-sm" href="<?= $e($i['url']) ?>" download="<?= $e($i['item']) ?>">Download</a>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ($captions !== []): ?>
                <h3 style="margin:0 0 8px">Captions</h3>
                <div class="teaser-captions">
                    <?php $n = 0; foreach ($captions as $platform => $text): $id = 'cap-' . $slug . '-' . $n++; ?>
                        <div>
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                                <strong><?= $e($platform) ?></strong>
                                <button class="btn btn-secondary btn-sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('<?= $id ?>').value); this.textContent='Copied'">Copy</button>
                            </div>
                            <textarea id="<?= $id ?>" readonly><?= $e($text) ?></textarea>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (isset($items['readme'])): ?>
                <details style="margin-bottom:10px">
                    <summary style="cursor:pointer">README: clips, licences, text</summary>
                    <pre><?= $e($items['readme']['content']) ?></pre>
                </details>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
<?php admin_foot(); ?>
