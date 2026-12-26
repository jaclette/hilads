<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminPushesTest extends TestCase
{
    public function testQuietHoursAcrossMidnight(): void
    {
        self::assertTrue(AdminPushes::inQuiet(23, 23, 7));
        self::assertTrue(AdminPushes::inQuiet(3, 23, 7));
        self::assertFalse(AdminPushes::inQuiet(7, 23, 7));
        self::assertFalse(AdminPushes::inQuiet(12, 23, 7));
        self::assertTrue(AdminPushes::inQuiet(13, 12, 14));
        self::assertFalse(AdminPushes::inQuiet(14, 12, 14));
    }

    public function testEveryPushHasASwitch(): void
    {
        foreach (['new_player', 'first_photo', 'photo_check', 'review_queue', 'proposals', 'twists', 'arrivals', 'daily_drop'] as $k) {
            self::assertArrayHasKey($k, AdminPushes::KEYS);
        }
        self::assertFalse(AdminPushes::KEYS['daily_drop'][3], 'problems are never held by quiet hours');
    }

    public function testNewPlayerText(): void
    {
        self::assertSame('🇲🇽', AdminNewPlayers::flag('MX'));
        self::assertSame('', AdminNewPlayers::flag(null));
        [$t, $b] = AdminNewPlayers::push(['username' => 'ana', 'display_name' => 'Ana', 'platform' => 'ios', 'app_version' => '2.3.2',
                                          'utm_source' => 'instagram', 'store_referrer' => null, 'city_id' => null]);
        self::assertSame('[Admin] New player · @ana', $t);
        self::assertSame('iOS 2.3.2 · instagram', $b);
    }
}
