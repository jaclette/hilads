<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';
require_once __DIR__ . '/../../src/WsTicket.php';

/**
 * Security audit H1, the API side: a ticket says who the caller is from its session and guest key, never from what it
 * sends, and a DM room's ticket is only for a participant. Local stack only (E2E.php); the WS side:
 * backend/ws/test/auth.test.mjs.
 */
final class WsTicketAttackTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    private function claims(string $ticket): array
    {
        [$payload] = explode('.', $ticket);
        return json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
    }

    public function testDmTicketOnlyForAParticipant(): void
    {
        [$aliceToken, $alice] = E2E::member();
        [, $bob] = E2E::member();
        [$malloryToken] = E2E::member();
        [$s, $conv] = E2E::call('POST', '/api/v1/conversations/direct', ['targetUserId' => $bob['id']], $aliceToken);
        $this->assertLessThan(300, $s, json_encode($conv));
        $convId = $conv['conversation']['id'] ?? $conv['id'] ?? $conv['conversationId'];
        [$s] = E2E::call('POST', '/api/v1/ws/ticket', ['conversationId' => $convId], $malloryToken);
        $this->assertSame(403, $s, 'someone outside the conversation gets no ticket for it');
        [$s] = E2E::call('POST', '/api/v1/ws/ticket', ['conversationId' => $convId]);
        $this->assertSame(403, $s, 'nor does an anonymous caller');
        [$s, $j] = E2E::call('POST', '/api/v1/ws/ticket', ['conversationId' => $convId], $aliceToken);
        $this->assertSame(200, $s);
        $this->assertSame(['u' => $alice['id'], 'c' => $convId], array_intersect_key($this->claims($j['ticket']), ['u' => 1, 'c' => 1]));
    }

    public function testIdentityComesFromTheSessionAndTheKeyNotTheBody(): void
    {
        [$token, $me] = E2E::member();
        [, $victim] = E2E::member();
        [, $j] = E2E::call('POST', '/api/v1/ws/ticket', ['userId' => $victim['id'], 'u' => $victim['id']], $token);
        $this->assertSame($me['id'], $this->claims($j['ticket'])['u']);
        $key = E2E::hex();
        [, $j] = E2E::call('POST', '/api/v1/ws/ticket', ['guestId' => $key]);
        $c = $this->claims($j['ticket']);
        $this->assertArrayNotHasKey('u', $c, 'a guest\'s ticket names no account');
        $this->assertNotSame($key, $c['g'], 'the ticket carries the public id, never the key');
    }
}
