<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/TeaserFunnel.php';

final class TeaserFunnelTest extends TestCase
{
    private function web(string $k, int $viewed, int $store = 0): array
    {
        return TeaserFunnel::row([$k, $viewed, 1, 1, 0, 0, 0, $store, 0, 0, 0, 0, 0, 0, 12.0, 0]);
    }

    public function testAppCountsGoOnTheRowWithTheSameKeyAndAppOnlyKeysAreAdded(): void
    {
        $rows = TeaserFunnel::withApp([$this->web('IN', 10, 2), $this->web('ig', 40, 2)],
            [['k' => 'IN', 'installs' => 3, 'accounts' => 1], ['k' => TeaserFunnel::NO_SOURCE, 'installs' => 4, 'accounts' => 2]]);
        $this->assertSame([3, 1], [$rows[0]['installs'], $rows[0]['accounts']]);
        $this->assertSame([0, 0], [$rows[1]['installs'], $rows[1]['accounts']]);
        $this->assertSame([TeaserFunnel::NO_SOURCE, 0, 4, 2], [$rows[2]['k'], $rows[2]['viewed'], $rows[2]['installs'], $rows[2]['accounts']]);
        $t = TeaserFunnel::total($rows);
        $this->assertSame([50, 4, 7, 3], [$t['viewed'], $t['store'], $t['installs'], $t['accounts']]);
    }

    public function testNoAppActivityAddsNoRow(): void
    {
        $this->assertCount(1, TeaserFunnel::withApp([$this->web('fb', 5)], []));
    }

    public function testSpendIsTypedLooselyAndStoredInCents(): void
    {
        $this->assertSame(1250, TeaserFunnel::parseAmount('12.50'));
        $this->assertSame(1250, TeaserFunnel::parseAmount('12,5'));
        $this->assertSame(4000, TeaserFunnel::parseAmount('$40'));
        $this->assertNull(TeaserFunnel::parseAmount(' '));
        $this->expectException(InvalidArgumentException::class);
        TeaserFunnel::parseAmount('12.5.1');
    }

    public function testSourcesAreTheirUtmSource(): void
    {
        $this->assertSame('ig', TeaserFunnel::cleanSource(' IG '));
        $this->assertNull(TeaserFunnel::cleanSource('(none)'));
        $this->assertNull(TeaserFunnel::cleanSource(''));
    }

    public function testCostPerUnitNeedsSpendAndUnits(): void
    {
        $this->assertSame(250, TeaserFunnel::per(1000, 4));
        $this->assertNull(TeaserFunnel::per(1000, 0));
        $this->assertNull(TeaserFunnel::per(null, 4));
        $this->assertSame('$2.50', TeaserFunnel::money(250));
    }

    public function testAMissingMedianStaysNull(): void
    {
        $this->assertNull(TeaserFunnel::row(['x', 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, null, 0])['median_s']);
    }

    public function testTheDayIsCheckedBeforeAnyQuery(): void
    {
        $this->assertSame(['error' => 'Bad day'], TeaserFunnel::day("2026-12-11' OR 1=1"));
    }

    public function testStoreOpenedAndNotOpenedAreRead(): void
    {
        $r = TeaserFunnel::row(['tiktok app', 50, 6, 6, 0, 0, 0, 4, 3, 4, 0, 1, 3, 2, 20.0, 1, 2]);
        $this->assertSame([1, 3, 2, 20, 1, 2], [$r['store_opened'], $r['store_failed'], $r['store_sheet'], $r['median_s'], $r['errors'], $r['dead']]);
        $this->assertStringContainsString("'store_sheet_shown'", TeaserFunnel::hogql('2026-12-16', 'browser'));
        $this->assertStringContainsString("'store_open_result'", TeaserFunnel::hogql('2026-12-16', 'browser'));
    }
}
