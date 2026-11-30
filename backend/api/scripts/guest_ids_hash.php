<?php
/**
 * Security audit 2026-11-30, C1, run ONCE right after deploying the guest identity change: every stored guest id
 * (until now the key the apps authenticate with, also shown in every payload) becomes its public id,
 * GuestIdentity::publicId(key). From then on a key read from an old payload owns nothing (it maps to a different id),
 * while the device that holds it keeps its identity (its key maps to the same public id).
 *
 *   php scripts/guest_ids_hash.php           # dry run: rows per table and column, nothing written
 *   php scripts/guest_ids_hash.php --apply   # one transaction; refused if it already ran (app_settings marker)
 *
 * Only 32-hex values are hashed (the shape of a key); anything else ('bot', empty) is left as is. Hashing twice would
 * cut every guest off from their rows: the marker app_settings.guest_ids_hashed_at stops a second run.
 */
declare(strict_types=1);

$apply = in_array('--apply', array_slice($argv, 1), true);

$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $vars = @parse_ini_file($envFile);
    if (is_array($vars)) {
        foreach ($vars as $key => $value) putenv("$key=$value");
    }
}
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Cache.php';
require_once __DIR__ . '/../src/GuestIdentity.php';

$pdo = Database::pdo();
$done = $pdo->query("SELECT value FROM app_settings WHERE key = 'guest_ids_hashed_at'")->fetchColumn();
if ($done !== false) {
    echo "Already done on {$done}: nothing to do (a second run would cut every guest off).\n";
    exit(0);
}

// The same derivation as GuestIdentity::publicId, in SQL.
$hash = static fn(string $col): string => "substr(encode(sha256(convert_to('hilads-guest:' || {$col}, 'UTF8')), 'hex'), 1, 32)";
$check = substr(hash('sha256', 'hilads-guest:0123456789abcdef0123456789abcdef'), 0, 32);
$sql = $pdo->query("SELECT " . $hash("'0123456789abcdef0123456789abcdef'"))->fetchColumn();
if ($sql !== $check || $check !== GuestIdentity::publicId('0123456789abcdef0123456789abcdef')) {
    fwrite(STDERR, "The SQL derivation differs from GuestIdentity::publicId: stopped.\n");
    exit(1);
}

echo ($apply ? "APPLY" : "DRY RUN (nothing written; --apply to hash)") . "\n\n";
$total = 0;
$pdo->beginTransaction();
try {
    foreach (GuestIdentity::COLUMNS as $table => $cols) {
        $exists = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = ?");
        $exists->execute([$table]);
        if ($exists->fetchColumn() === false) {
            printf("%-24s %-20s %8s\n", $table, '-', 'no table');
            continue;
        }
        foreach ($cols as $col) {
            $where = "{$col} ~ '^[a-f0-9]{32}$'";
            $n = (int) $pdo->query("SELECT count(*) FROM {$table} WHERE {$where}")->fetchColumn();
            if ($apply && $n > 0) {
                $pdo->exec("UPDATE {$table} SET {$col} = " . $hash($col) . " WHERE {$where}");
            }
            printf("%-24s %-20s %8d\n", $table, $col, $n);
            $total += $n;
        }
    }
    if ($apply) {
        $pdo->prepare("INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES ('guest_ids_hashed_at', ?, now(), 'guest_ids_hash.php')")
            ->execute([gmdate('Y-m-d H:i') . ' UTC']);
        $pdo->commit();
    } else {
        $pdo->rollBack();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Stopped, nothing written: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "\n{$total} values " . ($apply ? 'hashed.' : 'would be hashed.') . "\n";
