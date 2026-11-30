<?php

declare(strict_types=1);

/**
 * The privacy policy's retention, run every night by Retention::daily once turned on (security audit 2026-11-30, H7):
 * - raw IP addresses (messages, bans) older than IP_DAYS: only the salted one-way fingerprint stays (Invites::ipHash,
 *   computed now when missing), plus the country and approximate city already stored (policy §06);
 * - accounts deleted more than AccountPurge::GRACE_DAYS ago: purged (AccountPurge; policy §07: within 30 days).
 * Private messages: kept while the account exists, removed with it (policy §06), so no time-based deletion.
 * Off until app_settings.privacy_retention = 'on' (scripts/privacy_cleanup.php --enable, after its dry run): turning it
 * on is the owner's go for deleting production data.
 */
final class PrivacyRetention
{
    public const IP_DAYS = 30;
    public const SETTING = 'privacy_retention';

    public static function enabled(): bool
    {
        $stmt = Database::pdo()->prepare("SELECT value FROM app_settings WHERE key = ?");
        $stmt->execute([self::SETTING]);
        return $stmt->fetchColumn() === 'on';
    }

    public static function setEnabled(bool $on, string $by): void
    {
        Database::pdo()->prepare("
            INSERT INTO app_settings (key, value, updated_at, updated_by) VALUES (?, ?, now(), ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now(), updated_by = EXCLUDED.updated_by
        ")->execute([self::SETTING, $on ? 'on' : 'off', $by]);
    }

    /** What a run would change: rows per kind. Reads only. */
    public static function report(): array
    {
        $pdo = Database::pdo();
        $q = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
        $old = "created_at < now() - interval '" . self::IP_DAYS . " days'";
        return [
            'messages with a raw IP > ' . self::IP_DAYS . ' days' => $q("SELECT count(*) FROM messages WHERE ip_address IS NOT NULL AND {$old}"),
            'bans with a raw IP > ' . self::IP_DAYS . ' days'     => $q("SELECT count(*) FROM bans WHERE ip_address IS NOT NULL AND {$old}"),
            'accounts deleted > ' . AccountPurge::GRACE_DAYS . ' days, not purged' => $q(self::toPurgeSql('count(*)')),
            'uploads never posted > ' . Uploads::ORPHAN_DAYS . ' days' => $q("SELECT count(*) FROM uploads WHERE used_at IS NULL AND created_at < now() - interval '" . Uploads::ORPHAN_DAYS . " days'"),
        ];
    }

    private static function toPurgeSql(string $select): string
    {
        return "SELECT {$select} FROM users WHERE deleted_at IS NOT NULL AND purged_at IS NULL
                AND deleted_at < now() - interval '" . AccountPurge::GRACE_DAYS . " days'";
    }

    /** One run: IPs scrubbed (in batches), accounts purged (at most $maxAccounts). */
    public static function run(int $batch = 1000, int $maxBatches = 50, int $maxAccounts = 50): array
    {
        return ['ips' => self::scrubIps($batch, $maxBatches), 'accounts' => self::purgeAccounts($maxAccounts),
                // Files uploaded but never posted (security audit M9), with the same go.
                'orphan_uploads' => class_exists('Uploads') ? Uploads::purgeOrphans() : 0];
    }

    /** Raw IPs older than IP_DAYS replaced by their fingerprint: rows changed per table. */
    public static function scrubIps(int $batch = 1000, int $maxBatches = 50): array
    {
        $pdo = Database::pdo();
        $done = [];
        foreach (['messages' => 'id', 'bans' => 'id'] as $table => $key) {
            $done[$table] = 0;
            for ($i = 0; $i < $maxBatches; $i++) {
                $rows = $pdo->query("SELECT {$key} AS k, ip_address AS ip, ip_hash AS h FROM {$table}
                                     WHERE ip_address IS NOT NULL AND created_at < now() - interval '" . self::IP_DAYS . " days'
                                     LIMIT " . (int) $batch)->fetchAll(PDO::FETCH_ASSOC);
                if ($rows === []) break;
                $upd = $pdo->prepare("UPDATE {$table} SET ip_hash = coalesce(ip_hash, ?), ip_address = NULL WHERE {$key} = ?");
                foreach ($rows as $r) {
                    $upd->execute([$r['h'] ?? Invites::ipHash((string) $r['ip']), $r['k']]);
                }
                $done[$table] += count($rows);
                if (count($rows) < $batch) break;
            }
        }
        return $done;
    }

    /** Accounts deleted more than GRACE_DAYS ago, purged: ['purged' => n, 'failed' => [user id => failed steps]]. */
    public static function purgeAccounts(int $max = 50): array
    {
        $ids = Database::pdo()->query(self::toPurgeSql('id') . ' ORDER BY deleted_at LIMIT ' . (int) $max)->fetchAll(PDO::FETCH_COLUMN);
        $out = ['purged' => 0, 'failed' => []];
        foreach ($ids as $id) {
            $failed = AccountPurge::purge((string) $id);
            if ($failed === []) $out['purged']++;
            else $out['failed'][(string) $id] = $failed;
        }
        return $out;
    }
}
