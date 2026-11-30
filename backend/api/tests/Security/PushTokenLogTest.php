<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/** Security audit M8: full Expo push tokens were written to the server log. Local stack only (reads its container log). */
final class PushTokenLogTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    public function testRegisteringAPushTokenDoesNotLogIt(): void
    {
        $secret = 'sec' . E2E::hex(8);
        $token = 'ExponentPushToken[' . $secret . ']';
        E2E::call('POST', '/api/v1/push/mobile-token', ['guestId' => E2E::hex(), 'token' => $token, 'platform' => 'ios']);
        E2E::call('POST', '/api/v1/push/mobile-token', ['guestId' => E2E::hex(), 'token' => 'bad-' . $secret, 'platform' => 'ios']);
        sleep(1);
        $log = (string) shell_exec('docker logs --since 2m hilads-api-1 2>&1');
        $this->assertStringContainsString('[push-subscribe]', $log, 'the registration is still logged');
        $this->assertStringNotContainsString($secret, $log, 'but never the token');
    }
}
