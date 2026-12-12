<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/TeaserFunnel.php';

final class TeaserFunnelTest extends TestCase
{
    private function web(string $k, int $viewed, int $store = 0): array
    {
        return TeaserFunnel::row([$k, $viewed, 1, 1, 0, 0, 0, $store, 12.0, 0]);
    }

    public function testCountryRowsGetTheirInstallsAndAccountsAndAppOnlyCountriesAreAdded(): void
    {
        $rows = TeaserFunnel::withApp([$this->web('IN', 10, 2)], [['k' => 'IN', 'installs' => 3, 'accounts' => 1], ['k' => 'VN', 'installs' => 0, 'accounts' => 2]], 'country');
        $this->assertSame([3, 1], [$rows[0]['installs'], $rows[0]['accounts']]);
        $this->assertSame(['VN', 0, 0, 2], [$rows[1]['k'], $rows[1]['viewed'], $rows[1]['installs'], $rows[1]['accounts']]);
    }

    public function testOtherTablesPutTheAppCountsOnOneRowWithNoSource(): void
    {
        $rows = TeaserFunnel::withApp([$this->web('reddit', 200), $this->web('ig', 40, 2)], [['k' => 'IN', 'installs' => 3, 'accounts' => 1], ['k' => 'VN', 'installs' => 1, 'accounts' => 2]], 'source');
        $this->assertCount(3, $rows);
        $this->assertSame([TeaserFunnel::NO_SOURCE, 4, 3], [$rows[2]['k'], $rows[2]['installs'], $rows[2]['accounts']]);
        $this->assertSame(0, $rows[0]['installs']);
        $t = TeaserFunnel::total($rows);
        $this->assertSame([240, 2, 4, 3], [$t['viewed'], $t['store'], $t['installs'], $t['accounts']]);
    }

    public function testNoAppActivityAddsNoRow(): void
    {
        $this->assertCount(1, TeaserFunnel::withApp([$this->web('fb', 5)], [], 'browser'));
    }

    public function testAMissingMedianStaysNull(): void
    {
        $this->assertNull(TeaserFunnel::row(['x', 1, 0, 0, 0, 0, 0, 0, null, 0])['median_s']);
    }

    public function testTheDayIsCheckedBeforeAnyQuery(): void
    {
        $this->assertSame(['error' => 'Bad day'], TeaserFunnel::day("2026-12-11' OR 1=1"));
    }
}
