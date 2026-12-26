<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The streak for two (2026-12-23): both posted each challenge day since the friendship; today counts once both did. */
final class FriendStreaksTest extends TestCase
{
    private const DAYS = ['2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23'];
    private static function set(string ...$d): array { return array_fill_keys($d, true); }

    public function testCountsBackFromYesterdayWhileTodayIsOpen(): void
    {
        $a = self::set('2026-12-20', '2026-12-21', '2026-12-22');
        $b = self::set('2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23');
        $this->assertSame([3, true], FriendStreaks::streak($a, $b, '2026-12-18', '2026-12-23', self::DAYS));
    }

    public function testTodayCountsOnceBothPosted(): void
    {
        $a = self::set('2026-12-22', '2026-12-23');
        $this->assertSame([2, true], FriendStreaks::streak($a, $a, '2026-12-18', '2026-12-23', self::DAYS));
    }

    public function testAMissedDayResets(): void
    {
        $a = self::set('2026-12-19', '2026-12-20', '2026-12-22');
        $b = self::set('2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22');
        $this->assertSame([1, true], FriendStreaks::streak($a, $b, '2026-12-18', '2026-12-23', self::DAYS));
        $c = self::set('2026-12-19', '2026-12-20');
        $this->assertSame([0, true], FriendStreaks::streak($c, $b, '2026-12-18', '2026-12-23', self::DAYS));
    }

    public function testNoBackfillBeforeTheFriendship(): void
    {
        $a = self::set('2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22');
        $this->assertSame([2, true], FriendStreaks::streak($a, $a, '2026-12-21', '2026-12-23', self::DAYS));
        $this->assertSame([0, false], FriendStreaks::streak($a, $a, '2026-12-23', '2026-12-23', self::DAYS));
    }

    public function testADayWithoutChallengeIsSkipped(): void
    {
        $a = self::set('2026-12-20', '2026-12-22');
        $days = ['2026-12-20', '2026-12-22', '2026-12-23'];   // no challenge on the 21st
        $this->assertSame([2, true], FriendStreaks::streak($a, $a, '2026-12-18', '2026-12-23', $days));
    }

    public function testTexts(): void
    {
        $this->assertSame(["yoseph just posted today's challenge", 'Your 4-day streak is waiting for your photo.'],
            FriendStreaks::text('friend_posted', 'en', ['actorName' => 'yoseph', 'n' => 4]));
        $this->assertSame(['yoseph is waiting for your photo.', "You're on a 1-day streak together."], FriendStreaks::text('friend_nudge', 'en', ['actorName' => 'yoseph', 'n' => 1]));
        $this->assertSame(['3 streaks end tonight.', null], FriendStreaks::text('friend_streaks_ending', 'en', ['n' => 3]));
        $this->assertNotSame('', FriendStreaks::text('friend_posted', 'ja', ['actorName' => 'x', 'n' => 2])[0]);
    }

    public function testCountryNamesAndStampText(): void
    {
        $this->assertSame('Japon', CountryNamesI18n::name('jp', 'fr'));
        $this->assertSame('Japan', CountryNamesI18n::name('JP', 'en'));
        $this->assertSame(['New stamp: Japan', 'You and yoseph both posted today.'],
            FriendStreaks::text('friend_stamp', 'en', ['actorName' => 'yoseph', 'countryName' => 'Japan']));
    }
}
