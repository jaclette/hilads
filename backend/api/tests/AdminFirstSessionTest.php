<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminFirstSessionTest extends TestCase
{
    public function testFactsWithinThreeAndTwentyFourHours(): void
    {
        $f = AdminFirstSession::facts(1000, 1000 + 2 * 3600, 1000 + 5 * 3600);
        $this->assertTrue($f['posted']);
        $this->assertTrue($f['within3h']);
        $this->assertTrue($f['within24h']);
        $this->assertTrue($f['old3h']);
        $this->assertFalse($f['old24h']);

        $late = AdminFirstSession::facts(1000, 1000 + 30 * 3600, 1000 + 40 * 3600);
        $this->assertTrue($late['posted']);
        $this->assertFalse($late['within24h']);

        $none = AdminFirstSession::facts(1000, null, 1000 + 3600);
        $this->assertFalse($none['posted']);
        $this->assertFalse($none['old3h']);
    }

    public function testTileIsGreyUnderTenAccounts(): void
    {
        $this->assertSame('grey', AdminFirstSession::alert(9, 0, 0.5));
    }

    public function testTileIsRedUnderHalfTheWeek(): void
    {
        $this->assertSame('red', AdminFirstSession::alert(10, 2, 0.5));    // 20 % < 25 %
        $this->assertSame('ok', AdminFirstSession::alert(10, 3, 0.5));     // 30 %
        $this->assertSame('ok', AdminFirstSession::alert(10, 0, null));    // no week to compare
    }

    public function testTallyCountsOnlyAccountsOldEnough(): void
    {
        $now = 100000;
        $acc = [
            AdminFirstSession::facts($now - 30 * 3600, $now - 29 * 3600, $now),  // old, posted in 1 h
            AdminFirstSession::facts($now - 26 * 3600, null, $now),              // old, no photo
            AdminFirstSession::facts($now - 3600, $now - 1800, $now),            // young, posted
        ];
        $t = AdminFirstSession::tally($acc);
        $this->assertSame(3, $t['n']);
        $this->assertSame(2, $t['posted']);
        $this->assertSame(2, $t['old24h']);
        $this->assertSame(1, $t['old24hPosted24h']);
        $this->assertSame(2, $t['old3h']);
        $this->assertSame(1, $t['old3hPosted3h']);
    }

    public function testRegularsPostedThreeOfSevenDays(): void
    {
        $by = ['a' => ['2026-12-01', '2026-12-03', '2026-12-07'], 'b' => ['2026-12-01', '2026-12-02']];
        $r = AdminFirstSession::regulars($by, ['2026-12-07', '2026-12-08']);
        $this->assertSame(1, $r['2026-12-07']);   // a: 3 days in Dec 1..7
        $this->assertSame(0, $r['2026-12-08']);   // a: Dec 3 and 7 in Dec 2..8
    }

    public function testRateIsNullWithoutAccounts(): void
    {
        $this->assertNull(AdminFirstSession::rate(0, 0));
        $this->assertSame(0.5, AdminFirstSession::rate(1, 2));
    }

    public function testWindowAlertReadsTheLatestAccounts(): void
    {
        $now = 1_800_000_000;
        $mk = fn (int $hoursAgo, bool $posted3h) => ['created' => $now - $hoursAgo * 3600] + AdminFirstSession::facts($now - $hoursAgo * 3600, $posted3h ? $now - $hoursAgo * 3600 + 600 : null, $now);
        $acc = [];
        for ($i = 0; $i < 20; $i++) $acc[] = $mk(4 + $i, $i < 2);          // the latest 20: 2 posted (10%)
        for ($i = 0; $i < 20; $i++) $acc[] = $mk(40 + $i, $i < 8);         // the rest: 8 of 20 (40%)
        $acc[] = $mk(1, false);                                             // under 3 h: not judged yet
        $acc[] = $mk(24 * 8, true);                                         // older than 7 days: out
        $w = AdminFirstSession::windowAlert($acc, $now);
        $this->assertSame([20, 2, 20, 8, 'red'], [$w['n'], $w['posted'], $w['refN'], $w['refPosted'], $w['state']]);
        $this->assertSame('2026-12-25|2/20', AdminFirstSession::alertSignature($w, '2026-12-25'));
        // Fewer than 10 accounts in the window: no alert.
        $few = array_slice($acc, 0, 8);
        $this->assertSame('grey', AdminFirstSession::windowAlert($few, $now)['state']);
        // At half the reference or more: ok.
        $okAcc = $acc; for ($i = 2; $i < 4; $i++) $okAcc[$i] = $mk(4 + $i, true);
        $this->assertSame('ok', AdminFirstSession::windowAlert($okAcc, $now)['state']);
    }

    public function testTrailingAveragesPoolAccounts(): void
    {
        $rows = [   // newest first, as funnel()
            ['day' => '2026-12-03', 'created' => 10, 'posted' => 0, 'within24h' => 1],
            ['day' => '2026-12-02', 'created' => 20, 'posted' => 0, 'within24h' => 8],
            ['day' => '2026-12-01', 'created' => 10, 'posted' => 0, 'within24h' => 3],
        ];
        $t = AdminFirstSession::trailing($rows, 3);
        $this->assertEqualsWithDelta(0.3, $t['2026-12-01'], 1e-9);
        $this->assertEqualsWithDelta(11 / 30, $t['2026-12-02'], 1e-9);
        $this->assertEqualsWithDelta(12 / 40, $t['2026-12-03'], 1e-9);
    }
}
