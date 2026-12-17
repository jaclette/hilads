<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit H3 (a real prize): fake accounts bought the daily podium and farmed invites. The contest now counts
 * podium likes and invited friends only from QUALIFIED accounts (confirmed email, 3+ days old, their own fixed device),
 * a participant's points only once their email is confirmed, and a real season can't end before a fair-play review.
 * Contest::build on a fixture season in 2020 written into the LOCAL database (E2E.php), removed afterwards.
 */
final class ContestIntegrityAttackTest extends TestCase
{
    private const P = 'sectest_';
    private ?int $seasonId = null;

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (['Cache', 'DailyClock', 'Scoring', 'DailyResults', 'Contest', 'ContestInvites'] as $c) {
            require_once __DIR__ . '/../../src/' . $c . '.php';
        }
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        if (E2E::base() !== null) {
            $this->cleanup();
        }
    }

    private function cleanup(): void
    {
        $p = self::P;
        foreach (["DELETE FROM contest_admin_log WHERE season_id IN (SELECT id FROM contest_seasons WHERE name = '{$p}season')",
                  "DELETE FROM contest_participants WHERE user_id LIKE '{$p}%'",
                  "DELETE FROM contest_seasons WHERE name = '{$p}season'",
                  "DELETE FROM score_events WHERE user_id LIKE '{$p}%'",
                  "DELETE FROM daily_votes WHERE voter_user_id LIKE '{$p}%'",
                  "DELETE FROM daily_proofs WHERE user_id LIKE '{$p}%'",
                  "DELETE FROM daily_challenges WHERE id = '{$p}c1'",
                  "DELETE FROM users WHERE id LIKE '{$p}%'"] as $sql) {
            Database::pdo()->exec($sql);
        }
    }

    /** An account: verified email or not, its fixed device ('' = none), 10 days old. */
    private function user(string $id, bool $verified, string $device): void
    {
        $old = time() - 10 * 86400;
        Database::pdo()->prepare("INSERT INTO users (id, display_name, created_at, updated_at, email_verified_at, first_install_id)
                                  VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([self::P . $id, $id, $old, $old, $verified ? '2020-01-01 00:00:00+00' : null, $device === '' ? null : $device]);
    }

    private function proof(string $id, string $user, string $postedAt): void
    {
        Database::pdo()->prepare("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status, created_at, approved_at)
                                  VALUES (?, ?, ?, 'https://media.test/x.jpg', 'approved', ?, ?)")
            ->execute([self::P . $id, self::P . 'c1', self::P . $user, $postedAt, $postedAt]);
        $this->event($user, 'daily_proof', 10, self::P . $id);
    }

    private function like(string $voter, string $proof): void
    {
        Database::pdo()->prepare("INSERT INTO daily_votes (challenge_id, proof_id, voter_user_id, vote_slot) VALUES (?, ?, ?, 1)")
            ->execute([self::P . 'c1', self::P . $proof, self::P . $voter]);
    }

    private function event(string $user, string $kind, int $points, ?string $proofId = null, ?string $subject = null): void
    {
        Database::pdo()->prepare("INSERT INTO score_events (id, user_id, role, kind, points, month_ref, daily_challenge_id, daily_proof_id, subject_user_id, created_at)
                                  VALUES (?, ?, 'daily', ?, ?, '2020-01', ?, ?, ?, '2020-01-03 12:00:00+00')")
            ->execute([self::P . E2E::hex(4), self::P . $user, $kind, $points, self::P . 'c1', $proofId, $subject === null ? null : self::P . $subject]);
    }

    /** The scenario, then Contest::build. */
    private function standings(): array
    {
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO daily_challenges (id, text_i18n, challenge_date, status) VALUES (?, '{\"en\":\"Sec test\"}'::jsonb, '2020-01-03', 'published')")
            ->execute([self::P . 'c1']);
        // A cheats: 5 throwaway accounts with no confirmed email and 2 sharing one device like A's photo; A invited a real
        // friend and a throwaway. B gets 2 likes from real accounts. U plays but never confirmed their email.
        foreach (['a' => 'dA', 'b' => 'dB', 'q1' => 'dQ1', 'q2' => 'dQ2', 'fq' => 'dFQ', 's1' => 'shared', 's2' => 'shared'] as $id => $dev) {
            $this->user($id, true, $dev);
        }
        foreach (['u' => 'dU', 'f1' => 'dF1', 'f2' => 'dF2', 'f3' => 'dF3', 'f4' => 'dF4', 'f5' => 'dF5', 'fu' => 'dFU'] as $id => $dev) {
            $this->user($id, false, $dev);
        }
        $this->proof('pa', 'a', '2020-01-03 08:00:00+00');   // A posted first: ties would go to A
        $this->proof('pb', 'b', '2020-01-03 09:00:00+00');
        $this->proof('pu', 'u', '2020-01-03 10:00:00+00');
        foreach (['f1', 'f2', 'f3', 'f4', 'f5', 's1', 's2'] as $v) $this->like($v, 'pa');
        foreach (['q1', 'q2'] as $v) $this->like($v, 'pb');
        $this->like('q1', 'pu');
        // The game's own podium, as DailyResults awarded it on raw likes (A 7, B 2, U 1): what the contest used to add up.
        $this->event('a', 'daily_top1', Scoring::points('daily_top1'), self::P . 'pa');
        $this->event('b', 'daily_top2', Scoring::points('daily_top2'), self::P . 'pb');
        $this->event('u', 'daily_top3', Scoring::points('daily_top3'), self::P . 'pu');
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, end_date, final_week_start, status, is_test, invite_bonus_on) VALUES (?, '2020-01-01', '2020-01-10', '2020-01-08', 'running', false, true) RETURNING id")
            ->execute([self::P . 'season']);
        $this->seasonId = (int) $pdo->query("SELECT id FROM contest_seasons WHERE name = '" . self::P . "season'")->fetchColumn();
        // A invited a real friend and a throwaway, both credited (the invite bonus, 2026-12-17): only the real one counts.
        foreach (['fq', 'fu'] as $f) {
            $pdo->prepare("INSERT INTO contest_invite_credits (season_id, inviter_id, friend_id, points) VALUES (?, ?, ?, 10)")
                ->execute([$this->seasonId, self::P . 'a', self::P . $f]);
        }
        foreach (['a', 'b', 'u'] as $id) {
            $pdo->prepare("INSERT INTO contest_participants (season_id, user_id, age_confirmed, country, rules_accepted_at, joined_at) VALUES (?, ?, true, 'FR', now(), '2019-12-31 00:00:00+00')")
                ->execute([$this->seasonId, self::P . $id]);
        }
        $season = Contest::season($this->seasonId);
        return Contest::build($season, '2026-11-30')['rows'];
    }

    public function testFakeLikesNoLongerBuyThePodium(): void
    {
        $rows = $this->standings();
        $a = $rows[self::P . 'a'];
        $b = $rows[self::P . 'b'];
        $this->assertSame(0, $a['seasonBy']['podium'], '7 likes from throwaway / shared-device accounts win nothing');
        $this->assertSame(Scoring::points('daily_top1'), $b['seasonBy']['podium'], '2 real likes take the day');
        $this->assertSame(2, $b['seasonLikes']);
        $this->assertSame(0, $a['seasonLikes'], 'the tie-break counts real likes only');
    }

    public function testOnlyRealFriendsCountAsInvites(): void
    {
        $rows = $this->standings();
        $this->assertSame(10, $rows[self::P . 'a']['seasonBy']['friends'], 'the real friend counts, the throwaway does not');
    }

    public function testAParticipantCountsOnceTheirEmailIsConfirmed(): void
    {
        $rows = $this->standings();
        $this->assertSame(0, $rows[self::P . 'u']['seasonPoints'], 'unconfirmed email: no points yet');
        Database::pdo()->exec("UPDATE users SET email_verified_at = now() WHERE id = '" . self::P . "u'");
        $rows = Contest::build(Contest::season($this->seasonId), '2026-11-30')['rows'];
        $this->assertSame(10 + Scoring::points('daily_top2'), $rows[self::P . 'u']['seasonPoints'], 'confirmed: its photo and its real like count');
    }

    public function testARealSeasonCannotEndBeforeTheFairPlayReview(): void
    {
        $this->standings();
        $season = Contest::season($this->seasonId);
        try {
            Contest::end($season, 'sectest', null);
            $this->fail('ended without a fair-play review');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('fair-play', $e->getMessage());
        }
        Contest::markFairplayReviewed($season, 'sectest');
        $this->assertTrue(Contest::fairplayReviewed(Contest::season($this->seasonId)));
        Database::pdo()->exec("UPDATE contest_seasons SET fairplay_reviewed_at = now() - interval '3 days' WHERE id = {$this->seasonId}");
        $this->assertFalse(Contest::fairplayReviewed(Contest::season($this->seasonId)), 'a stale review is not enough');
    }
}
