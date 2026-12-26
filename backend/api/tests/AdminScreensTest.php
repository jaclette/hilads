<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminScreensTest extends TestCase
{
    public function testPeriods(): void
    {
        $p = AdminScreens::period('week', '', '', '2026-12-25');
        $this->assertSame(['2026-12-19', '2026-12-25', 7, '2026-12-12', '2026-12-18'], [$p['from'], $p['to'], $p['days'], $p['prevFrom'], $p['prevTo']]);
        $y = AdminScreens::period('yesterday', '', '', '2026-12-25');
        $this->assertSame(['2026-12-24', '2026-12-24', '2026-12-23'], [$y['from'], $y['to'], $y['prevFrom']]);
        $c = AdminScreens::period('custom', '2026-12-25', '2026-12-18', '2026-12-25');
        $this->assertSame(['2026-12-18', '2026-12-25', 8], [$c['from'], $c['to'], $c['days']]);
        $this->assertSame('2026-12-31', AdminScreens::period('custom', '2026-12-31', '2027-01-05', '2027-01-03')['from']);
        $this->assertSame('2027-01-03', AdminScreens::period('custom', '2026-12-31', '2027-01-05', '2027-01-03')['to']);
        $this->assertSame('2026-12-19', AdminScreens::period('custom', 'bad', '', '2026-12-25')['from']);
        // Saigon days in UTC.
        $this->assertSame(['2026-12-17 17:00:00', '2026-12-25 17:00:00'], AdminScreens::utcBounds('2026-12-18', '2026-12-25'));
    }

    public function testShapeSharesExitsAndSort(): void
    {
        $rows = [
            ['active', '', '', '', 100, 1000, 4.0, 400, 0],
            ['rank', 'today', '', '', 90, 600, 3.0, 300, 20],
            ['rank', 'trip', '', '', 80, 100, 20.0, 90, 5],
            ['rank', 'chat', '', '', 2, 2, 20.0, 2, 0],
            ['first', 'today', '', '', 90, 350, 0, 350, 0],
            ['last', 'today', '', '', 60, 150, 0, 150, 0],
            ['last', 'trip', '', '', 40, 50, 0, 50, 0],
            ['path', 'today', 'trip', 'today', 30, 31, 0, 31, 0],
        ];
        $s = AdminScreens::shape($rows);
        $this->assertSame(['today', 'trip', 'chat'], array_column($s['rank'], 'screen'));
        $this->assertEqualsWithDelta(0.9, $s['rank'][0]['share'], 1e-9);
        $this->assertEqualsWithDelta(600 / 90, $s['rank'][0]['perPlayer'], 1e-9);
        $this->assertEqualsWithDelta(0.25, $s['rank'][0]['exitRate'], 1e-9);   // 150 of 600 visits ended a session
        $this->assertEqualsWithDelta(0.375, $s['last'][0]['ofSessions'], 1e-9); // 150 of 400 sessions
        $this->assertSame(['today', 'trip', 'today'], $s['paths'][0]['path']);
        $this->assertSame(['trip', 'chat', 'today'], array_column(AdminScreens::sortRows($s['rank'], 'med'), 'screen'));   // a tie: more players first
        $this->assertSame(['chat', 'trip', 'today'], array_column(AdminScreens::sortRows($s['rank'], 'players', 'asc'), 'screen'));
        $c = AdminScreens::compare($s['rank'], [['screen' => 'today', 'players' => 60]]);
        $this->assertEqualsWithDelta(0.5, $c[0]['change'], 1e-9);
        $this->assertNull($c[1]['change']);
    }

    public function testShownPairs(): void
    {
        $p = AdminScreens::shownPairs([
            'next_step_shown' => ['players' => 32, 'n' => 112], 'next_step_tapped' => ['players' => 11, 'n' => 15],
            'next_step_closed' => ['players' => 3, 'n' => 3], 'likes_card_shown' => ['players' => 13, 'n' => 26],
            'tab_pressed' => ['players' => 120, 'n' => 616],
        ]);
        $this->assertSame('next_step_shown', $p[0]['shown']);
        $this->assertSame('next_step_tapped', $p[0]['acted']);
        $this->assertSame(11, $p[0]['actedBy']);
        $this->assertNull($p[1]['acted']);
        $this->assertCount(2, $p);
    }

    public function testQueriesKeepIdsAndFiltersSafe(): void
    {
        $v = AdminScreens::visitsSql('2026-12-17 17:00:00', '2026-12-25 17:00:00', ["x'); DROP--", 'a-b'], ["abc' OR 1=1" => 1797649765]);
        $this->assertStringNotContainsString("'); DROP", $v);
        $this->assertStringNotContainsString("' OR 1=1", $v);
        $this->assertStringContainsString("s <> 'index'", $v);
        $this->assertStringContainsString('WHERE p0 <> s', $v);   // the same screen twice in a row counts once
        $this->assertSame('', AdminScreens::filterSql('all', 'all'));
        $this->assertSame("WHERE who = 'guest' AND plat = 'ios'", AdminScreens::filterSql('guest', 'ios'));
        $this->assertSame('', AdminScreens::filterSql("x' OR 1", 'nope'));
        $this->assertStringContainsString("s = 'daily/[date]'", AdminScreens::screenSql($v, "daily/[date]'", 'all', 'all'));
    }

    public function testShapeTimeColumnsAndFlow(): void
    {
        $s = AdminScreens::shape([
            ['active', '', '', '', 10, 100, 4.0, 40, 0, 1000, 10.0, 30.0, 25, 6.0],
            ['rank', 'today', '', '', 9, 60, 3.0, 30, 0, 300, 5.0, 12.0, 20, 5.0],
            ['rank', 'trip', '', '', 8, 40, 17.0, 10, 0, 700, 17.5, 40.0, 5, 21.0],
        ]);
        $this->assertEqualsWithDelta(0.3, $s['rank'][0]['timeShare'], 1e-9);
        $this->assertEqualsWithDelta(20 / 60, $s['rank'][0]['bounce'], 1e-9);
        $this->assertSame(6.0, $s['active']['med1']);
        $this->assertSame(['trip', 'today'], array_column(AdminScreens::sortRows($s['rank'], 'timeShare'), 'screen'));
        $f = AdminScreens::shapeFlow([
            ['from', 'trip', 'today', 6], ['from', 'trip', '', 3], ['from', 'trip', 'chats', 1], ['from', 'trip', 'ranks', 1],
            ['to', 'trip', '', 4], ['day', 'trip', '2026-12-26', 5], ['day', 'trip', '2026-12-25', 2],
        ]);
        $this->assertSame(['today', '', 'chats'], array_column($f['trip']['from'], 0));
        $this->assertEqualsWithDelta(6 / 11, $f['trip']['from'][0][1], 1e-9);
        $this->assertSame(['2026-12-25' => 2, '2026-12-26' => 5], $f['trip']['days']);
    }

    public function testEveryQueryHasAnExplicitLimit(): void
    {
        // HogQL adds LIMIT 100 to a query without one: the page's union of 126 rows lost Today (2026-12-26).
        $v = AdminScreens::visitsSql('2026-12-19 17:00:00', '2026-12-26 17:00:00', [], []);
        foreach ([AdminScreens::pageSql($v, 'all', 'all'), AdminScreens::flowSql($v, 'all', 'all'), AdminScreens::screenSql($v, 'today', 'all', 'all')] as $sql) {
            $this->assertMatchesRegularExpression('/LIMIT \d{4,}\s*$/', trim($sql));
        }
    }
}
