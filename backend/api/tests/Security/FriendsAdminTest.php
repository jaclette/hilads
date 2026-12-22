<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';
require_once __DIR__ . '/../../src/FriendRequestRepository.php';
require_once __DIR__ . '/../../src/AnalyticsService.php';

/**
 * Friends (2026-12-22): a friend request keeps the screen it was sent from (source: a short key, anything else
 * dropped; older apps send none), and Admin › Friends counts real friendships only, @jaclette apart, internal
 * accounts out. Local stack (E2E.php); its requests and friendships are deleted afterwards.
 */
final class FriendsAdminTest extends TestCase
{
    private array $ids = [];

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
    }

    protected function tearDown(): void
    {
        foreach ($this->ids as $id) Database::pdo()->prepare("UPDATE users SET is_review = false WHERE id = ?")->execute([$id]);
        foreach ($this->ids as $id) {
            foreach (["DELETE FROM friend_requests WHERE sender_id = ? OR receiver_id = ?", "DELETE FROM user_friends WHERE user_id = ? OR friend_id = ?",
                      "DELETE FROM notifications WHERE user_id = ? AND ? <> ''"] as $sql) {
                Database::pdo()->prepare($sql)->execute([$id, $id]);
            }
        }
    }

    public function testSourceAndAdminCounts(): void
    {
        [$ta, $a] = E2E::member();
        [$tb, $b] = E2E::member();
        [$tc, $c] = E2E::member();
        [, $d] = E2E::member();
        $this->ids = [$a['id'], $b['id'], $c['id'], $d['id']];

        // A → B from the likes list: the key is kept.
        [$s, $j] = E2E::call('POST', "/api/v1/users/{$b['id']}/friends", ['source' => 'likes'], $ta);
        $this->assertSame(201, $s);
        $this->assertSame('likes', E2E::db("SELECT source FROM friend_requests WHERE id = '{$j['request']['id']}'"));
        // C → A with a junk key, and B → C with no body (an older app): no source.
        [$s, $j2] = E2E::call('POST', "/api/v1/users/{$a['id']}/friends", ['source' => "x'); DROP"], $tc);
        $this->assertSame(201, $s);
        $this->assertSame('', E2E::db("SELECT coalesce(source, '') FROM friend_requests WHERE id = '{$j2['request']['id']}'"));
        [$s] = E2E::call('POST', "/api/v1/users/{$c['id']}/friends", null, $tb);
        $this->assertSame(201, $s);

        // B accepts A's request; D is a contest tester (internal) and becomes C's friend: left out.
        [$s] = E2E::call('POST', "/api/v1/friend-requests/{$j['request']['id']}/accept", [], $tb);
        $this->assertSame(200, $s);
        // D is internal: the store review flag is one of AnalyticsService::internalIds' rules.
        E2E::db("UPDATE users SET is_review = true WHERE id = '{$d['id']}'");
        FriendRequestRepository::insertFriendship($c['id'], $d['id']);

        $today = AdminFriends::today();
        $ds = AdminFriends::dayStart($today);
        $de = AdminFriends::dayStart(gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") + 86400));
        $mine = fn (array $rows, string $k1, string $k2): array => array_values(array_filter($rows,
            fn ($r) => in_array($r[$k1], $this->ids, true) || in_array($r[$k2], $this->ids, true)));

        $fs = array_values(array_filter(AdminFriends::friendships($ds, $de), fn ($f) => in_array($f['a']['id'], $this->ids, true)));
        $this->assertCount(1, $fs, 'A-B only; C-D has an internal account');
        $this->assertSame('likes', $fs[0]['source']);
        $this->assertSame('new_new', $fs[0]['mix']);
        $this->assertSame('real', $fs[0]['kind']);

        $rq = $mine(AdminFriends::requests($ds, $de), 'sender_id', 'receiver_id');
        $this->assertCount(3, $rq);
        $by = array_count_values(array_column($rq, 'status'));
        $this->assertSame(1, $by['accepted'] ?? 0);
        $this->assertSame(2, $by['pending'] ?? 0);
        $this->assertSame(1, count(array_filter($rq, fn ($r) => $r['acc_in'])));
        // Badge: 3 requests sent + 1 friendship made (C-D: internal, not counted).
        $this->assertGreaterThanOrEqual(4, AdminFriends::countSinceSeen(gmdate('Y-m-d H:i:sP', time() - 600)));
        $dash = AdminFriends::dashboard();
        $this->assertArrayNotHasKey('error', $dash);
    }
}
