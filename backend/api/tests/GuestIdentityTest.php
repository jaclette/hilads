<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/GuestIdentity.php';

/** Security audit C1: the request normalization (pure part). The attacks themselves: tests/Security/GuestIdentityAttackTest.php. */
final class GuestIdentityTest extends TestCase
{
    private const LEGACY = '0123456789abcdef0123456789abcdef';

    /** The same vectors as backend/ws/test/guestIdentity.test.mjs: the API and the WS server derive the same id. */
    public function testPublicIdVectors(): void
    {
        $this->assertSame('42e6c3eba837595f9f06c3148384fbe6', GuestIdentity::publicId(self::LEGACY));
        $this->assertSame('414d47f395417fb925800d64c90b8156', GuestIdentity::publicId('gk1_' . str_repeat('ab', 32)));
    }

    public function testIssuedKeysAndPublicIdsNeverCoincide(): void
    {
        [$key, $public] = GuestIdentity::issue();
        $this->assertTrue(GuestIdentity::isIssuedKey($key));
        $this->assertTrue(GuestIdentity::isLegacyKey($public), 'the public id keeps the 32-hex shape apps handle');
        $this->assertSame($public, GuestIdentity::publicId($key));
        $this->assertNotSame($public, GuestIdentity::publicId($public), 'a public id replayed as a key is someone else');
    }

    /** An older app: its key in the body / query becomes its public id everywhere a handler reads it. */
    public function testLegacyKeyNormalized(): void
    {
        $p = GuestIdentity::publicId(self::LEGACY);
        [$body, $get, $public, $source] = GuestIdentity::normalize(['guestId' => self::LEGACY, 'content' => 'hi'], [], []);
        $this->assertSame(['guestId' => $p, 'content' => 'hi'], $body);
        $this->assertSame([$p, 'legacy'], [$public, $source]);
        [, $get] = GuestIdentity::normalize(null, ['guestId' => self::LEGACY], []);
        $this->assertSame($p, $get['guestId']);
        [$body] = GuestIdentity::normalize(['guest_id' => self::LEGACY], [], []);
        $this->assertSame($p, $body['guest_id']);
        [, , $public] = GuestIdentity::normalize(null, [], ['HTTP_X_GUEST_ID' => self::LEGACY]);
        $this->assertSame($p, $public);
    }

    /** A current app: the header key wins; the public id it puts in the body is replaced, never trusted. */
    public function testHeaderKeyWinsOverTheBody(): void
    {
        [$key, $p] = GuestIdentity::issue();
        [$body, $get, $public, $source] = GuestIdentity::normalize(['guestId' => 'ffffffffffffffffffffffffffffffff'], [], [GuestIdentity::HEADER => $key]);
        $this->assertSame($p, $body['guestId']);
        $this->assertSame($p, $get['guestId']);
        $this->assertSame([$p, 'header'], [$public, $source]);
        [$body] = GuestIdentity::normalize(['content' => 'hi'], [], [GuestIdentity::HEADER => $key]);
        $this->assertSame($p, $body['guestId'], 'set even when the body had none');
    }

    /** Anything that is not a key leaves the request without a guest (handlers answer "guestId is required"). */
    public function testNoKeyNoGuest(): void
    {
        [$body, , $public] = GuestIdentity::normalize(['guestId' => 'bot', 'content' => 'x'], [], [GuestIdentity::HEADER => 'nope']);
        $this->assertNull($public);
        $this->assertNull($body['guestId']);
        [$body] = GuestIdentity::normalize(['content' => 'x'], [], []);
        $this->assertArrayNotHasKey('guestId', $body);
    }

    /** Other ids in a body (a target guest, mentions, legacyGuestId) are never touched. */
    public function testOnlyTheCallersIdIsRewritten(): void
    {
        [$body] = GuestIdentity::normalize(['guestId' => self::LEGACY, 'blockedGuestId' => 'abc', 'legacyGuestId' => self::LEGACY,
            'mentions' => [['guestId' => 'def']]], [], []);
        $this->assertSame('abc', $body['blockedGuestId']);
        $this->assertSame(self::LEGACY, $body['legacyGuestId']);
        $this->assertSame('def', $body['mentions'][0]['guestId']);
    }
}
