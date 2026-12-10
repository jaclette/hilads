<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/ContestNotify.php';

/** The teaser guest list's details (2026-12-10): device and OS from the browser or the app, the referrer's host only. Pure. */
final class ContestGuestDetailsTest extends TestCase
{
    public function testDeviceFromTheBrowser(): void
    {
        $this->assertSame(['phone', 'iOS 18.0'], ContestNotify::device('web', null, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame(['tablet', 'iOS 17.4'], ContestNotify::device('web', null, 'Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X) AppleWebKit/605.1.15'));
        $this->assertSame(['phone', 'Android 14'], ContestNotify::device('web', null, 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'));
        $this->assertSame(['tablet', 'Android 13'], ContestNotify::device('web', null, 'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 Chrome/131.0 Safari/537.36'));
        $this->assertSame(['desktop', 'Windows'], ContestNotify::device('web', null, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0'));
        $this->assertSame(['desktop', 'macOS'], ContestNotify::device('web', null, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Safari/605.1.15'));
        $this->assertSame([null, null], ContestNotify::device('web', null, ''));
    }

    public function testDeviceFromTheApp(): void
    {
        $this->assertSame(['tablet', 'iOS 18.2'], ContestNotify::device('ios', ['type' => 'tablet', 'os' => '18.2'], 'Hilads/2.2 CFNetwork'));
        $this->assertSame([null, 'Android (API 34)'], ContestNotify::device('android', ['os' => 34], 'okhttp/4.12'));
        $this->assertSame([null, 'iOS'], ContestNotify::device('ios', ['type' => 'watch', 'os' => '<script>'], ''));
    }

    public function testReferrerIsTheHostOnly(): void
    {
        $this->assertSame('reddit.com', ContestNotify::referrerHost('https://www.reddit.com/r/travel/comments/abc?x=1'));
        $this->assertSame('reddit.com', ContestNotify::referrerHost('reddit.com'));
        $this->assertSame('l.instagram.com', ContestNotify::referrerHost('https://l.instagram.com/?u=https%3A%2F%2Fhilads.live'));
        $this->assertNull(ContestNotify::referrerHost('https://hilads.live/join'));
        $this->assertNull(ContestNotify::referrerHost('not a host'));
        $this->assertNull(ContestNotify::referrerHost(null));
    }
}
