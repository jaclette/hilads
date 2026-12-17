<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/DailyClock.php';
require_once __DIR__ . '/../src/DailyProofRepository.php';
require_once __DIR__ . '/../src/Scoring.php';
require_once __DIR__ . '/../src/Ordinal.php';
require_once __DIR__ . '/../src/Contest.php';

/**
 * Launch Season: the pure standings. Since 2026-11-26 the campaign adds up the regular Hilads
 * points (play, podium, perfect week, friends) on the season's challenges, from the day a player
 * joined; the final week starts from zero plus the head-start; ties go to likes, then the first
 * to the score; only players with points are ranked.
 */
final class ContestTest extends TestCase
{
    private const SEASON = [
        'id' => 1, 'name' => 'Launch Season', 'status' => 'running', 'is_test' => true, 'paused' => false,
        'start_date' => '2026-12-01', 'final_week_start' => '2026-12-22', 'end_date' => '2026-12-28',
        'vote_cap_per_photo' => 20, 'referral_points' => 20, 'referral_min_photos' => 2, 'referral_cap' => 1,
        'headstart_top_n' => 10, 'prize_threshold_players' => 2, 'prize_threshold_photos' => 2,
    ];

    private static function p(string $id, string $joinDate = '2026-12-01', bool $dq = false): array
    {
        return ['user_id' => $id, 'username' => $id, 'joined_at' => $joinDate . ' 10:00:00+00', 'join_date' => $joinDate, 'disqualified' => $dq];
    }

    private static function e(string $user, string $date, string $kind, int $points, int $at = 1000): array
    {
        return ['user_id' => $user, 'date' => $date, 'kind' => $kind, 'points' => $points, 'at' => $at];
    }

    private static function photo(string $user, string $date, int $votes): array
    {
        return ['id' => $user . $date, 'user_id' => $user, 'date' => $date, 'votes' => $votes];
    }

    public function testRegularPointsAreAddedUpAndSplitAtTheFinalWeek(): void
    {
        $st = Contest::compute(self::SEASON, [self::p('a')], [
            self::e('a', '2026-12-02', 'daily_proof', 10), self::e('a', '2026-12-02', 'daily_top1', 30),
            self::e('a', '2026-12-06', 'perfect_week', 30), self::e('a', '2026-12-07', 'friend_joined', 10),
            self::e('a', '2026-12-07', 'crew_bonus', 50), self::e('a', '2026-12-22', 'daily_proof', 10),
            self::e('a', '2026-12-23', 'daily_top3', 10),
            self::e('a', '2026-12-23', 'daily_vote', 99),     // not a campaign kind (no vote points in v2)
        ], [], []);
        $r = $st['rows']['a'];
        self::assertSame(40, $r['seasonPoints'], 'the perfect week is not a campaign kind, nor the regular friend / crew points (2026-12-17)');
        self::assertSame(['play' => 10, 'podium' => 30, 'week' => 0, 'friends' => 0], $r['seasonBy']);
        self::assertSame(20, $r['finalPoints'], 'the final week starts from zero');
        self::assertSame(['play' => 10, 'podium' => 10, 'week' => 0, 'friends' => 0], $r['finalBy']);
    }

    public function testThePerfectWeekNeverCountsInTheCampaignNorInTheHeadStart(): void
    {
        // b plays 7 days (70) + a perfect week (30 in the game); a plays 7 days (70) + a podium (+10).
        $events = [];
        foreach (range(1, 7) as $d) {
            $date = sprintf('2026-12-%02d', $d);
            $events[] = self::e('a', $date, 'daily_proof', 10);
            $events[] = self::e('b', $date, 'daily_proof', 10, 500);
        }
        $events[] = self::e('b', '2026-12-07', 'perfect_week', 30, 600);
        $events[] = self::e('a', '2026-12-07', 'daily_top3', 10);
        // ... and a perfect week inside the final week doesn't count either.
        $events[] = self::e('b', '2026-12-28', 'perfect_week', 30, 700);
        $st = Contest::compute(self::SEASON, [self::p('a'), self::p('b')], $events, [], []);
        self::assertSame(70, $st['rows']['b']['seasonPoints']);
        self::assertSame(0, $st['rows']['b']['seasonBy']['week']);
        self::assertSame(0, $st['rows']['b']['finalPoints']);
        self::assertSame(['a', 'b'], $st['season'], 'a is ahead: without the perfect week b has 70, a has 80');
        self::assertSame(Contest::headstartPoints(1, 10), 10);
        self::assertNotContains('perfect_week', array_keys(Contest::KIND_GROUPS));
    }

