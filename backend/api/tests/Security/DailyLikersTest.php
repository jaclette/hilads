<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Who liked a photo (2026-12-21): anyone may see the list, newest first, with the viewer marked (isMe) and their
 * wave state; blocked people (either direction), deleted accounts and banned accounts (by account or by device)
 * left out. DailyVotes::likers on fixtures written into the LOCAL database (E2E.php), removed afterwards.
 */
final class DailyLikersTest extends TestCase
{
    private const P = 'lktest_';

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        require_once __DIR__ . '/../../src/BlockRepository.php';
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
        foreach (["DELETE FROM blocks WHERE blocker_user_id LIKE '{$p}%' OR blocked_user_id LIKE '{$p}%'",
                  "DELETE FROM bans WHERE user_id LIKE '{$p}%' OR guest_id LIKE '{$p}%'",
                  "DELETE FROM waves WHERE from_user_id LIKE '{$p}%'",
                  "DELETE FROM daily_votes WHERE voter_user_id LIKE '{$p}%'",
                  "DELETE FROM daily_proofs WHERE user_id LIKE '{$p}%'",
                  "DELETE FROM daily_challenges WHERE id LIKE '{$p}%'",
                  "DELETE FROM users WHERE id LIKE '{$p}%'"] as $sql) {
            Database::pdo()->exec($sql);
        }
    }

    public function testListRules(): void
    {
        $pdo = Database::pdo();
        $p = self::P;
        $pdo->exec("INSERT INTO daily_challenges (id, text_i18n, challenge_date, status) VALUES ('{$p}c', '{\"en\":\"LK test\"}'::jsonb, '2020-03-01', 'published')");
        foreach (['author', 'me', 'friend', 'old', 'blocked', 'blocker', 'gone', 'banned', 'bandev'] as $id) {
            $pdo->prepare("INSERT INTO users (id, username, display_name, guest_id, created_at, updated_at) VALUES (?, ?, ?, ?, 1577836800, 1577836800)")
                ->execute([$p . $id, $p . $id, $id, $p . 'g_' . $id]);
        }
        $pdo->exec("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status, created_at, approved_at)
                    VALUES ('{$p}proof', '{$p}c', '{$p}author', 'https://media.test/x.jpg', 'approved', now(), now())");
        // Oldest first: old, friend, me ... banned (newest).
        foreach (['old', 'friend', 'me', 'blocked', 'blocker', 'gone', 'banned', 'bandev'] as $i => $id) {
            $pdo->prepare("INSERT INTO daily_votes (challenge_id, proof_id, voter_user_id, vote_slot, created_at) VALUES (?, ?, ?, 1, now() - make_interval(mins => ?))")
                ->execute([$p . 'c', $p . 'proof', $p . $id, 100 - $i]);
        }
        $pdo->exec("UPDATE users SET deleted_at = now() WHERE id = '{$p}gone'");
        $pdo->exec("INSERT INTO bans (user_id, reason, created_by) VALUES ('{$p}banned', 'lk test', 'lktest')");
        $pdo->exec("INSERT INTO bans (guest_id, reason, created_by) VALUES ('{$p}g_bandev', 'lk test', 'lktest')");
        BlockRepository::create($p . 'me', null, $p . 'blocked', null);
        BlockRepository::create($p . 'blocker', null, $p . 'me', null);
        $pdo->exec("INSERT INTO waves (from_user_id, to_user_id, wave_day, is_back, source) VALUES ('{$p}me', '{$p}friend', current_date, false, 'members')");

        $blocks = array_map('strval', BlockRepository::getBidirectional($p . 'me', null)['user_ids'] ?? []);
        $r = DailyVotes::likers($p . 'proof', $p . 'me', $blocks);
        $this->assertSame([$p . 'me', $p . 'friend', $p . 'old'], array_column($r['items'], 'id'), 'newest first; blocked, deleted and banned left out');
        $this->assertSame(3, $r['total']);
        $this->assertTrue($r['items'][0]['isMe'], 'my own like is marked');
        $this->assertFalse($r['items'][1]['isMe']);
        $this->assertSame('sent', $r['items'][1]['wave'], 'I already waved at friend');
        $this->assertSame('none', $r['items'][2]['wave']);

        // A guest sees the same people (no blocks of their own), never marked, no waves.
        $g = DailyVotes::likers($p . 'proof', null, []);
        $this->assertSame([$p . 'blocker', $p . 'blocked', $p . 'me', $p . 'friend', $p . 'old'], array_column($g['items'], 'id'));
        $this->assertSame([false], array_values(array_unique(array_column($g['items'], 'isMe'))));
    }
}
