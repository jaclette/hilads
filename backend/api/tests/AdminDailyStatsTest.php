<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminDailyStatsTest extends TestCase
{
    private static function db(array $over = []): array
    {
        return $over + ['id' => 'c1', 'theme' => 'taste', 'special_id' => null, 'proposed_by_user_id' => null, 'compare_type' => 'word',
            'text' => 'Find a soup.', 'proposer' => null, 'by_winner' => false, 'ask' => 'food', 'setting' => 'either', 'tagged_by' => 'claude',
            'photos' => 10, 'players' => 9, 'cities' => 5, 'countries' => 3, 'likes' => 40, 'comments' => 5, 'commented' => 4,
            'answered' => 8, 'removed' => 1, 'off_topic' => 2, 'firsts' => 3, 'push_sent' => 100];
    }

    public function testPeriod(): void
    {
        $p = AdminDailyStats::period('7', '', '', '2026-12-27');
        $this->assertSame(['2026-12-20', '2026-12-26', 7, '2026-12-13', '2026-12-19'], [$p['from'], $p['to'], $p['days'], $p['prevFrom'], $p['prevTo']]);
        $this->assertSame('28', AdminDailyStats::period('bad', '', '', '2026-12-27')['key']);
        $c = AdminDailyStats::period('custom', '2026-12-30', '2026-12-01', '2026-12-27');
        $this->assertSame(['2026-12-01', '2026-12-27'], [$c['from'], $c['to']]);
    }

    public function testRowsRatesAndTotals(): void
    {
        $ph = ['days' => ['2026-12-25' => ['active' => 100, 'opened' => 50, 'started' => 20, 'posted' => 10, 'pushOpened' => 6, 'pushPosted' => 3, 'shares' => 5]], 'times' => []];
        $rows = AdminDailyStats::rows([
            '2026-12-25' => self::db(),
            '2026-12-26' => self::db(['id' => 'c2', 'compare_type' => null, 'photos' => 30, 'likes' => 60, 'proposed_by_user_id' => 'u', 'proposer' => 'kim', 'by_winner' => true]),
        ], $ph);
        $this->assertEqualsWithDelta(0.1, $rows[0]['participation'], 1e-9);
        $this->assertEqualsWithDelta(0.5, $rows[0]['openRate'], 1e-9);
        $this->assertEqualsWithDelta(0.4, $rows[0]['startRate'], 1e-9);
        $this->assertEqualsWithDelta(0.5, $rows[0]['postRate'], 1e-9);
        $this->assertEqualsWithDelta(0.8, $rows[0]['answerRate'], 1e-9);
        $this->assertNull($rows[1]['answerRate']);                 // no question that day
        $this->assertNull($rows[1]['participation']);              // nothing from PostHog that day
        $this->assertSame(['winner', 'Winner @kim'], [$rows[1]['who'], $rows[1]['whoLabel']]);
        $this->assertSame('Fri', $rows[0]['weekday']);
        $t = AdminDailyStats::totals($rows);
        $this->assertEqualsWithDelta(20.0, $t['photosPerDay'], 1e-9);
        $this->assertEqualsWithDelta(2.5, $t['likesPer'], 1e-9);  // 100 likes / 40 photos
        $this->assertEqualsWithDelta(0.1, $t['participation'], 1e-9);   // only the day PostHog knows
        $this->assertEqualsWithDelta(0.8, $t['answerRate'], 1e-9);      // only days with a question
        $g = AdminDailyStats::groups($rows, 'who');
        $this->assertSame(1, $g['winner']['days']);
        $this->assertSame(2, AdminDailyStats::groups($rows, fn ($r) => $r['ask'])['food']['days']);
    }

    public function testSetByAndHoursAndAnswers(): void
    {
        $this->assertSame('special', AdminDailyStats::setBy(['special_id' => 'halloween'])[0]);
        $this->assertSame(['player', 'Player @ana'], AdminDailyStats::setBy(['proposed_by_user_id' => 'x', 'proposer' => 'ana', 'by_winner' => 'f']));
        $this->assertSame('hilads', AdminDailyStats::setBy([])[0]);
        $drop = AdminDailyStats::dropAt('2026-12-25');
        $h = AdminDailyStats::hours([['2026-12-25', $drop + 30, 'Europe/Paris'], ['2026-12-25', $drop + 3 * 3600 + 5, 'Bad/Zone'], ['2026-12-25', $drop + 40 * 3600, '']]);
        $this->assertSame([1, 1, 1], [$h['since'][0], $h['since'][3], $h['since'][23]]);
        $this->assertSame(3, array_sum($h['local']));
        $this->assertSame('08:30', AdminDailyStats::answer(['answer_minutes' => 510]));
        $this->assertSame('12.5', AdminDailyStats::answer(['answer_number' => '12.50']));
        $this->assertSame('pho', AdminDailyStats::answer(['answer_text' => 'pho']));
        $this->assertSame('find a soup', AdminDailyStats::key(' Find a SOUP! '));
    }

    public function testQueriesHaveLimits(): void
    {
        foreach ([AdminDailyStats::funnelSql('2026-12-20', '2026-12-26', '2026-12-20 02:00:00', '2026-12-27 02:00:00', [], 7200),
                  AdminDailyStats::postedSql('2026-12-20', '2026-12-26', '2026-12-20 02:00:00', '2026-12-27 02:00:00', [])] as $sql) {
            $this->assertMatchesRegularExpression('/LIMIT \d{4,}\s*$/', trim($sql));
            $this->assertStringNotContainsString("IN ('')", $sql);
        }
    }
}
