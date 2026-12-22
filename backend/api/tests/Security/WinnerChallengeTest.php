<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';
require_once __DIR__ . '/../../src/AnalyticsService.php';

/**
 * The day's winner sets a challenge (WinnerChallenge, 2026-12-22). Pure rules always; the whole flow on the local
 * stack (E2E.php): the right at the close (internal account and ties), the handover to the runner-up, the 14-day
 * cooldown, sending, asking for another idea, approving (the planned challenge moves, no points). Its rows are deleted.
 */
final class WinnerChallengeTest extends TestCase
{
    private array $users = [];
    private array $challenges = [];
    private ?string $settingBefore = null;

    public function testPickSkipsExcludedAndZeroVotes(): void
    {
        $rows = DailyResults::rankProofs([
            ['id' => 'a', 'user_id' => 'u1', 'vote_count' => 5, 'created_at' => '2026-12-23 10:00:00+00'],
            ['id' => 'b', 'user_id' => 'u2', 'vote_count' => 5, 'created_at' => '2026-12-23 09:00:00+00'],
            ['id' => 'c', 'user_id' => 'u3', 'vote_count' => 0, 'created_at' => '2026-12-23 08:00:00+00'],
        ]);
        $this->assertSame('b', WinnerChallenge::pick($rows, [])['id'], 'a tie goes to the earliest post');
        $this->assertSame('a', WinnerChallenge::pick($rows, ['u2' => true])['id']);
        $this->assertNull(WinnerChallenge::pick($rows, ['u1' => true, 'u2' => true]), 'no like, no win');
    }

    public function testValidate(): void
    {
        $this->assertSame(['The view from your door.', 'local_find', null], WinnerChallenge::validate(['text' => ' The view  from your door. ', 'theme' => 'local_find']));
        $this->assertSame('invalid_text', WinnerChallenge::validate(['text' => str_repeat('a', 61), 'theme' => 'taste'])[2]);
        $this->assertSame('invalid_theme', WinnerChallenge::validate(['text' => 'ok', 'theme' => 'nope'])[2]);
    }

    public function testEveryLocaleHasEveryPush(): void
    {
        $keys = array_keys(WinnerText::catalog()['en']);
        foreach (DailyI18n::LOCALES as $l) {
            $this->assertSame($keys, array_keys(WinnerText::catalog()[$l] ?? []), $l);
        }
        $this->assertStringContainsString('{date}', WinnerText::catalog()['fr']['push_scheduled']);
        $this->assertSame('December 26', WinnerText::date('2026-12-26', 'en'));
        $this->assertSame('12月26日', WinnerText::date('2026-12-26', 'ja'));
    }

