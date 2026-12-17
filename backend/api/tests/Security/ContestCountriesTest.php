<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Excluded countries (2026-12-09): residents of a season's excluded countries (the country DECLARED at join) can't join,
 * are out of the ranking and the players' counter, and an invited friend from one gives the inviter no contest points.
 * The declaration is stored with its time and the list shown. Contest::build / Contest::join on a fixture season written
 * into the LOCAL database (E2E.php), removed afterwards.
 */
final class ContestCountriesTest extends TestCase
{
    private const P = 'cctest_';
    private ?int $seasonId = null;

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (['Cache', 'DailyClock', 'Scoring', 'DailyResults', 'Invites', 'Contest', 'ContestInvites'] as $c) {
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
                  "DELETE FROM user_signups WHERE user_id LIKE '{$p}%'",
                  "DELETE FROM daily_proofs WHERE user_id LIKE '{$p}%'",
                  "DELETE FROM daily_challenges WHERE id LIKE '{$p}%'",
                  "DELETE FROM users WHERE id LIKE '{$p}%'"] as $sql) {
            Database::pdo()->exec($sql);
        }
    }

    /** A qualified account (confirmed email, its own device, 10 days old). */
    private function user(string $id, ?string $home = null): void
    {
        $t = time() - 10 * 86400;
        Database::pdo()->prepare("INSERT INTO users (id, display_name, created_at, updated_at, email_verified_at, first_install_id, home_country)
                                  VALUES (?, ?, ?, ?, '2020-01-01 00:00:00+00', ?, ?)")
            ->execute([self::P . $id, $id, $t, $t, 'dev-' . self::P . $id, $home]);
    }

    private function event(string $user, string $kind, int $points, ?string $proof = null, ?string $subject = null): void
    {
        Database::pdo()->prepare("INSERT INTO score_events (id, user_id, role, kind, points, month_ref, daily_challenge_id, daily_proof_id, subject_user_id, created_at)
                                  VALUES (?, ?, 'daily', ?, ?, '2020-03', ?, ?, ?, '2020-03-03 12:00:00+00')")
            ->execute([self::P . E2E::hex(4), self::P . $user, $kind, $points, self::P . 'c1', $proof === null ? null : self::P . $proof,
                       $subject === null ? null : self::P . $subject]);
    }

    /** A season with BR excluded: A (declared FR) and B (declared BR) both played; A invited a Brazilian and a French friend. */
    private function season(): array
    {
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO daily_challenges (id, text_i18n, challenge_date, status) VALUES (?, '{\"en\":\"CC test\"}'::jsonb, '2020-03-03', 'published')")
            ->execute([self::P . 'c1']);
        $this->user('a');
        $this->user('b');
        $this->user('fbr', 'BR');                 // their home country says Brazil
        $this->user('ffr');
        $pdo->prepare("INSERT INTO user_signups (user_id, signed_up_at, country) VALUES (?, now(), 'FR')")->execute([self::P . 'ffr']);
        foreach (['a' => 'pa', 'b' => 'pb'] as $u => $proof) {
            $pdo->prepare("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status, created_at, approved_at)
                           VALUES (?, ?, ?, 'https://media.test/x.jpg', 'approved', '2020-03-03 08:00:00+00', '2020-03-03 08:00:00+00')")
                ->execute([self::P . $proof, self::P . 'c1', self::P . $u]);
            $this->event($u, 'daily_proof', 10, $proof);
        }
        // A running real season (so join() is open), its dates spanning the fixture day.
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, end_date, final_week_start, status, is_test, excluded_countries, prize_threshold_photos, invite_bonus_on)
                       VALUES (?, '2020-03-01', '2099-12-31', '2099-12-25', 'running', false, '{BR}', 1, true)")
            ->execute([self::P . 'season']);
        $this->seasonId = (int) $pdo->query("SELECT id FROM contest_seasons WHERE name = '" . self::P . "season'")->fetchColumn();
        // A invited two friends whose first photos were approved (the invite bonus, 2026-12-17).
        foreach (['fbr', 'ffr'] as $f) {
            $pdo->prepare("INSERT INTO contest_invite_credits (season_id, inviter_id, friend_id, points) VALUES (?, ?, ?, 10)")
                ->execute([$this->seasonId, self::P . 'a', self::P . $f]);
        }
        foreach (['a' => 'FR', 'b' => 'BR'] as $id => $cc) {
            $pdo->prepare("INSERT INTO contest_participants (season_id, user_id, age_confirmed, country, rules_accepted_at, joined_at) VALUES (?, ?, true, ?, now(), '2020-02-28 00:00:00+00')")
                ->execute([$this->seasonId, self::P . $id, $cc]);
        }
        return Contest::season($this->seasonId);
    }

    public function testAResidentOfAnExcludedCountryIsOutOfTheRankingAndTheCounter(): void
    {
        $st = Contest::build($this->season(), '2020-03-04');
        $this->assertArrayHasKey(self::P . 'a', $st['rows']);
        $this->assertArrayNotHasKey(self::P . 'b', $st['rows'], 'declared BR: not ranked');
        $this->assertSame(1, $st['counter']['players'], 'and not counted toward the players goal');
    }

    public function testAFriendFromAnExcludedCountryGivesNoContestPoints(): void
    {
        $st = Contest::build($this->season(), '2020-03-04');
        $this->assertSame(10, $st['rows'][self::P . 'a']['seasonBy']['friends'], 'the French friend counts, the Brazilian one does not');
    }

    public function testWithoutAListEverythingCountsAsBefore(): void
    {
        $this->season();
        Database::pdo()->exec("UPDATE contest_seasons SET excluded_countries = '{}' WHERE id = {$this->seasonId}");
        $st = Contest::build(Contest::season($this->seasonId), '2020-03-04');
        $this->assertArrayHasKey(self::P . 'b', $st['rows']);
        $this->assertSame(20, $st['rows'][self::P . 'a']['seasonBy']['friends']);
    }

    public function testJoiningNeedsTheDeclarationAndRefusesAnExcludedCountry(): void
    {
        $season = $this->season();
        $this->user('c');
        $base = ['ageConfirmed' => true, 'rulesAccepted' => true];
        foreach ([[['country' => 'BR', 'eligibilityConfirmed' => true], 'country_excluded'],
                  [['country' => 'FR'], 'invalid_eligibility']] as [$body, $code]) {
            try {
                Contest::join($season, self::P . 'c', $base + $body, false);
                $this->fail("joined without {$code}");
            } catch (InvalidArgumentException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
        $this->assertSame('joined', Contest::join($season, self::P . 'c', $base + ['country' => 'FR', 'eligibilityConfirmed' => true], false));
        $row = Contest::participant($this->seasonId, self::P . 'c');
        $this->assertNotNull($row['eligibility_declared_at'], 'the declaration is stored with its time');
        $this->assertSame(['BR'], Contest::parseCountries($row['excluded_countries_shown']), 'and the list shown');
    }
}
