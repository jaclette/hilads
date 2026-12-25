<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../admin/_chart.php';

final class AdminChartTest extends TestCase
{
    private function days(string $from, string $to): array
    {
        $out = [];
        for ($d = $from; $d <= $to; $d = AdminSignups::shift($d, 1)) $out[] = $d;
        return $out;
    }

    private function data(string $html): array
    {
        preg_match('/data-chart="([^"]*)"/', $html, $m);
        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    }

    public function testAxisShowsFirstLastAndEveryMonday(): void
    {
        $days = $this->days('2026-11-26', '2026-12-25');
        $h = admin_chart('t', $days, ['A' => array_fill_keys($days, 1)]);
        preg_match_all('/<text[^>]*>([A-Z][a-z]{2} \d+)<\/text>/', $h, $m);
        self::assertSame(['Nov 26', 'Nov 30', 'Dec 7', 'Dec 14', 'Dec 21', 'Dec 25'], $m[1]);
    }

    public function testTheHoverDataCarriesDatesCountsAndMarks(): void
    {
        $days = ['2026-12-24', '2026-12-25'];
        $h = admin_chart('t', $days, ['Rate' => ['2026-12-24' => 0.4, '2026-12-25' => null]], [
            'unit' => '%', 'counts' => ['Rate' => ['2026-12-24' => [8, 20]]], 'grey' => ['2026-12-25' => true],
            'marks' => [['day' => '2026-12-25', 'kind' => 'app', 'label' => 'App update: revert of the direct camera'], ['day' => '2026-01-01', 'kind' => 'ad', 'label' => 'out of range']],
        ]);
        $d = $this->data($h);
        self::assertSame(['Thursday 24 December', 'Friday 25 December'], $d['full']);
        self::assertSame([[8, 20], null], $d['series'][0]['k']);
        self::assertSame([0.4, null], $d['series'][0]['v']);
        self::assertSame([false, true], $d['grey']);
        self::assertSame('App update: revert of the direct camera', $d['marks']['1'][0]['label']);
        self::assertCount(1, $d['marks']);
        self::assertStringContainsString('class="ac-mark" data-i="1"', $h);
        self::assertStringContainsString('class="ac-pt" data-i="0"', $h);
    }

    public function testWeeksAndHiddenSeries(): void
    {
        $h = admin_chart('t', ['2026-12-14', '2026-12-21'], ['Bars' => ['2026-12-14' => 3, '2026-12-21' => 5], 'Only in the box' => ['2026-12-14' => 99]], ['week' => true, 'bars' => ['Bars'], 'hidden' => ['Only in the box'], 'bare' => true]);
        $d = $this->data($h);
        self::assertSame('Week of Monday 14 December', $d['full'][0]);
        self::assertStringNotContainsString('Only in the box</span>', $h);     // not in the legend
        self::assertStringNotContainsString('class="card"', $h);
        self::assertSame(2, substr_count($h, 'class="ac-bar"'));
    }
}
