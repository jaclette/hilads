<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * The guessing teaser on a draft season (2026-12-09): visible while it runs, one guess per account, per guest and per app
 * install (changeable), the percentages capped per network, and never the answer in the overview. Local database (E2E.php).
 */
final class ContestTeaserGuessTest extends TestCase
{
    private const P = 'tgtest_';
    private ?array $season = null;

    protected function setUp(): void
    {
        if (E2E::base() === null) $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (['Cache', 'DailyClock', 'Scoring', 'DailyResults', 'DailyI18n', 'Invites', 'ContestNotify', 'Contest', 'ContestTeaser'] as $c) {
            require_once __DIR__ . '/../../src/' . $c . '.php';
        }
        $this->cleanup();
        $pdo = Database::pdo();
        $t = time() - 10 * 86400;
        foreach (['u1', 'u2'] as $id) {
            $pdo->prepare("INSERT INTO users (id, display_name, created_at, updated_at) VALUES (?, ?, ?, ?)")->execute([self::P . $id, $id, $t, $t]);
        }
        // Other running seasons would come first: none in this test's way (only drafts with a teaser are added here).
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, final_week_start, end_date, status, is_test, teaser_on, teaser_on_at, teaser_reveal_at, teaser, teaser_answer)
                       VALUES (?, '2099-02-01', '2099-02-22', '2099-02-28', 'draft', false, true, now(), now() + interval '20 days', ?::jsonb, 'a')")
            ->execute([self::P . 'season', json_encode(ContestTeaser::parse('{"headline": {"en": "One Hilads player wins a 7-day trip"}, "question": {"en": "Where to?"},
              "options": [{"emoji": "🇻🇳", "label": {"en": "Vietnam"}}, {"emoji": "🇯🇵", "label": {"en": "Japan"}}, {"emoji": "🇲🇽", "label": {"en": "Mexico"}}]}'))]);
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
        foreach (["DELETE FROM contest_guesses WHERE season_id IN (SELECT id FROM contest_seasons WHERE name = '{$p}season')",
                  "DELETE FROM contest_interest WHERE season_id IN (SELECT id FROM contest_seasons WHERE name = '{$p}season')",
                  "DELETE FROM contest_seasons WHERE name = '{$p}season'", "DELETE FROM users WHERE id LIKE '{$p}%'"] as $sql) {
            Database::pdo()->exec($sql);
        }
    }

    public function testOneGuessPerAccountChangeable(): void
    {
        $s = $this->season;
        $this->assertSame('teaser', Contest::phase($s));
        $this->assertSame('new', ContestTeaser::guess($s, self::P . 'u1', null, 'inst-1', 'ip-1', 'b'));
        $this->assertSame('same', ContestTeaser::guess($s, self::P . 'u1', null, 'inst-1', 'ip-1', 'b'));
        $this->assertSame('changed', ContestTeaser::guess($s, self::P . 'u1', null, 'inst-1', 'ip-1', 'c'));
        $this->assertSame('c', ContestTeaser::myGuess($s['id'], self::P . 'u1', null, null));
        $this->assertSame(1, ContestTeaser::counts($s['id'])['total']);
    }

    public function testAGuestGuessesOncePerInstall(): void
    {
        $s = $this->season;
        $this->assertSame('new', ContestTeaser::guess($s, null, 'guest-aaaaaaaa', 'inst-9', 'ip-2', 'a'));
        // A new guest identity on the same install changes that install's guess, it doesn't add one.
        $this->assertSame('changed', ContestTeaser::guess($s, null, 'guest-bbbbbbbb', 'inst-9', 'ip-2', 'b'));
        $this->assertSame(1, ContestTeaser::counts($s['id'])['raw']);
        $this->assertSame('b', ContestTeaser::myGuess($s['id'], null, 'guest-aaaaaaaa', 'inst-9'));
        try { ContestTeaser::guess($s, null, 'guest-cccccccc', null, null, 'd'); $this->fail('a 4th option'); } catch (InvalidArgumentException $e) { $this->assertSame('invalid_option', $e->getMessage()); }
    }

    public function testANetworkCountsAtMostFiveTimes(): void
    {
        $s = $this->season;
        for ($i = 0; $i < 8; $i++) ContestTeaser::guess($s, null, "guest-ip{$i}xxxxx", null, 'same-ip', 'c');
        ContestTeaser::guess($s, null, 'guest-otherxxx', null, 'other-ip', 'a');
        $c = ContestTeaser::counts($s['id']);
        $this->assertSame(9, $c['raw']);
        $this->assertSame(6, $c['total']);
        $this->assertSame(['a' => 1, 'b' => 0, 'c' => 5], $c['counts']);
    }

    public function testTheDraftSeasonShowsOnlyItsTeaserAndNeverTheAnswer(): void
    {
        $s = $this->season;
        $this->assertSame($s['id'], Contest::visibleFor(null)['id'] ?? null, 'a draft season is visible while its teaser runs');
        ContestTeaser::guess($s, self::P . 'u2', null, null, 'ip-3', 'b');
        $ov = Contest::overview(self::P . 'u2', 'en');
        $this->assertSame('teaser', $ov['season']['phase']);
        $this->assertSame('b', $ov['teaser']['myGuess']);
        $this->assertSame('teaserGuessed', $ov['banner']['state']);
        $this->assertNull($ov['season']['prize']);
        $json = json_encode($ov);
        foreach (['teaser_answer', '"answer"', '"correct"'] as $leak) $this->assertStringNotContainsString($leak, $json);
        // The public rules (linked from /join) never show the teaser's season, asked for or not.
        $this->assertNull(Contest::rules(null, 'en')['season']);
        $this->assertNull(Contest::rules($s['id'], 'en')['season']);
        $this->assertNull(Contest::landing('en')['season']);
        // /join (2026-12-10): the headline, the goal and the start, the guess's options; never the answer.
        $lt = Contest::landing('en')['teaser'] ?? null;
        $this->assertSame('One Hilads player wins a 7-day trip', $lt['headline'] ?? null);
        $this->assertSame('2099-02-01', $lt['startDate'] ?? null);
        // Slice 2: /join is the guess, so the three options are there, never which one is right.
        $this->assertCount(3, $lt['options']);
        foreach (['teaser_answer', '"answer"', '"correct"', '"right"', 'Win a week'] as $leak) $this->assertStringNotContainsString($leak, json_encode(Contest::landing('en')));
        $this->assertArrayHasKey('goalPlayers', $ov['season']);
        // "I'm in" then: the banner says so; the reveal confirmed in the past hides the draft season again.
        ContestNotify::register($s['id'], self::P . 'u2');
        $this->assertSame('teaserIn', Contest::overview(self::P . 'u2', 'en')['banner']['state']);
        Database::pdo()->exec("UPDATE contest_seasons SET teaser_answer_confirmed_at = now(), teaser_reveal_at = now() - interval '1 minute' WHERE id = {$s['id']}");
        $this->assertNotSame($s['id'], Contest::visibleFor(null)['id'] ?? null);
    }
}
