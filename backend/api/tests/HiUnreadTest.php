<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Hi unread rules (owner, 2026-12-25): shared answers count once, where written, read once seen in either chat. */
final class HiUnreadTest extends TestCase
{
    private const FALLBACK = 0;
    private function row(string $channel, int $at, ?string $thread = null, ?string $writtenIn = null): array
    {
        return ['channel_id' => $channel, 'created_at' => $at, 'world_thread' => $thread, 'written_in' => $writtenIn];
    }

    public function testAReplyTypedInWorldCountsInWorldNotInItsCity(): void
    {
        $r = $this->row('city_1', 100, 'ans1', 'world');
        $this->assertSame('world', HiUnread::placeOf('city_1', 'ans1', 'world'));
        $this->assertTrue(HiUnread::isUnread($r, 'world', [], self::FALLBACK));
        $this->assertFalse(HiUnread::isUnread($r, 'city_1', [], self::FALLBACK));
    }

    public function testAnAnswerWrittenInTheCityCountsInTheCityOnce(): void
    {
        $r = $this->row('city_1', 100, 'ans1', null);
        $this->assertTrue(HiUnread::isUnread($r, 'city_1', [], self::FALLBACK));
        $this->assertFalse(HiUnread::isUnread($r, 'world', [], self::FALLBACK));
    }

    public function testASharedRowSeenInEitherChatIsReadInBoth(): void
    {
        $inCity = $this->row('city_1', 100, 'ans1', null);
        $this->assertFalse(HiUnread::isUnread($inCity, 'city_1', ['world' => 150], self::FALLBACK));   // seen in World
        $inWorld = $this->row('city_1', 100, 'ans1', 'world');
        $this->assertFalse(HiUnread::isUnread($inWorld, 'world', ['city_1' => 150], self::FALLBACK));  // seen in the city
    }

    public function testAPlainMessageStillFollowsItsOwnMarker(): void
    {
        $r = $this->row('city_1', 100);
        $this->assertTrue(HiUnread::isUnread($r, 'city_1', ['world' => 150, 'city_1' => 50], self::FALLBACK));
        $this->assertFalse(HiUnread::isUnread($r, 'city_1', ['city_1' => 100], self::FALLBACK));
    }

    public function testTheIconIsTheSumOfTheHiScreenNumbers(): void
    {
        $dms = [['conversationId' => 'a', 'unread' => 5], ['conversationId' => 'b', 'unread' => 2]];
        $plans = [['channelId' => 'p', 'unread' => 4]];
        $this->assertSame(5 + 2 + 4 + 1 + 0, HiUnread::iconCount($dms, $plans, 1, 0));
        $t = Hi::tally($dms + [2 => ['conversationId' => 'c', 'unread' => 0]], $plans, ['unread' => 9, 'mentions' => 1], ['unread' => 0, 'mentions' => 0], 20, []);
        $this->assertSame(12, $t['count']);
    }
}
