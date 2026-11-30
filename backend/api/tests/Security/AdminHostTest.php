<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/** Security audit M2: the back office answered on hilads-api.onrender.com too. Local stack only (E2E.php). */
final class AdminHostTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    private function hostStatus(string $host): int
    {
        $ch = curl_init(E2E::base() . '/admin/login');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: ' . $host]]);
        curl_exec($ch);
        $s = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $s;
    }

    public function testOnlyItsOwnDomain(): void
    {
        $this->assertSame(404, $this->hostStatus('hilads-api.onrender.com'), 'the provider\'s name: not found');
        $this->assertSame(404, $this->hostStatus('anything.example'));
        $this->assertSame(200, $this->hostStatus('api.hilads.live'), 'its own domain');
        $this->assertSame(200, $this->hostStatus('localhost:8080'), 'local development');
    }
}
