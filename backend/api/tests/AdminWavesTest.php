<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminWavesTest extends TestCase
{
    private function w(string $f, string $t, int $ts, ?int $ret, bool $b = false, string $d = '2026-12-20'): array
    {
        return ['id' => $ts, 'f' => $f, 't' => $t, 'b' => $b, 'src' => 'members', 'ts' => $ts, 'd' => $d, 'ret' => $ret, 'fcc' => 'FR', 'tcc' => 'MX'];
    }

    public function testMutualsOnePerPairAndDayOfTheReturn(): void
    {
        $day = AdminSignups::startOf('2026-12-20');
        $rows = [
            $this->w('a', 'b', $day + 100, $day + 500),
            $this->w('b', 'a', $day + 500, null, true),            // the wave back itself: not a first wave
            $this->w('b', 'a', $day + 200, $day + 900),             // both waved first on the same day: still one pair
            $this->w('c', 'd', $day - 86400, $day + 3600),          // sent the day before, returned today: today's pair
            $this->w('e', 'f', $day + 10, null),                    // never returned
        ];
        $m = AdminWaves::mutuals($rows, $day, $day + 86400);
        self::assertCount(2, $m);
        self::assertSame(['a', 'b', $day + 500], [$m[0]['a'], $m[0]['b'], $m[0]['at']]);
        self::assertSame(['c', 'd'], [$m[1]['a'], $m[1]['b']]);
        self::assertSame([], AdminWaves::mutuals($rows, $day + 86400, $day + 2 * 86400));
    }

    public function testByDayCountsFirstWavesAndTheirReturns(): void
    {
        $rows = [
            $this->w('a', 'b', 1000, 1600),
            $this->w('b', 'a', 1600, null, true),
            $this->w('a', 'c', 2000, null),
            $this->w('c', 'a', 3000, 3600, false, '2026-12-21'),
        ];
        $by = AdminWaves::byDay($rows, ['2026-12-20', '2026-12-21']);
        $x = $by['2026-12-20'];
        self::assertSame([3, 2, 1, 2, 3], [$x['sent'], $x['first'], $x['returned'], $x['senders'], $x['receivers']]);
        self::assertSame(0.5, $x['rate']);
        self::assertSame(600.0, $x['medWait']);
        self::assertSame(1.0, $by['2026-12-21']['rate']);
    }

    public function testSourceLabels(): void
    {
        self::assertSame('Hi › People', AdminWaves::sourceLabel('members'));
        self::assertSame('Newcomers (Welcome)', AdminWaves::sourceLabel('welcome'));
        self::assertSame(AdminWaves::ELSEWHERE, AdminWaves::sourceLabel('push'));
        self::assertSame(AdminWaves::ELSEWHERE, AdminWaves::sourceLabel(null));
        self::assertNull(AdminWaves::median([]));
        self::assertSame(2.5, AdminWaves::median([4, 1, 2, 3]));
    }
}
