<?php

declare(strict_types=1);

/**
 * Sign-up without the code (owner, 2026-12-17): on the app's account sheet a NEW address creates the account at once
 * (guess locked, early guess bonus granted); the address is confirmed later, by the link emailed in the background or by
 * a code (required before the first photo). Such an account is "pending": users.email_pending_at set, email_verified_at
 * null. An address that already has an account still needs the code, which signs in to it.
 *
 * Rules:
 * - The real owner (2026-12-17): a code for a pending account's address, sent from another person (not signed in to it,
 *   and not on a guest linked to it), does not open that account. The pending account loses the address
 *   (email NULL, email_released_at set: it keeps its guess and bonus, and is asked for another email) and the code's
 *   owner gets a fresh, confirmed account. Same person (signed in to it, or on its guest): the code confirms it.
 * - Emails to a pending address: the code (asked for), the confirmation link, and the January 1 reveal while it has
 *   not hard-bounced. Nothing else (daily email, start-day email, password reset).
 * - A hard bounce (Resend webhook, email.bounced Permanent) sets users.email_bounced_at: that address gets no further
 *   email (AuthService::sendEmail checks it) and the app asks the player to correct it.
 */
final class EmailClaim
{
    /** A pending account: created on its address alone, not confirmed yet. */
    public static function isPending(array $user): bool
    {
        return !empty($user['email_pending_at']) && empty($user['email_verified_at']);
    }

    /** The code's sender is this account's person: signed in to it, or on a guest linked to it. */
    public static function samePerson(array $user, ?array $current, ?string $guestId): bool
    {
        if ($current !== null && ($current['id'] ?? null) === $user['id']) return true;
        if ($guestId === null || $guestId === '') return false;
        if (($user['guest_id'] ?? null) === $guestId) return true;
        $st = Database::pdo()->prepare("SELECT 1 FROM user_guest_links WHERE guest_id = ? AND user_id = ?");
        $st->execute([$guestId, $user['id']]);
        return $st->fetchColumn() !== false;
    }

    /** The real owner took the address back: the pending account keeps everything but the address. */
    public static function release(array $user): void
    {
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE users SET email = NULL, email_pending_at = NULL, email_bounced_at = NULL, email_released_at = now()
                       WHERE id = ? AND email_verified_at IS NULL")->execute([$user['id']]);
        $pdo->prepare("UPDATE email_verification_tokens SET used_at = now() WHERE user_id = ? AND used_at IS NULL")->execute([$user['id']]);
        error_log('[email-claim] address released from pending account ' . $user['id']);
    }

    /** Confirmed (link or code): no longer pending, the address works. */
    public static function confirmed(string $userId): void
    {
        Database::pdo()->prepare("UPDATE users SET email_verified_at = coalesce(email_verified_at, now()), email_pending_at = NULL,
                                  email_bounced_at = NULL, email_released_at = NULL WHERE id = ?")->execute([$userId]);
    }

    /** No email goes to an address that hard-bounced. */
    public static function bounced(string $email): bool
    {
        try {
            $st = Database::pdo()->prepare("SELECT 1 FROM users WHERE lower(email) = lower(?) AND email_bounced_at IS NOT NULL LIMIT 1");
            $st->execute([$email]);
            return $st->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;   // before the migration
        }
    }

    /** Resend reported a hard bounce for these addresses. Returns the accounts marked. */
    public static function markBounced(array $emails): int
    {
        $n = 0;
        foreach ($emails as $e) {
            if (!is_string($e) || $e === '') continue;
            $st = Database::pdo()->prepare("UPDATE users SET email_bounced_at = coalesce(email_bounced_at, now()) WHERE lower(email) = lower(?)");
            $st->execute([trim($e)]);
            $n += $st->rowCount();
        }
        return $n;
    }

    /**
     * Resend's webhook signature (Svix): "v1,<base64 HMAC-SHA256 of id.timestamp.body>" with the secret's base64 part
     * (whsec_…). Pure. $now: unix time; older than 5 minutes is refused.
     */
    public static function validSignature(string $secret, string $id, string $timestamp, string $body, string $header, int $now): bool
    {
        if ($secret === '' || $id === '' || !ctype_digit($timestamp) || abs($now - (int) $timestamp) > 300) return false;
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false) return false;
        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
        foreach (preg_split('/\s+/', trim($header)) ?: [] as $part) {
            [$v, $sig] = array_pad(explode(',', $part, 2), 2, '');
            if ($v === 'v1' && hash_equals($expected, $sig)) return true;
        }
        return false;
    }

    /** The addresses of a hard bounce event, else []. Pure. */
    public static function hardBounceAddresses(array $event): array
    {
        if (($event['type'] ?? '') !== 'email.bounced') return [];
        $type = strtolower((string) ($event['data']['bounce']['type'] ?? ''));
        if ($type !== '' && $type !== 'permanent') return [];
        $to = $event['data']['to'] ?? [];
        return array_values(array_filter(is_array($to) ? $to : [$to], 'is_string'));
    }
}
