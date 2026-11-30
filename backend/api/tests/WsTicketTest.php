<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/WsTicket.php';

/** Security audit H1: the API's WebSocket tickets. The WS side: backend/ws/test/auth.test.mjs. */
final class WsTicketTest extends TestCase
{
    /** A ticket signed by the WS server's code (Node) verifies here: both sides derive the same key and signature. */
    public function testSameSignatureAsTheWsServer(): void
    {
        $node = 'eyJ1IjoidTEiLCJleHAiOjIwMDAwMDAwMDB9.jHXms10exZcu8yhpzOWaHh2mAF_OAVOFfiPa2I6Jwig';
        $this->assertSame(['u' => 'u1', 'exp' => 2000000000], WsTicket::verify($node, WsTicket::key('test-token'), 1900000000));
        $this->assertSame($node, WsTicket::issue(['u' => 'u1'], WsTicket::key('test-token'), 2000000000 - WsTicket::TTL));
    }

    public function testTamperedWrongKeyOrExpiredIsRefused(): void
    {
        $key = WsTicket::key('k1');
        $t = WsTicket::issue(['u' => 'victim', 'c' => str_repeat('a', 32)], $key, 1000);
        $this->assertNotNull(WsTicket::verify($t, $key, 1100));
        $this->assertNull(WsTicket::verify($t, WsTicket::key('k2'), 1100), 'another key');
        $this->assertNull(WsTicket::verify($t, $key, 1000 + WsTicket::TTL + 1), 'expired');
        [$payload, $sig] = explode('.', $t);
        $forged = rtrim(strtr(base64_encode(json_encode(['u' => 'attacker', 'exp' => 9999999999])), '+/', '-_'), '=');
        $this->assertNull(WsTicket::verify($forged . '.' . $sig, $key, 1100), 'claims changed under the old signature');
    }

    public function testNoTokenNoTickets(): void
    {
        $this->assertNull(WsTicket::key(''));
    }
}
