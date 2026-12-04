<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/UserSignups.php';

/** user_registered carries the sign-up's campaign (tracking item 4, 2026-12-04). */
final class UserSignupsSourceTest extends TestCase
{
    public function testWebUtm(): void
    {
        $o = UserSignups::analyticsSource(['source' => ['utm' => ['utm_source' => 'TikTok', 'utm_medium' => 'paid', 'ttclid' => 'E.C']]]);
        $this->assertSame('tiktok', $o['signup_source']);
        $this->assertSame('paid', $o['signup_utm_medium']);
        $this->assertSame('E.C', $o['signup_ttclid']);
    }

    public function testPlayReferrerWhenNoUtm(): void
    {
        $o = UserSignups::analyticsSource(['source' => ['store_referrer' => 'utm_source%3Dig%26utm_medium%3Dsocial']]);
        $this->assertSame('ig', $o['signup_source']);
        $this->assertSame('social', $o['signup_utm_medium']);
        $o = UserSignups::analyticsSource(['source' => ['store_referrer' => 'utm_source=google-play&utm_medium=organic']]);
        $this->assertSame('google-play', $o['signup_source']);
    }

    public function testClickIdAloneAndNothing(): void
    {
        $this->assertSame('meta', UserSignups::analyticsSource(['source' => ['utm' => ['fbclid' => 'IwZ']]])['signup_source']);
        $this->assertSame('none', UserSignups::analyticsSource([])['signup_source']);
        $this->assertSame('none', UserSignups::analyticsSource(null)['signup_source']);
    }
}
