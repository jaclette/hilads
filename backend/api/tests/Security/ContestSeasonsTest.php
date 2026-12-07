<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Seasons lifecycle (2026-12-01): duplicate keeps the content and rules and none of the players; delete only for a
 * season nobody played and never a file another season uses; archive hides from the apps; an ended season gives way
 * to any running one of its kind; overlapping real seasons are refused. Local database only (E2E.php).
 */
final class ContestSeasonsTest extends TestCase
{
    private string $p;
    private array $ids = [];

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (['Cache', 'DailyClock', 'Scoring', 'DailyResults', 'Contest', 'R2Uploader', 'ContestSeasons'] as $c) {
            require_once __DIR__ . '/../../src/' . $c . '.php';
        }
        $this->p = 'cs' . E2E::hex(3);
    }

    protected function tearDown(): void
    {
        if (!isset($this->p)) return;   // skipped in setUp (no local stack): nothing was created
        foreach ($this->ids as $id) {
            E2E::db("DELETE FROM contest_admin_log WHERE season_id = {$id}");
            E2E::db("DELETE FROM contest_seasons WHERE id = {$id}");
        }
        E2E::db("DELETE FROM users WHERE id LIKE '{$this->p}%'");
    }

    private function season(string $status, string $start, string $end, bool $test = true, string $photos = '[]'): int
    {
        $id = (int) E2E::db("INSERT INTO contest_seasons (name, status, is_test, start_date, final_week_start, end_date, photos)
                             VALUES ('{$this->p} {$status}', '{$status}', {$this->bool($test)}, '{$start}', '{$start}', '{$end}', '{$photos}'::jsonb) RETURNING id");
        $this->ids[] = $id;
        return $id;
    }

    private function bool(bool $b): string { return $b ? 'true' : 'false'; }

    public function testDuplicateKeepsContentAndRulesNotPlayers(): void
    {
        $src = $this->season('ended', '2026-01-01', '2026-01-10', true, '[{"url":"https://media.test/contest/aaaaaaaaaaaaaaaaaaaaaaaa.jpg","caption":"c"}]');
        E2E::db("INSERT INTO contest_rules (season_id, locale, body) VALUES ({$src}, 'en', 'Rules EN'), ({$src}, 'fr', 'Règles FR')");
        E2E::db("INSERT INTO users (id, email, display_name, created_at, updated_at) VALUES ('{$this->p}u1', '{$this->p}@example.test', 'X', 1, 1)");
        E2E::db("INSERT INTO contest_participants (season_id, user_id, age_confirmed, country, rules_accepted_at) VALUES ({$src}, '{$this->p}u1', true, 'VN', now())");
        $dup = ContestSeasons::duplicate($src);
        $this->ids[] = $dup;
        $this->assertSame('draft', E2E::db("SELECT status FROM contest_seasons WHERE id = {$dup}"));
        $this->assertSame(E2E::db("SELECT photos::text FROM contest_seasons WHERE id = {$src}"), E2E::db("SELECT photos::text FROM contest_seasons WHERE id = {$dup}"));
        $this->assertSame('en,fr', E2E::db("SELECT string_agg(locale, ',' ORDER BY locale) FROM contest_rules WHERE season_id = {$dup}"));
        $this->assertSame('0', E2E::db("SELECT count(*) FROM contest_participants WHERE season_id = {$dup}"));
        // The file is shared: deleting the copy keeps it (the original still shows it).
        $plan = ContestSeasons::deletionPlan($dup);
        $this->assertTrue($plan['allowed']);
        $this->assertSame([], $plan['files']);
        $this->assertSame(1, $plan['sharedFiles']);
        // The original had a player: it can't be deleted, only archived.
        $this->assertFalse(ContestSeasons::deletionPlan($src)['allowed']);
        ContestSeasons::delete($dup);
        $this->ids = array_values(array_diff($this->ids, [$dup]));
        $this->assertSame('0', E2E::db("SELECT count(*) FROM contest_seasons WHERE id = {$dup}"));
        $this->assertSame('1', E2E::db("SELECT count(*) FROM contest_seasons WHERE id = {$src}"));
    }

    public function testArchivedAndSupersededSeasonsAreHiddenFromTheApps(): void
    {
        $today = DailyClock::currentDate();
        $ended = $this->season('ended', date('Y-m-d', strtotime($today . ' -10 days')), date('Y-m-d', strtotime($today . ' -2 days')));
        E2E::db("INSERT INTO users (id, email, display_name, created_at, updated_at) VALUES ('{$this->p}t', '{$this->p}t@example.test', 'T', 1, 1)");
        E2E::db("INSERT INTO contest_testers (season_id, user_id) VALUES ({$ended}, '{$this->p}t')");
        $this->assertSame($ended, (int) (Contest::visibleFor("{$this->p}t")['id'] ?? 0), 'an ended season shows its winner screen');
        // A new test season, published but paused: the ended one no longer comes back.
        $next = $this->season('running', date('Y-m-d', strtotime($today . ' +5 days')), date('Y-m-d', strtotime($today . ' +20 days')));
        E2E::db("UPDATE contest_seasons SET paused = true WHERE id = {$next}");
        // (Whatever real season the local database has may show instead; never the superseded test season.)
        $this->assertNotSame($ended, (int) (Contest::visibleFor("{$this->p}t")['id'] ?? 0));
        E2E::db("DELETE FROM contest_seasons WHERE id = {$next}");
        $this->assertSame($ended, (int) (Contest::visibleFor("{$this->p}t")['id'] ?? 0), 'back once the new season is gone');
        ContestSeasons::archive($ended);
        $this->assertNotSame($ended, (int) (Contest::visibleFor("{$this->p}t")['id'] ?? 0), 'archived: hidden');
    }

    public function testOverlappingRealSeasonsAreRefused(): void
    {
        $a = $this->season('ended', '2031-03-01', '2031-03-20', false);
        $this->assertSame("{$this->p} ended", ContestSeasons::overlapping(null, '2031-03-15', '2031-04-10', false));
        $this->assertNull(ContestSeasons::overlapping(null, '2031-03-21', '2031-04-10', false));
        $this->assertNull(ContestSeasons::overlapping(null, '2031-03-15', '2031-04-10', true), 'a test season may overlap');
        $this->assertNull(ContestSeasons::overlapping($a, '2031-03-01', '2031-03-25', false), 'a season never overlaps itself');
    }
}
