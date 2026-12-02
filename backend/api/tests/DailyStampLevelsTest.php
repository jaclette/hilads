<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DailyStampLevelsTest extends TestCase
{
    public function testLevelThresholds(): void
    {
        $this->assertSame([0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5], array_map([DailyStampLevels::class, 'level'], [0, 1, 2, 3, 6, 7, 14, 15, 29, 30, 99]));
    }

    public function testTierIsTheWeakestStamp(): void
    {
        $all = fn(int $n) => array_fill_keys(DailyThemes::keys(), $n);
        $this->assertSame(0, DailyStampLevels::tier(['taste' => 5] + $all(0)));
        $this->assertSame(1, DailyStampLevels::tier($all(1)));
        $this->assertSame(1, DailyStampLevels::tier(['sip' => 2] + $all(30)));
        $this->assertSame(2, DailyStampLevels::tier(['sip' => 4] + $all(6)));
        $this->assertSame(5, DailyStampLevels::tier($all(30)));
    }

    public function testCountsReadOldAndRenamedThemesAsToday(): void
    {
        $rows = [['theme' => 'join_in', 'challenge_date' => '2026-10-22'], ['theme' => 'ask_local', 'challenge_date' => '2026-10-15'],
                 ['theme' => 'street_food', 'challenge_date' => '2026-10-07'], ['theme' => 'special', 'challenge_date' => '2026-10-31']];
        $n = DailyStampLevels::countRows($rows);
        $this->assertSame(2, $n['get_around']);
        $this->assertSame(1, $n['taste']);
        $this->assertArrayNotHasKey('special', $n);
    }

    public function testPageNamesTheNearestWayToTheNextTier(): void
    {
        $c = array_fill_keys(DailyThemes::keys(), 6);
        $c['sip'] = 4;
        $p = DailyStampLevels::page($c, true);
        $this->assertSame(2, $p['tier']);
        $this->assertSame('regular', $p['tierKey']);
        $this->assertSame('insider', $p['nextTier']['key']);
        $this->assertSame(0, $p['nextTier']['at']);
        $this->assertSame(1, $p['nextTier']['missing'][0]['more']);
        $this->assertSame(3, $p['stamps']['sip']['toNext']);
    }

    public function testAPassAlreadyEarnedIsAtLeastStamped(): void
    {
        $zero = array_fill_keys(DailyThemes::keys(), 0);
        $this->assertSame(1, DailyStampLevels::page($zero, true)['tier']);
        $this->assertSame(0, DailyStampLevels::page($zero, false)['tier']);
    }
}
