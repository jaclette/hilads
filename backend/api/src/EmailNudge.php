<?php

declare(strict_types=1);

/**
 * "Confirm your email to keep your points for the trip" (owner, 2026-12-20): one entry in the in-app notification centre,
 * once per account, never a push. Due 24 hours after sign-up while the account is still unconfirmed (EmailClaim::isPending:
 * created on its address without the code). users.email_nudged_at marks it sent. Opens the Trip tab, where the code card
 * is. Run from the Daily tick (DailyDrop::tick), a batch per tick. Never throws.
 */
final class EmailNudge
{
    public const TYPE       = 'email_unconfirmed';
    public const AFTER_SECS = 86400;
    private const BATCH     = 50;

    public const TITLE = 'Confirm your email to keep your points for the trip.';

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $r = Cache::remember('schema_users_email_nudged_at_v1', 300, static function (): array {
            try {
                $n = Database::pdo()->query("SELECT count(*) FROM information_schema.columns
                    WHERE table_name = 'users' AND column_name = 'email_nudged_at'")->fetchColumn();
                return ['ok' => (int) $n > 0];
            } catch (\Throwable) {
                return ['ok' => false];
            }
        });
        return $ok = (bool) ($r['ok'] ?? false);
    }

    /** Send the due entries (a batch). */
    public static function sendDue(?DateTimeImmutable $now = null): array
    {
        if (!self::ready()) {
            return ['status' => 'not_migrated'];
        }
        $t = ($now ?? new DateTimeImmutable('now'))->getTimestamp();
        try {
            $pdo  = Database::pdo();
            $stmt = $pdo->prepare("
                SELECT id FROM users
                WHERE email_nudged_at IS NULL AND email_pending_at IS NOT NULL AND email_verified_at IS NULL
                  AND deleted_at IS NULL AND email IS NOT NULL
                  AND NOT COALESCE(is_demo, false) AND NOT COALESCE(is_review, false)
                  AND created_at <= ?
                ORDER BY created_at
                LIMIT " . self::BATCH);
            $stmt->execute([$t - self::AFTER_SECS]);
            $sent = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                // Claim first: one entry per account even if two ticks overlap.
                $claim = $pdo->prepare("UPDATE users SET email_nudged_at = now() WHERE id = ? AND email_nudged_at IS NULL");
                $claim->execute([$id]);
                if ($claim->rowCount() === 0) {
                    continue;
                }
                NotificationRepository::createUnchecked((string) $id, self::TYPE, self::TITLE, null, [], null, false);
                $sent++;
            }
            return ['status' => 'ok', 'sent' => $sent];
        } catch (\Throwable $e) {
            error_log('[email-nudge] ' . $e->getMessage());
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }
}
