<?php

declare(strict_types=1);

admin_require_login();

// Admin › Messages › @hilads (owner, 2026-12-23): the @hilads account's private chats (the day's winner's message, and
// what players write to @hilads), read here and answered as @hilads (AdminHiladsInbox).

$esc = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$self = '/admin/messages/hilads';
$cid = preg_match('/^[a-f0-9]{16,64}$/', (string) ($_GET['c'] ?? '')) ? (string) $_GET['c'] : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $to = preg_match('/^[a-f0-9]{16,64}$/', (string) ($_POST['c'] ?? '')) ? (string) $_POST['c'] : '';
    try {
        $btnDest = (string) ($_POST['button'] ?? '');
        $button = $btnDest !== '' ? MessageButton::make($btnDest, (string) ($_POST['proof_id'] ?? '')) : null;
        if ($btnDest !== '' && $button === null) throw new InvalidArgumentException('That button needs a photo id (the photo\'s id, from Back office › Photos).');
        AdminHiladsInbox::reply($to, (string) ($_POST['text'] ?? ''), admin_actor(), $button);
        flash_set('success', 'Sent as @hilads. The player gets a push.');
    } catch (InvalidArgumentException $e) {
        flash_set('error', $e->getMessage());
    }
    admin_redirect($self . '?c=' . $to);
}

$thread = null;
if ($cid !== '') {
    try {
        $thread = AdminHiladsInbox::thread($cid);
    } catch (InvalidArgumentException $e) {
        flash_set('error', $e->getMessage());
    }
}
$chats = AdminHiladsInbox::chats();
$hilads = WinnerAnnounce::hiladsId();

admin_head('@hilads inbox');
admin_nav('/admin/messages/hilads');
?>
<div class="admin-main">
  <?= ui_page_head('Messages', '@hilads', 'Private chats of the @hilads account: the day\'s winner\'s message, and anything players write to @hilads. Open a chat to read it and answer as @hilads.') ?>
  <?= flash_html() ?>
  <div class="card card-pad" style="margin-bottom:16px">
    <div class="table-wrapper"><table>
      <thead><tr><th>Player</th><th>Last message</th><th>When (UTC)</th><th>New</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($chats as $c): ?>
        <tr<?= $c['id'] === $cid ? ' class="row-on"' : '' ?>>
          <td>@<?= $esc($c['username'] ?: $c['display_name']) ?><?= $c['source'] === 'winner' ? ' <span class="badge b-warn">winner</span>' : '' ?></td>
          <td><?= $c['last_mine'] ? '<span class="daily-muted">You: </span>' : '' ?><?= $esc(mb_strimwidth((string) $c['last'], 0, 90, '…')) ?></td>
          <td class="td-mono"><?= $c['last_at'] ? $esc(gmdate('D j M H:i', (int) $c['last_at'])) : '–' ?></td>
          <td><?= (int) $c['unread'] > 0 ? '<span class="badge b-info">' . (int) $c['unread'] . ' new</span>' : '' ?></td>
          <td class="td-actions"><a class="btn btn-sm" href="<?= $self ?>?c=<?= $esc($c['id']) ?>">Open</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if ($chats === []): ?><tr><td colspan="5" class="no-results">No chat yet.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div>

  <?php if ($thread !== null): [$who, $messages] = $thread; ?>
  <div class="card card-pad" id="thread">
    <h3 style="margin:0 0 10px">With @<?= $esc($who['username'] ?: $who['display_name']) ?>
      <?php if ($who['id']): ?> · <a href="/admin/users/<?= $esc($who['id']) ?>">profile</a><?php endif; ?></h3>
    <?php foreach ($messages as $m): $mine = $m['sender_id'] === $hilads; ?>
      <div style="margin:6px 0;display:flex;<?= $mine ? 'justify-content:flex-end' : '' ?>">
        <div style="max-width:70%;padding:8px 12px;border-radius:12px;<?= $mine ? 'background:var(--brand-soft);color:var(--text)' : 'background:var(--surface-2);color:var(--text)' ?>">
          <div class="daily-muted" style="font-size:12px"><?= $mine ? '@hilads' : '@' . $esc($who['username'] ?: $who['display_name']) ?> · <?= $esc(gmdate('D j M H:i', strtotime((string) $m['created_at']))) ?> UTC</div>
          <?php if ($m['deleted_at']): ?><em class="daily-muted">deleted</em>
          <?php elseif ($m['type'] === 'image'): ?><a href="<?= $esc($m['image_url']) ?>" target="_blank" rel="noopener">photo</a>
          <?php else: ?><?= nl2br($esc($m['content'])) ?><?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    <form method="post" action="<?= $self ?>" style="margin-top:12px">
      <?= csrf_input() ?><input type="hidden" name="c" value="<?= $esc($cid) ?>">
      <textarea name="text" rows="3" maxlength="<?= AdminHiladsInbox::TEXT_MAX ?>" style="width:100%" placeholder="Answer as @hilads" required></textarea>
      <div class="form-actions" style="flex-wrap:wrap">
        <label class="daily-muted">Add a button <select name="button" onchange="this.form.querySelector('[name=proof_id]').style.display = this.value === 'photo_view' ? '' : 'none'"><?= MessageButton::options(MessageButton::HILADS_DESTS) ?></select></label>
        <input type="text" name="proof_id" placeholder="Photo id" style="display:none;width:180px" aria-label="Photo id">
        <button class="btn btn-primary" type="submit">Send as @hilads</button>
        <span class="daily-muted">The player sees it in their Hilads chat and gets a push.</span></div>
    </form>
  </div>
  <?php endif; ?>
</div>
<?php admin_foot(); ?>
