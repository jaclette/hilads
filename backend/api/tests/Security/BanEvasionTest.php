<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit M7: a banned member came back with a new guest id, and plan chats checked no ban at all. Local stack
 * only (E2E.php); the bans it writes are removed after.
 */
final class BanEvasionTest extends TestCase
{
    private array $users = [];

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $id) E2E::db("DELETE FROM bans WHERE user_id = '{$id}'");
    }

    private function post(string $guestKey, ?string $token): int
    {
        $h = E2E::hex();
        [$s] = E2E::call('POST', '/api/v1/channels/1/messages', ['guestId' => $guestKey, 'nickname' => 'SecTest', 'content' => 'sec-ban ' . E2E::hex(3),
            'sessionId' => substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12)], $token);
        return $s;
    }

    public function testABannedMemberCantComeBackWithANewGuestId(): void
    {
        [$token, $user] = E2E::member();
        $this->users[] = $user['id'];
        $key = E2E::hex();
        $this->assertLessThan(300, $this->post($key, $token));
        // Banned from the back office by the guest id seen on their message (what moderators click).
        $public = E2E::db("SELECT guest_id FROM messages WHERE user_id = '{$user['id']}' ORDER BY created_at DESC LIMIT 1");
        // What BanRepository::banGuestId now writes: the guest id, and every account behind it.
        E2E::db("INSERT INTO bans (guest_id, reason, created_by, expires_at) VALUES ('{$public}', 'sec test', 'sectest', now() + interval '1 day')");
        E2E::db("INSERT INTO bans (user_id, reason, created_by, expires_at)
                 SELECT DISTINCT user_id, 'sec test', 'sectest', now() + interval '1 day' FROM messages WHERE guest_id = '{$public}' AND user_id IS NOT NULL");
        $this->assertSame(403, $this->post(E2E::hex(), $token), 'a fresh guest id does not help: the account is banned');
    }

    public function testPlanChatsCheckBans(): void
    {
        [$token, $user] = E2E::member();
        $this->users[] = $user['id'];
        $start = time() + 7200;
        [, $e] = E2E::call('POST', '/api/v1/channels/1/events', ['guestId' => E2E::hex(), 'nickname' => 'SecTest',
            'title' => 'Sec ban plan ' . E2E::hex(2), 'starts_at' => $start, 'ends_at' => $start + 3600, 'type' => 'drinks'], $token);
        $eventId = $e['event']['id'] ?? $e['id'];
        E2E::db("INSERT INTO bans (user_id, reason, created_by, expires_at) VALUES ('{$user['id']}', 'sec test', 'sectest', now() + interval '1 day')");
        [$s] = E2E::call('POST', "/api/v1/events/{$eventId}/messages", ['guestId' => E2E::hex(), 'nickname' => 'SecTest', 'content' => 'still here'], $token);
        $this->assertSame(403, $s, 'a plan chat refuses a banned account');
    }

    /** BanRepository itself, against the local database: banning a guest id bans the account behind it. */
    public function testBanningAGuestIdBansItsAccount(): void
    {
        [$token, $user] = E2E::member();
        $this->users[] = $user['id'];
        $this->post(E2E::hex(), $token);
        $public = E2E::db("SELECT guest_id FROM messages WHERE user_id = '{$user['id']}' ORDER BY created_at DESC LIMIT 1");
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        require_once __DIR__ . '/../../src/BanRepository.php';
        BanRepository::banGuestId($public, 'sec test', 'sectest', 1);
        $this->assertSame('1', E2E::db("SELECT count(*) FROM bans WHERE user_id = '{$user['id']}'"), 'the account behind the guest id is banned');
        E2E::db("DELETE FROM bans WHERE guest_id = '{$public}'");
        $this->assertTrue(BanRepository::isBanned(null, null, $user['id']));
    }
}
