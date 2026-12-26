<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminRegularsTest extends TestCase
{
    private static function set(array $days): array { return array_fill_keys($days, true); }

    public function testStreaksCountTheRunEndingTodayOrYesterday(): void
    {
        $days = self::set(['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-20', '2026-12-24', '2026-12-25']);
        $this->assertSame([2, 3], AdminRegulars::streaks($days, '2026-12-26'));   // yesterday still counts
        $this->assertSame([2, 3], AdminRegulars::streaks($days, '2026-12-25'));
        $this->assertSame([0, 3], AdminRegulars::streaks($days, '2026-12-27'));
        $this->assertSame([0, 0], AdminRegulars::streaks([], '2026-12-27'));
    }

    public function testStreakAcrossTheMonth(): void
    {
        $this->assertSame([3, 3], AdminRegulars::streaks(self::set(['2026-11-30', '2026-12-01', '2026-12-02']), '2026-12-02'));
    }

    public function testBuckets(): void
    {
        $this->assertSame(['', '1 day', '2 days', '3–4 days', '3–4 days', '5–6 days', '5–6 days', 'Every day'],
            array_map([AdminRegulars::class, 'bucket'], [0, 1, 2, 3, 4, 5, 6, 7]));
    }

    public function testDailyMix(): void
    {
        $active = [
            'a' => self::set(['2026-12-20', '2026-12-21']),                 // new on the 20th, returning on the 21st
            'b' => self::set(['2026-12-10', '2026-12-21']),                 // reactivated on the 21st (11 days away)
            'c' => self::set(['2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21']),
        ];
        $out = AdminRegulars::daily($active, ['a' => '2026-12-20', 'b' => '2026-12-01', 'c' => '2026-12-01'], ['2026-12-20', '2026-12-21']);
        $this->assertSame(['new' => 1, 'returning' => 1, 'reactivated' => 0], array_intersect_key($out['2026-12-20'], ['new' => 0, 'returning' => 0, 'reactivated' => 0]));
        $this->assertSame(['new' => 0, 'returning' => 2, 'reactivated' => 1], array_intersect_key($out['2026-12-21'], ['new' => 0, 'returning' => 0, 'reactivated' => 0]));
        $this->assertSame(['1 day' => 1, '2 days' => 1, '3–4 days' => 0, '5–6 days' => 0, 'Every day' => 1], $out['2026-12-21']['buckets']);
    }

    public function testLostPerWeek(): void
    {
        // Weeks of 14 and 21 Dec (Mondays). a: both weeks; b: only the first; c: only the second.
        $active = ['a' => self::set(['2026-12-15', '2026-12-22']), 'b' => self::set(['2026-12-16']), 'c' => self::set(['2026-12-23'])];
        $this->assertSame([1, 2], AdminRegulars::lost($active, ['2026-12-21'])['2026-12-21']);
    }

    public function testSlipping(): void
    {
        $today = '2026-12-26';   // the week two weeks ago: 6 to 12 Dec; since: 13 Dec on
        $active = [
            'gone' => self::set(['2026-12-06', '2026-12-08', '2026-12-12']),
            'back' => self::set(['2026-12-06', '2026-12-08', '2026-12-12', '2026-12-20']),
            'two'  => self::set(['2026-12-06', '2026-12-08']),
        ];
        $this->assertSame(['gone' => [3, '2026-12-12']], AdminRegulars::slipping($active, $today));
    }

    public function testSpan(): void
    {
        $this->assertSame(7, AdminRegulars::span('2026-12-20', '2026-12-26'));
        $this->assertSame(0, AdminRegulars::span('2026-12-27', '2026-12-26'));
    }
}
