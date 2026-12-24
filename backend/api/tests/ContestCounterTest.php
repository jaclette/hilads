<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The players' goal counter's exclusions (owner, 2026-12-24): one test each, plus who still counts. */
final class ContestCounterTest extends TestCase
{
    private static function p(string $id, string $username = 'player', ?string $install = null, int $created = 1000): array
    {
        return ['id' => $id, 'username' => $username, 'installId' => $install, 'createdAt' => $created];
    }

    public function testAPlainPlayerCounts(): void
    {
        $this->assertSame([], ContestCounter::reasons([self::p('a', 'ana', 'phone-a')], [], []));
    }

    public function testABannedAccountDoesNotCount(): void
    {
        $this->assertSame(['b' => 'banned'], ContestCounter::reasons([self::p('a'), self::p('b')], ['b'], []));
    }

    public function testATestSignupDoesNotCount(): void
    {
        $this->assertSame(['t' => 'test_signup'], ContestCounter::reasons([self::p('a'), self::p('t')], [], ['t']));
    }

    public function testTheTeamAccountsDoNotCountWhateverTheCase(): void
    {
        $r = ContestCounter::reasons([self::p('h', 'hilads'), self::p('j', 'Jaclette'), self::p('a', 'hiladsfan')], [], []);
        $this->assertSame(['h' => 'team', 'j' => 'team'], $r);
    }

    public function testTheSecondAccountOnAPhoneDoesNotCountTheOldestDoes(): void
    {
        $r = ContestCounter::reasons([self::p('new', 'b', 'phone-1', 2000), self::p('old', 'a', 'phone-1', 1000), self::p('c', 'c', 'phone-2')], [], []);
        $this->assertSame(['new' => 'second_on_phone'], $r);
    }

    public function testAThirdAccountOnThePhoneDoesNotCountEither(): void
    {
        $r = ContestCounter::reasons([self::p('1', 'a', 'x', 1), self::p('2', 'b', 'x', 2), self::p('3', 'c', 'x', 3)], [], []);
        $this->assertSame(['2' => 'second_on_phone', '3' => 'second_on_phone'], $r);
    }

    public function testAdminCanLetTheSecondAccountCount(): void
    {
        $players = [self::p('old', 'a', 'phone-1', 1), self::p('new', 'b', 'phone-1', 2)];
        $this->assertSame([], ContestCounter::reasons($players, [], [], ['new' => true]));
        $this->assertSame(['new' => 'second_on_phone'], ContestCounter::reasons($players, [], [], ['new' => false]));
    }

    public function testAnAccountWithoutAnInstallIdIsNeverPaired(): void
    {
        $this->assertSame([], ContestCounter::reasons([self::p('a', 'a', null, 1), self::p('b', 'b', '', 2)], [], []));
    }

    public function testAnExcludedAccountDoesNotMakeTheOtherOnThePhoneASecond(): void
    {
        // The older account is banned: the newer one is the only counted player on that phone.
        $r = ContestCounter::reasons([self::p('old', 'a', 'phone-1', 1), self::p('new', 'b', 'phone-1', 2)], ['old'], []);
        $this->assertSame(['old' => 'banned'], $r);
    }

    public function testPairsListTheOldestFirst(): void
    {
        $pairs = ContestCounter::pairs([self::p('b', 'b', 'x', 5), self::p('a', 'a', 'x', 1), self::p('z', 'z', 'y', 1)]);
        $this->assertSame([['installId' => 'x', 'first' => 'a', 'others' => ['b']]], $pairs);
    }
}
