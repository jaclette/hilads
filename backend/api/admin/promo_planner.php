<?php

declare(strict_types=1);

// Admin › Growth › Promo planner (2026-12-10, the owner): the teaser campaign's posts (PromoPlanner). Every field saves
// on change; copy buttons give the text, the reply and the link with the variables filled. Nothing is posted from here.

admin_require_login();

$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$now = time();
$today = PromoPlanner::today($now);
$s = PromoPlanner::season();
$vars = PromoPlanner::seasonVars($s);
$clueDates = PromoPlanner::clueDates($s);

/** What the editor shows of a post once its fields are filled: texts as copied, link, warnings. */
$view = static function (array $p) use ($vars, $clueDates, $now, $today): array {
    return [
        'text'     => PromoPlanner::fill((string) $p['body'], $p, $vars, $today)['text'],
        'reply'    => $p['reply'] !== null && $p['reply'] !== '' ? PromoPlanner::fill((string) $p['reply'], $p, $vars, $today)['text'] : '',
        'link'     => PromoPlanner::link($p),
        'warnings' => PromoPlanner::warnings($p, $vars, $clueDates, $now),
        'when'     => PromoPlanner::local($p['planned_at'], 'D M j, H:i') ?? 'Not planned',
        'posted'   => $p['posted_at'] ? 'Posted ' . PromoPlanner::local($p['posted_at'], 'M j, H:i') : '',
        'chars'    => mb_strlen(PromoPlanner::fill((string) $p['body'], $p, $vars, $today)['text']),
        'max'      => $p['channel'] === 'threads' ? PromoPlanner::THREADS_MAX : 0,
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $do = (string) ($_POST['do'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $back = (string) ($_POST['back'] ?? '/admin/promo');
    if (!str_starts_with($back, '/admin/promo')) $back = '/admin/promo';
    if ($do === 'field') {
        header('Content-Type: application/json');
        try {
            PromoPlanner::setField($id, (string) ($_POST['field'] ?? ''), (string) ($_POST['value'] ?? ''));
            $p = PromoPlanner::find($id) ?? throw new InvalidArgumentException('No such post.');
            echo json_encode(['ok' => true] + $view($p));
        } catch (\Throwable $ex) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'Not saved.']);
        }
        exit;
    }
    try {
        if ($do === 'new') {
            $new = PromoPlanner::find(PromoPlanner::create((string) ($_POST['channel'] ?? '')));
            flash_set('success', 'Post ' . $new['short_id'] . ' added as an idea.');
            admin_redirect('/admin/promo?view=list#p-' . $new['short_id']);
        } elseif ($do === 'duplicate') {
            $new = PromoPlanner::find(PromoPlanner::duplicate($id));
            flash_set('success', 'Copied as ' . $new['short_id'] . ' (an idea, its own link).');
            admin_redirect('/admin/promo?view=list#p-' . $new['short_id']);
        } elseif ($do === 'translate') {
            $new = PromoPlanner::find(PromoPlanner::translate($id, (string) ($_POST['lang'] ?? '')));
            flash_set('success', 'Copied as ' . strtoupper($new['short_id']) . ' (an idea, its own link on /' . $new['lang'] . '/join): rewrite its text in that language.');
            admin_redirect('/admin/promo?view=list#p-' . $new['short_id']);
        } elseif ($do === 'posted') {
            PromoPlanner::markPosted($id);
            flash_set('success', 'Marked as posted. Add the post’s URL.');
        }
    } catch (\Throwable $ex) {
        flash_set('error', $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'Not saved.');
    }
    admin_redirect($back);
}

$posts = PromoPlanner::all();
$results = PromoPlanner::results();
$viewName = ($_GET['view'] ?? '') === 'list' ? 'list' : 'week';
$fChannel = isset(PromoPlanner::CHANNELS[$_GET['channel'] ?? '']) ? (string) $_GET['channel'] : '';
$fStatus = in_array($_GET['status'] ?? '', PromoPlanner::STATUSES, true) ? (string) $_GET['status'] : '';
$tz = PromoPlanner::tz();
$wParam = (string) ($_GET['w'] ?? '');
$monday = (new DateTimeImmutable(preg_match('/^\d{4}-\d{2}-\d{2}$/', $wParam) && strtotime($wParam) ? $wParam : $today, $tz))->modify('monday this week');
$self = '/admin/promo?' . http_build_query(array_filter(['view' => $viewName === 'list' ? 'list' : null, 'w' => $_GET['w'] ?? null, 'channel' => $fChannel ?: null, 'status' => $fStatus ?: null]));

