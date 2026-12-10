<?php

declare(strict_types=1);

/**
 * A guest's identity (security audit 2026-11-30, C1). Two values, never the same:
 * - the guest KEY: the secret a client authenticates with. Issued by POST /guest/session ("gk1_" + 64 hex, sent in the
 *   X-Guest-Key header by current clients), or the 32-hex id an older app generated itself and still sends as
 *   `guestId` in a body or query (a "legacy" key). Never stored, never returned to anyone but its owner, never logged.
 * - the PUBLIC id: publicId(key), 32 hex. The only value stored in guest_id columns and the only one in payloads, so
 *   showing it gives nothing to act with: whoever presents it is a different guest (publicId of a public id).
 * Every /api/ request is normalized on entry (apply()): the handlers' `guestId` (JSON body, query) is the caller's
 * public id, derived from the header (preferred) or the legacy key; a retired legacy key (rotated, see rotate()) is
 * refused with 403 (never 401: apps sign out on a 401). Ownership of a row that has an account (user_id / created_by) is the session's alone.
 */
final class GuestIdentity
{
    public const HEADER = 'HTTP_X_GUEST_KEY';
    public const ISSUED_PREFIX = 'gk1_';

    /** Every guest id column (table => columns), re-keyed by rotate() and hashed once by scripts/guest_ids_hash.php. */
    public const COLUMNS = [
        'messages'              => ['guest_id'],
        'daily_push_log'        => ['guest_id'],
        'channel_events'        => ['guest_id'],
        'event_series'          => ['guest_id'],
        'mobile_push_tokens'    => ['guest_id'],
        'message_reactions'     => ['guest_id'],
        'event_participants'    => ['guest_id'],
        'user_guest_links'      => ['guest_id'],
        'channel_challenges'    => ['guest_id'],
        'challenge_participants' => ['guest_id'],
        'user_signups'          => ['guest_id'],
        'users'                 => ['guest_id'],
        'photo_watch'           => ['guest_id'],
        'presence'              => ['guest_id'],
        'channel_topics'        => ['guest_id'],
        'bans'                  => ['guest_id'],
        'user_reports'          => ['reporter_guest_id', 'target_guest_id'],
        'contest_interest_guest' => ['guest_id'],
        'old_app_seen'          => ['guest_id'],
        'blocks'                => ['blocker_guest_id', 'blocked_guest_id'],
        'daily_proof_reports'   => ['reporter_guest_id'],
        'photo_comment_reports' => ['reporter_guest_id'],
        'message_reports'       => ['reporter_guest_id'],
        'cities'                => ['created_by_guest_id'],
    ];

    /** The request's guest, once resolved: [publicId|null, source 'header'|'legacy'|null]. */
    private static ?array $current = null;

    /** The public id of a key: 32 hex, the same shape as the ids apps already handle. Pure. */
    public static function publicId(string $key): string
    {
        return substr(hash('sha256', 'hilads-guest:' . $key), 0, 32);
    }

    public static function isLegacyKey(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[a-f0-9]{32}$/', $v) === 1;
    }

    public static function isIssuedKey(mixed $v): bool
    {
        return is_string($v) && preg_match('/^gk1_[a-f0-9]{64}$/', $v) === 1;
    }

    /** A new key and its public id: [key, publicId]. */
    public static function issue(): array
    {
        $key = self::ISSUED_PREFIX . bin2hex(random_bytes(32));
        return [$key, self::publicId($key)];
    }

    /**
     * The key a request presents: the X-Guest-Key header (an issued or a legacy key), else an older app's legacy key
     * (body guestId / guest_id, query guestId, X-Guest-Id header). [key|null, 'header'|'legacy'|null]. Pure.
     */
    public static function presentedKey(?array $body, array $get, array $server): array
    {
        $h = $server[self::HEADER] ?? null;
        if (self::isIssuedKey($h) || self::isLegacyKey($h)) {
            return [$h, 'header'];
        }
        foreach ([$body['guestId'] ?? null, $body['guest_id'] ?? null, $get['guestId'] ?? null, $server['HTTP_X_GUEST_ID'] ?? null] as $v) {
            if (self::isLegacyKey($v)) {
                return [$v, 'legacy'];
            }
        }
        return [null, null];
    }

