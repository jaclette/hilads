<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * The contest's invite bonus (2026-12-17, owner, ContestInvites): +10 per friend whose first photo is approved, whatever
 * the date, until the final week starts; at most 5 friends for the whole contest and +50 at the 5th (100 at most); only
 * qualified friends from allowed countries; cancellable in Admin; removed with the photo; nothing while off. Local database.
 */
final class ContestInvitesTest extends TestCase
{
    private const P = 'citest_';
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
        $old = time() - 10 * 86400;
        // i: the inviter. f1..f6: qualified friends. young: 1 day old. br: lives in an excluded country. noemail: unconfirmed.
        $users = ['i' => [$old, 'US', true], 'young' => [time() - 86400, 'US', true], 'br' => [$old, 'BR', true], 'noemail' => [$old, 'US', false]];
        for ($k = 1; $k <= 6; $k++) $users["f{$k}"] = [$old, 'US', true];
        foreach ($users as $id => [$created, $cc, $email]) {
            $pdo->prepare("INSERT INTO users (id, display_name, username, created_at, updated_at, first_install_id, home_country, email_verified_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([self::P . $id, $id, self::P . $id, $created, $created, 'dev-' . self::P . $id, $cc, $email ? gmdate('Y-m-d H:i:s') . '+00' : null]);
        }
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, final_week_start, end_date, status, is_test, invite_bonus_on, excluded_countries)
                       VALUES (?, '2099-02-01', '2099-03-08', '2099-03-14', 'draft', true, true, '{BR}')")->execute([self::P . 'season']);
        $this->season = Contest::season((int) $pdo->query("SELECT id FROM contest_seasons WHERE name = '" . self::P . "season'")->fetchColumn());
    }

    protected function tearDown(): void
    {
        if (E2E::base() !== null) $this->cleanup();
    }

    private function cleanup(): void
    {
        $p = self::P;
        foreach (["DELETE FROM contest_invite_credits WHERE friend_id LIKE '{$p}%'",
                  "DELETE FROM contest_invalidations WHERE season_id IN (SELECT id FROM contest_seasons WHERE name = '{$p}season')",
                  "DELETE FROM contest_seasons WHERE name = '{$p}season'", "DELETE FROM users WHERE id LIKE '{$p}%'"] as $sql) {
            Database::pdo()->exec($sql);
        }
    }

    private function credit(string $friend, string $today = '2026-12-17'): bool
    {
        return in_array((int) $this->season['id'], ContestInvites::credit(self::P . 'i', self::P . $friend, 'photo-' . $friend, $today), true);
    }

    private function points(): int
    {
        return ContestInvites::forSeason(Contest::season((int) $this->season['id']))[self::P . 'i'] ?? 0;
    }

    public function testTenPerFriendBeforeTheStartFiveAtMostAndFiftyAtTheFifth(): void
    {
        self::assertTrue($this->credit('f1'), 'credited in December, before the February start');
        self::assertFalse($this->credit('f1'), 'once per friend');
        self::assertSame(10, $this->points());
        foreach (['f2', 'f3', 'f4'] as $f) $this->credit($f);
        self::assertSame(40, $this->points());
        $this->credit('f5');
        self::assertSame(100, $this->points(), '5 x 10 + 50 at the 5th');
        $this->credit('f6');
        self::assertSame(100, $this->points(), 'at most 5 friends for the whole contest: 100');
        $p = ContestInvites::payload(Contest::season((int) $this->season['id']), self::P . 'i');
        self::assertSame(['points' => 10, 'cap' => 5, 'crewPoints' => 50, 'max' => 100, 'lastDay' => '2099-03-07', 'open' => true,
                          'friends' => 5, 'earned' => 100, 'crewDone' => true, 'pending' => 0], $p);
    }

    public function testOnlyQualifiedFriendsFromAllowedCountriesCount(): void
    {
        foreach (['young', 'br', 'noemail'] as $f) self::assertTrue($this->credit($f), 'recorded at the approval');
        self::assertSame(0, $this->points(), 'a 1-day-old account, a resident of an excluded country, an unconfirmed email: none counts');
        self::assertSame(3, ContestInvites::payload(Contest::season((int) $this->season['id']), self::P . 'i')['pending']);
        // The young account turns 3 days old: it counts.
        Database::pdo()->exec("UPDATE users SET created_at = " . (time() - 4 * 86400) . " WHERE id = '" . self::P . "young'");
        self::assertSame(10, $this->points());
        // A second account on the friend's phone: not a new person any more.
        Database::pdo()->prepare("INSERT INTO users (id, display_name, created_at, updated_at, first_install_id) VALUES (?, 'x', ?, ?, ?)")
            ->execute([self::P . 'dup', time(), time(), 'dev-' . self::P . 'young']);
        self::assertSame(0, $this->points());
    }

    public function testNothingFromTheFinalWeekOnNorWhileOff(): void
    {
        self::assertFalse($this->credit('f1', '2099-03-08'), 'the final week has started');
        self::assertTrue($this->credit('f1', '2099-03-07'), 'the day before it');
        Database::pdo()->exec("UPDATE contest_seasons SET invite_bonus_on = false WHERE id = " . (int) $this->season['id']);
        $off = Contest::season((int) $this->season['id']);
        self::assertFalse($this->credit('f2'));
        self::assertSame([], ContestInvites::forSeason($off), 'off: nothing counts');
        self::assertNull(ContestInvites::payload($off, self::P . 'i'), 'off: nothing shows');
    }

    public function testAdminCancelsAFriendAndModerationRemovesTheCredit(): void
    {
        foreach (['f1', 'f2', 'f3', 'f4', 'f5', 'f6'] as $f) $this->credit($f);
        self::assertSame(100, $this->points());
        Contest::invalidate((int) $this->season['id'], 'invite', self::P . 'f1', 'test');
        self::assertSame(100, $this->points(), 'f6 takes the cancelled friend\'s place');
        Contest::invalidate((int) $this->season['id'], 'invite', self::P . 'f2', 'test');
        self::assertSame(40, $this->points(), '4 friends, no 5th-friend bonus');
        ContestInvites::revoke(self::P . 'f3', 'photo-f3');
        self::assertSame(30, $this->points(), 'the photo was removed');
        ContestInvites::revoke(self::P . 'f4', 'another-photo');
        self::assertSame(30, $this->points(), 'only that photo\'s record goes');
    }

    public function testTheStandingsAddItToTheSeasonPointsOnly(): void
    {
        // The real load (SQL totals + the invite records), the one the end of a season saves (Contest::end stores build()).
        $sid = (int) $this->season['id'];
        Database::pdo()->prepare("INSERT INTO contest_participants (season_id, user_id, age_confirmed, country, rules_accepted_at) VALUES (?, ?, true, 'US', now())")
            ->execute([$sid, self::P . 'i']);
        foreach (['f1', 'f2', 'f3'] as $f) $this->credit($f);
        Contest::forget($sid);
        $st = Contest::build(Contest::season($sid), '2099-02-02');
        $r = $st['rows'][self::P . 'i'];
        self::assertSame(30, $r['invite']);
        self::assertSame(30, $r['seasonPoints']);
        self::assertSame(30, $r['seasonBy']['friends']);
        self::assertSame(0, $r['finalPoints']);
        self::assertSame([], $st['season'], 'no approved photo yet: not ranked, like the guess bonus');
    }
}
