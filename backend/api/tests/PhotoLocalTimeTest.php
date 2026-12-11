<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The post time on the photo city's clock (2026-12-11): hour and minute only, nothing without a timezone. */
final class PhotoLocalTimeTest extends TestCase
{
    public function testConvertsToTheCityClock(): void
    {
        $this->assertSame(['hour' => 17, 'minute' => 34], DailyProofRepository::localTime('2026-12-11 10:34:59+00', 'Asia/Ho_Chi_Minh'));
        $this->assertSame(['hour' => 11, 'minute' => 34], DailyProofRepository::localTime('2026-12-11 10:34:59+00', 'Europe/Paris'));
        // Across midnight and a half-hour zone.
        $this->assertSame(['hour' => 1, 'minute' => 4], DailyProofRepository::localTime('2026-12-11 19:34:00+00', 'Asia/Kolkata'));
    }

    public function testNoSecondsOrDateLeak(): void
    {
        $this->assertSame(['hour', 'minute'], array_keys(DailyProofRepository::localTime('2026-12-11 10:34:59+00', 'UTC')));
    }

    public function testNothingWithoutATimezoneOrTime(): void
    {
        $this->assertNull(DailyProofRepository::localTime('2026-12-11 10:34:00+00', null));
        $this->assertNull(DailyProofRepository::localTime('2026-12-11 10:34:00+00', ''));
        $this->assertNull(DailyProofRepository::localTime('2026-12-11 10:34:00+00', 'Not/AZone'));
        $this->assertNull(DailyProofRepository::localTime(null, 'Europe/Paris'));
    }
}
