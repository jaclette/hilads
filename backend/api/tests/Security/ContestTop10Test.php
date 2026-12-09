<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * The day's top 10 in the Launch Season (2026-12-09): places 1-3 earn 30 / 20 / 10, places 4 to 10 earn 5 on a day with
 * at least top10_min_photos (50) approved photos, counted with qualified likes like the podium. Contest::build on a
 * fixture day in April 2020 written into the LOCAL database (E2E.php), removed afterwards.
 */
final class ContestTop10Test extends TestCase
{
    private const P = 't10test_';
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

    /** $photos authors posted in order (a1 first); a1..a10 got one real like each (ties go to who posted first). */
    private function day(int $photos): array
    {
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO daily_challenges (id, text_i18n, challenge_date, status) VALUES (?, '{\"en\":\"T10 test\"}'::jsonb, '2020-04-03', 'published')")
            ->execute([self::P . 'c1']);
        $old = time() - 10 * 86400;
        $user = $pdo->prepare("INSERT INTO users (id, display_name, created_at, updated_at, email_verified_at, first_install_id)
                               VALUES (?, ?, ?, ?, '2020-01-01 00:00:00+00', ?)");
        $proof = $pdo->prepare("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status, created_at, approved_at)
                                VALUES (?, ?, ?, 'https://media.test/x.jpg', 'approved', ?, ?)");
        for ($i = 1; $i <= $photos; $i++) {
            $user->execute([self::P . "a{$i}", "a{$i}", $old, $old, 'dev-' . self::P . "a{$i}"]);
            $at = sprintf('2020-04-03 08:%02d:00+00', $i);
            $proof->execute([self::P . "p{$i}", self::P . 'c1', self::P . "a{$i}", $at, $at]);
        }
        for ($i = 1; $i <= 10; $i++) {
            $user->execute([self::P . "v{$i}", "v{$i}", $old, $old, 'dev-' . self::P . "v{$i}"]);
            $pdo->prepare("INSERT INTO daily_votes (challenge_id, proof_id, voter_user_id, vote_slot) VALUES (?, ?, ?, 1)")
                ->execute([self::P . 'c1', self::P . "p{$i}", self::P . "v{$i}"]);
        }
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, end_date, final_week_start, status, is_test) VALUES (?, '2020-04-01', '2020-04-10', '2020-04-08', 'running', false)")
            ->execute([self::P . 'season']);
        $this->seasonId = (int) $pdo->query("SELECT id FROM contest_seasons WHERE name = '" . self::P . "season'")->fetchColumn();
        foreach (['a2', 'a5', 'a10', 'a11'] as $id) {
            $pdo->prepare("INSERT INTO contest_participants (season_id, user_id, age_confirmed, country, rules_accepted_at, joined_at) VALUES (?, ?, true, 'FR', now(), '2020-03-31 00:00:00+00')")
                ->execute([$this->seasonId, self::P . $id]);
        }
        return Contest::build(Contest::season($this->seasonId), '2020-04-04')['rows'];
    }

    public function testOnA50PhotoDayPlaces4To10Earn5(): void
    {
        $rows = $this->day(50);
        $this->assertSame(Scoring::points('daily_top2'), $rows[self::P . 'a2']['seasonBy']['podium']);
        $this->assertSame(5, $rows[self::P . 'a5']['seasonBy']['podium'], '5th place');
        $this->assertSame(5, $rows[self::P . 'a10']['seasonBy']['podium'], '10th place');
        $this->assertSame(0, $rows[self::P . 'a11']['seasonBy']['podium'], '11th: nothing (and no like)');
    }

    public function testOnA49PhotoDayOnlyThePodiumPays(): void
    {
        $rows = $this->day(49);
        $this->assertSame(Scoring::points('daily_top2'), $rows[self::P . 'a2']['seasonBy']['podium']);
        $this->assertSame(0, $rows[self::P . 'a5']['seasonBy']['podium']);
        $this->assertSame(0, $rows[self::P . 'a10']['seasonBy']['podium']);
    }
}
