<?php
/**
 * Turn the comments the three quick buttons made (🔥 😍 😂 alone, not a reply) into reactions (owner, 2026-12-26).
 *
 *   php scripts/photo_reactions_convert.php            # the numbers before and after, changes nothing
 *   php scripts/photo_reactions_convert.php --apply    # converts
 *
 * One reaction per player per photo per emoji; none on the author's own photo (a reaction is not available there).
 * The comments are removed the way a deleted comment is (deleted_at, so the trigger recounts comment_count); their
 * ids are printed so a reversal can restore them (UPDATE photo_comments SET deleted_at = NULL WHERE id IN (...)).
 * The rule cannot tell a button tap from a typed single 🔥 😍 or 😂: those are converted too. Idempotent.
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
require_once __DIR__ . '/../src/PhotoReactions.php';

$apply = in_array('--apply', $argv, true);
$pdo = Database::pdo();
if (!PhotoReactions::exists()) { echo "Run migrate.php first (photo_reactions).\n"; exit(1); }

$rows = $pdo->query("
    SELECT c.id, c.photo_id, c.user_id, trim(c.body) AS emoji, (c.user_id = p.user_id) AS own
      FROM photo_comments c JOIN daily_proofs p ON p.id = c.photo_id
     WHERE c.deleted_at IS NULL AND c.hidden_at IS NULL AND c.reply_to_comment_id IS NULL AND trim(c.body) IN ('🔥', '😍', '😂')
     ORDER BY c.created_at
")->fetchAll(PDO::FETCH_ASSOC);
$visible = (int) $pdo->query("SELECT count(*) FROM photo_comments WHERE deleted_at IS NULL AND hidden_at IS NULL")->fetchColumn();
$b = static fn($v) => $v === true || $v === 't';
$keys = []; $own = 0;
foreach ($rows as $r) {
    if ($b($r['own'])) { $own++; continue; }
    $keys[$r['photo_id'] . '|' . $r['user_id'] . '|' . $r['emoji']] = $r;
}
$photos = count(array_unique(array_column($rows, 'photo_id')));
printf("Comments now: %d. Button comments: %d on %d photos (%d by the photo's own author, dropped). Reactions: %d. Comments after: %d.\n",
    $visible, count($rows), $photos, $own, count($keys), $visible - count($rows));

if (!$apply) { echo "Dry run: nothing changed. Run with --apply to convert.\n"; exit(0); }
$pdo->beginTransaction();
$ins = $pdo->prepare("INSERT INTO photo_reactions (photo_id, user_id, emoji) VALUES (?, ?, ?) ON CONFLICT DO NOTHING");
foreach ($keys as $r) $ins->execute([$r['photo_id'], $r['user_id'], $r['emoji']]);
$del = $pdo->prepare("UPDATE photo_comments SET deleted_at = now() WHERE id = ?");
foreach ($rows as $r) $del->execute([$r['id']]);
$pdo->commit();
echo "Converted. Comment ids removed: " . implode(',', array_column($rows, 'id')) . "\n";
