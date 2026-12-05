<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/DailyClock.php';
require_once __DIR__ . '/../src/DailyI18n.php';
require_once __DIR__ . '/../src/DailyEmail.php';
require_once __DIR__ . '/../src/PlayerAnalytics.php';

/** "Email me tomorrow's challenge" (2026-12-05): the email's words and the utm tags on photo_posted. No network, no DB. */
final class DailyEmailTest extends TestCase
{
    private const KEYS = ['welcome_subject', 'welcome_body', 'welcome_cta', 'daily_intro', 'daily_cta', 'footer', 'unsubscribe', 'unsubscribed'];

    public function testEveryLanguageHasEveryString(): void
    {
        foreach (DailyI18n::LOCALES as $locale) {
            $s = DailyEmail::strings($locale);
            foreach (self::KEYS as $k) {
                $this->assertNotSame('', trim($s[$k] ?? ''), "{$locale}.{$k}");
            }
            if ($locale !== 'en') {
                $this->assertNotSame(DailyEmail::strings('en')['daily_cta'], $s['daily_cta'], "{$locale} is translated");
            }
        }
    }

    public function testAnUnknownLanguageFallsBackToEnglish(): void
    {
        $this->assertSame(DailyEmail::strings('en'), DailyEmail::strings('xx'));
    }

    public function testTheUnsubscribeLinkCarriesTheToken(): void
    {
        $t = str_repeat('a', 64);
        $this->assertStringEndsWith('/api/v1/email/unsubscribe?t=' . $t, DailyEmail::unsubscribeUrl($t));
    }

    public function testABadTokenNeverReachesTheDatabase(): void
    {
        $this->assertFalse(DailyEmail::unsubscribe('nope'));
        $this->assertFalse(DailyEmail::unsubscribe(str_repeat('z', 64)));
    }

    public function testSignupUtmBecomesSignupProperties(): void
    {
        $this->assertSame(
            ['signup_utm_source' => 'reddit', 'signup_utm_campaign' => 'dec_test_mobile'],
            PlayerAnalytics::utmProps(['utm_source' => 'reddit', 'utm_campaign' => 'dec_test_mobile', 'ref' => 'X', 'gclid' => 'y'])
        );
        $this->assertSame([], PlayerAnalytics::utmProps(null));
    }
}
