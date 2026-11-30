<?php
/**
 * Security audit 2026-11-30, C1, run ONCE right after deploying the guest identity change: every stored guest id
 * (until now the key the apps authenticate with, also shown in every payload) becomes its public id,
 * GuestIdentity::publicId(key). From then on a key read from an old payload owns nothing (it maps to a different id),
 * while the device that holds it keeps its identity (its key maps to the same public id).
 *
 *   php scripts/guest_ids_hash.php --since="2026-11-30 15:00"           # dry run: what would change, nothing written
 *   php scripts/guest_ids_hash.php --since="2026-11-30 15:00" --apply   # one transaction; refused if it already ran
 *
 * --since is the time (UTC) the new API went live: from then on it writes public ids, which have the same shape
 * (32 hex) as the old keys. Each stored value is classed:
 *   - public (left as is): the public id of another stored value (a guest seen on both sides of the deploy), or a
 *     value first seen at or after --since (a guest new since the deploy);
 *   - old key with a public twin: hashed row by row; when the hashed row duplicates the twin's (a link, a reaction,
 *     presence...) the old duplicate is dropped, only in MERGEABLE tables (anywhere else: stopped, nothing written);
 *   - old key: hashed.
 * Anything not 32 hex ('bot', empty) is left as is. Hashing twice would cut guests off from their rows: the marker
 * app_settings.guest_ids_hashed_at stops a second run.
 */
declare(strict_types=1);

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$since = null;
foreach ($args as $a) {
    if (str_starts_with($a, '--since=')) $since = substr($a, 8);
}
if ($since === null || strtotime($since . ' UTC') === false) {
    fwrite(STDERR, "--since=\"YYYY-MM-DD HH:MM\" is required: the time (UTC) the new API went live.\n");
    exit(1);
}
$since = gmdate('Y-m-d H:i:s', strtotime($since . ' UTC')) . '+00';

$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $vars = @parse_ini_file($envFile);
    if (is_array($vars)) {
        foreach ($vars as $key => $value) {
            if (getenv($key) === false) putenv("$key=$value");   // the environment wins over .env
        }
    }
}
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Cache.php';
require_once __DIR__ . '/../src/GuestIdentity.php';

/** When a row was created, per table (to tell a guest new since the deploy). Tables absent here count as old. */
const CREATED = [
    'messages' => 'created_at', 'daily_push_log' => 'created_at', 'channel_events' => 'created_at',
    'event_series' => 'created_at', 'mobile_push_tokens' => 'created_at', 'message_reactions' => 'created_at',
    'event_participants' => 'joined_at', 'user_guest_links' => 'linked_at', 'channel_challenges' => 'created_at',
    'challenge_participants' => 'joined_at', 'user_signups' => 'signed_up_at', 'users' => 'to_timestamp(created_at)',
    'photo_watch' => 'created_at', 'presence' => 'last_seen_at', 'channel_topics' => 'created_at', 'bans' => 'created_at',
    'user_reports' => 'created_at', 'contest_interest_guest' => 'created_at', 'old_app_seen' => 'seen_at',
    'blocks' => 'created_at', 'daily_proof_reports' => 'created_at', 'photo_comment_reports' => 'created_at',
    'message_reports' => 'created_at',
];
/** Where an old key's row may be dropped when its hashed form duplicates its public twin's row. */
const MERGEABLE = ['user_guest_links', 'message_reactions', 'event_participants', 'challenge_participants', 'presence',
    'mobile_push_tokens', 'photo_watch', 'blocks', 'contest_interest_guest', 'old_app_seen'];

$pdo = Database::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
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

echo ($apply ? "APPLY" : "DRY RUN (nothing written; --apply to hash)") . ", new API live since {$since}\n\n";
$tables = [];
foreach (GuestIdentity::COLUMNS as $table => $cols) {
    $exists = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = ?");
    $exists->execute([$table]);
    if ($exists->fetchColumn() !== false) $tables[$table] = $cols;
}

