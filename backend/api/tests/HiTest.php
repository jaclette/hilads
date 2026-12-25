<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Hi.php';
require_once __DIR__ . '/../src/NotificationRepository.php';

/** The header Hi icon: a number for conversations waiting for me, a dot for channel chatter, mutes count nothing. */
final class HiTest extends TestCase
{
    private function dm(string $id, int $unread): array { return ['conversationId' => $id, 'unread' => $unread]; }
    private function plan(string $id, int $unread): array { return ['channelId' => $id, 'unread' => $unread]; }

    public function testNothingWhenAllIsRead(): void
    {
        $t = Hi::tally([$this->dm('a', 0)], [$this->plan('p', 0)], ['unread' => 0, 'mentions' => 0], ['unread' => 0, 'mentions' => 0], 20, []);
        $this->assertSame(0, $t['count']);
        $this->assertFalse($t['dot']);
    }

    public function testNumberIsTheSumOfTheHiScreenNumbers(): void
    {
        // 2026-12-25 (owner): the icon is the sum of what the Hi screen shows (was one per conversation).
        $t = Hi::tally([$this->dm('a', 5), $this->dm('b', 0)], [$this->plan('p', 4)], ['unread' => 9, 'mentions' => 2], ['unread' => 0, 'mentions' => 0], 20, []);
        $this->assertSame(11, $t['count']);   // 5 in the DM + 4 in the plan + 2 mentions in the city
        $this->assertTrue($t['dot']);
    }

    public function testChannelMessagesOnlyLightTheDot(): void
    {
        $t = Hi::tally([], [], ['unread' => 12, 'mentions' => 0], ['unread' => 3, 'mentions' => 0], 20, []);
        $this->assertSame(0, $t['count']);
        $this->assertTrue($t['dot']);
    }

    public function testMutedChatsNeverCount(): void
    {
        $muted = array_flip(['dm:a', 'event:p', 'city_20', 'world']);
        $t = Hi::tally([$this->dm('a', 2)], [$this->plan('p', 1)], ['unread' => 5, 'mentions' => 1], ['unread' => 5, 'mentions' => 1], 20, $muted);
        $this->assertSame(0, $t['count']);
        $this->assertFalse($t['dot']);
        $this->assertTrue($t['city']['muted']);
    }

    /** The bubbles row (2026-12-01): here now first, then just landed; never me, never twice, 10 at most. */
    public function testBubblesOrderAndCap(): void
    {
        $m = static fn(string $id) => ['id' => $id, 'displayName' => "u{$id}", 'photo' => null];
        $here = array_map($m, ['me', 'a', 'b']);
        $landed = array_map($m, ['b', 'n1', 'n2']);
        $r = Hi::bubbles($here, $landed, 'me');
        $this->assertSame(['a', 'b', 'n1', 'n2'], array_column($r['list'], 'id'));
        $this->assertSame([true, true, false, false], array_column($r['list'], 'here'));
        $this->assertSame([false, false, true, true], array_column($r['list'], 'new'));
        $this->assertFalse($r['more']);

        $many = Hi::bubbles(array_map($m, range(1, 8)), array_map($m, range(20, 25)), null);
        $this->assertCount(10, $many['list']);
        $this->assertTrue($many['more']);
    }

    public function testTargets(): void
    {
        foreach (['city_20', 'world', 'event:abcdef0123456789', 'dm:3f2a'] as $ok) $this->assertMatchesRegularExpression(Hi::TARGET, $ok);
        foreach (['city_x', 'dm:', 'event:a b', 'everything'] as $bad) $this->assertDoesNotMatchRegularExpression(Hi::TARGET, $bad);
    }

    public function testMuteTargetOfEachChatNotification(): void
    {
        $this->assertSame('dm:c1', NotificationRepository::muteTarget('dm_message', ['conversationId' => 'c1']));
        $this->assertSame('event:e1', NotificationRepository::muteTarget('event_message', ['eventId' => 'e1']));
        $this->assertSame('city_20', NotificationRepository::muteTarget('channel_message', ['channelId' => 20]));
        $this->assertSame('city_20', NotificationRepository::muteTarget('city_here', ['channelId' => '20']));
        $this->assertSame('world', NotificationRepository::muteTarget('mention', ['channelId' => 'world']));
        $this->assertSame('event:e1', NotificationRepository::muteTarget('mention', ['eventId' => 'e1', 'channelId' => 20]));
        $this->assertNull(NotificationRepository::muteTarget('mention', ['challengeId' => 'x', 'channelId' => 20]));
        $this->assertNull(NotificationRepository::muteTarget('daily_result', ['channelId' => 20]));
    }
}