    /**
     * The request with its guest normalized (pure): the caller's public id (or nothing) in place of every guestId /
     * guest_id it carried, in the body and the query; with a header key, the public id is set even if the body had
     * none. [body, get, publicId|null, source].
     */
    public static function normalize(?array $body, array $get, array $server): array
    {
        [$key, $source] = self::presentedKey($body, $get, $server);
        $public = $key !== null ? self::publicId($key) : null;
        if (is_array($body)) {
            foreach (['guestId', 'guest_id'] as $k) {
                if (array_key_exists($k, $body) || ($k === 'guestId' && $source === 'header')) {
                    $body[$k] = $public;
                }
            }
        }
        if (array_key_exists('guestId', $get) || $source === 'header') {
            $get['guestId'] = $public;
        }
        return [$body, $get, $public, $source];
    }

    /**
     * On entry of every /api/ request: handlers then only ever see public ids. A retired legacy key (its owner rotated
     * to an issued key) is refused (403, code guest_key_retired; never 401, the apps sign out on a 401): it may have been read from an old payload.
     */
    public static function apply(): void
    {
        $body = Request::json();
        [$body, $get, $public, $source] = self::normalize($body, $_GET, $_SERVER);
        if ($source === 'legacy' && $public !== null && self::isRetired($public)) {
            Response::json(['error' => 'This guest key was replaced: restart the app.', 'code' => 'guest_key_retired'], 403);
        }
        if (is_array($body)) {
            Request::setJson($body);
        }
        $_GET = $get;
        unset($_SERVER['HTTP_X_GUEST_ID']);
        if ($public !== null) {
            $_SERVER['HTTP_X_GUEST_ID'] = $public;
        }
        self::$current = [$public, $source];
    }

    /** The caller's public id (after apply()), or null. */
    public static function current(): ?string
    {
        return self::$current[0] ?? null;
    }

    /** Whether a public id belongs to a retired legacy key (cached a minute per server; rotate() clears its own). */
    public static function isRetired(string $publicId): bool
    {
        $r = Cache::remember('guest_retired_v1:' . $publicId, 60, static function () use ($publicId): array {
            $stmt = Database::pdo()->prepare('SELECT 1 FROM guest_retired WHERE public_id = ?');
            $stmt->execute([$publicId]);
            return ['retired' => $stmt->fetchColumn() !== false];
        });
        return (bool) ($r['retired'] ?? false);
    }

    /**
     * Rotation: an older app's legacy key, exchanged once for an issued key. Every row of the old identity (its public
     * id, or the raw legacy key on a row not yet hashed) moves to the new public id, and the legacy key is retired, in
     * one transaction. A key already exchanged (by its owner, or by someone who read it from an old payload) migrates
     * nothing: the caller gets a fresh identity. [key, publicId, rotated].
     */
    public static function rotate(string $legacyKey): array
    {
        [$key, $public] = self::issue();
        if (!self::isLegacyKey($legacyKey)) {
            return [$key, $public, false];
        }
        $old = self::publicId($legacyKey);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $claim = $pdo->prepare('INSERT INTO guest_retired (public_id) VALUES (?) ON CONFLICT DO NOTHING RETURNING public_id');
            $claim->execute([$old]);
            if ($claim->fetchColumn() === false) {
                $pdo->rollBack();
                return [$key, $public, false];
            }
            foreach (self::COLUMNS as $table => $cols) {
                foreach ($cols as $col) {
                    $pdo->prepare("UPDATE {$table} SET {$col} = ? WHERE {$col} IN (?, ?)")->execute([$public, $old, $legacyKey]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        Cache::forget('guest_retired_v1:' . $old);
        return [$key, $public, true];
    }
}