$pdo->beginTransaction();
try {
    // Every stored value, with when it was first seen.
    $pdo->exec("CREATE TEMP TABLE gv (v text PRIMARY KEY, first_at timestamptz, h text, kind text) ON COMMIT DROP");
    foreach ($tables as $table => $cols) {
        $ts = CREATED[$table] ?? 'NULL::timestamptz';
        foreach ($cols as $col) {
            $pdo->exec("INSERT INTO gv (v, first_at)
                        SELECT {$col}, min({$ts}) FROM {$table} WHERE {$col} ~ '^[a-f0-9]{32}$' GROUP BY {$col}
                        ON CONFLICT (v) DO UPDATE SET first_at = least(gv.first_at, excluded.first_at)");
        }
    }
    $pdo->exec("UPDATE gv SET h = " . $hash('v'));
    $pdo->exec("UPDATE gv SET kind = 'public' WHERE v IN (SELECT h FROM gv)");
    $pdo->exec("UPDATE gv SET kind = 'twin' WHERE kind IS NULL AND h IN (SELECT v FROM gv)");
    $pdo->prepare("UPDATE gv SET kind = 'new' WHERE kind IS NULL AND first_at >= ?::timestamptz")->execute([$since]);
    $pdo->exec("UPDATE gv SET kind = 'old' WHERE kind IS NULL");
    foreach ($pdo->query("SELECT kind, count(*) FROM gv GROUP BY kind ORDER BY kind")->fetchAll(PDO::FETCH_NUM) as [$k, $n]) {
        printf("  %-7s %6d  %s\n", $k, $n, [
            'new' => 'public ids of guests new since the deploy: left as is',
            'old' => 'old keys: hashed',
            'public' => 'public ids written since the deploy: left as is',
            'twin' => 'old keys whose public id is already stored: hashed and merged',
        ][$k] ?? '');
    }
    echo "\n";

    $total = 0;
    $dropped = 0;
    foreach ($tables as $table => $cols) {
        foreach ($cols as $col) {
            $n = (int) $pdo->query("SELECT count(*) FROM {$table} WHERE {$col} IN (SELECT v FROM gv WHERE kind = 'old')")->fetchColumn();
            if ($n > 0) {
                $pdo->exec("UPDATE {$table} SET {$col} = " . $hash($col) . " WHERE {$col} IN (SELECT v FROM gv WHERE kind = 'old')");
            }
            // Old keys with a public twin: row by row, a duplicate of the twin's row dropped (mergeable tables only).
            $rows = $pdo->query("SELECT ctid::text FROM {$table} WHERE {$col} IN (SELECT v FROM gv WHERE kind = 'twin')")->fetchAll(PDO::FETCH_COLUMN);
            $upd = $pdo->prepare("UPDATE {$table} SET {$col} = " . $hash($col) . " WHERE ctid = ?::tid");
            $del = $pdo->prepare("DELETE FROM {$table} WHERE ctid = ?::tid");
            $d = 0;
            foreach ($rows as $ctid) {
                $pdo->exec('SAVEPOINT g');
                try {
                    $upd->execute([$ctid]);
                    $pdo->exec('RELEASE SAVEPOINT g');
                } catch (PDOException $e) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT g');
                    if ($e->getCode() !== '23505' || !in_array($table, MERGEABLE, true)) {
                        throw $e;
                    }
                    $del->execute([$ctid]);
                    $d++;
                }
            }
            printf("%-24s %-20s %8d%s\n", $table, $col, $n + count($rows), $d > 0 ? "  ({$d} duplicate(s) of the public twin dropped)" : '');
            $total += $n + count($rows);
            $dropped += $d;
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
echo "\n{$total} values " . ($apply ? 'hashed' : 'would be hashed') . ($dropped > 0 ? ", {$dropped} duplicate row(s) dropped" : '') . ".\n";