    public function testPointsCountFromTheDayYouJoined(): void
    {
        $st = Contest::compute(self::SEASON, [self::p('a', '2026-12-05')], [
            self::e('a', '2026-12-04', 'daily_proof', 10), self::e('a', '2026-12-05', 'daily_proof', 10),
        ], [self::photo('a', '2026-12-04', 3), self::photo('a', '2026-12-05', 2)], []);
        self::assertSame(10, $st['rows']['a']['seasonPoints']);
        self::assertSame(1, $st['rows']['a']['photos']);
        self::assertSame(2, $st['rows']['a']['seasonLikes']);
    }

    public function testFinalScoreAddsTheHeadstart(): void
    {
        $st = Contest::compute(self::SEASON, [self::p('a'), self::p('b')], [
            self::e('a', '2026-12-02', 'daily_proof', 10), self::e('b', '2026-12-22', 'daily_proof', 10),
        ], [], ['a' => 10]);
        self::assertSame(10, $st['rows']['a']['finalPoints']);
        self::assertSame(10, $st['rows']['b']['finalPoints']);
    }

    public function testTiesGoToLikesThenTheFirstToTheScore(): void
    {
        $events = [self::e('a', '2026-12-22', 'daily_proof', 10, 300), self::e('b', '2026-12-22', 'daily_proof', 10, 200),
                   self::e('c', '2026-12-22', 'daily_proof', 10, 100)];
        $photos = [self::photo('a', '2026-12-22', 5), self::photo('b', '2026-12-22', 2), self::photo('c', '2026-12-22', 2)];
        $st = Contest::compute(self::SEASON, [self::p('a'), self::p('b'), self::p('c')], $events, $photos, []);
        self::assertSame(['a', 'c', 'b'], $st['final'], 'most likes first, then the earliest to reach the score');
    }

    public function testOnlyPlayersWithPointsAreRanked(): void
    {
        $st = Contest::compute(self::SEASON, [self::p('a'), self::p('zero')], [self::e('a', '2026-12-02', 'daily_proof', 10)], [], []);
        self::assertSame(['a'], $st['season']);
        self::assertNull($st['rows']['zero']['seasonRank'], 'never "#1" with 0 points');
    }

    public function testMovementComparesWithBeforeTodaysChallenge(): void
    {
        $events = [self::e('a', '2026-12-02', 'daily_proof', 10), self::e('b', '2026-12-02', 'daily_proof', 10, 2000),
                   self::e('b', '2026-12-03', 'daily_top1', 30)];
        $st = Contest::compute(self::SEASON, [self::p('a'), self::p('b')], $events, [], [], '2026-12-03');
        self::assertSame(1, $st['rows']['b']['seasonRank']);
        self::assertSame(2, $st['rows']['b']['prevSeasonRank']);
        self::assertSame(1, $st['rows']['a']['prevSeasonRank']);
    }

    public function testDisqualifiedAreOutOfRankingsAndTheGoal(): void
    {
        $st = Contest::compute(self::SEASON, [self::p('a'), self::p('dq', '2026-12-01', true)],
            [self::e('a', '2026-12-02', 'daily_proof', 10), self::e('dq', '2026-12-02', 'daily_proof', 10)],
            [self::photo('a', '2026-12-02', 0), self::photo('a', '2026-12-03', 0), self::photo('dq', '2026-12-02', 0), self::photo('dq', '2026-12-03', 0)], []);
        self::assertSame(['a'], $st['season']);
        self::assertSame(1, $st['counter']['players']);
        self::assertFalse($st['counter']['reached']);
    }

    public function testTheGoalNeedsEnoughPlayersWithEnoughPhotos(): void
    {
        $photos = [self::photo('a', '2026-12-02', 0), self::photo('a', '2026-12-03', 0), self::photo('b', '2026-12-02', 0), self::photo('b', '2026-12-03', 0)];
        $st = Contest::compute(self::SEASON, [self::p('a'), self::p('b')], [], $photos, []);
        self::assertSame(['players' => 2, 'threshold' => 2, 'goal' => 2, 'photos' => 2, 'seatNext' => 3, 'finalPhotos' => 0, 'lastJoinDate' => null,
                          'reached' => true, 'showFrom' => 0, 'countFrom' => 10, 'recent' => []], $st['counter']);
    }

    public function testNoGoalMeansEveryoneInTheRaceIsOnBoardAndThePrizeIsUnconditional(): void
    {
        $season = ['prize_threshold_players' => null] + self::SEASON;
        $st = Contest::compute($season, [self::p('a'), self::p('b'), self::p('dq', '2026-12-01', true)], [], [self::photo('a', '2026-12-02', 0)], []);
        self::assertNull($st['counter']['goal']);
        self::assertSame(0, $st['counter']['threshold']);
        self::assertSame(2, $st['counter']['players']);
        self::assertTrue($st['counter']['reached']);
    }

