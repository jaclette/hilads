<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Arrivals (2026-12-01, the "camilo" row): an arrival takes its account from a live session only, never from a guest
 * id an account once used, and keeps the platform the client sends. Local stack only (E2E.php).
 */
final class ArrivalIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    private static function session(): string
    {
        $h = E2E::hex();
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    /** Joins Paris; returns the arrival row written for this nickname (user_id|platform), or '' when none. */
    private function join(string $guestKey, string $nickname, ?string $token, string $platform): string
    {
        E2E::call('POST', '/api/v1/channels/1/join', ['guestId' => $guestKey, 'sessionId' => self::session(), 'nickname' => $nickname, 'how' => 'saved'],
            $token, ['X-Platform' => $platform]);
        return (string) E2E::db("SELECT coalesce(user_id, '') || '|' || platform FROM messages WHERE type = 'system' AND event = 'join' AND nickname = '{$nickname}' ORDER BY created_at DESC LIMIT 1");
    }

    public function testASignedOutDeviceArrivesAsAGuestNotAsTheOldAccount(): void
    {
        $oldKey = E2E::hex();
        [, $old] = E2E::member($oldKey);   // the account signed up on this device (its guest id is stamped on it)
        $nick = 'arrold' . E2E::hex(3);
        $this->assertSame('|web', $this->join($oldKey, $nick, null, 'web'), 'no session: a guest arrival, not ' . $old['id']);
    }

    public function testANewSignUpOnAnAndroidDeviceArrivesAsTheNewAccount(): void
    {
        $key = E2E::hex();
        [, $previous] = E2E::member($key);   // the account that used this device before
        [$token, $new] = E2E::member($key);  // signed out, then a new sign-up on the same device (same guest id)
        $nick = 'arrnew' . E2E::hex(3);
        $this->assertSame($new['id'] . '|android', $this->join($key, $nick, $token, 'android'));
        $this->assertNotSame($previous['id'], $new['id']);
    }
}
