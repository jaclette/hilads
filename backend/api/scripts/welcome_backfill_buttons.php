<?php
/**
 * Add the action button to the welcome messages already sent, in place (owner, 2026-12-26).
 *
 *   php scripts/welcome_backfill_buttons.php            # counts only, changes nothing
 *   php scripts/welcome_backfill_buttons.php --apply    # writes the buttons
 *
 * The button follows the player's state now: no photo yet → today ("Take today's photo"); a photo but no profile
 * photo → profile_photo ("Add my photo"); both → reply ("Write to Jacques"). Only the message's payload changes:
 * no new message, no push, no unread mark, the chat keeps its place in the list (conversations.updated_at untouched).
 * A player with two welcome messages keeps the button on the first only. The button is marked backfilled, and
 * welcome_messages.button_backfilled_at keeps these out of the stats of the messages that had one from the start.
 * The old action/label of this morning's apps follows the new button (reply: none). Idempotent.
 */

declare(strict_types=1);

$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $m) && getenv($m[1]) === false) {
            putenv($m[1] . '=' . trim($m[2], "\"' "));
        }
    }
}
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Cache.php';
require_once __DIR__ . '/../src/AppConfig.php';
require_once __DIR__ . '/../src/DailyI18n.php';
require_once __DIR__ . '/../src/MessageButton.php';
require_once __DIR__ . '/../src/Welcome.php';

$apply = in_array('--apply', $argv, true);
$pdo = Database::pdo();
$s = Welcome::settings();

$rows = $pdo->query("
    SELECT m.id, m.payload::text AS payload, w.user_id, w.message_id, w.button_backfilled_at,
           EXISTS (SELECT 1 FROM daily_proofs p WHERE p.user_id = w.user_id AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false)) AS photo,
           coalesce(u.profile_photo_url, '') <> '' AS face,
           row_number() OVER (PARTITION BY w.user_id ORDER BY m.created_at) AS nth
      FROM conversation_messages m
      JOIN conversation_participants cp ON cp.conversation_id = m.conversation_id AND cp.user_id <> m.sender_id
      JOIN welcome_messages w ON w.user_id = cp.user_id
      JOIN users u ON u.id = w.user_id
     WHERE m.payload->>'kind' = 'welcome' AND m.deleted_at IS NULL
")->fetchAll(PDO::FETCH_ASSOC);

$count = ['today' => 0, 'profile_photo' => 0, 'reply' => 0, 'second' => 0, 'already' => 0];
$b = static fn($v) => $v === true || $v === 't' || $v === 1 || $v === '1';
$pdo->beginTransaction();
foreach ($rows as $r) {
    $p = json_decode((string) $r['payload'], true) ?: [];
    if ((int) $r['nth'] > 1) {
        // A second welcome to the same player: no button.
        $count['second']++;
        if ($apply) {
            unset($p['button'], $p['action'], $p['label']);
            $pdo->prepare("UPDATE conversation_messages SET payload = ?::jsonb WHERE id = ?")->execute([json_encode($p, JSON_UNESCAPED_UNICODE), $r['id']]);
        }
        continue;
    }
    if (!empty($p['button']) || $r['button_backfilled_at'] !== null) { $count['already']++; continue; }
    $dest = !$b($r['photo']) ? 'today' : (!$b($r['face']) ? 'profile_photo' : 'reply');
    $count[$dest]++;
    if (!$apply) continue;
    $p['button'] = MessageButton::make($dest) + ['backfilled' => true];
    unset($p['action'], $p['label']);
    $legacy = ['today' => ['challenge', 'btn_challenge'], 'profile_photo' => ['profile', 'btn_profile']][$dest] ?? null;
    if ($legacy !== null) $p += ['action' => $legacy[0], 'label' => Welcome::text($s, (string) ($p['locale'] ?? 'en'), $legacy[1])];
    $pdo->prepare("UPDATE conversation_messages SET payload = ?::jsonb WHERE id = ?")->execute([json_encode($p, JSON_UNESCAPED_UNICODE), $r['id']]);
    $pdo->prepare("UPDATE welcome_messages SET button_backfilled_at = now() WHERE user_id = ?")->execute([$r['user_id']]);
}
$apply ? $pdo->commit() : $pdo->rollBack();

printf("%s %d welcome messages: Take today's photo %d, Add my photo %d, Write to Jacques %d, second message (no button) %d, already done %d\n",
    $apply ? 'Wrote' : 'Would write (dry run)', count($rows), $count['today'], $count['profile_photo'], $count['reply'], $count['second'], $count['already']);
