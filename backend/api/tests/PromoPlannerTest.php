<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/ContestTeaser.php';
require_once __DIR__ . '/../src/PromoSeed.php';
require_once __DIR__ . '/../src/PromoPlanner.php';

/** The promo planner's guard rail, variables and link (2026-12-10). Pure. */
final class PromoPlannerTest extends TestCase
{
    private const OPTS = [['key' => 'a', 'label' => 'Vietnam'], ['key' => 'b', 'label' => 'Japan'], ['key' => 'c', 'label' => 'Mexico']];

    public function testVietnamAloneIsFlaggedNotTheListOfThree(): void
    {
        $this->assertSame([], PromoPlanner::vietnamAlone("I'm not saying where yet. Vietnam, Japan or Mexico. What's your guess?"));
        $this->assertSame([], PromoPlanner::vietnamAlone('Vietnam for the food, Japan for the trains, Mexico for the colours.'));
        $this->assertSame(['Pack for Vietnam!'], PromoPlanner::vietnamAlone('Big news. Pack for Vietnam! See you.'));
        $this->assertSame(['Việt Nam is calling'], PromoPlanner::vietnamAlone("Việt Nam is calling\nGuess now"));
    }

    public function testNoSeedPostNamesVietnamAlone(): void
    {
        foreach (PromoSeed::POSTS as $p) $this->assertSame([], PromoPlanner::vietnamAlone($p[5] . "\n" . ($p[6] ?? '')), $p[0]);
    }

    public function testAVariableNamingVietnamIsCaught(): void
    {
        $p = ['short_id' => 't7', 'channel' => 'threads', 'planned_at' => '2026-12-16 12:00:00+00', 'status' => 'ready', 'angle' => 'results',
              'body' => '{{guesses}} of you have guessed so far, and {{leader}} is winning.', 'reply' => null];
        $vars = ['guesses' => '60', 'leader' => 'Vietnam', 'start_date' => 'February 1', 'goal' => '500', 'revealAt' => '2027-01-01 14:00:00+00'];
        $w = PromoPlanner::warnings($p, $vars, [], strtotime('2026-12-10 00:00:00 UTC'));
        $this->assertCount(1, $w);
        $this->assertStringContainsString('and Vietnam is winning', $w[0]);
        $this->assertSame([], PromoPlanner::warnings($p, ['leader' => 'Japan'] + $vars, [], strtotime('2026-12-10 00:00:00 UTC')));
        // After the reveal, naming it is the point.
        $this->assertSame([], PromoPlanner::warnings(['planned_at' => '2027-01-02 12:00:00+00'] + $p, $vars, [], strtotime('2026-12-10 00:00:00 UTC')));
    }

    public function testLeaderNeverOnATieNorWithoutGuesses(): void
    {
        $this->assertSame('Vietnam', PromoPlanner::leader(['a' => 3, 'b' => 1, 'c' => 1], self::OPTS));
        $this->assertNull(PromoPlanner::leader(['a' => 0, 'b' => 0, 'c' => 0], self::OPTS));
        $this->assertSame('Japan', PromoPlanner::leader(['a' => 5, 'b' => 12, 'c' => 4], self::OPTS));
        $this->assertNull(PromoPlanner::leader(['a' => 10, 'b' => 10, 'c' => 4], self::OPTS));
    }

    public function testDaysLeftCountsSaigonDays(): void
    {
        // The reveal: January 1 14:00 UTC = 21:00 in Saigon.
        $this->assertSame(22, PromoPlanner::daysLeft('2027-01-01 14:00:00+00', '2026-12-10'));
        $this->assertSame(9, PromoPlanner::daysLeft('2027-01-01 14:00:00+00', '2026-12-23'));
        $this->assertSame(0, PromoPlanner::daysLeft('2027-01-01 14:00:00+00', '2027-01-02'));
        $this->assertNull(PromoPlanner::daysLeft(null, '2026-12-10'));
    }

    public function testFillAndLink(): void
    {
        $p = ['short_id' => 't12', 'channel' => 'threads', 'planned_at' => '2026-12-23 12:00:00+00'];
        $vars = ['guesses' => '57', 'leader' => 'Japan', 'start_date' => 'February 1', 'goal' => '500', 'revealAt' => '2027-01-01 14:00:00+00'];
        $out = PromoPlanner::fill('{{leader}} ahead, {{days_left}} days. {{link}} · {{goal}} · {{nope}}', $p, $vars, '2026-12-10');
        $this->assertSame('Japan ahead, 9 days. https://hilads.live/join?utm_source=threads&utm_campaign=dec_mystery&utm_content=t12 · 500 · {{nope}}', $out['text']);
        $this->assertSame(['nope'], $out['missing']);
        $this->assertSame(['leader'], PromoPlanner::fill('{{leader}}', $p, ['leader' => null] + $vars, '2026-12-10')['missing']);
    }

    public function testSeedIdsAreUniqueAndTimesParse(): void
    {
        $ids = array_column(PromoSeed::POSTS, 0);
        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertSame('2026-12-10 12:00:00+00:00', PromoPlanner::fromLocal('2026-12-10T19:00'));
    }
}
