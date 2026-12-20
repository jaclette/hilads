<?php
/**
 * Data retention (src/Retention.php): presence > 1 day, notifications hidden from the bell > 7 days,
 * other notifications > 90 days (pending group reveals kept).
 *
 *   php scripts/retention_cleanup.php           # dry run: what would go, per table and type, oldest and newest
 *   php scripts/retention_cleanup.php --apply   # delete, in batches of 1,000 rows (a short pause between)
 *   ... --batch=500                             # another batch size
 */
declare(strict_types=1);

$args  = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$batch = 1000;
foreach ($args as $a) {
    if (preg_match('/^--batch=(\d+)$/', $a, $m)) $batch = max(1, min(10000, (int) $m[1]));
}

// ── .env (same pattern as migrate.php) ───────────────────────────────────────
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $vars = @parse_ini_file($envFile);
    if (is_array($vars)) {
        foreach ($vars as $key => $value) putenv("$key=$value");
    }
}
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/ProfileViews.php';
require_once __DIR__ . '/../src/Retention.php';

$total = 0;
echo ($apply ? "APPLY" : "DRY RUN (nothing deleted; --apply to delete)") . "\n\n";
printf("%-45s %-32s %8s  %-26s %s\n", 'rule', 'type', 'rows', 'oldest', 'newest');
foreach (Retention::report() as $r) {
    printf("%-45s %-32s %8d  %-26s %s\n", $r['rule'], $r['type'], $r['rows'], substr((string) $r['oldest'], 0, 19), substr((string) $r['newest'], 0, 19));
    $total += $r['rows'];
}
echo "\n{$total} rows " . ($apply ? "to delete now" : "would be deleted") . ".\n";
if (!$apply) exit(0);

$t = microtime(true);
$done = Retention::apply($batch, 1000, static function (string $line): void { echo "  {$line}\n"; });
echo "\nDeleted: " . json_encode($done) . sprintf(" in %.1f s\n", microtime(true) - $t);
