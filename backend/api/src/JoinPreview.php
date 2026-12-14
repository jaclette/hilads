<?php

declare(strict_types=1);

/**
 * /join?preview=bonus (2026-12-14, owner): the early guess bonus as /join would show it, before switching it on.
 * Shown only to an internal person (an internal account, or a guest or install tied to one: the same list as Admin's
 * stats) or to whoever opens Admin's signed preview link (Admin's session cookie is scoped to /admin, so the link
 * carries a short-lived token instead). The page tracks nothing and grants nothing in preview.
 */
final class JoinPreview
{
    public const TTL = 86400;

    /** The signing key, derived from IP_HASH_SALT; null when it isn't set (then only internal sessions can preview). */
    public static function key(?string $salt = null): ?string
    {
        $salt ??= (string) (getenv('IP_HASH_SALT') ?: '');
        return $salt === '' ? null : hash_hmac('sha256', 'hilads-join-preview-v1', $salt, true);
    }

    /** A preview token valid TTL seconds from $now. */
    public static function token(string $key, ?int $now = null): string
    {
        $exp = (string) (($now ?? time()) + self::TTL);
        return $exp . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', 'preview.' . $exp, $key, true)), '+/', '-_'), '=');
    }

    public static function validToken(string $token, ?string $key, ?int $now = null): bool
    {
        if ($key === null || !preg_match('/^(\d{10})\.([A-Za-z0-9_-]{43})$/', $token, $m)) return false;
        $want = rtrim(strtr(base64_encode(hash_hmac('sha256', 'preview.' . $m[1], $key, true)), '+/', '-_'), '=');
        return hash_equals($want, $m[2]) && (int) $m[1] >= ($now ?? time());
    }

    /** May this request see the preview? A valid Admin token, or an internal account, guest or install. */
    public static function allowed(?string $token, ?string $userId, ?string $guestId, ?string $installId): bool
    {
        if ($token !== null && $token !== '' && self::validToken($token, self::key())) return true;
        if ($userId === null && $guestId === null && ($installId === null || $installId === '')) return false;
        return class_exists('TeaserAlerts') && TeaserAlerts::isInternal($userId, $guestId, null, $installId);
    }
}
