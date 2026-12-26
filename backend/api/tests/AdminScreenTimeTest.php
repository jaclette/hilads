<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminScreenTimeTest extends TestCase
{
    public function testDist(): void
    {
        $d = AdminScreenTime::dist([10, 1, 5, 100, 2]);
        $this->assertSame(5, $d['n']);
        $this->assertSame(5.0, $d['med']);
        $this->assertSame(100.0, $d['p90']);
        $this->assertSame(100.0, $d['max']);
        $this->assertEqualsWithDelta(23.6, $d['avg'], 1e-9);
        $this->assertNull(AdminScreenTime::dist([])['med']);
    }

    public function testComputeSegmentsSpreadAndHours(): void
    {
        $t = strtotime('2026-12-25 03:00:00 UTC');   // 10:00 Saigon, 04:00 Paris
        $rows = [
            // pid, sid, did, t0, t1, screens, plat, cc, tz
            ['p1', 'p1:1', 'u1', $t, $t + 5, 1, 'android', 'VN', 'Asia/Ho_Chi_Minh'],
            ['p1', 'p1:2', 'u1', $t + 3600, $t + 3600 + 95, 4, 'android', 'VN', 'Asia/Ho_Chi_Minh'],
            ['p2', 'p2:1', 'guest-x', $t, $t + 1000, 9, 'ios', 'FR', 'Europe/Paris'],
            ['p3', 'p3:1', 'u3', $t + 86400, $t + 86400 + 20, 2, 'ios', 'FR', 'Bad/Zone'],
        ];
        $accounts = ['u1' => $t - 86400, 'u3' => $t - 30 * 86400];
        $out = AdminScreenTime::compute($rows, $accounts, ['u1|2026-12-25' => true], '2026-12-25', '2026-12-26');
        $all = $out['segments']['all'];
        $this->assertSame(4, $all['sessions']);
        $this->assertSame(3, $all['players']);
        $this->assertSame(3, $all['playerDays']);
        $this->assertEqualsWithDelta(4 / 3, $all['perPlayerDay'], 1e-9);
        $this->assertSame(100.0, $all['playerDay']['med']);     // p1 100 s that day, p2 1000, p3 20
        $this->assertSame(2, $out['segments']['acct']['players']);
        $this->assertSame(1, $out['segments']['guest']['players']);
        $this->assertSame(2, $out['segments']['new']['sessions']);   // u1 is a day old
        $this->assertSame(1, $out['segments']['old']['sessions']);
        $this->assertSame(2, $out['segments']['posted']['sessions']);
        $this->assertSame(1, $out['segments']['notposted']['sessions']);
        $this->assertSame(['FR', 'VN'], $out['countries']);          // FR: 2 players
        $this->assertEqualsWithDelta(0.25, $out['spread']['all']['shares']['under 10 s'], 1e-9);
        $this->assertEqualsWithDelta(0.25, $out['spread']['all']['shares']['over 15 min'], 1e-9);
        $this->assertSame(1100, $out['series']['total']['2026-12-25']);
        $this->assertSame(1, $out['series']['players']['2026-12-26']);
        $this->assertSame(1, $out['hours'][4]);    // Paris
        $this->assertSame(2, $out['hours'][10]);   // Saigon, and the bad zone falls back to Saigon
        $this->assertSame(1, $out['hours'][11]);
    }

    public function testComputeFirst(): void
    {
        $t = strtotime('2026-12-20 03:00:00 UTC');
        $rows = [
            ['p1', 'p1:1', 'u1', $t, $t + 60, 3, 'ios', 'VN', '', 'daily/proof', ['today', 'daily/[date]', 'daily/proof']],
            ['p1', 'p1:2', 'u1', $t + 7200, $t + 7300, 1, 'ios', 'VN', '', 'today', ['today']],
            ['p2', 'p2:1', 'u2', $t, $t + 10, 1, 'android', 'VN', '', 'today', ['today']],
            ['p9', 'p9:1', 'old', $t, $t + 10, 1, 'android', 'VN', '', 'today', ['today']],
        ];
        $f = AdminScreenTime::computeFirst($rows, ['u1' => true, 'u2' => true], ['p1' => ['2026-12-21' => true]], '2026-12-30');
        $this->assertSame(2, $f['n']);
        $this->assertSame(['daily/proof' => 1, 'today' => 1], $f['ends']);
        $this->assertSame(['n' => 2, 'back' => 1], $f['next']);
        $this->assertSame(['n' => 2, 'back' => 1], $f['week']);
        $this->assertSame(2, $f['byScreen']['today']['n']);
        $this->assertSame(1, $f['byScreen']['daily/proof']['b1']);
        $this->assertEqualsWithDelta(35, $f['len']['avg'], 1e-9);
        $this->assertSame(['p1', 'p2'], $f['pids']);
        // The next day not over yet: not counted.
        $this->assertSame(0, AdminScreenTime::computeFirst($rows, ['u1' => true], [], '2026-12-21')['next']['n']);
    }

    public function testQueriesHaveLimitsAndNoEmptyUuid(): void
    {
        foreach ([AdminScreenTime::sessionsSql('2026-12-19 17:00:00', '2026-12-26 17:00:00', []),
                  AdminScreenTime::activeSql('2026-12-20', '2026-12-26', '2026-11-20 17:00:00', '2026-12-26 17:00:00', []),
                  AdminScreenTime::daysSql('2026-12-19 17:00:00', '2026-12-26 17:00:00', [])] as $sql) {
            $this->assertMatchesRegularExpression('/LIMIT \d{3,}\s*$/', trim($sql));
            $this->assertStringNotContainsString("IN ('')", $sql);
        }
    }
}
