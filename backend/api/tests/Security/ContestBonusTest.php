<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * The early guess bonus (2026-12-14, owner): granted to an account with a guess before the deadline, once per account
 * and per device, never to internal or test accounts, nothing while off; the payload is null while off. Local database.
 */
final class ContestBonusTest extends TestCase
{
    private const P = 'gbtest_';
    private ?array $season = null;

    protected function setUp(): void
    {
        if (E2E::base() === null) $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (glob(__DIR__ . '/../../src/*.php') as $f) if (!class_exists(basename($f, '.php'), false)) require_once $f;
        $this->cleanup();
        $pdo = Database::pdo();
        $t = time() - 10 * 86400;
        foreach (['u1' => 'dev-1', 'u2' => 'dev-1', 'u3' => 'dev-3', 'u4' => null] as $id => $dev) {
            $pdo->prepare("INSERT INTO users (id, display_name, created_at, updated_at, first_install_id) VALUES (?, ?, ?, ?, ?)")
                ->execute([self::P . $id, $id, $t, $t, $dev]);
        }
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, final_week_start, end_date, status, is_test, teaser_on, teaser_on_at, teaser_reveal_at, teaser, teaser_answer, guess_bonus_on)
                       VALUES (?, '2099-02-01', '2099-02-22', '2099-02-28', 'draft', false, true, now(), now() + interval '20 days', ?::jsonb, 'a', true)")
            ->execute([self::P . 'season', json_encode(ContestTeaser::parse('{"headline": {"en": "Trip"}, "question": {"en": "Where to?"},
              "options": [{"emoji": "1", "label": {"en": "A"}}, {"emoji": "2", "label": {"en": "B"}}, {"emoji": "3", "label": {"en": "C"}}]}'))]);
        $id = (int) $pdo->query("SELECT id FROM contest_seasons WHERE name = '" . self::P . "season'")->fetchColumn();
        $this->season = Contest::season($id);
    }

    protected function tearDown(): void
    {
        if (E2E::base() !== null) $this->cleanup();
    }

    private function cleanup(): void
    {
        $p = self::P;
        foreach (["DELETE FROM contest_bonuses WHERE user_id LIKE '{$p}%'", "DELETE FROM user_signups WHERE user_id LIKE '{$p}%'",
                  "DELETE FROM user_devices WHERE user_id LIKE '{$p}%'",
                  "DELETE FROM contest_guesses WHERE season_id IN (SELECT id FROM contest_seasons WHERE name = '{$p}season')",
                  "DELETE FROM contest_seasons WHERE name = '{$p}season'", "DELETE FROM users WHERE id LIKE '{$p}%'"] as $sql) {
            Database::pdo()->exec($sql);
        }
    }

    private function bonuses(): array
    {
        return Database::pdo()->query("SELECT user_id, points, type, source FROM contest_bonuses WHERE season_id = {$this->season['id']} ORDER BY user_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testAnAccountThatGuessesGetsItOnceWhateverTheGuess(): void
    {
        $s = $this->season;
        ContestTeaser::guess($s, self::P . 'u1', null, null, 'ip-1', 'b', ['surface' => 'app']);
        ContestTeaser::guess($s, self::P . 'u1', null, null, 'ip-1', 'c');
        $b = $this->bonuses();
        $this->assertCount(1, $b);
        $this->assertSame([self::P . 'u1', 10, 'early_guess_bonus', 'app'], [$b[0]['user_id'], (int) $b[0]['points'], $b[0]['type'], $b[0]['source']]);
        $this->assertSame(['points' => 10, 'open' => true, 'banked' => true], array_intersect_key(ContestBonus::payload($s, self::P . 'u1'), array_flip(['points', 'open', 'banked'])));
        $this->assertFalse(ContestBonus::payload($s, self::P . 'u3')['banked']);
    }

    public function testAGuestGuessClaimedByAnAccountGetsIt(): void
    {
        $s = $this->season;
        ContestTeaser::guess($s, null, 'guest-gb-1', null, 'ip-2', 'a', ['surface' => 'join', 'utm' => '{"utm_source":"tiktok","utm_content":"video2_en"}']);
        Database::pdo()->prepare("UPDATE users SET guest_id = 'guest-gb-1' WHERE id = ?")->execute([self::P . 'u3']);
        $this->assertSame('a', ContestTeaser::myGuess((int) $s['id'], self::P . 'u3', null, null));
        $r = Database::pdo()->query("SELECT source, utm_content FROM contest_bonuses WHERE user_id = '" . self::P . "u3'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['join', 'video2_en'], [$r['source'], $r['utm_content']]);
    }

    public function testOnePerDevice(): void
    {
        $s = $this->season;
        ContestTeaser::guess($s, self::P . 'u1', null, null, 'ip-1', 'a');
        ContestTeaser::guess($s, self::P . 'u2', null, null, 'ip-1', 'a');
        $this->assertSame([self::P . 'u1'], array_column($this->bonuses(), 'user_id'));
        $this->assertSame('same_device', ContestBonus::grant($s, self::P . 'u2'));
    }

    public function testOffDeadlineAndTestAccounts(): void
    {
        $pdo = Database::pdo();
        $s = $this->season;
        // Off: nothing granted, nothing shown.
        $pdo->exec("UPDATE contest_seasons SET guess_bonus_on = false WHERE id = {$s['id']}");
        $off = Contest::season((int) $s['id']);
        ContestTeaser::guess($off, self::P . 'u3', null, null, 'ip-3', 'a');
        $this->assertSame([], $this->bonuses());
        $this->assertNull(ContestBonus::payload($off, self::P . 'u3'));
        // On again: grantAll gives it to the account that already guessed.
        $pdo->exec("UPDATE contest_seasons SET guess_bonus_on = true WHERE id = {$s['id']}");
        $on = Contest::season((int) $s['id']);
        $this->assertSame(['granted' => 1], ContestBonus::grantAll($on));
        $this->assertSame('existing', $this->bonuses()[0]['source']);
        // Past the deadline: closed.
        $pdo->exec("UPDATE contest_seasons SET guess_bonus_deadline = now() - interval '1 minute' WHERE id = {$s['id']}");
        $late = Contest::season((int) $s['id']);
        ContestTeaser::guess($late, self::P . 'u4', null, null, 'ip-4', 'b');
        $this->assertSame('closed', ContestBonus::grant($late, self::P . 'u4'));
        // A review (test) account never gets one.
        $pdo->exec("UPDATE contest_seasons SET guess_bonus_deadline = NULL WHERE id = {$s['id']}");
        $pdo->exec("UPDATE users SET is_review = true WHERE id = '" . self::P . "u4'");
        $this->assertSame('excluded', ContestBonus::grant(Contest::season((int) $s['id']), self::P . 'u4'));
    }

    private function signup(string $id, string $referrer): void
    {
        Database::pdo()->prepare("INSERT INTO user_signups (user_id, signed_up_at, platform, store_referrer, source) VALUES (?, now(), 'android', ?, 'signup')")
            ->execute([self::P . $id, $referrer]);
    }

    /** 2026-12-18: an app guess carries no campaign; the account's Play referrer fills the guess and the bonus. */
    public function testTheAccountsAdSetGoesOnTheGuessAndTheBonus(): void
    {
        $s = $this->season;
        $this->signup('u1', 'hilads_action=teaser&utm_source=instagram&utm_medium=paid&utm_campaign=dec_mystery&utm_content=ph_en_ig1&fbclid=X');
        ContestTeaser::guess($s, self::P . 'u1', null, null, 'ip-1', 'b', ['surface' => 'app']);
        $g = Database::pdo()->query("SELECT utm FROM contest_guesses WHERE user_id = '" . self::P . "u1'")->fetchColumn();
        $this->assertEqualsCanonicalizing(['utm_source' => 'instagram', 'utm_medium' => 'paid', 'utm_campaign' => 'dec_mystery', 'utm_content' => 'ph_en_ig1'], json_decode($g, true));
        $b = Database::pdo()->query("SELECT utm_source, utm_campaign, utm_content FROM contest_bonuses WHERE user_id = '" . self::P . "u1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['utm_source' => 'instagram', 'utm_campaign' => 'dec_mystery', 'utm_content' => 'ph_en_ig1'], $b);
    }

    /** 2026-12-18: test runs and new accounts on an internal person's phone never get a real bonus. */
    public function testTestRunsAndInternalDevicesGetNone(): void
    {
        $s = $this->season;
        $this->signup('u3', 'utm_source=instagram&utm_campaign=dec_mystery&utm_content=test_e2e');
        ContestTeaser::guess($s, self::P . 'u3', null, null, 'ip-3', 'a');
        $this->assertSame('test', ContestBonus::grant($s, self::P . 'u3'));
        // u4 signs up on the phone of an admin (u1's device dev-1).
        $pdo = Database::pdo();
        $pdo->exec("UPDATE users SET is_admin = true WHERE id = '" . self::P . "u1'");
        $pdo->exec("INSERT INTO user_devices (user_id, install_id, platform) VALUES ('" . self::P . "u1', 'dev-admin', 'android')");
        $pdo->exec("UPDATE users SET first_install_id = 'dev-admin' WHERE id = '" . self::P . "u4'");
        ContestTeaser::guess($s, self::P . 'u4', null, null, 'ip-4', 'a');
        $this->assertSame('internal', ContestBonus::grant($s, self::P . 'u4'));
        $this->assertSame([], $this->bonuses());
    }
}