    public function testSeatsFollowTheJoinOrderWithoutTheDisqualified(): void
    {
        $p = static fn(string $id, string $at, bool $dq = false) => ['joined_at' => $at] + self::p($id, '2026-12-01', $dq);
        $st = Contest::compute(self::SEASON, [$p('late', '2026-12-03 10:00:00'), $p('dq', '2026-12-01 09:00:00', true), $p('first', '2026-12-01 10:00:00')], [], [], []);
        self::assertSame(1, Contest::seatOf($st['rows'], 'first'));
        self::assertSame(2, Contest::seatOf($st['rows'], 'late'));
        self::assertNull(Contest::seatOf($st['rows'], 'dq'));
        self::assertSame(3, $st['counter']['seatNext']);
    }

    public function testRecentPlayersAreTheLatestWithAPhotoNewestFirst(): void
    {
        $p = static fn(string $id, string $at, ?string $thumb) => ['joined_at' => $at, 'thumb' => $thumb, 'username' => $id] + self::p($id);
        $season = ['prize_threshold_players' => null] + self::SEASON;
        $st = Contest::compute($season, [$p('a', '2026-12-01 10:00:00', 'a.jpg'), $p('b', '2026-12-02 10:00:00', 'b.jpg'), $p('c', '2026-12-03 10:00:00', null)], [], [], []);
        self::assertSame(['b', 'a'], array_column($st['counter']['recent'], 'userId'));
    }

    public function testHeadstartPoints(): void
    {
        self::assertSame(10, Contest::headstartPoints(1, 10));
        self::assertSame(1, Contest::headstartPoints(10, 10));
        self::assertSame(0, Contest::headstartPoints(11, 10));
        self::assertSame(3, Contest::headstartPoints(1, 3));
        self::assertSame(0, Contest::headstartPoints(1, 0));
    }

    public function testHeadstartPointsPerRank(): void
    {
        // 2026-12-09: per rank 1 (the default, every season from before) is unchanged; the real season's 3 = 30 … 3.
        self::assertSame(10, Contest::headstartPoints(1, 10, 1));
        self::assertSame(30, Contest::headstartPoints(1, 10, 3));
        self::assertSame(27, Contest::headstartPoints(2, 10, 3));
        self::assertSame(3, Contest::headstartPoints(10, 10, 3));
        self::assertSame(0, Contest::headstartPoints(11, 10, 3));
        self::assertSame(10, Contest::headstartPoints(1, 10, 0), 'never below 1 per rank');
    }

    public function testTheHeadStartAddsToTheFinalScoreAtItsStoredValue(): void
    {
        $st = Contest::compute(self::SEASON + ['final_week_min_photos' => 0], [self::p('a'), self::p('b')],
            [self::e('a', '2026-12-22', 'daily_proof', 10), self::e('b', '2026-12-22', 'daily_proof', 10), self::e('b', '2026-12-23', 'daily_top1', 30)],
            [], ['a' => Contest::headstartPoints(1, 10, 3), 'b' => Contest::headstartPoints(2, 10, 3)]);
        self::assertSame(40, $st['rows']['a']['finalPoints']);
        self::assertSame(67, $st['rows']['b']['finalPoints']);
        self::assertSame(['b', 'a'], $st['final'], 'a 1st place outweighs the 3-point gap between #1 and #2');
    }

    public function testFinalWeekVotesCountAsBeforeWhenTheRuleIsOff(): void
    {
        // Off (the default): every like the qualified-account rule lets through counts, final week or not.
        self::assertTrue(Contest::finalVoteCounts(self::SEASON, '2026-12-23', time(), null));
        self::assertSame(['', []], Contest::finalVoterSql(self::SEASON, 'vu', 'dc'));
    }

    public function testFinalWeekVotesNeedAnOldAccountWithAPhotoBeforeIt(): void
    {
        $s = self::SEASON + ['final_week_strict_votes' => true];
        $drop = DailyClock::dropAt('2026-12-22')->getTimestamp();
        // Before the final week: unchanged.
        self::assertTrue(Contest::finalVoteCounts($s, '2026-12-21', $drop + 999, null));
        // In it: account created before the final week's drop AND an approved photo dated before it.
        self::assertTrue(Contest::finalVoteCounts($s, '2026-12-23', $drop - 1, '2026-12-05'));
        self::assertFalse(Contest::finalVoteCounts($s, '2026-12-23', $drop - 1, null), 'no photo');
        self::assertFalse(Contest::finalVoteCounts($s, '2026-12-23', $drop - 1, '2026-12-22'), 'first photo in the final week');
        self::assertFalse(Contest::finalVoteCounts($s, '2026-12-23', $drop, '2026-12-05'), 'account created at the drop');
        [$sql, $args] = Contest::finalVoterSql($s, 'vu', 'dc');
        self::assertStringContainsString('vu.created_at < ?', $sql);
        self::assertStringContainsString("vp.moderation_status = 'approved'", $sql);
        self::assertSame(['2026-12-22', $drop, '2026-12-22'], $args);
        // The totals query carries the clause and its parameters in the right place.
        [$q, $params] = Contest::totalsQuery($s, [self::p('a')], '2026-12-24');
        self::assertStringContainsString($sql, $q);
        self::assertSame(substr_count($q, '?'), count($params));
        [$q0, $p0] = Contest::totalsQuery(self::SEASON, [self::p('a')], '2026-12-24');
        self::assertSame(count($p0) + 3, count($params));
    }