    public function testFlowOnTheLocalStack(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $pdo = Database::pdo();
        $this->settingBefore = AppConfig::settings()[WinnerChallenge::SETTING] ?? null;

        [$ta, $a] = E2E::member();   // most liked, but internal
        [$tb, $b] = E2E::member();   // ties with C, posted first: the winner
        [$tc, $c] = E2E::member();   // the runner-up
        $this->users = [$a['id'], $b['id'], $c['id']];
        E2E::db("UPDATE users SET is_review = true WHERE id = '{$a['id']}'");

        // A closed day far in the past (no real challenge there), and a planned day after it.
        $win = '2031-03-04'; $target = '2031-03-07';
        $pdo->prepare("DELETE FROM daily_challenges WHERE challenge_date IN (?, ?, ?)")->execute([$win, $target, '2031-03-08']);
        $cid = 'wtest_closed_day';
        $planned = 'wtest_planned_day';
        Cache::forget('daily_challenge_v2_' . $win);
        $this->challenges = [$cid, $planned];
        $pdo->prepare("INSERT INTO daily_challenges (id, challenge_date, text_i18n, status, theme) VALUES (?, ?, '{\"en\":\"Test day\"}', 'published', 'taste')")->execute([$cid, $win]);
        $pdo->prepare("INSERT INTO daily_challenges (id, challenge_date, text_i18n, status, theme) VALUES (?, ?, '{\"en\":\"Planned\"}', 'scheduled', 'sip')")->execute([$planned, $target]);
        $ins = $pdo->prepare("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status, vote_count, created_at) VALUES (?, ?, ?, 'https://x/p.jpg', 'approved', ?, ?)");
        $ins->execute(['wp_a' . $cid, $cid, $a['id'], 9, '2031-03-04 05:00:00+00']);
        $ins->execute(['wp_b' . $cid, $cid, $b['id'], 4, '2031-03-04 06:00:00+00']);
        $ins->execute(['wp_c' . $cid, $cid, $c['id'], 4, '2031-03-04 07:00:00+00']);
        $pdo->prepare("INSERT INTO winner_days (win_date, target_date) VALUES (?, ?) ON CONFLICT (win_date) DO UPDATE SET target_date = EXCLUDED.target_date")->execute([$win, $target]);

        $now = new DateTimeImmutable('2031-03-05 03:00:00+00');
        AppConfig::saveSetting(WinnerChallenge::SETTING, '0', 'test');
        $this->assertSame('off', WinnerChallenge::atClose($win, $now)['status']);
        AppConfig::saveSetting(WinnerChallenge::SETTING, '1', 'test');
        $r = WinnerChallenge::atClose($win, $now);
        $this->assertSame(['status' => 'awarded', 'user' => $b['id']], $r, 'A is internal; B ties C and posted first');
        $this->assertSame('already', WinnerChallenge::atClose($win, $now)['status']);

        // B lets it pass: the runner-up C gets it.
        WinnerChallenge::sweep(new DateTimeImmutable('2031-03-06 04:00:00+00'));
        $this->assertSame('lapsed', E2E::db("SELECT status FROM winner_rights WHERE win_date = '{$win}' AND place = 1"));
        $right = E2E::db("SELECT id FROM winner_rights WHERE win_date = '{$win}' AND place = 2 AND user_id = '{$c['id']}' AND status = 'open'");
        $this->assertNotSame('', (string) $right);
        $pdo->prepare("UPDATE winner_rights SET deadline_at = now() + interval '1 day' WHERE id = ?")->execute([$right]);

        // The app: C sees the right, sends too long then a good one; the admin asks for another idea; C sends again.
        [$s, $st] = E2E::call('GET', '/api/v1/daily/winner', null, $tc);
        $this->assertSame(200, $s);
        $this->assertSame('open', $st['right']['status']);
        $this->assertTrue($st['right']['celebrate']);
        [$s] = E2E::call('POST', '/api/v1/daily/winner/seen', ['id' => $right], $tc);
        $this->assertFalse(E2E::call('GET', '/api/v1/daily/winner', null, $tc)[1]['right']['celebrate']);
        [$s] = E2E::call('POST', '/api/v1/daily/winner/challenge', ['id' => $right, 'theme' => 'taste', 'text' => str_repeat('x', 61)], $tc);
        $this->assertSame(422, $s);
        [$s] = E2E::call('POST', '/api/v1/daily/winner/challenge', ['id' => $right, 'theme' => 'taste', 'text' => 'Your breakfast plate.'], $tb);
        $this->assertSame(404, $s, "B can't use C's right");
        [$s, $st] = E2E::call('POST', '/api/v1/daily/winner/challenge', ['id' => $right, 'theme' => 'taste', 'text' => 'Your breakfast plate.'], $tc);
        $this->assertSame(201, $s);
        $this->assertSame('sent', $st['right']['status']);
        $pid = E2E::db("SELECT id FROM daily_proposals WHERE right_id = '{$right}' AND status = 'pending'");
        $this->assertSame([], array_filter(DailyProposals::listPending(), fn ($p) => $p['id'] === $pid), 'not in the players\' list');
        WinnerChallenge::askAgain($pid, 'Something people can shoot outdoors?');
        $st = E2E::call('GET', '/api/v1/daily/winner', null, $tc)[1];
        $this->assertSame('redo', $st['right']['status']);
        $this->assertSame('Something people can shoot outdoors?', $st['right']['message']);
        [$s] = E2E::call('POST', '/api/v1/daily/winner/challenge', ['id' => $right, 'theme' => 'local_find', 'text' => 'The view from your front door.'], $tc);
        $this->assertSame(201, $s);
        $pid = E2E::db("SELECT id FROM daily_proposals WHERE right_id = '{$right}' AND status = 'pending'");

        // Approve (no API key in tests: English only): on the target date, the planned one moved, credited, a winner's.
        [$ch, , $moved] = WinnerChallenge::approve($pid, 'The view from your front door.', 'local_find');
        $this->challenges[] = $ch['id'];
        $this->assertSame($target, (string) $ch['challenge_date']);
        $this->assertSame($moved, E2E::db("SELECT challenge_date::text FROM daily_challenges WHERE id = '{$planned}'"));
        $this->assertGreaterThan($target, $moved);
        $this->assertSame($c['id'], E2E::db("SELECT proposed_by_user_id FROM daily_challenges WHERE id = '{$ch['id']}'"));
        $this->assertTrue(WinnerChallenge::isWinnerChallenge($ch['id']));
        $this->assertSame('winner', DailyChallengeRepository::credit($ch['id'], $c['id'])['kind']);
        $this->assertSame('approved', E2E::db("SELECT status FROM winner_rights WHERE id = '{$right}'"));

        // 14 days: C can't win the next planned day; B (who let it pass) can't either.
        $this->assertArrayHasKey($c['id'], array_flip(array_map('strval', $pdo->query("SELECT DISTINCT user_id FROM winner_rights WHERE win_date >= '2031-03-10'::date - 14")->fetchAll(PDO::FETCH_COLUMN))));
    }

