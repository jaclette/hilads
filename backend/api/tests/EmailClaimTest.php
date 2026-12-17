<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/EmailClaim.php';

final class EmailClaimTest extends TestCase
{
    public function testPendingMeansCreatedOnTheAddressAloneAndNotConfirmed(): void
    {
        $this->assertTrue(EmailClaim::isPending(['email_pending_at' => '2026-12-17 10:00', 'email_verified_at' => null]));
        $this->assertFalse(EmailClaim::isPending(['email_pending_at' => '2026-12-17 10:00', 'email_verified_at' => '2026-12-17 11:00']));
        $this->assertFalse(EmailClaim::isPending(['email_pending_at' => null, 'email_verified_at' => null]));
        $this->assertFalse(EmailClaim::isPending([]));
    }

    public function testAccountSignedInToIsTheSamePerson(): void
    {
        $this->assertTrue(EmailClaim::samePerson(['id' => 'u1', 'guest_id' => 'g1'], ['id' => 'u1'], 'g9'));
        $this->assertTrue(EmailClaim::samePerson(['id' => 'u1', 'guest_id' => 'g1'], null, 'g1'));
    }

    /** Svix's scheme, signed here with a known secret. */
    public function testResendSignatureIsChecked(): void
    {
        $key = random_bytes(24);
        $secret = 'whsec_' . base64_encode($key);
        $body = '{"type":"email.bounced"}';
        $ts = '1797480000';
        $sig = base64_encode(hash_hmac('sha256', 'msg_1.' . $ts . '.' . $body, $key, true));
        $this->assertTrue(EmailClaim::validSignature($secret, 'msg_1', $ts, $body, 'v1,' . $sig, 1797480100));
        $this->assertTrue(EmailClaim::validSignature($secret, 'msg_1', $ts, $body, 'v1,AAAA v1,' . $sig, 1797480100));
        $this->assertFalse(EmailClaim::validSignature($secret, 'msg_1', $ts, $body . ' ', 'v1,' . $sig, 1797480100), 'body changed');
        $this->assertFalse(EmailClaim::validSignature($secret, 'msg_1', $ts, $body, 'v1,' . $sig, 1797480000 + 301), 'too old');
        $this->assertFalse(EmailClaim::validSignature('', 'msg_1', $ts, $body, 'v1,' . $sig, 1797480100), 'no secret');
    }

    public function testOnlyHardBouncesCount(): void
    {
        $hard = ['type' => 'email.bounced', 'data' => ['to' => ['a@example.com'], 'bounce' => ['type' => 'Permanent']]];
        $this->assertSame(['a@example.com'], EmailClaim::hardBounceAddresses($hard));
        $soft = ['type' => 'email.bounced', 'data' => ['to' => ['a@example.com'], 'bounce' => ['type' => 'Transient']]];
        $this->assertSame([], EmailClaim::hardBounceAddresses($soft));
        $this->assertSame([], EmailClaim::hardBounceAddresses(['type' => 'email.delivered', 'data' => ['to' => ['a@example.com']]]));
    }
}
