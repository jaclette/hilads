<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/DailyClock.php';
require_once __DIR__ . '/../src/DailyProofRepository.php';
require_once __DIR__ . '/../src/Scoring.php';
require_once __DIR__ . '/../src/Ordinal.php';
require_once __DIR__ . '/../src/Contest.php';

/**
 * The early guess bonus in the standings (2026-12-14, owner): in the season points from day one, never in the final
 * week's points nor the "first to reach" time, and a player with the bonus is ranked only after a first approved photo.
 */
final class ContestBonusRankTest extends TestCase
{
    private const SEASON = [
        'id' => 1, 'name' => 'Launch Season', 'status' => 'running', 'is_test' => true, 'paused' => false,
        'start_date' => '2026-12-01', 'final_week_start' => '2026-12-22', 'end_date' => '2026-12-28',
        'vote_cap_per_photo' => 20, 'referral_points' => 20, 'referral_min_photos' => 2, 'referral_cap' => 1,
        'headstart_top_n' => 10, 'prize_threshold_players' => 2, 'prize_threshold_photos' => 2,
    ];

    private static function p(string $id): array
    {
        return ['user_id' => $id, 'username' => $id, 'joined_at' => '2026-12-01 10:00:00+00', 'join_date' => '2026-12-01', 'disqualified' => false];
    }

    /** Totals as load() builds them, with a bonus. */
    private static function totals(string $id, array $events, array $photos, int $bonus): array
    {
        $t = Contest::aggregate(self::SEASON, [self::p($id)], $events, $photos)[$id];
        $t['bonus'] = $bonus;
        return $t;
    }

    public function testTheBonusAddsToTheSeasonPointsOnly(): void
    {
        $ev = [['user_id' => 'a', 'date' => '2026-12-02', 'kind' => 'daily_proof', 'points' => 10, 'at' => 1000],
               ['user_id' => 'a', 'date' => '2026-12-23', 'kind' => 'daily_proof', 'points' => 10, 'at' => 2000]];
        $ph = [['id' => 'p1', 'user_id' => 'a', 'date' => '2026-12-02', 'votes' => 0]];
        $st = Contest::rank(self::SEASON, [self::p('a')], ['a' => self::totals('a', $ev, $ph, 10)], []);
        $r = $st['rows']['a'];
        self::assertSame(20, $r['seasonPoints']);
        self::assertSame(20, $r['prevSeasonPoints']);
        self::assertSame(10, $r['finalPoints'], 'never in the final week');
        self::assertSame(1000, $r['seasonReached'], 'never the time a score was reached');
        self::assertSame(10, Contest::rowPayload($r, 'season')['bonus']);
        self::assertSame(0, Contest::rowPayload($r, 'final')['bonus']);
    }

    public function testABonusOnlyPlayerIsNotRankedUntilAPhoto(): void
    {
        $ev = [['user_id' => 'b', 'date' => '2026-12-02', 'kind' => 'daily_proof', 'points' => 10, 'at' => 1000]];
        $ph = [['id' => 'p1', 'user_id' => 'b', 'date' => '2026-12-02', 'votes' => 0]];
        $st = Contest::rank(self::SEASON, [self::p('a'), self::p('b')],
            ['a' => self::totals('a', [], [], 10), 'b' => self::totals('b', $ev, $ph, 0)], []);
        self::assertSame(['b'], $st['season'], 'a has only the bonus: not ranked');
        self::assertNull($st['rows']['a']['seasonRank']);
        self::assertSame(10, $st['rows']['a']['seasonPoints'], 'the bonus is banked all the same');
        // a's first approved photo: ranked, the bonus ahead of b.
        $evA = [['user_id' => 'a', 'date' => '2026-12-03', 'kind' => 'daily_proof', 'points' => 10, 'at' => 1500]];
        $phA = [['id' => 'p2', 'user_id' => 'a', 'date' => '2026-12-03', 'votes' => 0]];
        $st = Contest::rank(self::SEASON, [self::p('a'), self::p('b')],
            ['a' => self::totals('a', $evA, $phA, 10), 'b' => self::totals('b', $ev, $ph, 0)], []);
        self::assertSame(['a', 'b'], $st['season']);
    }

    public function testWithoutABonusNothingChanges(): void
    {
        $ev = [['user_id' => 'a', 'date' => '2026-12-02', 'kind' => 'daily_proof', 'points' => 10, 'at' => 1000]];
        $st = Contest::rank(self::SEASON, [self::p('a')], ['a' => self::totals('a', $ev, [], 0)], []);
        self::assertSame(['a'], $st['season'], 'points without a photo row still rank, as before');
    }

    /** Totals with the invite bonus (2026-12-17, ContestInvites), as load() builds them. */
    private static function withInvite(string $id, array $events, array $photos, int $invite, int $bonus = 0): array
    {
        $t = self::totals($id, $events, $photos, $bonus);
        $t['invite'] = $invite;
        return $t;
    }

    public function testTheInviteBonusCountsLikeTheGuessBonus(): void
    {
        $ev = [['user_id' => 'a', 'date' => '2026-12-02', 'kind' => 'daily_proof', 'points' => 10, 'at' => 1000],
               ['user_id' => 'a', 'date' => '2026-12-23', 'kind' => 'daily_proof', 'points' => 10, 'at' => 2000]];
        $ph = [['id' => 'p1', 'user_id' => 'a', 'date' => '2026-12-02', 'votes' => 0]];
        $st = Contest::rank(self::SEASON, [self::p('a')], ['a' => self::withInvite('a', $ev, $ph, 100, 10)], []);
        $r = $st['rows']['a'];
        self::assertSame(120, $r['seasonPoints'], 'photo 10 + guess bonus 10 + invites 100');
        self::assertSame(120, $r['prevSeasonPoints']);
        self::assertSame(100, $r['seasonBy']['friends'], 'shown in the friends group');
        self::assertSame(10, $r['finalPoints'], 'never in the final week');
        self::assertSame(0, $r['finalBy']['friends']);
        self::assertSame(1000, $r['seasonReached'], 'never the time a score was reached');
        self::assertSame(100, Contest::rowPayload($r, 'season')['invite']);
        self::assertSame(0, Contest::rowPayload($r, 'final')['invite']);
    }

    public function testAnInviteOnlyPlayerIsNotRankedUntilAPhoto(): void
    {
        $st = Contest::rank(self::SEASON, [self::p('a')], ['a' => self::withInvite('a', [], [], 30)], []);
        self::assertSame([], $st['season']);
        self::assertSame(30, $st['rows']['a']['seasonPoints'], 'banked all the same');
        $ph = [['id' => 'p1', 'user_id' => 'a', 'date' => '2026-12-02', 'votes' => 0]];
        $ev = [['user_id' => 'a', 'date' => '2026-12-02', 'kind' => 'daily_proof', 'points' => 10, 'at' => 1000]];
        $st = Contest::rank(self::SEASON, [self::p('a')], ['a' => self::withInvite('a', $ev, $ph, 30)], []);
        self::assertSame(['a'], $st['season']);
        self::assertSame(40, $st['rows']['a']['seasonPoints']);
    }
}