    public function testPreviewWritesNothingToTheResults(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $this->settingBefore = AppConfig::settings()[WinnerChallenge::SETTING] ?? null;
        $previewBefore = AppConfig::settings()[WinnerChallenge::PREVIEW] ?? null;
        [$tp, $p] = E2E::member();
        [$to] = E2E::member();
        $this->users = [$p['id']];
        $name = E2E::db("SELECT username FROM users WHERE id = '{$p['id']}'");
        $rights = E2E::db("SELECT count(*) FROM winner_rights");
        $props  = E2E::db("SELECT count(*) FROM daily_proposals");
        try {
            WinnerChallenge::addPreview('@' . $name, 'test');
            $st = E2E::call('GET', '/api/v1/daily/winner', null, $tp)[1];
            $this->assertSame('preview', $st['right']['id']);
            $this->assertTrue($st['right']['preview']);
            $this->assertTrue($st['right']['celebrate']);
            $this->assertNull(E2E::call('GET', '/api/v1/daily/winner', null, $to)[1]['right'], 'only the listed account');
            E2E::call('POST', '/api/v1/daily/winner/seen', ['id' => 'preview'], $tp);
            $this->assertFalse(E2E::call('GET', '/api/v1/daily/winner', null, $tp)[1]['right']['celebrate']);
            [$s] = E2E::call('POST', '/api/v1/daily/winner/challenge', ['id' => 'preview', 'theme' => 'taste', 'text' => str_repeat('x', 61)], $tp);
            $this->assertSame(422, $s);
            [$s, $st] = E2E::call('POST', '/api/v1/daily/winner/challenge', ['id' => 'preview', 'theme' => 'taste', 'text' => 'Your breakfast plate.'], $tp);
            $this->assertSame(201, $s);
            $this->assertSame('sent', $st['right']['status']);
            [$s] = E2E::call('POST', '/api/v1/daily/winner/challenge', ['id' => 'preview', 'theme' => 'taste', 'text' => 'Nope.'], $to);
            $this->assertSame(404, $s);
            $this->assertSame($rights, E2E::db("SELECT count(*) FROM winner_rights"));
            $this->assertSame($props, E2E::db("SELECT count(*) FROM daily_proposals"));
            $this->assertArrayHasKey('switch', WinnerChallenge::armed());
        } finally {
            AppConfig::saveSetting(WinnerChallenge::PREVIEW, $previewBefore ?? '{}', 'test');
        }
    }

    protected function tearDown(): void
    {
        if ($this->challenges === [] && $this->users === []) {
            return;
        }
        $pdo = Database::pdo();
        foreach ($this->users as $id) {
            foreach (["DELETE FROM daily_proposals WHERE user_id = ?", "DELETE FROM winner_rights WHERE user_id = ?",
                      "DELETE FROM daily_proofs WHERE user_id = ?", "UPDATE users SET is_review = false WHERE id = ?"] as $sql) {
                $pdo->prepare($sql)->execute([$id]);
            }
        }
        foreach ($this->challenges as $id) {
            $pdo->prepare("DELETE FROM daily_challenges WHERE id = ?")->execute([$id]);
        }
        $pdo->exec("DELETE FROM winner_days WHERE win_date = '2031-03-04'");
        AppConfig::saveSetting(WinnerChallenge::SETTING, $this->settingBefore ?? '0', 'test');
    }
}
