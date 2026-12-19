<?php

declare(strict_types=1);

/**
 * "Finish your passport" (owner, 2026-12-19): one entry in the in-app notification centre, once per account,
 * never a push. Due 24 hours after sign-up while the profile has no photo or no bio (username and
 * Local/Exploring don't count). Accounts that existed before LAUNCH get it spread over SPREAD_HOURS
 * (a hash of the id), not all at once. users.profile_nudged_at marks it sent (it outlives the bell row,
 * which retention may remove). Run from the Daily tick (DailyDrop::tick), a batch per tick. Never throws.
 */
final class ProfileNudge
{
    public const TYPE         = 'profile_incomplete';
    public const AFTER_SECS   = 86400;
    /** The first tick after the deploy: older accounts are spread from here. */
    public const LAUNCH       = '2026-12-19 12:00:00+00';
    public const SPREAD_HOURS = 72;
    private const BATCH       = 50;

    public const TITLE = 'Finish your passport: add a photo and a few words.';

    /** Is the account's profile incomplete (no photo or no bio)? */
    public static function incomplete(?string $photo, ?string $bio): bool
    {
        return trim((string) $photo) === '' || trim((string) $bio) === '';
    }

    /** When an account's entry is due (unix seconds): 24 h after sign-up, an older account's spread slot at the earliest. */
    public static function dueAt(string $userId, int $createdAt): int
    {
        $after  = $createdAt + self::AFTER_SECS;
        $launch = (int) strtotime(self::LAUNCH);
        if ($after >= $launch) {
            return $after;
        }
        $slot = hexdec(substr(md5($userId), 0, 6)) % (self::SPREAD_HOURS * 3600);
        return $launch + $slot;
    }

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $r = Cache::remember('schema_users_profile_nudged_at_v1', 300, static function (): array {
            try {
                $n = Database::pdo()->query("SELECT count(*) FROM information_schema.columns
                    WHERE table_name = 'users' AND column_name = 'profile_nudged_at'")->fetchColumn();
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
            $pdo = Database::pdo();
            // Real accounts only, 24 h old at least, never sent, still incomplete.
            $stmt = $pdo->prepare("
                SELECT id, created_at FROM users
                WHERE profile_nudged_at IS NULL AND deleted_at IS NULL AND email IS NOT NULL
                  AND NOT COALESCE(is_demo, false) AND NOT COALESCE(is_review, false)
                  AND created_at <= ?
                  AND (COALESCE(btrim(profile_photo_url), '') = '' OR COALESCE(btrim(about_me), '') = '')
                ORDER BY created_at
                LIMIT 2000
            ");
            $stmt->execute([$t - self::AFTER_SECS]);
            $sent = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
                if ($sent >= self::BATCH) {
                    break;
                }
                if (self::dueAt((string) $u['id'], (int) $u['created_at']) > $t) {
                    continue;
                }
                // Claim first: one entry per account even if two ticks overlap.
                $claim = $pdo->prepare("UPDATE users SET profile_nudged_at = now() WHERE id = ? AND profile_nudged_at IS NULL");
                $claim->execute([$u['id']]);
                if ($claim->rowCount() === 0) {
                    continue;
                }
                NotificationRepository::createUnchecked((string) $u['id'], self::TYPE, self::TITLE, null, [], null, false);
                $sent++;
            }
            return ['status' => 'ok', 'sent' => $sent];
        } catch (\Throwable $e) {
            error_log('[profile-nudge] ' . $e->getMessage());
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }
}
