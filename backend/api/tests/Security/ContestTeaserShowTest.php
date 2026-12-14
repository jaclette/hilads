<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * The teaser's entrances (2026-12-14, owner): "Show in app" off drops the Today banner and the Trip tab (entrances false)
 * but keeps the teaser itself (/trip, /join's cards); the rules never name the destination while the answer is secret,
 * even with "Teaser on" off. Local database.
 */
final class ContestTeaserShowTest extends TestCase
{
    private const P = 'tstest_';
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
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, final_week_start, end_date, status, is_test, teaser_on, teaser_on_at, teaser_reveal_at, teaser, teaser_answer)
                       VALUES (?, '2099-02-01', '2099-02-22', '2099-02-28', 'draft', false, true, now(), now() + interval '20 days', ?::jsonb, 'a')")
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
        foreach (["DELETE FROM contest_guesses WHERE season_id IN (SELECT id FROM contest_seasons WHERE name = '{$p}season')",
                  "DELETE FROM contest_seasons WHERE name = '{$p}season'"] as $sql) {
            Database::pdo()->exec($sql);
        }
    }

    private function set(string $sql): void
    {
        Database::pdo()->exec("UPDATE contest_seasons SET {$sql} WHERE id = {$this->season['id']}");
    }

    public function testShownByDefault(): void
    {
        $o = Contest::overview(null, 'en');
        $this->assertSame($this->season['id'], $o['season']['id']);
        $this->assertTrue($o['season']['tab']['entrances']);
        $this->assertNotNull($o['banner']);
    }

    public function testHiddenKeepsTheTeaserButNotItsEntrances(): void
    {
        $this->set('teaser_show = false');
        $o = Contest::overview(null, 'en');
        $this->assertSame('teaser', $o['season']['phase']);
        $this->assertFalse($o['season']['tab']['entrances']);
        $this->assertNull($o['banner']);
        $this->assertCount(3, $o['teaser']['options']);
        $this->assertCount(3, Contest::landing('en')['teaser']['options']);
        $this->assertSame('teaser', Contest::phase(Contest::season($this->season['id'])));
    }

    public function testRulesStaySecretWithTheTeaserOff(): void
    {
        $this->set('teaser_on = false');
        $this->assertTrue(Contest::rules($this->season['id'], 'en')['teaser'] ?? false);
        $this->assertTrue(Contest::rules(null, 'de')['teaser'] ?? false);
    }
}