$statusDot = ['idea' => '#9ca3af', 'ready' => '#2563eb', 'posted' => '#16a34a', 'skipped' => '#d1d5db'];
$res = static fn (array $p): array => $results['posts'][strtolower($p['short_id'])] ?? ['visits' => null, 'guesses' => 0, 'in' => 0];
$resLine = static function (array $r) use ($results): string {
    $v = $r['visits'] === null ? ($results['visitsError'] ? '–' : '0') : (string) $r['visits'];
    return $v . ' visits · ' . $r['guesses'] . ' guesses · ' . $r['in'] . ' in';
};

/** One post: every field editable in place, the copy buttons, the actions, its results. */
$editor = static function (array $p, bool $withAnchor) use ($e, $view, $res, $resLine, $statusDot, $self): string {
    $v = $view($p);
    $local = PromoPlanner::local($p['planned_at'], 'Y-m-d\TH:i') ?? '';
    $opt = static fn (array $list, string $cur, bool $labels) => implode('', array_map(
        fn ($k, $l) => '<option value="' . $e($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . $e($labels ? $l : $k) . '</option>',
        array_keys($list), $list));
    ob_start(); ?>
    <article class="pp-post card" data-id="<?= (int) $p['id'] ?>"<?= $withAnchor ? ' id="p-' . $e($p['short_id']) . '"' : '' ?>>
      <div class="pp-row">
        <b class="pp-id"><i class="pp-dot" style="background:<?= $statusDot[$p['status']] ?? '#999' ?>"></i><?= $e(strtoupper($p['short_id'])) ?></b>
        <select data-field="channel" aria-label="Channel"><?= $opt(PromoPlanner::CHANNELS, (string) $p['channel'], true) ?></select>
        <input data-field="angle" value="<?= $e($p['angle']) ?>" placeholder="angle" aria-label="Angle" size="12">
        <input type="datetime-local" data-field="planned_at" value="<?= $e($local) ?>" aria-label="Planned (Saigon)">
        <select data-field="status" aria-label="Status"><?= $opt(array_combine(PromoPlanner::STATUSES, PromoPlanner::STATUSES), (string) $p['status'], false) ?></select>
        <select data-field="lang" aria-label="Language"><?= $opt(array_combine(Contest::LOCALES, Contest::LOCALES), (string) ($p['lang'] ?? 'en'), false) ?></select>
        <?php if (!empty($p['source_short'])): ?><span class="muted">translates <?= $e(strtoupper($p['source_short'])) ?></span><?php endif; ?>
        <span class="pp-saved muted" aria-live="polite"></span>
      </div>
      <label class="pp-lab">Text <button type="button" class="btn btn-sm" data-copy="text">Copy text</button>
        <span class="pp-count<?= $v['max'] && $v['chars'] > $v['max'] ? ' is-over' : '' ?>" data-out="chars" data-max="<?= $v['max'] ?>"><?= $v['chars'] ?> characters<?= $v['max'] ? ' / ' . $v['max'] : '' ?></span></label>
      <textarea data-field="body" rows="4"><?= $e($p['body']) ?></textarea>
      <pre class="pp-out" data-out="text"><?= $e($v['text']) ?></pre>
      <label class="pp-lab">Reply (for the link) <button type="button" class="btn btn-sm" data-copy="reply"<?= $v['reply'] === '' ? ' hidden' : '' ?>>Copy reply</button></label>
      <textarea data-field="reply" rows="2" placeholder="none"><?= $e($p['reply']) ?></textarea>
      <pre class="pp-out" data-out="reply"<?= $v['reply'] === '' ? ' hidden' : '' ?>><?= $e($v['reply']) ?></pre>
      <label class="pp-lab">Link <button type="button" class="btn btn-sm" data-copy="link">Copy link</button></label>
      <code class="pp-link" data-out="link"><?= $e($v['link']) ?></code>
      <ul class="pp-warn" data-out="warnings"><?php foreach ($v['warnings'] as $w): ?><li><?= $e($w) ?></li><?php endforeach; ?></ul>
      <details class="pp-more"<?= ($p['notes'] ?? '') !== '' ? ' open' : '' ?>><summary>Notes, asset, post URL</summary>
        <label class="pp-lab">Notes</label><textarea data-field="notes" rows="2"><?= $e($p['notes']) ?></textarea>
        <label class="pp-lab">Asset</label><input data-field="asset" value="<?= $e($p['asset']) ?>" placeholder="file, folder or what to film">
        <label class="pp-lab">Post URL</label><input data-field="post_url" value="<?= $e($p['post_url']) ?>" placeholder="https://…">
      </details>
      <div class="pp-row pp-foot">
        <span class="muted"><?= $e($resLine($res($p))) ?></span>
        <span class="muted"><?= $e($v['posted']) ?></span>
        <span style="flex:1"></span>
        <?php if (empty($p['source_id'])): ?>
        <form method="post" class="pp-row"><?= csrf_input() ?><input type="hidden" name="do" value="translate"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
          <select name="lang" aria-label="Translate into"><?php foreach (Contest::LOCALES as $l) if ($l !== ($p['lang'] ?? 'en')) echo '<option' . ($l === 'fr' ? ' selected' : '') . '>' . $e($l) . '</option>'; ?></select>
          <button class="btn btn-sm btn-ghost">Translate</button></form>
        <?php endif; ?>
        <form method="post"><?= csrf_input() ?><input type="hidden" name="do" value="duplicate"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn btn-sm btn-ghost">Duplicate</button></form>
        <?php if ($p['status'] !== 'posted'): ?>
        <form method="post"><?= csrf_input() ?><input type="hidden" name="do" value="posted"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="back" value="<?= $e($self) ?>"><button class="btn btn-sm">Mark as posted</button></form>
        <?php endif; ?>
      </div>
    </article>
    <?php return (string) ob_get_clean();
};

$todayPosts = array_values(array_filter($posts, fn ($p) => PromoPlanner::local($p['planned_at'], 'Y-m-d') === $today && $p['status'] !== 'skipped'));
$revealLocal = PromoPlanner::local($vars['revealAt'], 'M j, H:i');
$daysLeft = PromoPlanner::daysLeft($vars['revealAt'], $today);

admin_head('Promo planner');
admin_nav('/admin/promo');
?>
<style>
.pp-facts{display:flex;flex-wrap:wrap;gap:6px 18px;font-size:14px}
.pp-today{border:2px solid var(--accent,#e86520)}
.pp-post{padding:14px;margin-bottom:12px;display:flex;flex-direction:column;gap:6px}
.pp-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.pp-row select,.pp-row input{width:auto}
.pp-id{display:inline-flex;align-items:center;gap:6px;min-width:52px}
.pp-dot{display:inline-block;width:10px;height:10px;border-radius:50%}
.pp-lab{display:flex;align-items:center;gap:8px;font-weight:700;font-size:13px;margin-top:4px}
.pp-post textarea,.pp-post .pp-more input{width:100%;font:inherit}
.pp-out{white-space:pre-wrap;margin:0;padding:8px 10px;border-radius:8px;background:var(--bg-soft,rgba(127,127,127,.1));font:inherit;font-size:14px}
.pp-link{display:block;padding:6px 10px;border-radius:8px;background:var(--bg-soft,rgba(127,127,127,.1));word-break:break-all}
.pp-warn{margin:0;padding:0;list-style:none}.pp-warn li{color:#b45309;font-size:13px;font-weight:600}.pp-warn li::before{content:'⚠ '}
.pp-foot form{margin:0}
.pp-count{margin-left:auto;font-weight:600;font-size:12px;color:var(--muted,#6b7280)}.pp-count.is-over{color:#b91c1c}
.pp-week{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:8px;margin-bottom:16px}
.pp-day{min-height:120px;padding:8px;border-radius:10px;background:var(--bg-soft,rgba(127,127,127,.08))}
.pp-day.is-today{outline:2px solid var(--accent,#e86520)}
.pp-day h3{font-size:13px;margin:0 0 6px}
.pp-mini{display:block;margin-bottom:6px;font-size:13px;padding:6px;border-radius:8px;background:var(--card,#fff);color:inherit;text-decoration:none}
.pp-mini.is-open{outline:2px solid var(--accent,#e86520)}
.pp-chip{font-size:11px;font-weight:700;padding:1px 6px;border-radius:999px;background:rgba(127,127,127,.18)}
.pp-filters{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px}
@media (max-width:1100px){.pp-week{grid-template-columns:1fr}}
</style>
<div class="admin-main">
  <?= ui_page_head('Growth', 'Promo planner', 'The teaser campaign’s posts, posted by hand. Each post’s link: /join with utm_source = channel, utm_campaign = ' . PromoPlanner::CAMPAIGN . ', utm_content = its id. Times are Saigon time. Every field saves when you leave it.') ?>
  <?= flash_html() ?>

  <div class="card card-pad" style="margin-bottom:16px">
    <div class="pp-facts">
      <?php if ($s === null): ?><b>No teaser season: the variables stay empty.</b>
      <?php else: ?>
        <span>Season <b><?= $e($s['name']) ?></b></span>
        <span>Reveal <b><?= $e($revealLocal ?? 'not set') ?></b><?= $daysLeft !== null ? ' · ' . $daysLeft . ' days left' : '' ?></span>
        <span><b><?= $e($vars['guesses']) ?></b> guesses</span>
        <span>Leader <b><?= $e($vars['leader'] ?? '— (a tie or no guess)') ?></b><?= ContestTeaser::MIN_FOR_PCT > 1 ? ' · percentages from ' . ContestTeaser::MIN_FOR_PCT . ' guesses' : '' ?></span>
        <span>Start <b><?= $e($vars['start_date'] ?? '–') ?></b></span>
        <span>Goal <b><?= $e($vars['goal'] ?? '–') ?></b> players</span>
        <span>Clues <b><?= $clueDates ? $e(implode(', ', $clueDates)) : 'none set' ?></b></span>
      <?php endif; ?>
    </div>
    <p class="hint" style="margin:8px 0 0">Variables: <?= $e(implode(' ', array_map(fn ($v) => '{{' . $v . '}}', PromoPlanner::VARIABLES))) ?>. {{days_left}} counts from the post’s day.<?= $results['visitsError'] ? ' ' . $e($results['visitsError']) . ' Guesses and “I’m in” per post below come from our database.' : '' ?></p>
  </div>

  <section class="card card-pad pp-today" style="margin-bottom:16px">
    <h2 style="margin:0 0 10px">Today · <?= $e((new DateTimeImmutable($today))->format('D M j')) ?></h2>
    <?php if ($todayPosts === []): ?><p class="muted" style="margin:0">Nothing planned today.</p><?php endif; ?>
    <?php foreach ($todayPosts as $p) echo $editor($p, false); ?>
  </section>

  <div class="pp-filters">
    <?= ui_tabs([['Week', '/admin/promo', null, $viewName === 'week'], ['List', '/admin/promo?view=list', count($posts), $viewName === 'list']]) ?>
    <form method="post" class="pp-row" style="margin:0 0 0 auto"><?= csrf_input() ?><input type="hidden" name="do" value="new">
      <select name="channel" aria-label="Channel"><?php foreach (PromoPlanner::CHANNELS as $k => $l): ?><option value="<?= $e($k) ?>"><?= $e($l) ?></option><?php endforeach; ?></select>
      <button class="btn btn-sm">New post</button></form>
  </div>

  <?php if ($viewName === 'week'):
      $prev = $monday->modify('-7 days')->format('Y-m-d'); $next = $monday->modify('+7 days')->format('Y-m-d'); ?>
    <div class="pp-row" style="margin-bottom:8px">
      <a class="btn btn-sm btn-ghost" href="/admin/promo?w=<?= $prev ?>">‹</a>
      <b><?= $e($monday->format('M j') . ' – ' . $monday->modify('+6 days')->format('M j')) ?></b>
      <a class="btn btn-sm btn-ghost" href="/admin/promo?w=<?= $next ?>">›</a>
      <a class="btn btn-sm btn-ghost" href="/admin/promo">This week</a>
    </div>
    <div class="pp-week">
      <?php for ($i = 0; $i < 7; $i++): $day = $monday->modify("+{$i} days")->format('Y-m-d'); ?>
        <div class="pp-day<?= $day === $today ? ' is-today' : '' ?>">
          <h3><?= $e((new DateTimeImmutable($day))->format('D j')) ?></h3>
          <?php foreach ($posts as $p): if (PromoPlanner::local($p['planned_at'], 'Y-m-d') !== $day) continue; $w = $view($p)['warnings']; ?>
            <a class="pp-mini" href="#p-<?= $e($p['short_id']) ?>" data-open="p-<?= $e($p['short_id']) ?>">
              <i class="pp-dot" style="background:<?= $statusDot[$p['status']] ?? '#999' ?>"></i>
              <b><?= $e(PromoPlanner::local($p['planned_at'], 'H:i')) ?> <?= $e(strtoupper($p['short_id'])) ?></b>
              <span class="pp-chip"><?= $e(PromoPlanner::CHANNELS[$p['channel']] ?? $p['channel']) ?></span><?= ($p['lang'] ?? 'en') !== 'en' ? ' <span class="pp-chip">' . $e(strtoupper($p['lang'])) . '</span>' : '' ?>
              <?= $e($p['angle']) ?><?= $w ? ' <span title="' . $e(implode(' · ', $w)) . '">⚠</span>' : '' ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endfor; ?>
    </div>
    <div class="pp-week-ed">
      <?php foreach ($posts as $p) {
          $d = PromoPlanner::local($p['planned_at'], 'Y-m-d');
          if ($d === null || $d < $monday->format('Y-m-d') || $d > $monday->modify('+6 days')->format('Y-m-d')) continue;
          echo '<div class="pp-pane" hidden>' . $editor($p, true) . '</div>';
      } ?>
    </div>
    <?php $unplanned = array_filter($posts, fn ($p) => $p['planned_at'] === null && $p['status'] !== 'skipped'); if ($unplanned): ?>
      <h2>Not planned (<?= count($unplanned) ?>)</h2>
      <?php foreach ($unplanned as $p) echo $editor($p, true); ?>
    <?php endif; ?>

  <?php else: ?>
    <form method="get" class="pp-filters"><input type="hidden" name="view" value="list">
      <select name="channel" aria-label="Channel"><option value="">All channels</option><?php foreach (PromoPlanner::CHANNELS as $k => $l): ?><option value="<?= $e($k) ?>"<?= $k === $fChannel ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select>
      <select name="status" aria-label="Status"><option value="">All statuses</option><?php foreach (PromoPlanner::STATUSES as $k): ?><option<?= $k === $fStatus ? ' selected' : '' ?>><?= $e($k) ?></option><?php endforeach; ?></select>
      <button class="btn btn-sm">Filter</button>
    </form>
    <?php $shown = 0; foreach ($posts as $p) {
        if (($fChannel && $p['channel'] !== $fChannel) || ($fStatus && $p['status'] !== $fStatus)) continue;
        $shown++;
        echo '<div class="muted" style="font-size:13px;margin:4px 0">' . $e($view($p)['when']) . '</div>' . $editor($p, true);
    }
    if ($shown === 0) echo ui_empty('No post here', 'Change the filters or add a post.'); ?>
  <?php endif; ?>

  <section class="card" style="margin-top:16px">
    <div class="card-head"><h2>Per channel</h2><span class="hint">From the UTM of each link (utm_campaign = <?= $e(PromoPlanner::CAMPAIGN) ?>). Visits: people who opened /join, PostHog, 10 min cache.</span></div>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Channel</th><th>Posts</th><th>Posted</th><th>Visits</th><th>Guesses</th><th>I'm in</th></tr></thead><tbody>
      <?php $chans = array_unique(array_merge(array_keys(PromoPlanner::CHANNELS), array_keys($results['channels'])));
      foreach ($chans as $c):
          $n = count(array_filter($posts, fn ($p) => $p['channel'] === $c)); $np = count(array_filter($posts, fn ($p) => $p['channel'] === $c && $p['status'] === 'posted'));
          $r = $results['channels'][$c] ?? ['visits' => null, 'guesses' => 0, 'in' => 0];
          if ($n === 0 && !isset($results['channels'][$c])) continue; ?>
        <tr><td><?= $e(PromoPlanner::CHANNELS[$c] ?? $c . ' (not a planner channel)') ?></td><td><?= $n ?></td><td><?= $np ?></td>
          <td><?= $r['visits'] === null ? '–' : (int) $r['visits'] ?></td><td><?= (int) $r['guesses'] ?></td><td><?= (int) $r['in'] ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </section>

  <section class="card" style="margin-top:16px">
    <div class="card-head"><h2>Per post</h2><span class="hint">Guesses and “I’m in” (accounts and emails) from our database, by the link’s utm_content; visits from PostHog when configured.</span></div>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Post</th><th>Lang</th><th>Channel</th><th>Status</th><th>When</th><th>Visits</th><th>Guesses</th><th>I'm in</th></tr></thead><tbody>
      <?php $known = [];
      foreach ($posts as $p): $known[strtolower($p['short_id'])] = true; $r = $res($p); ?>
        <tr><td><a href="/admin/promo?view=list#p-<?= $e($p['short_id']) ?>"><?= $e(strtoupper($p['short_id'])) ?></a></td><td><?= $e($p['lang'] ?? 'en') ?></td>
          <td><?= $e(PromoPlanner::CHANNELS[$p['channel']] ?? $p['channel']) ?></td><td><?= $e($p['status']) ?></td><td><?= $e($view($p)['when']) ?></td>
          <td><?= $r['visits'] === null ? '–' : (int) $r['visits'] ?></td><td><?= (int) $r['guesses'] ?></td><td><?= (int) $r['in'] ?></td></tr>
      <?php endforeach;
      foreach ($results['posts'] as $c => $r): if (isset($known[$c])) continue; ?>
        <tr><td><?= $e($c) ?> <span class="muted">(not a planner post)</span></td><td></td><td></td><td></td><td></td>
          <td><?= $r['visits'] === null ? '–' : (int) $r['visits'] ?></td><td><?= (int) $r['guesses'] ?></td><td><?= (int) $r['in'] ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </section>
</div>
<script>
(function () {
  var csrf = <?= json_encode(csrf_token()) ?>;
  function post(card) { return card.closest('.pp-post'); }
  function apply(card, d) {
    card.querySelector('[data-out="text"]').textContent = d.text;
    var r = card.querySelector('[data-out="reply"]'); r.textContent = d.reply; r.hidden = !d.reply;
    card.querySelector('[data-copy="reply"]').hidden = !d.reply;
    card.querySelector('[data-out="link"]').textContent = d.link;
    count(card, d.chars);
    var ul = card.querySelector('[data-out="warnings"]'); ul.innerHTML = '';
    d.warnings.forEach(function (w) { var li = document.createElement('li'); li.textContent = w; ul.appendChild(li); });
  }
  function count(card, n) {
    var c = card.querySelector('[data-out="chars"]'), max = +c.dataset.max;
    c.textContent = n + ' characters' + (max ? ' / ' + max : ''); c.classList.toggle('is-over', !!max && n > max);
  }
  // While typing: the raw text's length ({{link}} and the other variables count once filled, on save).
  document.addEventListener('input', function (ev) { if (ev.target.matches('.pp-post [data-field="body"]')) count(post(ev.target), ev.target.value.length); });
  function save(el) {
    var card = post(el), say = card.querySelector('.pp-saved'), fd = new FormData();
    fd.append('csrf_token', csrf); fd.append('do', 'field'); fd.append('id', card.dataset.id);
    fd.append('field', el.dataset.field); fd.append('value', el.value);
    say.textContent = 'Saving…';
    fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (!d.ok) { say.textContent = d.error || 'Not saved'; say.style.color = '#b91c1c'; return; }
        say.style.color = ''; say.textContent = 'Saved'; apply(card, d); setTimeout(function () { say.textContent = ''; }, 1500); })
      .catch(function () { say.textContent = 'Not saved (network)'; say.style.color = '#b91c1c'; });
  }
  // Week: a card opens its post under the calendar (one at a time); a link to #p-… opens it too.
  function open(id) {
    var el = document.getElementById(id), pane = el && el.closest('.pp-pane'); if (!pane) return false;
    document.querySelectorAll('.pp-pane').forEach(function (x) { x.hidden = x !== pane || !x.hidden; });
    document.querySelectorAll('.pp-mini').forEach(function (m) { m.classList.toggle('is-open', m.dataset.open === id && !pane.hidden); });
    if (!pane.hidden) el.scrollIntoView({ block: 'start', behavior: 'smooth' });
    return true;
  }
  document.addEventListener('click', function (ev) { var m = ev.target.closest('[data-open]'); if (m && open(m.dataset.open)) ev.preventDefault(); });
  if (location.hash.indexOf('#p-') === 0) open(location.hash.slice(1));
  document.addEventListener('change', function (ev) { if (ev.target.matches('.pp-post [data-field]')) save(ev.target); });
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-copy]'); if (!b) return;
    var src = post(b).querySelector('[data-out="' + b.dataset.copy + '"]');
    navigator.clipboard.writeText(src.textContent).then(function () { var t = b.textContent; b.textContent = 'Copied ✓'; setTimeout(function () { b.textContent = t; }, 1200); });
  });
})();
</script>
<?php admin_foot(); ?>
