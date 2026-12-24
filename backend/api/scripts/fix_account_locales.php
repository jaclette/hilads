<?php
/**
 * One-off (2026-12-24): accounts saved in English while their app runs in another language.
 * Sign-up never wrote the app's language on the account (users.locale kept its 'en' default), so pushes, the bell
 * and emails reached Spanish and French phones in English. New sign-ups and every request from an updated app now
 * save it (UserSignups::saveLocale, AuthService::currentUser).
 *
 * The app's language we know: the latest push token's locale (the app's language when it registered, including a
 * language picked in the app), else the sign-up's locale. The server never received a language choice before this
 * fix, so a saved 'en' is the default, never the player's pick.
 *
 *   php scripts/fix_account_locales.php                    # dry run: counts per language, nothing written
 *   php scripts/fix_account_locales.php --apply            # write them
 *   --since=YYYY-MM-DD   accounts created from that day (default 2026-12-17); --since=all for every account
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/DailyI18n.php';

$args  = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$since = '2026-12-17';
foreach ($args as $a) {
    if (str_starts_with($a, '--since=')) $since = substr($a, 8);
}
if ($since !== 'all' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) {
    fwrite(STDERR, "--since must be YYYY-MM-DD or all\n");
    exit(1);
}

$pdo = Database::pdo();
$sql = "
    SELECT u.id, coalesce(
             (SELECT t.locale FROM mobile_push_tokens t WHERE t.user_id = u.id AND t.locale IS NOT NULL AND t.locale <> ''
               ORDER BY t.last_used_at DESC NULLS LAST LIMIT 1),
             s.locale) AS app_locale
    FROM users u LEFT JOIN user_signups s ON s.user_id = u.id
    WHERE u.deleted_at IS NULL AND u.locale = 'en'" . ($since === 'all' ? '' : " AND u.created_at >= extract(epoch from ?::timestamptz)");
$st = $pdo->prepare($sql);
$st->execute($since === 'all' ? [] : [$since . ' 00:00:00+00']);

$fix = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $raw = strtolower(str_replace('_', '-', trim((string) $r['app_locale'])));
    if ($raw === '' || str_starts_with($raw, 'en')) continue;
    $l = DailyI18n::normalize($raw);
    if ($l === 'en') continue;               // a language we don't support: English stays
    $fix[$r['id']] = $l;
}

$per = array_count_values($fix);
arsort($per);
echo ($apply ? 'Fixing ' : 'Would fix ') . count($fix) . " account(s), since $since:\n";
foreach ($per as $l => $n) echo "  $l: $n\n";

if ($apply && $fix !== []) {
    $up = $pdo->prepare("UPDATE users SET locale = ? WHERE id = ? AND locale = 'en'");
    $done = 0;
    foreach ($fix as $id => $l) {
        $up->execute([$l, $id]);
        $done += $up->rowCount();
    }
    echo "Done: $done updated.\n";
} elseif (!$apply) {
    echo "Dry run: nothing written. Add --apply to write.\n";
}
