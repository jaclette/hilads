<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit 2026-11-30, C1: the guestId was both a credential and published in every payload. Each test
 * replays the attack against the local stack (see E2E.php) and must fail before the fix, pass after it.
 */
final class GuestIdentityAttackTest extends TestCase
{
    private const CITY = 1;

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    /** Posts a text message as $guestKey (legacy body credential, optionally a member's token); returns the payload row as others see it. */
    private function post(string $guestKey, ?string $token = null, array $headers = []): array
    {
        $text = 'sec-' . E2E::hex(4);
        [$s, $j] = E2E::call('POST', '/api/v1/channels/' . self::CITY . '/messages',
            ['guestId' => $guestKey, 'nickname' => 'SecTest', 'content' => $text, 'sessionId' => $this->uuid()], $token, $headers);
        $this->assertLessThan(300, $s, 'post failed: ' . json_encode($j));
        // What an anonymous visitor sees.
        [, $list] = E2E::call('GET', '/api/v1/channels/' . self::CITY . '/messages');
        foreach ($list['messages'] ?? [] as $m) {
            if (($m['content'] ?? null) === $text) {
                return $m;
            }
        }
        $this->fail('posted message not found in the public list');
    }

    private function uuid(): string
    {
        $h = E2E::hex();
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    /** The key a client authenticates with never appears in what others receive. */
    public function testPayloadNeverCarriesTheGuestKey(): void
    {
        $key = E2E::hex();
        $m = $this->post($key);
        $this->assertNotSame($key, $m['guestId'] ?? null, 'the public list must not expose the guest key');
        $this->assertStringNotContainsString($key, json_encode($m));
    }

    /** The attack: read a member's message, replay its published guestId to edit and delete it. */
    public function testMemberMessageCannotBeEditedOrDeletedWithItsPublishedGuestId(): void
    {
        [$token] = E2E::member();
        $m = $this->post(E2E::hex(), $token);
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['guestId' => $m['guestId'], 'content' => 'hijacked']);
        $this->assertSame(404, $s, 'editing a member\'s message with its published guestId must fail');
        [$s] = E2E::call('DELETE', '/api/v1/messages/' . $m['id'], ['guestId' => $m['guestId']]);
        $this->assertSame(404, $s, 'deleting a member\'s message with its published guestId must fail');
    }

