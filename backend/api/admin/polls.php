<?php

declare(strict_types=1);

admin_require_login();

// Admin › Polls (2026-12-21, Polls.php): the player poll pinned at the top of Hi World for signed-in players while it
// is on. One poll on at a time. Totals and breakdowns of both questions; the per-account answers for super admins
// only. The push to every account (each in their language, opening Hi World on the poll) is sent from here only.

$pdo = Database::pdo();
$esc = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $do = (string) ($_POST['do'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    try {
        if ($do === 'switch') {
            $on = !empty($_POST['on']);
            Polls::setActive($id, $on);
            flash_set('success', $on ? 'Poll on: it shows at the top of Hi World.' : 'Poll off.');
        } elseif ($do === 'create') {
            $id = Polls::create($_POST);
            flash_set('success', 'Poll added (off). Turn it on when ready.');
        } elseif ($do === 'push' || $do === 'push_test') {
            $poll = Polls::find($id) ?? throw new InvalidArgumentException('Poll not found.');
            if ($do === 'push_test') {
                $me = trim((string) (getenv('ADMIN_TEST_USER_ID') ?: ''));
                if ($me === '') throw new InvalidArgumentException('A test push needs ADMIN_TEST_USER_ID in Render.');
                $bid = PushBroadcastService::recordBroadcast(admin_actor(), $_SERVER['REMOTE_ADDR'] ?? null, Polls::text($poll['push_title'], 'en'),
                    Polls::text($poll['push_body'], 'en'), 'test', ['userId' => $me, 'poll' => $poll['id']], Polls::LINK, 1);
                Polls::dispatchPush($poll, $bid, [$me]);
                flash_set('success', 'Test push sent to your test account.');
            } else {
                if (($_POST['confirm'] ?? '') !== 'SEND') throw new InvalidArgumentException('Type SEND to confirm.');
                if (!$poll['active']) throw new InvalidArgumentException('Turn the poll on first: the push opens it in Hi World.');
                [$bid, $ids] = Polls::pushAll($poll, admin_actor(), $_SERVER['REMOTE_ADDR'] ?? null);
                flash_set('success', 'Sending to ' . count($ids) . ' accounts. Progress in Growth › Push history.');
                // Sent after the page answers (the list can take a while).
                ignore_user_abort(true);
                register_shutdown_function(static function () use ($poll, $bid, $ids): void {
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    @set_time_limit(0);
                    try { Polls::dispatchPush($poll, $bid, $ids); }
                    catch (\Throwable $e) { error_log('[poll-push] ' . $e->getMessage()); PushBroadcastService::markFailed($bid); }
                });
            }
        }
    } catch (\Throwable $e) {
        flash_set('error', $e->getMessage());
    }
    admin_redirect('/admin/polls' . ($id ? '?id=' . $id : ''));
}

// Opening the page clears the "Polls" badge (AdminSeen); the answers newer than the last visit are marked below.
$me = AdminAuth::user();
$pollsSeenPrev = AdminSeen::markSeen('polls', (string) ($me['email'] ?? 'admin'));
$pollsSeenTs = AdminSeen::epoch($pollsSeenPrev);
$pollsNew = $pollsSeenPrev !== '' ? Polls::countSinceSeen($pollsSeenPrev) : 0;
$saigon = static fn(int $ts): string => (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'))->format('M j, H:i');
$plural = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

$polls = $pdo->query("SELECT p.id, p.key, p.question, p.active, p.created_at, p.started_at, p.ended_at, p.pushed_at
                      FROM polls p ORDER BY p.id DESC")->fetchAll(PDO::FETCH_ASSOC);
foreach ($polls as &$p) $p['votes'] = Polls::results(Polls::find((int) $p['id']))['total'];   // counted answers only
unset($p);
$sel = isset($_GET['id']) ? Polls::find((int) $_GET['id']) : (Polls::active() ?? ($polls ? Polls::find((int) $polls[0]['id']) : null));
$audience = count(PushBroadcastService::resolveAudience('all', []));

// One question's table: rows = groups, columns = options (count and share of the row).
$table = static function (array $poll, string $column, string $by, string $title) use ($esc): string {
    $opts = $column === 'followup_key' ? ($poll['followup_options'] ?? []) : $poll['options'];
    // One failing breakdown shows its error and never cuts the page (the push section is below).
    try { $rows = Polls::breakdown($poll['id'], $column, $by); }
    catch (\Throwable $e) { error_log('[admin/polls] ' . $by . ': ' . $e->getMessage()); return '<h3 style="margin:16px 0 6px">' . $esc($title) . '</h3><p class="muted">Could not load this breakdown.</p>'; }
    $grid = [];
    foreach ($rows as $r) $grid[(string) $r['g']][(string) $r['o']] = (int) $r['n'];
    uasort($grid, static fn($a, $b) => array_sum($b) <=> array_sum($a));
    $h = '<h3 style="margin:16px 0 6px">' . $esc($title) . '</h3><div class="table-wrapper"><table class="data"><thead><tr><th></th><th style="width:70px">Answers</th>';
    foreach ($opts as $o) $h .= '<th>' . $esc(Polls::text($o['label'], 'en')) . '</th>';
    $h .= '</tr></thead><tbody>';
    if ($grid === []) $h .= '<tr><td colspan="' . (count($opts) + 2) . '" class="muted">No answer yet.</td></tr>';
    foreach ($grid as $g => $cells) {
        $sum = array_sum($cells);
        $h .= '<tr><td>' . $esc($g === '' ? '(unknown)' : $g) . '</td><td><b>' . $sum . '</b></td>';
        foreach ($opts as $o) {
            $n = $cells[$o['key']] ?? 0;
            $h .= '<td>' . ($n ? $n . ' <span class="muted">· ' . round($n * 100 / max(1, $sum)) . '%</span>' : '<span class="muted">0</span>') . '</td>';
        }
        $h .= '</tr>';
    }
    return $h . '</tbody></table></div>';
};

admin_head('Polls');
admin_nav('/admin/polls');
?>
<div class="admin-main">
  <?= ui_page_head('Growth', 'Polls', 'A question pinned at the top of the Hi World chat for signed-in players, while it is on. Players see the totals only after they vote, never who voted what. One poll on at a time; Admin numbers count real accounts only.') ?>
  <?= flash_html() ?>

  <section class="card" style="margin-bottom:16px">
    <div class="card-head"><h2>Polls</h2></div>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Question</th><th style="width:90px">Answers</th><th style="width:200px">Dates</th><th style="width:230px">Switch</th></tr></thead><tbody>
    <?php foreach ($polls as $p): $q = json_decode((string) $p['question'], true); ?>
      <tr<?= $sel && $sel['id'] === (int) $p['id'] ? ' class="row-on"' : '' ?>>
        <td><a href="/admin/polls?id=<?= (int) $p['id'] ?>"><?= $esc(Polls::text($q, 'en')) ?></a> <span class="muted">· <?= count($q ?? []) ?> languages</span></td>
        <td><?= (int) $p['votes'] ?></td>
        <td class="muted"><?= $p['started_at'] ? 'On since ' . $esc(substr((string) $p['started_at'], 0, 16)) : 'Never on' ?><?= $p['ended_at'] && !$p['active'] ? '<br>Off since ' . $esc(substr((string) $p['ended_at'], 0, 16)) : '' ?><?= $p['pushed_at'] ? '<br>Push sent ' . $esc(substr((string) $p['pushed_at'], 0, 16)) : '' ?></td>
        <td>
          <form method="post" style="display:flex;gap:8px;align-items:center;margin:0"><?= csrf_input() ?>
            <input type="hidden" name="do" value="switch"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
            <?php if ($p['active']): ?><span class="badge b-ok">On</span><button class="btn btn-sm">Turn off</button>
            <?php else: ?><input type="hidden" name="on" value="1"><span class="badge b-mute">Off</span><button class="btn btn-sm btn-primary">Turn on</button><?php endif; ?>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if ($polls === []): ?><tr><td colspan="4" class="muted">No poll yet: run migrate (it adds "What brought you to Hilads?").</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>

  <?php if ($sel): $res = Polls::results($sel); ?>
  <?php // The list first (owner, 2026-12-26): who answered what, then the push; the results and breakdowns in Stats. ?>
  <?= ui_pane_tabs('Answers', '/admin/polls?' . http_build_query(['id' => $sel['id']]), '/admin/polls?' . http_build_query(['id' => $sel['id'], 'pane' => 'stats'])) ?>
  <?php if (ui_pane_stats()): ?>
  <section class="card card-pad" style="margin-bottom:16px">
    <h2 style="margin-top:0">“<?= $esc(Polls::text($sel['question'], 'en')) ?>” <?= $sel['active'] ? '<span class="badge b-ok">On</span>' : '<span class="badge b-mute">Off</span>' ?></h2>
    <?php $latest = Polls::latestAnswer((int) $sel['id']); ?>
    <p style="margin:0 0 4px"><?php if ($pollsSeenTs > 0): ?><b><?= $plural($pollsNew, 'new answer', 'new answers') ?></b> since your last visit (<?= $esc($saigon($pollsSeenTs)) ?> Saigon)<?= $pollsNew > 0 ? ', marked "new" under Answers per account' : '' ?>.<?php else: ?>From now on, the answers since your last visit are counted on "Polls" in the menu and marked here.<?php endif; ?>
      Latest vote: <b><?= $latest ? $esc($saigon((int) (new DateTimeImmutable($latest))->getTimestamp())) . ' Saigon' : 'none yet' ?></b>.</p>
    <p class="muted" style="margin:0 0 8px">What players see: <?= $plural($res['total'], 'vote', 'votes') ?> from <?= $plural($res['countries'], 'country', 'countries') ?>. Internal and test accounts (admins, testers, review, fake, demo, the usernames in ANALYTICS_INTERNAL_USERNAMES) never count, here or for players; their answers stay listed below, marked "test".</p>
    <?= $table($sel, 'option_key', 'total', 'Totals') ?>
    <?php if ($sel['followup_question']): ?>
      <?= $table($sel, 'followup_key', 'total', 'Second question: “' . Polls::text($sel['followup_question'], 'en') . '” (never shown to players)') ?>
    <?php endif; ?>
  </section>

  <section class="card card-pad" style="margin-bottom:16px">
    <h2 style="margin-top:0">Breakdowns</h2>
    <?php foreach (['country' => 'By country', 'adset' => 'By ad set (utm_content)', 'photo' => 'By activity: posted a photo', 'returned' => 'By activity: came back on another day'] as $by => $title): ?>
      <?= $table($sel, 'option_key', $by, $title) ?>
      <?php if ($sel['followup_question']): ?><?= $table($sel, 'followup_key', $by, $title . ' · second question') ?><?php endif; ?>
    <?php endforeach; ?>
    <p class="muted" style="margin-top:12px">"Came back another day": seen, posted a photo, liked or wrote on a later day than the sign-up day.</p>
  </section>

  <?php else: ?>
  <section class="card" style="margin-bottom:16px">
    <div class="card-head"><h2>Answers per account</h2><span class="hint">Super admins only</span></div>
    <?php if (AdminAuth::isSuper()): $ans = Polls::answers($sel['id']); $internal = Polls::internalSet();
      $newSince = static fn(?string $t): bool => $pollsSeenTs > 0 && $t !== null && (new DateTimeImmutable($t))->getTimestamp() > $pollsSeenTs;
      $label = static function (?array $opts, ?string $key): string { foreach ($opts ?? [] as $o) if ($o['key'] === $key) return Polls::text($o['label'], 'en'); return (string) $key; }; ?>
      <div class="table-wrapper"><table class="data"><thead><tr><th>Account</th><th>Answer</th><th>Answered (UTC)</th><th>Second question</th><th>Country</th><th>Ad set</th></tr></thead><tbody>
      <?php foreach ($ans as $a): ?>
        <?php $test = isset($internal[(string) $a['user_id']]); $isNew = !$test && ($newSince($a['answered_at']) || $newSince($a['followup_at'])); ?>
        <tr class="<?= $isNew ? 'new' : '' ?>"><td><a href="/admin/users/<?= $esc($a['user_id']) ?>">@<?= $esc($a['username'] ?? $a['user_id']) ?></a><?= $isNew ? ' <span class="badge b-brand">new</span>' : '' ?><?= $test ? ' <span class="badge b-mute">test</span>' : '' ?></td>
          <td><?= $esc($label($sel['options'], $a['option_key'])) ?><?= (int) $a['changes'] > 0 ? ' <span class="muted">(changed ' . (int) $a['changes'] . '×)</span>' : '' ?></td>
          <td class="muted"><?= $esc(substr((string) $a['answered_at'], 0, 16)) ?></td>
          <td><?= $a['followup_key'] ? $esc($label($sel['followup_options'], $a['followup_key'])) . ' <span class="muted">' . $esc(substr((string) $a['followup_at'], 0, 16)) . '</span>' : '<span class="muted">-</span>' ?></td>
          <td><?= $esc($a['country'] ?? '') ?></td><td class="muted"><?= $esc($a['adset'] ?? '') ?></td></tr>
      <?php endforeach; ?>
      <?php if ($ans === []): ?><tr><td colspan="6" class="muted">No answer yet.</td></tr><?php endif; ?>
      </tbody></table></div>
    <?php else: ?>
      <div class="card-body muted">Only super admins see who answered what.</div>
    <?php endif; ?>
  </section>
  <section class="card card-pad" style="margin-bottom:16px" id="push">
    <h2 style="margin-top:0">Push</h2>
    <?php if ($sel['push_title']): ?>
      <p style="margin:0 0 4px"><b><?= $esc(Polls::text($sel['push_title'], 'en')) ?></b></p>
      <p style="margin:0 0 8px"><?= $esc(Polls::text($sel['push_body'], 'en')) ?></p>
      <p class="muted" style="margin:0 0 12px">Each account gets it in its language (<?= count($sel['push_title']) ?> languages, else English); it opens Hi World on the poll. Audience: <?= $audience ?> accounts (all accounts that kept Hilads announcements on). Nothing is sent until you press Send.<?= $sel['pushed_at'] ? ' <b>Already sent ' . $esc(substr((string) $sel['pushed_at'], 0, 16)) . ' UTC.</b>' : '' ?></p>
      <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">
        <form method="post" style="margin:0"><?= csrf_input() ?><input type="hidden" name="do" value="push_test"><input type="hidden" name="id" value="<?= $sel['id'] ?>"><button class="btn btn-sm">Send a test to my account</button></form>
        <form method="post" style="margin:0;display:flex;gap:8px;align-items:center"><?= csrf_input() ?><input type="hidden" name="do" value="push"><input type="hidden" name="id" value="<?= $sel['id'] ?>">
          <input type="text" name="confirm" placeholder="Type SEND" style="width:110px" autocomplete="off">
          <button class="btn btn-sm btn-primary"<?= $sel['active'] ? '' : ' disabled title="Turn the poll on first"' ?>>Send to <?= $audience ?> accounts</button></form>
      </div>
    <?php else: ?>
      <p class="muted">This poll has no push text.</p>
    <?php endif; ?>
  </section>

  <?php endif; ?>
  <?php endif; ?>

  <section class="card card-pad">
    <h2 style="margin-top:0">New poll</h2>
    <p class="muted" style="margin-top:0">English texts here; other languages in the translations box (missing ones show English). Added off.</p>
    <form method="post" style="display:grid;gap:10px;max-width:720px"><?= csrf_input() ?><input type="hidden" name="do" value="create">
      <label>Question<input type="text" name="question" maxlength="140" required></label>
      <label>Options (2 to 6, one per line)<textarea name="options" rows="4" required></textarea></label>
      <label>Second question (optional, results never shown to players)<input type="text" name="followup" maxlength="140"></label>
      <label>Its options (one per line)<textarea name="followup_options" rows="3"></textarea></label>
      <label>Push title<input type="text" name="push_title" maxlength="80"></label>
      <label>Push text<input type="text" name="push_body" maxlength="200"></label>
      <label>Translations (JSON, optional)<textarea name="translations" rows="6" placeholder='{"fr": {"question": "…", "options": ["…", "…"], "followup": "…", "followupOptions": ["…"], "pushTitle": "…", "pushBody": "…"}}'></textarea></label>
      <div><button class="btn btn-primary">Add the poll</button></div>
    </form>
  </section>
</div>
<?php admin_foot(); ?>
