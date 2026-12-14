<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * The teaser's full official rules (2026-12-14, owner, App Review 5.3): complete (organiser, Apple, eligibility, free
 * entry, tie-break, the players' goal, the announcement) in every language, and never the answer: each option's name
 * appears exactly once (the list "among A, B and C"), even when the season's fallback prize names it. Local database.
 */
final class ContestTeaserRulesTest extends TestCase
{
    private const P = 'trtest_';

    protected function setUp(): void
    {
        if (E2E::base() === null) $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (glob(__DIR__ . '/../../src/*.php') as $f) if (!class_exists(basename($f, '.php'), false)) require_once $f;
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        if (E2E::base() !== null) $this->cleanup();
    }

    private function cleanup(): void
    {
        Database::pdo()->exec("DELETE FROM contest_seasons WHERE name LIKE '" . self::P . "%'");
    }

    public function testFullRulesNeverNameTheDestination(): void
    {
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO contest_seasons (name, start_date, final_week_start, end_date, status, is_test, teaser_on, teaser_on_at, teaser_reveal_at, teaser, teaser_answer, excluded_countries, fallback_prize_i18n)
                       VALUES (?, '2098-02-01', '2098-02-22', '2098-02-28', 'draft', false, false, now(), now() + interval '20 days', ?::jsonb, 'a', '{\"BR\",\"IT\"}', ?::jsonb)")
            ->execute([self::P . 'season', json_encode(ContestTeaser::parse('{"headline": {"en": "Trip"}, "question": {"en": "Where to?"},
              "options": [{"emoji": "1", "label": {"en": "Atlantis"}}, {"emoji": "2", "label": {"en": "Borduria"}}, {"emoji": "3", "label": {"en": "Carpathia"}}]}')),
              json_encode(['en' => 'a souvenir from Atlantis', 'fr' => 'un souvenir d\'Atlantis'])]);
        $id = (int) $pdo->query("SELECT id FROM contest_seasons WHERE name = '" . self::P . "season'")->fetchColumn();
        $s = Contest::season($id);
        $build = new ReflectionMethod(Contest::class, 'teaserRules');
        foreach (Contest::LOCALES as $l) {
            $b = $build->invoke(null, $s, $l)['body'];
            foreach (['## 1. Organiser', 'organised by Jacques Huynh, an individual', 'Apple Inc. and Google LLC are not sponsors', '18 or older', 'Brazil and Italy', 'No purchase',
                      'Tie-break', 'players\' goal', 'How the winner is announced', 'among Atlantis, Borduria and Carpathia'] as $must) {
                $this->assertStringContainsString($must, $b, "$l: $must");
            }
            foreach (['Atlantis', 'Borduria', 'Carpathia'] as $lab) $this->assertSame(1, substr_count($b, $lab), "$l: $lab once");
            $this->assertStringContainsString('a souvenir from the destination country', $b);
            $this->assertStringNotContainsString('{{', $b, "$l: a token left");
        }
        $this->assertNotNull($s);
    }
}
