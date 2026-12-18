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

    /** The account's utm (user_signups.utm): the web's, else the Play referrer's (2026-12-18: it stayed empty on Android). */
    public function testUtmOfFallsBackToTheReferrer(): void
    {
        $ref = 'hilads_action=teaser&hilads_guess=b&utm_source=instagram&utm_medium=paid&utm_campaign=dec_mystery&utm_content=ph_en_ig1&utm_term=1202';
        $this->assertSame(['utm_source' => 'instagram', 'utm_medium' => 'paid', 'utm_campaign' => 'dec_mystery', 'utm_content' => 'ph_en_ig1', 'utm_term' => '1202'],
            UserSignups::utmOf(null, $ref));
        $this->assertSame('mx_es_ig1', UserSignups::utmOf(null, 'utm_source%3Dinstagram%26utm_content%3Dmx_es_ig1')['utm_content']);
        $this->assertSame(['utm_source' => 'web'], UserSignups::utmOf(['utm_source' => 'web'], $ref));
        $this->assertNull(UserSignups::utmOf(null, null));
        $this->assertNull(UserSignups::utmOf(null, 'hilads_action=join'));
    }
}
