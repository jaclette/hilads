<?php

declare(strict_types=1);

/**
 * WebSocket tickets (security audit 2026-11-30, H1). The WS server trusts no id a client sends: a client first gets a
 * ticket from the API (POST /api/v1/ws/ticket) and sends it as {event: 'auth', ticket} when it connects; the ticket
 * says who it is (u: the account id, g: the guest's public id) and, for a DM, the one conversation it may follow (c),
 * checked here against its participants. The WS server verifies the signature and the expiry (backend/ws/server.js
 * verifyTicket) with a key derived from WS_INTERNAL_TOKEN, the secret both sides already share.
 * Format: base64url(json payload) . '.' . base64url(HMAC-SHA256(payload, key)).
 */
final class WsTicket
{
    public const TTL = 300;

    /** The signing key, or null when WS_INTERNAL_TOKEN is not set (no tickets: the WS server refuses to start anyway). */
    public static function key(?string $token = null): ?string
    {
        $token ??= (string) (getenv('WS_INTERNAL_TOKEN') ?: '');
        return $token === '' ? null : hash_hmac('sha256', 'hilads-ws-ticket-v1', $token, true);
    }

    /** A signed ticket for these claims (u, g, c), valid TTL seconds from $now. Pure given the key. */
    public static function issue(array $claims, string $key, ?int $now = null): string
    {
        $payload = self::b64(json_encode(array_filter($claims, static fn($v) => $v !== null) + ['exp' => ($now ?? time()) + self::TTL]));
        return $payload . '.' . self::b64(hash_hmac('sha256', $payload, $key, true));
    }

    /** The claims of a valid, unexpired ticket, else null (tests; the WS server has its own check). Pure given the key. */
    public static function verify(string $ticket, string $key, ?int $now = null): ?array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || !hash_equals(self::b64(hash_hmac('sha256', $parts[0], $key, true)), $parts[1])) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
        return is_array($claims) && (int) ($claims['exp'] ?? 0) >= ($now ?? time()) ? $claims : null;
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
