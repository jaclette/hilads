<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * The final week's voters (2026-12-09, final_week_strict_votes): a like on a final-week photo counts for the contest
 * (the day's places, the tie-break) only from an account created before the final week's drop with an approved photo
 * dated before it. Off (the default), the qualified-account rule alone, as before. Contest::build on a fixture season
 * in February 2020 written into the LOCAL database (E2E.php), removed afterwards.
 */
final class ContestFinalVotesTest extends TestCase
{
    private const P = 'fvtest_';
    private ?int $seasonId = null;

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (['Cache', 'DailyClock', 'Scoring', 'DailyResults', 'Contest'] as $c) {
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
                  "DELETE FROM daily_challenges WHERE id LIKE '{$p}%'",
                  "DELETE FROM users WHERE id LIKE '{$p}%'"] as $sql) {
            Database::pdo()->exec($sql);
        }
    }

    /** A qualified account (confirmed email, its own device), created at $created. */
    private function user(string $id, string $created): void
    {
        $t = strtotime($created);
        Database::pdo()->prepare("INSERT INTO users (id, display_name, created_at, updated_at, email_verified_at, first_install_id)
                                  VALUES (?, ?, ?, ?, '2020-01-01 00:00:00+00', ?)")
            ->execute([self::P . $id, $id, $t, $t, 'dev-' . self::P . $id]);
    }

    private function proof(string $id, string $user, string $challenge, string $postedAt, bool $points = true): void
    {
        Database::pdo()->prepare("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status, created_at, approved_at)
                                  VALUES (?, ?, ?, 'https://media.test/x.jpg', 'approved', ?, ?)")
            ->execute([self::P . $id, self::P . $challenge, self::P . $user, $postedAt, $postedAt]);
        if ($points) {
            Database::pdo()->prepare("INSERT INTO score_events (id, user_id, role, kind, points, month_ref, daily_challenge_id, daily_proof_id, created_at)
                                      VALUES (?, ?, 'daily', 'daily_proof', 10, '2020-02', ?, ?, ?)")
                ->execute([self::P . E2E::hex(4), self::P . $user, self::P . $challenge, self::P . $id, $postedAt]);
        }
    }

    private function like(string $voter, string $proof, string $challenge): void
    {
        Database::pdo()->prepare("INSERT INTO daily_votes (challenge_id, proof_id, voter_user_id, vote_slot) VALUES (?, ?, ?, 1)")
            ->execute([self::P . $challenge, self::P . $proof, self::P . $voter]);
    }

    /** The scenario: A's final-week photo gets 1 like from a real player, B's 3 likes from accounts the rule leaves out. */
    private function standings(bool $strict): array
    {
        $pdo = Database::pdo();
        foreach (['c1' => '2020-02-03', 'c2' => '2020-02-08'] as $id => $date) {
            $pdo->prepare("INSERT INTO daily_challenges (id, text_i18n, challenge_date, status) VALUES (?, '{\"en\":\"FV test\"}'::jsonb, ?, 'published')")
                ->execute([self::P . $id, $date]);
        }
        foreach (['a', 'b', 'ok', 'nophoto', 'late'] as $id) $this->user($id, '2020-01-01 00:00:00 UTC');
        $this->user('new', '2020-02-08 12:00:00 UTC');                   // created after the final week's drop
        $this->proof('a1', 'a', 'c2', '2020-02-08 08:00:00+00');
        $this->proof('b1', 'b', 'c2', '2020-02-08 09:00:00+00');
        $this->proof('ok1', 'ok', 'c1', '2020-02-03 09:00:00+00', false);  // a photo before the final week
        $this->proof('late1', 'late', 'c2', '2020-02-08 10:00:00+00', false); // only in the final week
        $this->proof('new1', 'new', 'c2', '2020-02-08 13:00:00+00', false);
        $this->like('ok', 'a1', 'c2');
        foreach (['nophoto', 'late', 'new'] as $v) $this->like($v, 'b1', 'c2');
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, end_date, final_week_start, status, is_test, final_week_strict_votes)
                       VALUES (?, '2020-02-01', '2020-02-10', '2020-02-08', 'running', false, ?)")
            ->execute([self::P . 'season', $strict ? 'true' : 'false']);
        $this->seasonId = (int) $pdo->query("SELECT id FROM contest_seasons WHERE name = '" . self::P . "season'")->fetchColumn();
        foreach (['a', 'b'] as $id) {
            $pdo->prepare("INSERT INTO contest_participants (season_id, user_id, age_confirmed, country, rules_accepted_at, joined_at) VALUES (?, ?, true, 'FR', now(), '2020-01-31 00:00:00+00')")
                ->execute([$this->seasonId, self::P . $id]);
        }
        return Contest::build(Contest::season($this->seasonId), '2020-02-09')['rows'];
    }

    public function testOffEveryQualifiedLikeCountsAsBefore(): void
    {
        $rows = $this->standings(false);
        $a = $rows[self::P . 'a'];
        $b = $rows[self::P . 'b'];
        $this->assertSame(3, $b['finalLikes']);
        $this->assertSame(Scoring::points('daily_top1'), $b['finalBy']['podium'], 'three likes take the day');
        $this->assertSame(Scoring::points('daily_top2'), $a['finalBy']['podium']);
    }

    public function testOnOnlyPlayersFromBeforeTheFinalWeekCount(): void
    {
        $rows = $this->standings(true);
        $a = $rows[self::P . 'a'];
        $b = $rows[self::P . 'b'];
        $this->assertSame(1, $a['finalLikes'], 'an old account with a photo before the final week counts');
        $this->assertSame(0, $b['finalLikes'], 'no photo / a photo only in the final week / a new account: none counts');
        $this->assertSame(Scoring::points('daily_top1'), $a['finalBy']['podium']);
        $this->assertSame(0, $b['finalBy']['podium'], 'no counted like, no place');
    }
}