    public function testTheWinnerIsAnnouncedOnlyAfterTheChecksAndTheAnnouncedTime(): void
    {
        $w = ['winner_user_id' => 'u1', 'winner_confirmed_at' => '2026-12-29 10:00:00+00'];
        // No announcement time (every season from before): as soon as Admin confirms.
        self::assertTrue(Contest::announced(self::SEASON + $w));
        self::assertFalse(Contest::announced(self::SEASON + ['winner_user_id' => 'u1', 'winner_confirmed_at' => null]));
        $at = strtotime('2026-12-30 02:00:00 UTC');
        $s = ['status' => 'ended', 'results_at' => '2026-12-30 02:00:00+00'] + self::SEASON;
        self::assertFalse(Contest::announced($s + $w, $at - 1), 'confirmed, but before the announced time');
        self::assertTrue(Contest::announced($s + $w, $at));
        self::assertFalse(Contest::announced(['status' => 'running'] + $s + $w, $at + 1), 'not ended: still checking');
        self::assertFalse(Contest::announced($s + ['winner_user_id' => 'u1', 'winner_confirmed_at' => null], $at + 1), 'not confirmed: still checking');
    }

    public function testPhase(): void
    {
        $s = self::SEASON;
        self::assertSame('upcoming', Contest::phase($s, '2026-11-30'));
        self::assertSame('season', Contest::phase($s, '2026-12-01'));
        self::assertSame('season', Contest::phase($s, '2026-12-21'));
        self::assertSame('final', Contest::phase($s, '2026-12-22'));
        self::assertSame('final', Contest::phase($s, '2026-12-28'));
        self::assertSame('over', Contest::phase($s, '2026-12-29'));
        self::assertSame('draft', Contest::phase(['status' => 'draft'] + $s, '2026-12-05'));
        self::assertSame('ended', Contest::phase(['status' => 'ended'] + $s, '2026-12-05'));
        self::assertSame('final', Contest::racePart('over'));
        self::assertSame('season', Contest::racePart('upcoming'));
    }

    public function testFallbackPrizeAndTabDefaults(): void
    {
        self::assertSame(Contest::DEFAULT_FALLBACK['fr'], Contest::fallbackPrize(self::SEASON, 'fr'));
        self::assertSame('a souvenir pack', Contest::fallbackPrize(self::SEASON + ['fallback_prize_i18n' => ['en' => 'a souvenir pack']], 'fr'));
        self::assertSame(['label' => 'Voyage', 'icon' => 'airplane', 'prizeCta' => 'Voir le lot', 'destination' => 'Vietnam',
                           'banner' => ['fullVisits' => 3, 'momentHours' => 24]], Contest::tab(self::SEASON, 'fr'));
        self::assertSame(['label' => 'Win', 'icon' => 'trophy', 'prizeCta' => 'Zum Preis', 'destination' => 'Vietnam',
                           'banner' => ['fullVisits' => 3, 'momentHours' => 24]], Contest::tab(self::SEASON + ['tab' => ['icon' => 'trophy', 'label' => ['en' => 'Win']]], 'de'));
        self::assertSame('airplane', Contest::tab(self::SEASON + ['tab' => ['icon' => 'not-an-icon']], 'en')['icon']);
        self::assertCount(19, Contest::DEFAULT_TAB['label']);
        self::assertCount(19, Contest::DEFAULT_FALLBACK);
    }

    public function testRulesTemplateIsFilledFromTheSeason(): void
    {
        $md = Contest::fillRules(Contest::placeholderRules(), self::withFinalMin(10) + ['souvenir' => ['enabled' => true, 'to' => 8],
                                                                               'fallback_prize_i18n' => ['en' => 'a Vietnam souvenir pack']]);
        self::assertStringNotContainsString('{{', $md, 'every placeholder is filled');
        self::assertStringContainsString('+10 points for each daily challenge you play', $md);
        self::assertStringContainsString('+30, +20 or +10 points', $md);
        self::assertStringContainsString('they receive a Vietnam souvenir pack instead of the trip', $md);
        self::assertStringContainsString('ranks 2 to 8 of the final-week ranking', $md);
        self::assertStringNotContainsString('capped at', $md, 'likes no longer score');
        self::assertStringNotContainsString('#', (string) preg_replace('/^#+ /m', '', $md), 'no "#" rank notation (markdown headings aside)');
        self::assertStringContainsString('10 points for first place, down to 1 point for 10th place', $md);
        self::assertStringContainsString("If the players' goal is reached (section 6)", $md);
        self::assertStringContainsString('at least 1 approved photo during the Contest', $md);
        self::assertStringContainsString('at least 10 approved photos posted during the Contest before 22 December 2026', $md);
        self::assertStringContainsString('you must join on 12 December 2026 at the latest', $md);
        self::assertStringContainsString('Duplicate or fake accounts are disqualified and do not count', $md);
        foreach (['seat', 'boarding', 'flight is', 'takes off'] as $w) self::assertStringNotContainsStringIgnoringCase($w, $md, "no flight metaphor: {$w}");
        self::assertStringContainsString('[TBD:', $md, 'open points stay visible until the text is final');
        self::assertStringNotContainsString('DRAFT', Contest::placeholderRules());
    }

