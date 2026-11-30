<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/WorldRepository.php';
require_once __DIR__ . '/../src/Hi.php';

/**
 * The per-viewer caches' keys (DailyViewerCache, Hi::counts): the user in every personal key, a new key at
 * once after a write (bump), the day rolling over at the daily drop and not at midnight UTC, nothing personal
 * in a guest's header key, one header per client version (theme keys, host).
 */
final class DailyViewerCacheTest extends TestCase
{
    private string $user;

    protected function setUp(): void
    {
        $this->user = 'test' . bin2hex(random_bytes(14));
        putenv('DAILY_FAKE_NOW=2026-11-24T15:00:00Z');
        putenv('DAILY_DROP_UTC');
    }

    protected function tearDown(): void
    {
        putenv('DAILY_FAKE_NOW');
        Cache::forget('daily_viewer_gen_v1:' . $this->user);
        Cache::forget('hi_counts_gen_v1:u:' . $this->user);
        unset($_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_THEMES'], $_SERVER['HTTP_X_THEMES_REV'], $_SERVER['HTTP_HOST']);
    }

    public function testEveryPersonalKeyHoldsTheUser(): void
    {
        $this->assertStringContainsString($this->user, DailyViewerCache::key('history', $this->user, 'p1'));
        $this->assertStringContainsString($this->user, DailyViewerCache::key('localpass', $this->user, 'city_20'));
        $this->assertStringContainsString($this->user, DailyViewerCache::headerKey('2026-11-24', 'city_20', $this->user, 'en'));
        $this->assertNotSame(DailyViewerCache::key('history', $this->user, 'p1'), DailyViewerCache::key('history', $this->user . 'x', 'p1'),
            'two users never share a key');
    }

    public function testAWriteGivesTheUserNewKeysAtOnce(): void
    {
        $before = [DailyViewerCache::key('history', $this->user, 'p1'), DailyViewerCache::headerKey('2026-11-24', 'city_20', $this->user, 'en')];
        DailyViewerCache::bump($this->user);
        $after = [DailyViewerCache::key('history', $this->user, 'p1'), DailyViewerCache::headerKey('2026-11-24', 'city_20', $this->user, 'en')];
        $this->assertNotSame($before[0], $after[0]);
        $this->assertNotSame($before[1], $after[1]);
    }

    public function testTheDayRollsOverAtTheDropNotAtMidnightUtc(): void
    {
        $at = function (string $iso): string {
            putenv('DAILY_FAKE_NOW=' . $iso);
            return DailyViewerCache::key('history', $this->user, 'p1');
        };
        $evening = $at('2026-11-24T23:59:00Z');
        $this->assertSame($evening, $at('2026-11-25T00:01:00Z'), 'midnight UTC: still the 24 Nov challenge');
        $this->assertSame($evening, $at('2026-11-25T01:59:00Z'));
        $this->assertNotSame($evening, $at('2026-11-25T02:00:00Z'), 'the drop (02:00 UTC): a new day');
        putenv('DAILY_DROP_UTC=05:30');
        $this->assertSame($at('2026-11-25T05:29:00Z'), $at('2026-11-24T06:00:00Z'), 'another drop time: before it, the same day');
        $this->assertNotSame($at('2026-11-25T05:29:00Z'), $at('2026-11-25T05:30:00Z'));
    }

    public function testAGuestHeaderKeyHoldsNothingPersonal(): void
    {
        $guest = DailyViewerCache::headerKey('2026-11-24', 'city_20', null, 'en');
        $this->assertStringStartsWith('daily_header_v1:guest:2026-11-24:city_20:en:', $guest);
        $this->assertNotSame($guest, DailyViewerCache::headerKey('2026-11-24', 'city_21', null, 'en'), 'per city');
        $this->assertNotSame($guest, DailyViewerCache::headerKey('2026-11-24', 'city_20', null, 'fr'), 'per language');
    }

    public function testOneHeaderPerClientVersion(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_HOST'] = 'api.hilads.live';
        $legacy = DailyViewerCache::headerKey('2026-11-24', 'city_20', $this->user, 'en');
        $_SERVER['HTTP_X_THEMES'] = '2';
        $_SERVER['HTTP_X_THEMES_REV'] = '4';
        $current = DailyViewerCache::headerKey('2026-11-24', 'city_20', $this->user, 'en');
        $_SERVER['HTTP_HOST'] = 'hilads.live';
        $otherHost = DailyViewerCache::headerKey('2026-11-24', 'city_20', $this->user, 'en');
        $this->assertNotSame($legacy, $current, 'older apps get older theme keys');
        $this->assertNotSame($current, $otherHost, 'thumbnail links follow the host');
    }

    public function testHiCountsGenerationChangesOnARead(): void
    {
        $gen = new ReflectionMethod('Hi', 'countsGeneration');
        $before = $gen->invoke(null, 'u:' . $this->user);
        Hi::bumpCounts('u:' . $this->user);
        $this->assertNotSame($before, $gen->invoke(null, 'u:' . $this->user));
        $this->assertSame('g0', $gen->invoke(null, 'u:' . $this->user . 'other'), 'another identity is untouched');
    }
}
