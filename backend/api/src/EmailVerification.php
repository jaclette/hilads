<?php

declare(strict_types=1);

/**
 * Email verification (security audit 2026-11-30, H3: contest integrity). A contest participant's points, and the likes
 * and invites that count for the contest, need a verified email (Contest::qualifiedSql): a throwaway account costs a
 * real inbox. The link (APP_URL/verify-email?token=…, opened in the browser: not an app link) carries a one-time token,
 * stored as its SHA-256, valid TTL_HOURS. Sent at signup and on demand (the contest screen's "Send me the link").
 */
final class EmailVerification
{
    public const TTL_HOURS = 72;

    public static function isVerified(array $user): bool
    {
        return !empty($user['email_verified_at']);
    }

    /** A new link for this account (earlier ones stop working), emailed. False when the account is verified or has no email. */
    public static function send(array $user): bool
    {
        if (self::isVerified($user) || empty($user['email'])) {
            return false;
        }
        $url = self::newLink($user);
        $first = explode(' ', (string) ($user['display_name'] ?? ''))[0] ?: 'there';
        $h = static fn(string $s): string => htmlspecialchars($s);
        $subject = 'Confirm your email for Hilads';
        $html = '<!DOCTYPE html><html lang="en"><body style="font-family:sans-serif;background:#0d0b09;color:#ede9e5;margin:0;padding:40px 20px">'
            . '<div style="max-width:480px;margin:0 auto"><h2 style="color:#FF7A3C;margin-bottom:8px">' . $h($subject) . '</h2>'
            . '<p>Hi ' . $h($first) . ',</p><p>Tap the button to confirm this is your email. Your points then count in Hilads contests.</p>'
            . '<p style="margin:28px 0"><a href="' . $h($url) . '" style="background:#FF7A3C;color:#fff;text-decoration:none;padding:14px 28px;border-radius:10px;font-weight:700;font-size:16px">Confirm my email</a></p>'
            . '<p style="color:#968880;font-size:14px">The link works for ' . self::TTL_HOURS . ' hours. Didn\'t sign up? Ignore this email.</p></div></body></html>';
        $text = "{$subject}\n\nHi {$first},\n\nConfirm this is your email (your points then count in Hilads contests):\n{$url}\n\n"
            . 'The link works for ' . self::TTL_HOURS . " hours. Didn't sign up? Ignore this email.";
        return AuthService::sendEmail((string) $user['email'], $subject, $html, $text);
    }

    /** A new confirmation link for this account (earlier ones stop working). Also the "later" email's double opt-in (DailyEmail). */
    public static function newLink(array $user): string
    {
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE email_verification_tokens SET used_at = now() WHERE user_id = ? AND used_at IS NULL")->execute([$user['id']]);
        $raw = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO email_verification_tokens (token_hash, user_id, expires_at) VALUES (?, ?, now() + make_interval(hours => ?))")
            ->execute([hash('sha256', $raw), $user['id'], self::TTL_HOURS]);
        return rtrim(getenv('APP_URL') ?: 'https://hilads.live', '/') . '/verify-email?token=' . $raw;
    }

    /**
     * The account a valid, unused, unexpired link verifies (once), or null. A link opened again (or an older link) of an
     * account that is already confirmed answers that account too, $already true: "Email confirmed", never "no longer
     * works" (2026-12-03: the owner, confirmed, opened the link twice and was told to ask for a new one).
     */
    public static function verify(string $raw, ?bool &$already = null): ?string
    {
        $already = false;
        if (!preg_match('/^[a-f0-9]{64}$/', $raw)) {
            return null;
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare("
            UPDATE email_verification_tokens SET used_at = now()
            WHERE token_hash = ? AND used_at IS NULL AND expires_at > now()
            RETURNING user_id
        ");
        $stmt->execute([hash('sha256', $raw)]);
        $userId = $stmt->fetchColumn();
        if ($userId === false) {
            $known = $pdo->prepare("SELECT u.id FROM email_verification_tokens t JOIN users u ON u.id = t.user_id
                                     WHERE t.token_hash = ? AND u.email_verified_at IS NOT NULL");
            $known->execute([hash('sha256', $raw)]);
            $id = $known->fetchColumn();
            if ($id === false) {
                return null;
            }
            $already = true;
            return (string) $id;
        }
        $pdo->prepare("UPDATE users SET email_verified_at = coalesce(email_verified_at, now()) WHERE id = ?")->execute([$userId]);
        if (class_exists('EmailClaim')) EmailClaim::confirmed((string) $userId);
        return (string) $userId;
    }
}
