<?php

declare(strict_types=1);

// Messages › Welcome (owner, 2026-12-26): @jaclette's welcome message to each new account (Welcome). The switch (off by
// default), the English templates and their 18 translations (generated on save, each editable), and the test's two
// groups side by side. Changes: super admins only, every change in the audit log.

admin_require_login();

$self = '/admin/messages/welcome';
$canEdit = AdminAuth::isSuper();

if ($method === 'POST') {
    csrf_verify();
    if (!$canEdit) { flash_set('error', 'Super admins only.'); admin_redirect($self); }
    $before = Welcome::settings();
    $do = (string) ($_POST['do'] ?? '');
    if ($do === 'toggle') {
        Welcome::setEnabled(($_POST['on'] ?? '') === '1', admin_actor());
        flash_set('success', ($_POST['on'] ?? '') === '1' ? 'The welcome message is on.' : 'The welcome message is off.');
    } elseif ($do === 'english') {
        $failed = Welcome::saveEnglish(array_intersect_key($_POST, array_flip(Welcome::FIELDS)), admin_actor());
        $why = $failed ? Welcome::translateError() : null;
        flash_set($failed ? 'error' : 'success', $failed ? 'Saved. Not translated (English shows there until a hand edit): ' . implode(', ', $failed) . '.'
            . ($why ? ' Why: ' . $why : ' Some texts lost a placeholder or the [ ] around the city part.') . ' Press Save and translate again to retry.' : 'Saved, and translated.');
    } elseif ($do === 'catchup') {
        if (!Welcome::settings()['enabled']) flash_set('error', 'Turn the welcome message on first.');
        elseif (!Welcome::hasCatchup()) flash_set('error', 'Run migrate.php first.');
        else {
            $n = Welcome::catchUp();
            AdminAuth::log('welcome.catchup', 'app_settings', Welcome::SETTINGS_KEY, null, ['queued' => $n, 'from' => Welcome::CATCHUP_FROM]);
            flash_set('success', $n . ' earlier accounts will get it: the 5-minute job sends 50 at a time.');
        }
        admin_redirect($self);
    } elseif ($do === 'buttons') {
        Welcome::saveButtons(['nophoto' => $_POST['btn_nophoto'] ?? '', 'posted' => $_POST['btn_posted'] ?? '', 'posted_face' => $_POST['btn_posted_face'] ?? ''], admin_actor());
        flash_set('success', 'Buttons saved: the next messages carry them.');
    } elseif ($do === 'locale') {
        $ok = Welcome::saveLocale((string) ($_POST['locale'] ?? ''), array_intersect_key($_POST, array_flip(Welcome::FIELDS)), admin_actor());
        flash_set($ok ? 'success' : 'error', $ok ? 'Saved.' : 'Not saved: keep {name}, {challenge}, {city} and the [ ] around the city part, as in the English.');
    }
    AdminAuth::log('welcome.' . $do, 'app_settings', Welcome::SETTINGS_KEY, ['enabled' => $before['enabled']], ['enabled' => Welcome::settings()['enabled']]);
    admin_redirect($self . (($_POST['locale'] ?? '') !== '' ? '#l-' . preg_replace('/[^a-z-]/', '', (string) $_POST['locale']) : ''));
}

