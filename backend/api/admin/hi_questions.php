<?php

declare(strict_types=1);

admin_require_login();

// Admin › Hi questions: the Hi chat's "question of the day" (HiQuestions). One list per
// scope (a city channel: local tips, {city} = the city's name; World: compare cities),
// rotated by date; an empty list uses the built-in defaults. The switch turns the
// question off everywhere.

$pdo = Database::pdo();
$esc = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $do = (string) ($_POST['do'] ?? '');
    try {
        if ($do === 'switch') {
            $pdo->prepare("INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES ('hi_question_enabled', ?, now(), ?)
                           ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by")->execute([!empty($_POST['enabled']) ? '1' : '0', admin_actor()]);
            AppConfig::forgetSettings();
            flash_set('success', 'Question of the day ' . (!empty($_POST['enabled']) ? 'on' : 'off') . '.');
        } elseif ($do === 'format') {
            $pdo->prepare("INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES ('hi_new_format', ?, now(), ?)
                           ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by")->execute([!empty($_POST['enabled']) ? '1' : '0', admin_actor()]);
            AppConfig::forgetSettings();
            flash_set('success', 'New question format ' . (!empty($_POST['enabled']) ? 'on' : 'off: questions are posted and answered as before, from the next day\'s question (a question already posted keeps its format)') . '.');
        } elseif ($do === 'schedule') {
            // A scheduled question (new format): its day, type, text and quick answers (one per line, in order:
            // "key | English label", "| nosort" to show it outside the board's sort). Changed text is translated again.
            $id = (int) ($_POST['id'] ?? 0);
            $text = trim((string) ($_POST['text'] ?? ''));
            if ($text === '' || mb_strlen($text) > 200) throw new InvalidArgumentException('Write a question (200 characters max).');
            $kind = ($_POST['kind'] ?? '') === 'comparable' ? 'comparable' : 'tip';
            $day = trim((string) ($_POST['day'] ?? ''));
            if ($day !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) throw new InvalidArgumentException('Day as YYYY-MM-DD.');
            $old = null;
            if ($id > 0) {
                $st = $pdo->prepare("SELECT * FROM hi_questions WHERE id = ?");
                $st->execute([$id]);
                $old = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $oldChoices = [];
            foreach (json_decode((string) ($old['choices'] ?? ''), true) ?: [] as $c) $oldChoices[$c['key']] = $c;
            $choices = [];
            if ($kind === 'comparable') {
                foreach (preg_split('/\R/', (string) ($_POST['choices'] ?? '')) as $line) {
                    $parts = array_map('trim', explode('|', $line));
                    if (($parts[0] ?? '') === '') continue;
                    $key = preg_replace('/[^a-z0-9_]/', '', strtolower($parts[0]));
                    $label = $parts[1] ?? '';
                    if ($key === '' || $label === '' || mb_strlen($label) > 40) throw new InvalidArgumentException('Each quick answer: "key | English label" (40 characters max).');
                    $c = ['key' => $key, 'en' => $label, 'i18n' => (($oldChoices[$key]['en'] ?? null) === $label) ? ($oldChoices[$key]['i18n'] ?? []) : []];
                    if (strtolower($parts[2] ?? '') === 'nosort') $c['sort'] = false;
                    $choices[] = $c;
                }
                if (count($choices) < 3 || count($choices) > 6) throw new InvalidArgumentException('A comparable question needs 3 to 6 quick answers.');
                if (count(array_unique(array_column($choices, 'key'))) !== count($choices)) throw new InvalidArgumentException('Each quick answer needs its own key.');
            }
            $i18n = ($old !== null && $old['text'] === $text) ? (json_decode((string) ($old['i18n'] ?? ''), true) ?: []) : [];
            $missing = $i18n === [] || array_filter($choices, static fn($c) => $c['i18n'] === []) !== [];
            $note = '';
            if ($missing) {
                $tr = HiQuestionTranslate::translate($text, array_column($choices, 'en', 'key'));
                if ($tr === []) $note = ' Not translated (no API key or an error): it shows in English.';
                else {
                    $i18n = $tr['text'];
                    foreach ($choices as &$c) $c['i18n'] = $tr['choices'][$c['key']] ?? $c['i18n'];
                    unset($c);
                    $note = ' Translated into ' . count($i18n) . ' languages.';
                }
            }
            $vals = [$text, $kind, $kind === 'comparable' ? json_encode($choices, JSON_UNESCAPED_UNICODE) : null, json_encode($i18n ?: (object) [], JSON_UNESCAPED_UNICODE),
                     $day !== '' ? $day : null, !empty($_POST['active']) ? 't' : 'f'];
            if ($id > 0) {
                $pdo->prepare("UPDATE hi_questions SET text = ?, kind = ?, choices = ?::jsonb, i18n = ?::jsonb, day = ?::date, active = ? WHERE id = ?")->execute([...$vals, $id]);
            } else {
                $pdo->prepare("INSERT INTO hi_questions (scope, text, kind, choices, i18n, day, active, position) VALUES ('city', ?, ?, ?::jsonb, ?::jsonb, ?::date, ?, 0)")->execute($vals);
            }
            flash_set('success', 'Saved.' . $note);
        } elseif ($do === 'add') {
            $scope = ($_POST['scope'] ?? '') === 'world' ? 'world' : 'city';
            $text  = trim((string) ($_POST['text'] ?? ''));
            if ($text === '' || mb_strlen($text) > 200) throw new InvalidArgumentException('Write a question (200 characters max).');
            $pdo->prepare("INSERT INTO hi_questions (scope, text, position) VALUES (?, ?, (SELECT coalesce(max(position), 0) + 1 FROM hi_questions WHERE scope = ?))")
                ->execute([$scope, $text, $scope]);
            flash_set('success', 'Question added.');
        } elseif ($do === 'save') {
            $id = (int) ($_POST['id'] ?? 0);
            $text = trim((string) ($_POST['text'] ?? ''));
            if ($text === '' || mb_strlen($text) > 200) throw new InvalidArgumentException('Write a question (200 characters max).');
            $pdo->prepare("UPDATE hi_questions SET text = ?, position = ?, active = ? WHERE id = ?")
                ->execute([$text, (int) ($_POST['position'] ?? 0), !empty($_POST['active']) ? 't' : 'f', $id]);
            flash_set('success', 'Saved.');
        } elseif ($do === 'delete') {
            $pdo->prepare("DELETE FROM hi_questions WHERE id = ?")->execute([(int) ($_POST['id'] ?? 0)]);
            flash_set('success', 'Deleted.');
        } elseif ($do === 'seed') {
            $scope = ($_POST['scope'] ?? '') === 'world' ? 'world' : 'city';
            $ins = $pdo->prepare("INSERT INTO hi_questions (scope, text, position) VALUES (?, ?, ?)");
            foreach ($scope === 'world' ? HiQuestions::WORLD : HiQuestions::CITY as $i => $q) $ins->execute([$scope, $q, $i + 1]);
            flash_set('success', 'Default questions copied, edit them freely.');
        }
    } catch (\Throwable $e) {
        flash_set('error', $e->getMessage());
    }
    admin_redirect('/admin/hi-questions');
}

$rows = $pdo->query("SELECT * FROM hi_questions ORDER BY scope, position, id")->fetchAll(PDO::FETCH_ASSOC);
$by   = ['city' => [], 'world' => []];
$planned = [];
foreach ($rows as $r) {
    // The new format's questions (a type, quick answers, a day; or kept in reserve) have their own section.
    if (($r['slug'] ?? null) !== null || ($r['day'] ?? null) !== null || ($r['kind'] ?? 'tip') === 'comparable') { $planned[] = $r; continue; }
    $by[$r['scope']][] = $r;
}
usort($planned, static fn($a, $b) => [$a['day'] === null ? 1 : 0, (string) $a['day'], (int) $a['id']] <=> [$b['day'] === null ? 1 : 0, (string) $b['day'], (int) $b['id']]);
$editId = (int) ($_GET['edit'] ?? 0);
$today = DailyClock::currentDate();

// Opening the page clears the menu badge (new answers from real players); answers newer than the last visit are marked.
$seenTs  = AdminSeen::epoch(AdminSeen::markSeen('hi', admin_actor()));
$answers = [];
$perDay  = [];
$statsError = null;
try {
    $answers = AdminHiAnswers::answers($today);
    $perDay  = AdminHiAnswers::days(14);
} catch (\Throwable $e) {
    $statsError = $e->getMessage();
}
$flag = static fn (?string $cc): string => $cc && preg_match('/^[A-Za-z]{2}$/', $cc)
    ? mb_chr(0x1F1E6 + ord(strtoupper($cc)[0]) - 65) . mb_chr(0x1F1E6 + ord(strtoupper($cc)[1]) - 65) : '';
$dash = static fn ($v): string => $v === null ? '<span class="faint">–</span>' : number_format((int) $v);

admin_head('Hi questions');
admin_nav('/admin/hi-questions');
?>
<div class="admin-main">
  <?= ui_page_head('Today', 'Hi questions', 'Once a day Hilads posts one question in every city chat (<code>{city}</code> becomes the city\'s name) and one in World. The list rotates by date; with no question here, the built-in ones are used.') ?>
  <?= flash_html() ?>
  <?php // The list first (owner, 2026-12-26): today's answers, then the settings and the schedule; the per-day numbers in Stats. ?>
  <?= ui_pane_tabs('Answers', '/admin/hi-questions', '/admin/hi-questions?pane=stats') ?>
  <?php if (ui_pane_stats()): ?>
  <?php if (!$statsError): ?>
  <section class="card" style="margin-bottom:16px">
    <div class="card-head"><h2>Per day</h2>
      <span class="hint">Challenge days (UTC+7, from the 09:00 drop) · real players · saw = the question on screen (Hi bar, a city chat or World), started = the reply box opened, both recorded from 2026-12-23 (“–” before, and only from the app update that sends them) · rate = answered / saw · replies and likes received on that day's answers</span></div>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Day</th><th>Type</th><th class="num">Saw</th><th class="num">Started</th><th class="num">Answered</th><th class="num">Rate</th><th class="num">Answers</th><th class="num">Reactions</th><th class="num">No reaction</th><th class="num">Board opened</th><th class="num">Back next day</th><th class="num">Replies</th><th class="num">Likes</th></tr></thead><tbody>
      <?php foreach ($perDay as $d): ?>
        <tr>
          <td><?= $esc($d['day']) ?><?= $d['day'] === $today ? ' <span class="faint">today</span>' : '' ?></td>
          <td><?= $d['kind'] === 'comparable' ? 'Comparable' : ($d['kind'] === 'tip' ? 'Local tip' : '<span class="faint">old</span>') ?></td>
          <td class="num"><?= $dash($d['saw']) ?></td>
          <td class="num"><?= $dash($d['started']) ?></td>
          <td class="num"><?= number_format($d['answered']) ?></td>
          <td class="num"><?= $d['rate'] === null ? '<span class="faint">–</span>' : $d['rate'] . '%' ?></td>
          <td class="num"><?= number_format($d['answers']) ?></td>
          <td class="num"><?= $dash($d['reactions']) ?></td>
          <td class="num"><?= $dash($d['unreacted']) ?></td>
          <td class="num"><?= $dash($d['boardOpened']) ?></td>
          <td class="num"><?= $d['returned'] === null ? '<span class="faint">–</span>' : number_format($d['returned']) . ' / ' . number_format((int) $d['answererAccounts']) ?></td>
          <td class="num"><?= number_format($d['replies']) ?></td>
          <td class="num"><?= number_format($d['likes']) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php
      // One line comparing the two types over these days (days of each type, answered and reactions per day, rate).
      $cmp = [];
      foreach ($perDay as $d) {
          if (!in_array($d['kind'], ['comparable', 'tip'], true)) continue;
          $c = &$cmp[$d['kind']];
          $c['days'] = ($c['days'] ?? 0) + 1; $c['answered'] = ($c['answered'] ?? 0) + $d['answered'];
          $c['saw'] = ($c['saw'] ?? 0) + (int) $d['saw']; $c['reactions'] = ($c['reactions'] ?? 0) + (int) $d['reactions'];
          unset($c);
      }
      $line = static fn(string $name, ?array $c): string => $c === null ? "{$name}: no day yet" : sprintf('%s: %d day%s, %.1f answered a day, rate %s, %.1f reactions a day',
          $name, $c['days'], $c['days'] === 1 ? '' : 's', $c['answered'] / $c['days'], $c['saw'] > 0 ? round(100 * $c['answered'] / $c['saw']) . '%' : '–', $c['reactions'] / $c['days']);
    ?>
    <div class="card-body"><span class="hint" style="margin:0"><?= $esc($line('Comparable', $cmp['comparable'] ?? null)) ?> · <?= $esc($line('Local tip', $cmp['tip'] ?? null)) ?> · reactions, no reaction and back next day count real players only; back next day = the day's answerers with an account who opened Hilads the next day (Saigon day). Small numbers: don't conclude from a few days.</span></div>
  </section>
  <?php endif; ?>
  <?php else: ?>
  <section class="card" style="margin-bottom:16px">
    <div class="card-head"><h2>Today's answers</h2>
      <span class="hint"><?= $esc($today) ?> · real players only (no test, internal, fake, demo, review or banned accounts, not @hilads or @jaclette) · latest first · “Open” opens the answer in the app (on your phone), to like it and reply</span></div>
    <?php if ($statsError): ?><div class="card-body"><div class="flash flash-error"><?= $esc($statsError) ?></div></div>
    <?php elseif ($answers === []): ?><div class="card-body"><?= ui_empty('No answer yet today', 'Answers from real players to today\'s question show here as they come.') ?></div>
    <?php else: ?>
    <div class="table-wrapper"><table class="data"><thead><tr><th>Player</th><th>City</th><th>Answer</th><th style="width:60px">Likes</th><th style="width:70px">Replies</th><th style="width:80px">First day</th><th style="width:90px"></th></tr></thead><tbody>
      <?php foreach ($answers as $a): $new = $seenTs > 0 && $a['at'] > $seenTs; ?>
        <tr>
          <td><a href="/admin/users/<?= rawurlencode($a['userId']) ?>/edit"><b>@<?= $esc($a['username'] ?? '?') ?></b></a><?= $new ? ' <span class="badge b-info">new</span>' : '' ?>
            <div class="hint" style="margin:0"><?= ui_ago($a['at']) ?></div></td>
          <td><span style="font-size:15px"><?= $flag($a['country']) ?></span> <?= $esc($a['city']) ?></td>
          <td style="max-width:420px;white-space:normal"><?= $a['photo'] ? '<a href="' . $esc($a['photo']) . '" target="_blank" rel="noopener">Photo</a> ' : '' ?><?= $esc($a['text']) ?></td>
          <td class="num"><?= (int) $a['likes'] ?></td>
          <td class="num"><?= (int) $a['replies'] ?></td>
          <td><?= $a['firstDay'] ? '<b>Yes</b>' : 'No' ?></td>
          <td><a class="btn btn-sm" href="<?= $esc($a['link']) ?>">Open</a></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </section>
  <div class="card card-pad" style="margin-bottom:16px">
    <form method="post" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:0">
      <?= csrf_input() ?><input type="hidden" name="do" value="switch">
      <label class="check"><input type="checkbox" name="enabled" value="1"<?= HiQuestions::enabled() ? ' checked' : '' ?>> Post the question of the day</label>
      <button class="btn btn-sm">Save</button>
    </form>
    <form method="post" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:12px 0 0">
      <?= csrf_input() ?><input type="hidden" name="do" value="format">
      <label class="check"><input type="checkbox" name="enabled" value="1"<?= HiQuestions::newFormat() ? ' checked' : '' ?>> New question format</label>
      <button class="btn btn-sm">Save</button>
      <span class="hint" style="margin:0">On: the day's scheduled question below (quick answers, react step, world board). Off: the question is posted and answered exactly as before, from the next question posted.</span>
    </form>
  </div>
  <section class="card" style="margin-bottom:16px">
    <div class="card-head"><h2>Scheduled questions (new format)</h2>
      <span class="hint">One question a day for every city chat, from its day. Comparable: 3 to 6 quick answers in order (the board's order); local tip: free text. A day with no question here uses the rotation below. A question without a day is kept in reserve. Changed text or answers are translated again on save (ANTHROPIC_API_KEY).</span></div>
    <div class="table-wrapper"><table class="data"><thead><tr><th style="width:110px">Day</th><th style="width:110px">Type</th><th>Question</th><th>Quick answers</th><th style="width:70px">Languages</th><th style="width:60px">On</th><th style="width:80px"></th></tr></thead><tbody>
      <?php foreach ($planned as $r): $cs = json_decode((string) ($r['choices'] ?? ''), true) ?: []; $tr = json_decode((string) ($r['i18n'] ?? ''), true) ?: []; ?>
        <tr<?= $r['day'] === $today ? ' class="row-on"' : '' ?>>
          <td><?= $r['day'] ? $esc($r['day']) . ($r['day'] === $today ? ' <span class="faint">today</span>' : '') : '<span class="faint">reserve</span>' ?></td>
          <td><?= $r['kind'] === 'comparable' ? 'Comparable' : 'Local tip' ?></td>
          <td style="white-space:normal"><?= $esc($r['text']) ?></td>
          <td style="white-space:normal"><?= $esc(implode(' · ', array_map(static fn($c) => $c['en'] . (($c['sort'] ?? true) === false ? ' (outside the sort)' : ''), $cs))) ?></td>
          <td class="num"><?= $r['kind'] === 'comparable' || $tr !== [] ? count($tr) + 1 : 'built-in' ?></td>
          <td><?= ($r['active'] === true || $r['active'] === 't') ? 'Yes' : 'No' ?></td>
          <td><a class="btn btn-sm" href="/admin/hi-questions?edit=<?= (int) $r['id'] ?>#edit">Edit</a></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php $e = null; foreach ($planned as $r) if ((int) $r['id'] === $editId) $e = $r;
          $ec = $e ? (json_decode((string) ($e['choices'] ?? ''), true) ?: []) : []; ?>
    <div class="card-body" id="edit">
      <h3 style="margin:0 0 10px"><?= $e ? 'Edit the question of ' . $esc($e['day'] ?? 'the reserve') : 'Add a question' ?></h3>
      <form method="post" style="display:grid;gap:10px;max-width:720px;margin:0">
        <?= csrf_input() ?><input type="hidden" name="do" value="schedule"><input type="hidden" name="id" value="<?= (int) ($e['id'] ?? 0) ?>">
        <div style="display:flex;gap:10px;flex-wrap:wrap">
          <label>Day <input class="input" type="date" name="day" value="<?= $esc($e['day'] ?? '') ?>"></label>
          <label>Type <select class="input" name="kind"><option value="comparable"<?= ($e['kind'] ?? 'comparable') === 'comparable' ? ' selected' : '' ?>>Comparable (quick answers)</option><option value="tip"<?= ($e['kind'] ?? '') === 'tip' ? ' selected' : '' ?>>Local tip (free text)</option></select></label>
          <label class="check"><input type="checkbox" name="active" value="1"<?= !$e || $e['active'] === true || $e['active'] === 't' ? ' checked' : '' ?>> On</label>
        </div>
        <label>Question (English, {city} = the city's name) <input class="input" type="text" name="text" maxlength="200" style="width:100%" value="<?= $esc($e['text'] ?? '') ?>" placeholder="In {city}, what time do you eat dinner?"></label>
        <label>Quick answers, one per line, in order: <code>key | English label</code>, add <code>| nosort</code> to show one outside the sort (comparable only)
          <textarea class="input" name="choices" rows="7" style="width:100%;font-family:monospace" placeholder="before7 | Before 7 pm&#10;7pm | 7 pm"><?= $esc(implode("\n", array_map(static fn($c) => $c['key'] . ' | ' . $c['en'] . (($c['sort'] ?? true) === false ? ' | nosort' : ''), $ec))) ?></textarea></label>
        <div><button class="btn btn-primary btn-sm"><?= $e ? 'Save' : 'Add' ?></button><?= $e ? ' <a class="btn btn-sm" href="/admin/hi-questions#edit">New question</a>' : '' ?></div>
      </form>
    </div>
  </section>
  <?php foreach (['city' => 'City chats', 'world' => 'World'] as $scope => $title): ?>
  <section class="card" style="margin-bottom:16px">
    <div class="card-head"><h2><?= $esc($title) ?></h2>
      <span class="hint"><?php if ($scope === 'world'): ?>Not posted since 2026-12-20: World shows each reader's city question, and every city answer is shared there. Kept for the record.<?php else: ?>Today: “<?= $esc(HiQuestions::render(HiQuestions::textFor($scope, $today), 'Saigon')) ?>” · one question a day for every city, {city} = each city's name, answers shared in World<?php endif; ?></span></div>
    <?php if ($by[$scope] === []): ?>
      <div class="card-body"><form method="post" style="display:flex;gap:10px;align-items:center;margin:0"><?= csrf_input() ?><input type="hidden" name="do" value="seed"><input type="hidden" name="scope" value="<?= $scope ?>">
        <span class="muted">Using the <?= count($scope === 'world' ? HiQuestions::WORLD : HiQuestions::CITY) ?> built-in questions.</span>
        <button class="btn btn-sm">Copy them here to edit</button></form></div>
    <?php endif; ?>
    <div class="table-wrapper"><table class="data"><thead><tr><th style="width:90px">Order</th><th>Question</th><th style="width:60px">On</th><th style="width:170px"></th></tr></thead><tbody>
      <?php foreach ($by[$scope] as $r): $fid = 'q' . (int) $r['id']; ?>
        <tr>
          <td><input class="input" form="<?= $fid ?>" type="number" name="position" value="<?= (int) $r['position'] ?>" style="width:70px" aria-label="Order"></td>
          <td><input class="input" form="<?= $fid ?>" type="text" name="text" value="<?= $esc($r['text']) ?>" maxlength="200" style="width:100%" aria-label="Question"></td>
          <td><input form="<?= $fid ?>" type="checkbox" name="active" value="1"<?= ($r['active'] === true || $r['active'] === 't') ? ' checked' : '' ?> aria-label="On"></td>
          <td><div style="display:flex;gap:6px;justify-content:flex-end">
            <form id="<?= $fid ?>" method="post" style="margin:0"><?= csrf_input() ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-sm">Save</button></form>
            <form method="post" style="margin:0" data-confirm="Delete this question?" data-confirm-text="It leaves the rotation." data-confirm-button="Delete"><?= csrf_input() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-sm btn-danger">Delete</button></form>
          </div></td>
        </tr>
      <?php endforeach; ?>
      <tr>
        <td></td>
        <td><input class="input" form="add-<?= $scope ?>" type="text" name="text" maxlength="200" style="width:100%" aria-label="New question"
                   placeholder="<?= $scope === 'city' ? "Where's the best phở in {city}?" : 'What do people in your city eat for breakfast?' ?>"></td>
        <td></td>
        <td><form id="add-<?= $scope ?>" method="post" style="margin:0;display:flex;justify-content:flex-end"><?= csrf_input() ?><input type="hidden" name="do" value="add"><input type="hidden" name="scope" value="<?= $scope ?>"><button class="btn btn-sm btn-primary">Add</button></form></td>
      </tr>
    </tbody></table></div>
  </section>
  <?php endforeach; ?>
  <?php endif; ?>
</div>
<?php
admin_foot();
