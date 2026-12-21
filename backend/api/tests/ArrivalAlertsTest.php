<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/CityNames.php';
require_once __DIR__ . '/../src/AdminSeen.php';
require_once __DIR__ . '/../src/AdminDashboard.php';
require_once __DIR__ . '/../src/ArrivalAlerts.php';

/** The owner's arrival alerts (2026-12-10): push text, digest line, the shared "new since" helpers. Pure. */
final class ArrivalAlertsTest extends TestCase
{
    public function testPushText(): void
    {
        self::assertSame('Alex · guest · iOS · reddit', ArrivalAlerts::eventText(null, 'Alex', null, 'ios', 'reddit'));
        self::assertSame('Mai · account · web', ArrivalAlerts::eventText('u1', 'Mai', '', 'web', null));
        self::assertSame('guest', ArrivalAlerts::eventText(null, '', null, 'unknown', ''));
    }

    public function testDigestLine(): void
    {
        $d = ['arrivals' => 14, 'arrivalsPrev' => 11, 'accounts' => 3, 'guests' => 11,
              'cities' => ['Saigon' => 6, 'Berlin' => 3], 'sources' => ['app' => 8, 'reddit' => 4]];
        self::assertSame('Arrivals 14 (+3): 11 guests, 3 accounts · Top cities: Saigon 6, Berlin 3 · Top: app 8, reddit 4', ArrivalAlerts::digestText($d));
        $one = ['arrivals' => 1, 'arrivalsPrev' => 1, 'accounts' => 0, 'guests' => 1, 'cities' => [], 'sources' => []];
        self::assertSame('Arrivals 1 (=): 1 guest, 0 accounts', ArrivalAlerts::digestText($one));
    }

    public function testSeenHelpers(): void
    {
        self::assertSame(0, AdminSeen::epoch(''));
        self::assertSame(gmmktime(11, 33, 20, 12, 10, 2026), AdminSeen::epoch('2026-12-10 11:33:20+00'));
        self::assertSame('2026-12-11', AdminSeen::today(gmmktime(17, 0, 0, 12, 10, 2026)));   // 17:00 UTC = 00:00 Saigon
        self::assertSame(gmmktime(17, 0, 0, 12, 10, 2026), AdminSeen::dayStart('2026-12-11'));
        // Every badge page has a counter and a link.
        foreach (AdminSeen::PAGES as $page => [$counter, $link]) {
            self::assertTrue(is_callable($counter), $page);
            self::assertStringStartsWith('/admin/', $link);
        }
    }
}
