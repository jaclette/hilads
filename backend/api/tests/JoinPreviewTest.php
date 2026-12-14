<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/JoinPreview.php';

/** /join?preview=bonus (2026-12-14): Admin's signed preview link. */
final class JoinPreviewTest extends TestCase
{
    public function testTokenIsValidUntilItExpires(): void
    {
        $key = JoinPreview::key('salt-a');
        $now = 1_800_000_000;
        $t = JoinPreview::token($key, $now);
        $this->assertTrue(JoinPreview::validToken($t, $key, $now));
        $this->assertTrue(JoinPreview::validToken($t, $key, $now + JoinPreview::TTL));
        $this->assertFalse(JoinPreview::validToken($t, $key, $now + JoinPreview::TTL + 1));
    }

    public function testTamperedOtherKeyOrNoKeyIsRefused(): void
    {
        $key = JoinPreview::key('salt-a');
        $now = 1_800_000_000;
        $t = JoinPreview::token($key, $now);
        [$exp, $mac] = explode('.', $t);
        $this->assertFalse(JoinPreview::validToken(($exp + 86400) . '.' . $mac, $key, $now));
        $this->assertFalse(JoinPreview::validToken($t, JoinPreview::key('salt-b'), $now));
        $this->assertFalse(JoinPreview::validToken($t, null, $now));
        $this->assertNull(JoinPreview::key(''));
        $this->assertFalse(JoinPreview::validToken('x', $key, $now));
    }

    public function testNobodyWithoutTokenOrSession(): void
    {
        $this->assertFalse(JoinPreview::allowed(null, null, null, null));
        $this->assertFalse(JoinPreview::allowed('', null, null, ''));
    }
}
