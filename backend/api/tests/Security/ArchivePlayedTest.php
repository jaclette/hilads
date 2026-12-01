<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * All challenges (2026-12-01): the archive says per challenge whether I played it (myStatus) and, on its first page,
 * how many challenges I played (collection.played). A guest gets neither. Local stack only (E2E.php).
 */
final class ArchivePlayedTest extends TestCase
{
    private array $proofs = [];

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->proofs as $id) E2E::db("DELETE FROM daily_proofs WHERE id = '{$id}'");
    }

    public function testMyStatusAndCollectionForAMemberNothingForAGuest(): void
    {
        [$token, $user] = E2E::member();
        $date = (string) E2E::db("SELECT challenge_date::text FROM daily_challenges WHERE status = 'published' AND challenge_date < current_date ORDER BY challenge_date DESC LIMIT 1");
        $this->assertNotSame('', $date, 'a past published challenge is needed locally');
        $cid  = (string) E2E::db("SELECT id FROM daily_challenges WHERE challenge_date = '{$date}' AND status = 'published' LIMIT 1");
        $pid  = 'ap' . E2E::hex(7);
        $this->proofs[] = $pid;
        E2E::db("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status, created_at, updated_at)
                 VALUES ('{$pid}', '{$cid}', '{$user['id']}', 'https://example.test/p.jpg', 'approved', now(), now())");
        E2E::db("DELETE FROM rate_limit_buckets");

        [$s, $j] = E2E::call('GET', '/api/v1/daily/archive?scope=world&limit=30', null, $token);
        $this->assertSame(200, $s);
        $byDate = array_column(array_map(static fn($i) => ['d' => $i['challenge']['date'], 'm' => $i['myStatus']], $j['items']), 'm', 'd');
        $this->assertSame('approved', $byDate[$date] ?? null, 'the challenge I played says approved');
        $this->assertCount(1, array_filter($byDate), 'only that one');
        $this->assertSame(1, $j['collection']['played'] ?? null);

        [, $page2] = E2E::call('GET', "/api/v1/daily/archive?scope=world&limit=5&before={$date}", null, $token);
        $this->assertArrayNotHasKey('collection', $page2, 'the count comes with the first page only');

        [, $guest] = E2E::call('GET', '/api/v1/daily/archive?scope=world&limit=30');
        $this->assertSame([], array_filter(array_column($guest['items'], 'myStatus')));
        $this->assertArrayNotHasKey('collection', $guest);
    }
}