$S = Welcome::settings();
$error = null;
$catchN = null; $catchDone = null;
try {
    $catchN = Welcome::catchupCount();
    if (Welcome::hasCatchup()) $catchDone = Database::pdo()->query("SELECT count(*) AS n, count(sent_at) AS sent, count(replied_at) AS replied FROM welcome_messages WHERE catchup")->fetch(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    error_log('[admin welcome] catchup: ' . $e->getMessage());
}
try {
    $R = Welcome::results();
    $challenge = Welcome::challengeTitle('en');
    $recent = Database::pdo()->query("SELECT w.*, u.username, u.display_name FROM welcome_messages w JOIN users u ON u.id = w.user_id ORDER BY w.created_at DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    $stats = Welcome::readStats();
    $photoAfter = Welcome::photosAfter(array_column($recent, 'user_id'));
} catch (\Throwable $ex) {
    error_log('[welcome] ' . $ex->getMessage());
    $error = 'The results could not be loaded (has migrate.php run?): ' . $ex->getMessage();
    $R = null; $recent = []; $challenge = ''; $photoAfter = [];
}
$labels = ['nophoto' => 'No photo yet', 'posted' => 'Already posted', 'posted_face' => 'Already posted, with a profile photo', 'btn_challenge' => 'Button: today\'s challenge', 'btn_profile' => 'Button: profile editor'];
$preview = function (string $locale, string $field) use ($S, $challenge): string {
    $t = Welcome::text($S, $locale, $field);
    if (str_starts_with($field, 'btn_')) return ui_e($t);
    static $titles = [];
    $c = $titles[$locale] ??= (Welcome::challengeTitle($locale) ?: ($challenge !== '' ? $challenge : 'Today\'s challenge'));
    return ui_e(Welcome::render($t, 'Sam', $c, 'Lisbon')) . '<br><span class="faint">Without a city: ' . ui_e(Welcome::render($t, 'Sam', $c, '')) . '</span>';
};
$cell = function (array $c): string {
    [$part, $of] = $c;
    if ($of < 20) return '<span class="faint">' . $part . ' of ' . $of . ' · too few to judge</span>';
    return '<b class="num">' . round(100 * $part / $of) . '%</b> <span class="faint">' . $part . ' of ' . $of . '</span>';
};
$day = fn (?int $t) => $t ? gmdate('j M', $t + 7 * 3600) : '–';

admin_head('Welcome message');
admin_nav($self);
echo '<div class="admin-main">';
echo ui_page_head('Messages', 'Welcome message', 'A private message from @jaclette to each new account, in its app language, 20 minutes after sign-up (or at the next app open after that), never during the first photo. Once per account; never to guests, test, internal, review, seeded or banned accounts, nor when either side blocked the other. Off by default. Replies arrive in your chats, tagged "Welcome".');
echo flash_html();
if ($error) echo '<div class="flash flash-error">' . ui_e($error) . '</div>';

// The list first (owner, 2026-12-26): the latest accounts right under the switch; the numbers in Stats.
echo ui_pane_tabs('Latest accounts', $self, $self . '?pane=stats');
// The switch.
$test = $S['testUntil'] !== null ? ($S['testUntil'] > time() ? 'Test until ' . gmdate('j M', $S['testUntil'] + 7 * 3600) . ': one new account in two gets it, at random.' : 'Every new account gets it (no test since ' . gmdate('j M', $S['testUntil'] + 7 * 3600) . ').')
                                    : 'Switching it on sends it to every new account.';
echo '<div class="card card-pad" style="margin-bottom:16px;display:flex;align-items:center;gap:12px;flex-wrap:wrap">'
    . '<span class="badge ' . ($S['enabled'] ? 'b-ok' : 'b-mute') . '">' . ($S['enabled'] ? 'On' : 'Off') . '</span><span class="hint">' . ui_e($test) . '</span>';
if ($canEdit) echo '<form method="post" action="' . $self . '" style="margin-left:auto">' . csrf_input() . '<input type="hidden" name="do" value="toggle"><input type="hidden" name="on" value="' . ($S['enabled'] ? '0' : '1') . '">'
    . '<button class="btn ' . ($S['enabled'] ? '' : 'btn-primary') . '" type="submit">' . ($S['enabled'] ? 'Turn off' : 'Turn on') . '</button></form>';
echo '</div>';

if (ui_pane_stats()) {
// Did they read it, and post after? (2026-12-26)
if (isset($stats)) {
    $pc = fn (int $part, int $of) => $of > 0 ? ' <span class="muted">' . round(100 * $part / $of) . '%</span>' : '';
    echo '<div class="card card-pad" style="margin-bottom:16px"><h3 style="margin:0 0 4px">Read, and posted after?</h3>'
        . '<p class="hint" style="margin:0 0 10px">The players who had never posted a photo when the message went out. Read: they opened the chat with you. Posted after it: their first Daily photo came after the message; after reading it: after opening the chat. Each message once per account. Under 20 sent, too few to judge.</p>'
        . '<div class="table-wrap"><table class="table"><thead><tr><th></th><th>Sent</th><th>Read</th><th>Posted a photo after it</th><th>Posted after reading it</th><th>Tapped the button</th><th>Done after the tap</th><th>Replied</th></tr></thead><tbody>';
    $bfNote = ' <span class="badge b-mute" title="The button was added to these messages after they were sent">backfilled</span>';
    foreach (['new' => 'New accounts, no photo yet', 'earlier' => 'Earlier accounts, no photo yet (sent by hand)', 'posted' => 'Had already posted (for comparison)',
              'new_bf' => 'New accounts, no photo yet', 'earlier_bf' => 'Earlier accounts, no photo yet (sent by hand)', 'posted_bf' => 'Had already posted (for comparison)'] as $g => $label) {
        $r = $stats[$g];
        if ($g !== 'new' && $r['sent'] === 0) continue;
        if (str_ends_with($g, '_bf')) $label .= "\x01";
        if (str_starts_with($g, 'posted')) {   // a photo after it means a second photo here: not the question, so not shown
            echo '<tr class="muted"><td>' . str_replace("\x01", '', ui_e($label)) . (str_contains($label, "\x01") ? $bfNote : '') . '</td><td>' . $r['sent'] . '</td><td>' . $r['read'] . $pc($r['read'], $r['sent']) . '</td><td>–</td><td>–</td>'
                . '<td>' . $r['tapped'] . $pc($r['tapped'], $r['sent']) . '</td><td>' . $r['done'] . $pc($r['done'], $r['tapped']) . '</td><td>' . $r['replied'] . $pc($r['replied'], $r['sent']) . '</td></tr>';
            continue;
        }
        echo '<tr><td><b>' . str_replace("\x01", '', ui_e($label)) . '</b>' . (str_contains($label, "\x01") ? $bfNote : '') . ($r['sent'] > 0 && $r['sent'] < 20 ? '<br><span class="hint">too few to judge</span>' : '') . '</td><td>' . $r['sent'] . '</td>'
            . '<td>' . $r['read'] . $pc($r['read'], $r['sent']) . '</td><td>' . $r['photo'] . $pc($r['photo'], $r['sent']) . '</td>'
            . '<td>' . $r['photo_after_read'] . $pc($r['photo_after_read'], $r['read']) . '</td>'
            . '<td>' . $r['tapped'] . $pc($r['tapped'], $r['sent']) . '</td><td>' . $r['done'] . $pc($r['done'], $r['tapped']) . '</td><td>' . $r['replied'] . $pc($r['replied'], $r['sent']) . '</td></tr>';
    }
    echo '</tbody></table></div><p class="hint" style="margin:8px 0 0">"Posted after reading it" is out of those who read it; the others out of those sent.</p></div>';
}

// The two groups.
if ($R !== null) {
    echo '<div class="card card-pad" style="margin-bottom:16px"><h3 style="margin:0 0 4px">The test: with and without the message</h3>'
        . '<p class="hint" style="margin:0 0 10px">New accounts since it was switched on, one in two at random. Day-one figures: accounts at least 24 h old; back the next day: once that day is over; back within 7 days: accounts 8 days old. Saigon days. Under 20 accounts in a group: too few to judge.</p>';
    echo '<div class="table-wrap"><table class="table"><thead><tr><th></th><th>With the message</th><th>Without</th></tr></thead><tbody>';
    echo '<tr><td>Accounts</td><td class="num">' . $R['send']['n'] . '</td><td class="num">' . $R['hold']['n'] . '</td></tr>';
    echo '<tr><td>Sent · opened · button tapped · done after the tap · replied</td><td class="num">' . $R['send']['sent'] . ' · ' . $R['send']['opened'] . ' · ' . $R['send']['tapped'] . ' · ' . $R['send']['done'] . ' · ' . $R['send']['replied'] . '</td><td class="faint">–</td></tr>';
    foreach (['day1Photo' => 'Posted on day one', 'photo24h' => 'Posted within 24 hours', 'face' => 'Profile photo set', 'reply' => 'Replied to my message', 'backNext' => 'Back the next day', 'back7' => 'Back within 7 days'] as $k => $label) {
        echo '<tr><td>' . ui_e($label) . '</td><td>' . $cell($R['send'][$k]) . '</td><td>' . ($k === 'reply' ? '<span class="faint">–</span>' : $cell($R['hold'][$k])) . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
}

} else {
// The latest accounts.
echo '<div class="card card-pad"><h3 style="margin:0 0 8px">Latest accounts</h3><div class="table-wrap"><table class="table"><thead><tr><th>Player</th><th>Group</th><th>Due</th><th>Sent</th><th>Template</th><th>Language</th><th>Read</th><th>Photo after it</th><th>Button</th><th>Replied</th></tr></thead><tbody>';
foreach ($recent as $w) {
    $ts = fn ($v) => $v ? strtotime((string) $v) : null;
    $grp = ['send' => '<span class="badge b-brand">gets it</span>', 'hold' => '<span class="badge b-mute">without</span>', 'skip' => '<span class="badge b-mute">left out: ' . ui_e((string) $w['skipped']) . '</span>'][$w['grp']] ?? '';
    if ($w['grp'] === 'send' && $w['skipped']) $grp .= ' <span class="badge b-warn">' . ui_e((string) $w['skipped']) . '</span>';
    if (!empty($w['catchup'])) $grp .= ' <span class="badge b-mute">earlier account</span>';
    echo '<tr><td><a href="/admin/users/' . ui_e(urlencode((string) $w['user_id'])) . '/edit">' . ui_e($w['username'] ? '@' . $w['username'] : ($w['display_name'] ?: $w['user_id'])) . '</a></td><td>' . $grp . '</td>'
        . '<td title="' . ui_e((string) $w['due_at']) . '">' . ui_e(gmdate('j M H:i', (int) $ts($w['due_at']) + 7 * 3600)) . '</td>'
        . '<td>' . ($w['sent_at'] ? ui_e(gmdate('j M H:i', (int) $ts($w['sent_at']) + 7 * 3600)) : '–') . '</td>'
        . '<td>' . ui_e((string) ($w['template'] ?? '–')) . '</td><td>' . ui_e((string) ($w['locale'] ?? '–')) . '</td>'
        . '<td>' . ($w['sent_at'] ? ($w['opened_at'] ? ui_e(gmdate('j M H:i', (int) $ts($w['opened_at']) + 7 * 3600)) : '<span class="muted">not yet</span>') : '–') . '</td>'
        . '<td>' . ($w['sent_at'] && ($w['template'] ?? '') === 'nophoto' ? (isset($photoAfter[$w['user_id']]) ? ui_e(gmdate('j M H:i', $photoAfter[$w['user_id']] + 7 * 3600)) : '<span class="muted">no</span>') : '–') . '</td>'
        . '<td>' . ($w['done_at'] ?? null ? 'tapped · done' : ($w['tapped_at'] ?? null ? 'tapped' : '<span class="muted">–</span>')) . '</td>'
        . '<td>' . ui_e($day($ts($w['replied_at']))) . '</td></tr>';
}
if (!$recent) echo '<tr><td colspan="10" class="muted">No account yet: it starts with the accounts created after it is switched on.</td></tr>';
echo '</tbody></table></div><p class="hint" style="margin:8px 0 0">Times: Saigon (UTC+7).</p></div>';
// Earlier accounts, once (2026-12-26).
$fromLabel = gmdate('j M', strtotime(Welcome::CATCHUP_FROM . ' 12:00:00 UTC'));
echo '<div class="card card-pad" style="margin-bottom:16px;display:flex;align-items:center;gap:12px;flex-wrap:wrap"><div><b>Earlier accounts</b><br><span class="hint">'
    . ($catchN === null ? 'Count not available.' : ui_e($catchN . ' accounts signed up from ' . $fromLabel . ' until you turned it on and never posted a photo. They get the "No photo yet" message, sent 50 every 5 minutes; kept out of the results below.'))
    . ($catchDone && (int) $catchDone['n'] > 0 ? '<br>' . ui_e('Already queued: ' . (int) $catchDone['n'] . ' · sent ' . (int) $catchDone['sent'] . ' · replied ' . (int) $catchDone['replied'] . '.') : '')
    . '</span></div>';
if ($canEdit && $catchN) echo '<form method="post" action="' . $self . '" style="margin-left:auto">' . csrf_input() . '<input type="hidden" name="do" value="catchup">'
    . '<button class="btn btn-primary" type="submit"' . ($S['enabled'] ? '' : ' disabled') . '>Send to these ' . (int) $catchN . '</button></form>';
echo '</div>';

// The button under each message (MessageButton): one destination from a fixed list, the label in the reader's language.
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 style="margin:0 0 4px">Buttons</h3><p class="hint" style="margin:0 0 10px">One button under the message, chosen from a fixed list (no links). The apps write its label in the player\'s language and show "Done" once it is done. Apps before 26 Dec only show the today and profile buttons.</p>'
    . '<form method="post" action="' . $self . '">' . csrf_input() . '<input type="hidden" name="do" value="buttons">';
foreach (['nophoto' => 'No photo yet', 'posted' => 'Posted, no profile photo', 'posted_face' => 'Posted, has a profile photo'] as $t => $lab) {
    echo '<label style="display:block;margin-bottom:8px"><b>' . ui_e($lab) . '</b> <select name="btn_' . $t . '"' . ($canEdit ? '' : ' disabled') . '>'
        . MessageButton::options(array_keys(MessageButton::DESTS), Welcome::buttonDest($S, $t)) . '</select></label>';
}
if ($canEdit) echo '<button class="btn" type="submit">Save the buttons</button>';
echo '</form></div>';

// English.
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 style="margin:0 0 4px">English</h3><p class="hint" style="margin:0 0 10px">{name} the player\'s name, {challenge} today\'s challenge in their language, {city} their city. The part in [ ] with {city} is dropped when the player has no city. Saving translates the fields you changed into the 18 other languages; your hand edits of the others stay.</p>';
echo '<form method="post" action="' . $self . '">' . csrf_input() . '<input type="hidden" name="do" value="english">';
foreach (Welcome::FIELDS as $k) {
    echo '<label style="display:block;margin-bottom:10px"><b>' . ui_e($labels[$k]) . '</b>'
        . (str_starts_with($k, 'btn_') ? '<input type="text" name="' . $k . '" maxlength="40" value="' . ui_e($S['en'][$k]) . '" style="width:100%"' . ($canEdit ? '' : ' disabled') . '>'
                                       : '<textarea name="' . $k . '" rows="3" style="width:100%"' . ($canEdit ? '' : ' disabled') . '>' . ui_e($S['en'][$k]) . '</textarea>')
        . '<span class="hint">' . $preview('en', $k) . '</span></label>';
}
if ($canEdit) echo '<button class="btn btn-primary" type="submit">Save and translate</button>';
echo '</form></div>';

// The translations.
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 style="margin:0 0 4px">Translations</h3><p class="hint" style="margin:0 0 10px">Each one editable. A language without a text shows the English. Shown with Sam, today\'s challenge and Lisbon (Lisbon stays in English here; players see their city\'s name in their language).</p>';
foreach (DailyI18n::LOCALES as $l) {
    if ($l === 'en') continue;
    $missing = count(array_filter(Welcome::FIELDS, fn ($k) => trim((string) ($S['i18n'][$l][$k] ?? '')) === ''));
    echo '<details id="l-' . $l . '"' . (in_array($l, ['fr', 'es', 'id'], true) ? ' open' : '') . ' style="border-top:1px solid var(--line);padding:8px 0"><summary style="cursor:pointer"><b>' . ui_e($l) . '</b>'
        . ($missing ? ' <span class="badge b-warn">' . $missing . ' in English</span>' : '') . '</summary>';
    echo '<form method="post" action="' . $self . '" style="margin-top:8px">' . csrf_input() . '<input type="hidden" name="do" value="locale"><input type="hidden" name="locale" value="' . $l . '">';
    foreach (Welcome::FIELDS as $k) {
        $v = (string) ($S['i18n'][$l][$k] ?? '');
        echo '<label style="display:block;margin-bottom:8px"><span class="hint">' . ui_e($labels[$k]) . '</span>'
            . (str_starts_with($k, 'btn_') ? '<input type="text" name="' . $k . '" maxlength="40" value="' . ui_e($v) . '" placeholder="' . ui_e($S['en'][$k]) . '" style="width:100%"' . ($canEdit ? '' : ' disabled') . '>'
                                           : '<textarea name="' . $k . '" rows="3" style="width:100%" placeholder="' . ui_e($S['en'][$k]) . '"' . ($canEdit ? '' : ' disabled') . '>' . ui_e($v) . '</textarea>')
            . '<span class="hint">' . $preview($l, $k) . '</span></label>';
    }
    if ($canEdit) echo '<button class="btn btn-sm" type="submit">Save ' . ui_e($l) . '</button>';
    echo '</form></details>';
}
echo '</div>';

}
echo '</div>';
admin_foot();