    // ── The final week's photo requirement (2026-12-07) ─────────────────────

    private static function withFinalMin(int $min): array
    {
        return ['final_week_min_photos' => $min, 'prize_threshold_photos' => 1] + self::SEASON;
    }

    /** $n photos for $user on consecutive days from $from. */
    private static function photos(string $user, string $from, int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::photo($user, gmdate('Y-m-d', strtotime("{$from} 12:00 UTC +{$i} days")), 0);
        }
        return $out;
    }

    public function testOnePhotoCountsTowardThePlayersGoal(): void
    {
        $st = Contest::compute(['prize_threshold_players' => 2] + self::withFinalMin(10),
            [self::p('a'), self::p('b'), self::p('c'), self::p('d', '2026-12-01', true)],
            [], [self::photo('a', '2026-12-02', 0), self::photo('b', '2026-12-22', 0), self::photo('d', '2026-12-02', 0)], []);
        self::assertSame(2, $st['counter']['players'], 'a and b count (1 photo each, before or in the final week); c has none, d is disqualified');
        self::assertTrue($st['counter']['reached']);
        self::assertSame(10, $st['counter']['finalPhotos']);
    }

    public function testOnlyPhotosBeforeTheFinalWeekQualify(): void
    {
        $photos = [...self::photos('a', '2026-12-01', 10), ...self::photos('b', '2026-12-13', 9), ...self::photos('b', '2026-12-22', 3)];
        $st = Contest::compute(self::withFinalMin(10), [self::p('a'), self::p('b')], [], $photos, []);
        self::assertSame(10, $st['rows']['a']['seasonPhotos']);
        self::assertTrue($st['rows']['a']['finalEligible']);
        self::assertSame(9, $st['rows']['b']['seasonPhotos'], 'final-week photos never qualify');
        self::assertSame(12, $st['rows']['b']['photos']);
        self::assertFalse($st['rows']['b']['finalEligible']);
    }

    public function testTheFinalWeekRanksOnlyQualifiedPlayersAndTheWinnerIsQualified(): void
    {
        $photos = [...self::photos('a', '2026-12-01', 10), ...self::photos('b', '2026-12-12', 5)];
        $events = [self::e('a', '2026-12-22', 'daily_proof', 10), self::e('b', '2026-12-22', 'daily_proof', 10),
                   self::e('b', '2026-12-23', 'daily_top1', 30)];
        $st = Contest::compute(self::withFinalMin(10), [self::p('a'), self::p('b')], $events, $photos, []);
        self::assertSame(['a'], $st['final'], 'b has more final points but did not qualify');
        self::assertNull($st['rows']['b']['finalRank']);
        self::assertSame(40, $st['rows']['b']['finalPoints'], 'their points are kept, just not ranked');
        self::assertSame(['a'], array_slice($st['final'], 0, 1));
    }

    public function testNoRequirementKeepsTheOldBehaviour(): void
    {
        $events = [self::e('a', '2026-12-22', 'daily_proof', 10), self::e('b', '2026-12-22', 'daily_proof', 10, 900)];
        foreach ([0, null] as $min) {
            $st = Contest::compute(['final_week_min_photos' => $min] + self::SEASON, [self::p('a'), self::p('b')], $events, [], []);
            self::assertCount(2, $st['final']);
            self::assertTrue($st['rows']['a']['finalEligible']);
        }
    }

    public function testTheHeadStartSkipsPlayersWhoDidNotQualify(): void
    {
        $rows = ['x' => ['finalEligible' => false], 'y' => ['finalEligible' => true], 'z' => ['finalEligible' => true]];
        self::assertSame(['y', 'z'], Contest::headstartOrder(['x', 'y', 'z'], $rows));
        self::assertSame(2, Contest::headstartPoints(1, 2), 'y, 2nd of the season, gets the #1 head start');
    }

    public function testTheLastDayToJoin(): void
    {
        self::assertSame('2026-12-12', Contest::lastJoinDate(self::withFinalMin(10)), 'final week 22 Dec, 10 photos: join by 12 Dec (12…21 = 10 days)');
        self::assertSame(10, Contest::daysBetween('2026-12-12', '2026-12-22'));
        self::assertNull(Contest::lastJoinDate(self::withFinalMin(0)));
        self::assertNull(Contest::lastJoinDate(self::SEASON));
    }

    public function testAPlayersFinalStatus(): void
    {
        $s = self::withFinalMin(10);
        $f = static fn(int $photos, string $today, bool $posted = false) => Contest::finalStatus($s, $photos, $today, $posted);
        self::assertSame(['state' => 'open', 'min' => 10, 'photos' => 3, 'toGo' => 7, 'daysLeft' => 9], $f(3, '2026-12-13'));
        self::assertSame('tight', $f(3, '2026-12-15')['state'], '7 to go, 7 days left (15…21)');
        self::assertSame('tight', $f(3, '2026-12-14', true)['state'], 'today already played: 7 to go, 7 days left (15…21)');
        self::assertSame(['state' => 'impossible', 'toGo' => 7, 'daysLeft' => 6], array_intersect_key($f(3, '2026-12-16'), ['state' => 1, 'toGo' => 1, 'daysLeft' => 1]));
        self::assertSame('impossible', $f(3, '2026-12-15', true)['state'], 'today played: 6 days left for 7');
        self::assertSame('ok', $f(10, '2026-12-16')['state']);
        self::assertSame('ok', $f(12, '2026-12-23')['state']);
        self::assertSame('out', $f(9, '2026-12-22')['state']);
        self::assertSame('none', Contest::finalStatus(self::SEASON, 0, '2026-12-22', false)['state']);
        // Before the start: every day of the first part is still ahead.
        self::assertSame(21, Contest::finalStatus($s, 0, '2026-11-20', false)['daysLeft']);
    }

    // ── Friend points and ties (2026-12-07) ─────────────────────────────────

    public function testRegularFriendPointsNeverCountForTheContest(): void
    {
        // 2026-12-17 (owner): the contest's invite bonus has its own records (ContestInvites); the regular friend_joined and
        // crew_bonus points stay in the game but never count here, before the final week or in it.
        $st = Contest::compute(self::SEASON, [self::p('a')], [
            self::e('a', '2026-12-10', 'friend_joined', 10, 100), self::e('a', '2026-12-11', 'crew_bonus', 50, 200),
            self::e('a', '2026-12-22', 'daily_proof', 10, 300),
            self::e('a', '2026-12-23', 'friend_joined', 10, 900), self::e('a', '2026-12-23', 'crew_bonus', 50, 950),
        ], [], []);
        $r = $st['rows']['a'];
        self::assertSame(0, $r['seasonPoints']);
        self::assertSame(0, $r['seasonBy']['friends']);
        self::assertSame(10, $r['finalPoints']);
        self::assertSame(0, $r['finalBy']['friends']);
        self::assertSame(300, $r['finalReached']);
        self::assertSame(0, $r['seasonReached'], 'nor in the tie-break time');
        [$q] = Contest::totalsQuery(self::SEASON, [self::p('a')], '2026-12-24');
        self::assertStringNotContainsString('friend_joined', $q, 'the totals query no longer reads them');
    }

    public function testTiesGoToTheEarliestToJoinThenTheEarliestAccount(): void
    {
        $p = static fn(string $id, string $at, int $created) => ['user_id' => $id, 'username' => $id, 'joined_at' => $at, 'join_date' => '2026-12-01',
                                                                  'disqualified' => false, 'account_created' => $created];
        $ev = static fn(string $u) => self::e($u, '2026-12-02', 'daily_proof', 10, 500);   // same points, same moment, no votes
        $st = Contest::compute(self::SEASON, [$p('z', '2026-12-01 09:00:00+00', 100), $p('a', '2026-12-01 10:00:00+00', 50)], [$ev('z'), $ev('a')], [], []);
        self::assertSame(['z', 'a'], $st['season'], 'z joined the contest first (the id would have put a first)');
        $st = Contest::compute(self::SEASON, [$p('z', '2026-12-01 10:00:00+00', 100), $p('a', '2026-12-01 10:00:00+00', 50)], [$ev('z'), $ev('a')], [], []);
        self::assertSame(['a', 'z'], $st['season'], 'same join time: the earliest account');
        $st = Contest::compute(self::SEASON, [$p('a', '2026-12-01 10:00:00+00', 50), $p('z', '2026-12-01 09:00:00+00', 100)],
            [$ev('z'), $ev('a'), self::e('a', '2026-12-03', 'daily_top3', 0, 600)], [self::photo('a', '2026-12-02', 4)], []);
        self::assertSame(['a', 'z'], $st['season'], 'votes come before the join time');
    }

    public function testExcludedCountriesAreParsedFromEveryShape(): void
    {
        self::assertSame(['BR', 'IT'], Contest::parseCountries('{BR,IT}'));
        self::assertSame(['BR', 'IT'], Contest::parseCountries(' br, it;BR '));
        self::assertSame(['BR'], Contest::parseCountries(['br', 'BRA', '', 'x1', 'BR']));
        self::assertSame([], Contest::parseCountries(null));
        self::assertSame([], Contest::parseCountries('{}'));
        self::assertSame('{BR,IT}', Contest::pgArray(['br', 'it']));
        self::assertSame('{}', Contest::pgArray([]));
    }

    public function testNoExcludedCountryMeansNoFilter(): void
    {
        // The default (every season from before): nothing added to the queries, nobody gated.
        self::assertSame('', Contest::countryOkSql(self::SEASON, 'cp.country'));
        self::assertSame('', Contest::countryOkSql(self::SEASON + ['excluded_countries' => []], 'cp.country'));
        self::assertNull(Contest::gateFor(self::SEASON + ['excluded_countries' => []], 'BR'));
    }

    public function testExcludedCountriesFilterAndGate(): void
    {
        $s = self::SEASON + ['excluded_countries' => ['BR', 'IT']];
        self::assertSame(" AND coalesce(cp.country, '') NOT IN ('BR', 'IT')", Contest::countryOkSql($s, 'cp.country'));
        self::assertSame(['country' => 'BR'], Contest::gateFor($s, 'BR'));
        self::assertNull(Contest::gateFor($s, 'FR'));
        self::assertNull(Contest::gateFor($s, null), 'no guess, no gate');
        // A friend from an excluded country (2026-12-17): checked where the invite bonus is counted (ContestInvitesTest),
        // no longer in the totals query.
        self::assertSame(" AND coalesce(x, '') NOT IN ('BR', 'IT')", Contest::countryOkSql($s, 'x'));
    }

    /** A banner input: a signed-in player in the season, nothing else (bannerState's keys). */
    private static function bin(array $over = []): array
    {
        return $over + ['phase' => 'season', 'guest' => false, 'gated' => false, 'joined' => false, 'notified' => false,
            'disqualified' => false, 'excludedLater' => false, 'out' => false, 'canStillWin' => true, 'goal' => 500, 'players' => 312,
            'reached' => false, 'signedUp' => null, 'final' => null, 'finalEligible' => false, 'rank' => null, 'points' => 0, 'gap' => null,
            'lead' => null, 'postedToday' => false, 'joinBy' => '2026-12-21', 'winner' => null, 'myFinalRank' => null, 'resultsAt' => null,
            'seasonDay' => 18, 'seasonDays' => 22, 'finalDay' => 4, 'finalDays' => 7];
    }

    /** [state, title, sub, action] of a banner. */
    private static function bsum(array $b): array
    {
        return [$b['state'], $b['title'], $b['sub'], $b['action']];
    }

    public function testBannerBeforeTheStart(): void
    {
        $up = ['phase' => 'upcoming'];
        self::assertSame(['teaser', 'prize', 'startsIn', 'notify'], self::bsum(Contest::bannerState(self::bin($up))));
        self::assertSame(['teaserIn', 'youreIn', 'startsIn', 'invite'], self::bsum(Contest::bannerState(self::bin($up + ['notified' => true]))));
        self::assertSame('start', Contest::bannerState(self::bin($up))['countdown']);
        // The "I'm in" count only above 50; never a bar toward the goal before the start.
        self::assertNull(Contest::bannerState(self::bin($up + ['signedUp' => 50]))['progress']);
        self::assertSame(['kind' => 'count', 'count' => 51], Contest::bannerState(self::bin($up + ['signedUp' => 51]))['progress']);
        self::assertNull(Contest::bannerState(self::bin($up + ['signedUp' => 51, 'notified' => true]))['progress'], 'not "Join them" once in');
        // A guest before the start can tap "I'm in" too.
        self::assertSame('notify', Contest::bannerState(self::bin($up + ['guest' => true]))['action']);
    }

    public function testBannerSeasonNotJoined(): void
    {
        $b = Contest::bannerState(self::bin());
        self::assertSame(['join', 'prize', 'joinBy', 'join'], self::bsum($b));
        self::assertSame(['kind' => 'bar', 'value' => 312, 'max' => 500], $b['progress']);
        self::assertSame(['guest', 'prize', 'createAccount', 'signup'], self::bsum(Contest::bannerState(self::bin(['guest' => true]))));
        // After the join-by date: help unlock the trip, then once unlocked, play and vote.
        self::assertSame(['helpUnlock', 'helpUnlock', 'players', 'join'], self::bsum(Contest::bannerState(self::bin(['canStillWin' => false]))));
        self::assertSame(['lateOpen', 'prize', 'stillPlay', 'ranking'], self::bsum(Contest::bannerState(self::bin(['canStillWin' => false, 'reached' => true]))));
    }

    public function testBannerSeasonJoined(): void
    {
        $j = ['joined' => true, 'final' => ['state' => 'open', 'photos' => 4, 'min' => 10]];
        $b = Contest::bannerState(self::bin($j));
        self::assertSame(['qualifying', 'photosFor', 'players', 'post'], self::bsum($b));
        self::assertSame(['kind' => 'bar', 'value' => 4, 'max' => 10], $b['progress']);
        // Posted today → See ranking. Prize unlocked → the rank replaces the counter.
        self::assertSame('ranking', Contest::bannerState(self::bin($j + ['postedToday' => true]))['action']);
        self::assertSame('rank', Contest::bannerState(self::bin($j + ['reached' => true, 'rank' => 37]))['sub']);
        self::assertSame('unranked', Contest::bannerState(self::bin($j + ['reached' => true]))['sub']);
        // Qualified; too late to qualify.
        $q = Contest::bannerState(self::bin(['joined' => true, 'final' => ['state' => 'ok', 'photos' => 10, 'min' => 10], 'rank' => 12]));
        self::assertSame(['qualified', 'qualified', 'rankFinalIn', 'post'], self::bsum($q));
        self::assertSame(['kind' => 'days', 'day' => 18, 'total' => 22], $q['progress']);
        self::assertSame('final', $q['countdown']);
        self::assertSame(['closedQual', 'qualClosed', 'stillPlay', 'post'],
            self::bsum(Contest::bannerState(self::bin(['joined' => true, 'final' => ['state' => 'impossible', 'photos' => 1, 'min' => 10]]))));
        // Disqualified: a plain banner, no mention.
        self::assertSame(['plain', 'prize', null, 'ranking'], self::bsum(Contest::bannerState(self::bin($j + ['disqualified' => true]))));
    }

    public function testBannerFinalWeek(): void
    {
        $f = ['phase' => 'final', 'joined' => true, 'finalEligible' => true, 'points' => 40];
        $b = Contest::bannerState(self::bin($f + ['rank' => 4, 'gap' => 12]));
        self::assertSame(['finalRank', 'finalRank', 'behind', 'post'], self::bsum($b));
        self::assertSame(['rank' => 4, 'gap' => 12, 'count' => 12, 'above' => 3], $b['params']);
        self::assertSame(['kind' => 'days', 'day' => 4, 'total' => 7], $b['progress']);
        self::assertSame('level', Contest::bannerState(self::bin($f + ['rank' => 4, 'gap' => 0]))['sub']);
        self::assertSame(['finalLead', 'finalRank', 'leading', 'ranking'], self::bsum(Contest::bannerState(self::bin($f + ['rank' => 1, 'lead' => 8, 'postedToday' => true]))));
        self::assertSame(['finalUnranked', 'finalUnranked', 'left', 'post'], self::bsum(Contest::bannerState(self::bin($f + ['points' => 0]))));
        self::assertSame(['finalWatch', 'finalOn', 'finalVote', 'vote'], self::bsum(Contest::bannerState(self::bin(['phase' => 'final', 'joined' => true]))));
        self::assertSame('vote', Contest::bannerState(self::bin(['phase' => 'final', 'guest' => true]))['action']);
    }

    public function testBannerAfterTheClose(): void
    {
        $o = ['phase' => 'over'];
        self::assertSame(['provisionalSoon', 'provisional', 'announceSoon', 'ranking'], self::bsum(Contest::bannerState(self::bin($o))));
        $b = Contest::bannerState(self::bin($o + ['resultsAt' => gmdate('Y-m-d H:i:s', time() + 3600) . '+00']));
        self::assertSame(['provisional', 'provisional', 'announceIn', 'ranking'], self::bsum($b));
        self::assertSame('results', $b['countdown']);
        self::assertSame('provisionalSoon', Contest::bannerState(self::bin($o + ['resultsAt' => '2020-01-01 00:00:00+00']))['state'], 'past the time: soon');
        $w = Contest::bannerState(self::bin(['phase' => 'ended', 'winner' => '@lina', 'myFinalRank' => 12]));
        self::assertSame(['winner', 'winner', 'finished', 'result'], self::bsum($w));
        self::assertNull(Contest::bannerState(self::bin(['phase' => 'ended', 'winner' => '@lina']))['sub'], 'no rank, no "You finished"');
    }

    public function testBannerCountryCases(): void
    {
        $g = Contest::bannerState(self::bin(['gated' => true]));
        self::assertSame(['gate', 'gateTitle', 'gateSub', 'elsewhere'], self::bsum($g));
        self::assertSame('neutral', $g['tone']);
        self::assertNull($g['progress']);
        $x = Contest::bannerState(self::bin(['joined' => true, 'excludedLater' => true, 'phase' => 'final']));
        self::assertSame(['excludedLater', 'excludedLater', 'excludedLaterSub', null], self::bsum($x));
    }
}

