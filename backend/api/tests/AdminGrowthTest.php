<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminGrowthTest extends TestCase
{
    public function testWeekStartsOnMonday(): void
    {
        self::assertSame('2026-12-21', AdminGrowth::weekOf('2026-12-25'));
        self::assertSame('2026-12-21', AdminGrowth::weekOf('2026-12-21'));
        self::assertSame('2026-12-21', AdminGrowth::weekOf('2026-12-27'));
        self::assertSame('2026-12-28', AdminGrowth::weekOf('2026-12-28'));
    }

    public function testRollingDayWeekAndHabit(): void
    {
        $days = ['2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25'];
        $by = [
            'a' => ['2026-12-19' => true, '2026-12-21' => true, '2026-12-25' => true],
            'b' => ['2026-12-18' => true],
        ];
        $r = AdminGrowth::rolling($by, $days);
        self::assertSame(['day' => 1, 'week' => 2, 'habit' => 0], $r['2026-12-19']);
        self::assertSame(['day' => 1, 'week' => 1, 'habit' => 1], $r['2026-12-25']);   // a: 19, 21, 25 within the 7 days to the 25th
        self::assertSame(['day' => 0, 'week' => 2, 'habit' => 0], $r['2026-12-24']);   // 18 to 24: a twice, b once
        self::assertSame(1, AdminGrowth::rolling($by, ['2026-12-26'])['2026-12-26']['week']);   // 20 to 26: b is out
    }

    public function testPerWeekCountsAPlayerOnce(): void
    {
        $days = ['2026-12-20', '2026-12-21', '2026-12-22'];
        $w = AdminGrowth::perWeek(['a' => ['2026-12-21' => true, '2026-12-22' => true], 'b' => ['2026-12-20' => true, '2026-12-15' => true]], $days);
        self::assertSame(['2026-12-14' => 1, '2026-12-21' => 1], $w);
    }

    public function testAdSourceAndChange(): void
    {
        self::assertSame('instagram · dec_mystery', AdminGrowth::adSource(['utm_source' => 'Instagram', 'utm_campaign' => 'dec_mystery']));
        self::assertSame('Without source', AdminGrowth::adSource(null));
        self::assertSame('Without source', AdminGrowth::adSource(['utm_source' => '(not set)']));
        self::assertSame('Shared link', AdminGrowth::adSource(['utm_source' => 'copy_link']));
        self::assertNull(AdminGrowth::change(5, 0));
        self::assertSame(0.5, AdminGrowth::change(15, 10));
    }
}