    /** Even with the member's real guest key, a member's message is owned by the session only. */
    public function testMemberMessageNeedsTheSessionNotTheGuestKey(): void
    {
        [$token] = E2E::member();
        $key = E2E::hex();
        $m = $this->post($key, $token);
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['guestId' => $key, 'content' => 'no session']);
        $this->assertSame(404, $s);
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['content' => 'my edit'], $token);
        $this->assertSame(200, $s, 'the author (session) can still edit');
    }

    /** A guest's message: the published id can't edit it, the guest's own key can (old apps keep working). */
    public function testGuestMessageOwnedByTheKeyNotThePublicId(): void
    {
        $key = E2E::hex();
        $m = $this->post($key);
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['guestId' => $m['guestId'], 'content' => 'hijacked']);
        $this->assertSame(404, $s, 'the published id is not a credential');
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['guestId' => $key, 'content' => 'my edit']);
        $this->assertSame(200, $s, 'an old app (key in the body) can still edit its own message');
    }

    /** New clients: a server-issued key in X-Guest-Key; the body's guestId (the public id) is then ignored. */
    public function testIssuedKeyInHeader(): void
    {
        [$s, $g] = E2E::call('POST', '/api/v1/guest/session', ['nickname' => 'SecTest']);
        $this->assertSame(201, $s);
        $this->assertArrayHasKey('guestKey', $g);
        $this->assertNotSame($g['guestKey'], $g['guestId']);
        $h = ['X-Guest-Key' => $g['guestKey']];
        $m = $this->post($g['guestId'], null, $h);   // a new client puts its public id in the body
        $this->assertSame($g['guestId'], $m['guestId'], 'the message carries the public id the session returned');
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['guestId' => $g['guestId'], 'content' => 'mine'], null, $h);
        $this->assertSame(200, $s);
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['guestId' => $g['guestId'], 'content' => 'not mine']);
        $this->assertSame(404, $s, 'the public id alone, without the key, is refused');
    }

    /** The attack on plans: read an event's published guest_id, then delete it (and its series) or rewrite it. */
    public function testMemberEventCannotBeDeletedWithItsPublishedGuestId(): void
    {
        [$token] = E2E::member();
        $start = time() + 7200;
        [$s, $e] = E2E::call('POST', '/api/v1/channels/' . self::CITY . '/events', ['guestId' => E2E::hex(), 'nickname' => 'SecTest',
            'title' => 'Sec test plan ' . E2E::hex(2), 'starts_at' => $start, 'ends_at' => $start + 3600, 'type' => 'drinks'], $token);
        $this->assertLessThan(300, $s, json_encode($e));
        $eventId = $e['event']['id'] ?? $e['id'];
        // The city's plan list is where every plan's guest_id is published.
        [, $list] = E2E::call('GET', '/api/v1/channels/' . self::CITY . '/events');
        $published = null;
        foreach ($list['events'] ?? [] as $ev) {
            if (($ev['id'] ?? null) === $eventId) {
                $published = $ev['guest_id'] ?? null;
            }
        }
        $this->assertNotNull($published, 'the plan list carries a guest_id to replay');
        [$s] = E2E::call('PUT', '/api/v1/events/' . $eventId, ['guestId' => $published, 'title' => 'Hijacked plan', 'starts_at' => $start,
            'ends_at' => $start + 3600, 'type' => 'drinks']);
        $this->assertContains($s, [401, 403, 404], 'rewriting a member\'s plan with its published guest_id must fail');
        // The same ownership check guards mode "series" (EventRepository::delete), here on a one-off plan.
        [$s] = E2E::call('DELETE', '/api/v1/events/' . $eventId, ['guestId' => $published]);
        $this->assertContains($s, [401, 403, 404], 'deleting a member\'s plan with its published guest_id must fail');
        [$s] = E2E::call('DELETE', '/api/v1/events/' . $eventId, ['guestId' => E2E::hex()], $token);
        $this->assertLessThan(300, $s, 'the creator (session) can still delete it');
    }

    /** Push hijack: registering a device for someone else's published guest id must not route their pushes. */
    public function testPushTokenCannotBeBoundToAPublishedGuestId(): void
    {
        $victimKey = E2E::hex();
        $m = $this->post($victimKey);
        $device = 'ExponentPushToken[sec' . E2E::hex(6) . ']';
        E2E::call('POST', '/api/v1/push/mobile-token', ['guestId' => $m['guestId'], 'token' => $device, 'platform' => 'ios']);
        $owner = $this->db("SELECT guest_id FROM mobile_push_tokens WHERE token = '" . $device . "'");
        $this->assertNotSame($m['guestId'], $owner, 'the device must not be registered under the victim\'s public id');
    }

    /** History attach: signing up with someone else's published guest id must not claim their guest history. */
    public function testSignupCannotClaimAPublishedGuestId(): void
    {
        $m = $this->post(E2E::hex());
        [, $user] = E2E::member($m['guestId']);
        $this->assertNotSame($m['guestId'], $this->db("SELECT guest_id FROM users WHERE id = '" . $user['id'] . "'"));
        $this->assertSame('0', $this->db("SELECT count(*) FROM user_guest_links WHERE guest_id = '" . $m['guestId'] . "'"));
    }

    /** Rotation: an old key is exchanged once for a new one; the old key then owns nothing; a second claim gets a fresh identity. */
    public function testRotationRetiresTheLegacyKey(): void
    {
        $legacy = E2E::hex();
        $m = $this->post($legacy);
        [$s, $g] = E2E::call('POST', '/api/v1/guest/session', ['nickname' => 'SecTest', 'legacyGuestId' => $legacy]);
        $this->assertSame(201, $s);
        $this->assertTrue($g['rotated'] ?? false);
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['guestId' => $legacy, 'content' => 'old key']);
        $this->assertSame(403, $s, 'the retired key is refused (never 401: apps sign out on it)');
        [$s] = E2E::call('PATCH', '/api/v1/messages/' . $m['id'], ['content' => 'new key'], null, ['X-Guest-Key' => $g['guestKey']]);
        $this->assertSame(200, $s, 'the new key owns the guest\'s past messages');
        [$s] = E2E::call('POST', '/api/v1/channels/' . self::CITY . '/messages',
            ['guestId' => $legacy, 'nickname' => 'SecTest', 'content' => 'after retirement', 'sessionId' => $this->uuid()]);
        $this->assertSame(403, $s, 'a retired key can no longer act');
        [, $again] = E2E::call('POST', '/api/v1/guest/session', ['nickname' => 'SecTest', 'legacyGuestId' => $legacy]);
        $this->assertFalse($again['rotated'] ?? true, 'a second claim of the same old key migrates nothing');
        $this->assertNotSame($g['guestId'], $again['guestId']);
    }

    /** One value from the local database (the e2e stack's own; never production). */
    private function db(string $sql): ?string
    {
        $out = shell_exec('docker exec hilads-db-1 psql -U hilads -d hilads -tAc ' . escapeshellarg($sql) . ' 2>/dev/null');
        return $out === null ? null : trim($out);
    }
}
