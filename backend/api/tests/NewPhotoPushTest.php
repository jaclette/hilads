<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** "New photo" pushes under back office control (2026-12-06): settings, the per-photo rules, the texts. No network, no DB. */
final class NewPhotoPushTest extends TestCase
{
    private const NOW = '2026-12-06T10:00:00Z';   // 17:00 in Saigon, 11:00 in Berlin

    private static function r(array $over = []): array
    {
        return $over + ['key' => 'u:1', 'userId' => '1', 'guestId' => null, 'tz' => 'Asia/Ho_Chi_Minh', 'city' => 'city_20'];
    }

    private static function photo(array $over = []): array
    {
        return $over + ['authorUserId' => '9', 'authorGuestId' => 'gauthor', 'city' => 'city_20', 'blockedBy' => [], 'friends' => []];
    }

    private static function s(array $over = []): array
    {
        return NewPhotoPush::normalize($over);
    }

    public function testTheDefaultsAreTodaysBehaviour(): void
    {
        $s = NewPhotoPush::normalize([]);
        $this->assertSame(['mode' => 'every', 'scope' => 'everyone', 'cap' => 3, 'digest_times' => ['12:00', '19:00'],
            'quiet' => false, 'quiet_start' => '22:00', 'quiet_end' => '08:00', 'world_fallback' => false], $s);
        // Everyone, anywhere, at any hour: a guest in another city at 3 am local still gets it.
        $night = new DateTimeImmutable('2026-12-06T20:00:00Z');   // 03:00 in Saigon
        $this->assertTrue(NewPhotoPush::allowedForPhoto(self::r(['key' => 'g:x', 'userId' => null, 'guestId' => 'x', 'city' => 'city_17']), self::photo(), $s, $night));
    }

    public function testInvalidValuesFallBackToTheDefaults(): void
    {
        $s = NewPhotoPush::normalize(['mode' => 'loud', 'scope' => 'mars', 'cap' => '0', 'digest_times' => 'noon, 25:00', 'quiet_start' => 'x']);
        $this->assertSame('every', $s['mode']);
        $this->assertSame('everyone', $s['scope']);
        $this->assertSame(3, $s['cap']);
        $this->assertSame(['12:00', '19:00'], $s['digest_times']);
        $this->assertSame('22:00', $s['quiet_start']);
        $this->assertSame(['08:30', '19:00'], NewPhotoPush::normalize(['digest_times' => '19:00, 8:30, 19:00'])['digest_times']);
    }

    public function testQuietHoursCrossMidnight(): void
    {
        $q = fn(string $t) => NewPhotoPush::inQuiet(NewPhotoPush::minutes($t), '22:00', '08:00');
        $this->assertTrue($q('22:00'));
        $this->assertTrue($q('23:59'));
        $this->assertTrue($q('03:00'));
        $this->assertTrue($q('07:59'));
        $this->assertFalse($q('08:00'));
        $this->assertFalse($q('21:59'));
        $this->assertTrue(NewPhotoPush::inQuiet(NewPhotoPush::minutes('13:00'), '12:00', '14:00'));
        $this->assertFalse(NewPhotoPush::inQuiet(NewPhotoPush::minutes('13:00'), '08:00', '08:00'));
    }

    public function testQuietHoursUseTheRecipientsLocalTime(): void
    {
        $s = self::s(['quiet' => '1']);
        $at = new DateTimeImmutable('2026-12-06T16:00:00Z');   // 23:00 in Saigon, 17:00 in Berlin
        $this->assertFalse(NewPhotoPush::allowedForPhoto(self::r(), self::photo(), $s, $at));
        $this->assertTrue(NewPhotoPush::allowedForPhoto(self::r(['tz' => 'Europe/Berlin']), self::photo(), $s, $at));
        $this->assertTrue(NewPhotoPush::allowedForPhoto(self::r(), self::photo(), self::s(['quiet' => '0']), $at));
    }

    public function testNeverTheAuthorNorWhoBlockedThem(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $s = self::s();
        $this->assertFalse(NewPhotoPush::allowedForPhoto(self::r(['key' => 'u:9', 'userId' => '9']), self::photo(), $s, $now));
        $this->assertFalse(NewPhotoPush::allowedForPhoto(self::r(['key' => 'g:gauthor', 'userId' => null, 'guestId' => 'gauthor']), self::photo(), $s, $now));
        $this->assertFalse(NewPhotoPush::allowedForPhoto(self::r(), self::photo(['blockedBy' => ['u:1' => true]]), $s, $now));
        $this->assertTrue(NewPhotoPush::allowedForPhoto(self::r(), self::photo(), $s, $now));
    }

    public function testScopes(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $here = self::r();
        $away = self::r(['key' => 'u:2', 'userId' => '2', 'city' => 'city_17']);
        $friendAway = self::r(['key' => 'u:3', 'userId' => '3', 'city' => 'city_17']);
        $guestHere = self::r(['key' => 'g:g1', 'userId' => null, 'guestId' => 'g1']);
        $noCity = self::r(['key' => 'u:4', 'userId' => '4', 'city' => null]);
        $p = self::photo(['friends' => ['3' => true]]);
        $ok = fn(array $r, string $scope) => NewPhotoPush::allowedForPhoto($r, $p, self::s(['scope' => $scope]), $now);

        foreach ([$here, $away, $friendAway, $guestHere, $noCity] as $r) {
            $this->assertTrue($ok($r, 'everyone'));
        }
        $this->assertSame([true, false, false, true, false], array_map(fn($r) => $ok($r, 'city'), [$here, $away, $friendAway, $guestHere, $noCity]));
        $this->assertSame([false, false, true, false, false], array_map(fn($r) => $ok($r, 'friends'), [$here, $away, $friendAway, $guestHere, $noCity]));
        $this->assertSame([true, false, true, true, false], array_map(fn($r) => $ok($r, 'city_friends'), [$here, $away, $friendAway, $guestHere, $noCity]));
    }

    public function testModes(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $this->assertFalse(NewPhotoPush::allowedForPhoto(self::r(), self::photo(), self::s(['mode' => 'off']), $now));
        $this->assertFalse(NewPhotoPush::allowedForPhoto(self::r(), self::photo(), self::s(['mode' => 'digest']), $now));
        $capped = self::s(['mode' => 'capped', 'cap' => '3']);
        $this->assertTrue(NewPhotoPush::allowedForPhoto(self::r(), self::photo(), $capped, $now, 2));
        $this->assertFalse(NewPhotoPush::allowedForPhoto(self::r(), self::photo(), $capped, $now, 3));
        // Every photo ignores the count.
        $this->assertTrue(NewPhotoPush::allowedForPhoto(self::r(), self::photo(), self::s(), $now, 40));
    }

    public function testDigestAndFallbackSlots(): void
    {
        $in = fn(string $t, string $slot) => NewPhotoPush::inSlot(NewPhotoPush::minutes($t), $slot);
        $this->assertTrue($in('12:00', '12:00'));
        $this->assertTrue($in('12:59', '12:00'));
        $this->assertFalse($in('13:00', '12:00'));
        $this->assertFalse($in('11:59', '12:00'));
        $this->assertTrue($in('00:10', '23:30'));
    }

    public function testThePace(): void
    {
        $this->assertSame(0.0, NewPhotoPush::pace(0, 0, 5));
        $this->assertSame(10.0, NewPhotoPush::pace(500, 100, 12));   // 5 each by noon → 10 a day
        $this->assertSame(48.0, NewPhotoPush::pace(200, 100, 0.2));  // less than an hour counts as one
    }

    public function testTheTextsInEveryLanguage(): void
    {
        $en = DailyPushes::newPhotoDigestMessage('2026-12-06', 12, 'Ho Chi Minh City', 'en');
        $this->assertSame("📸 12 people in Saigon played today's challenge", $en['title']);
        $this->assertSame('See their photos 👀', $en['body']);
        $this->assertSame(['date' => '2026-12-06', 'kind' => 'new_photo_digest'], array_intersect_key($en['data'], ['date' => 1, 'kind' => 1]));
        $this->assertArrayNotHasKey('proofId', $en['data']);   // the app opens today's photos, not one photo
        $this->assertSame("📸 5 cities played today's challenge", DailyPushes::newPhotoWorldMessage('2026-12-06', 5, 'en')['title']);
        foreach (DailyI18n::LOCALES as $loc) {
            if ($loc === 'en') continue;
            $d = DailyPushes::newPhotoDigestMessage('2026-12-06', 12, 'Ho Chi Minh City', $loc);
            $w = DailyPushes::newPhotoWorldMessage('2026-12-06', 5, $loc);
            $this->assertStringContainsString('12', $d['title'], $loc);
            $this->assertStringNotContainsString('Ho Chi Minh', $d['title'], $loc);
            $this->assertStringContainsString('5', $w['title'], $loc);
            $this->assertNotSame($en['body'], $d['body'], "$loc is translated");
            $this->assertStringNotContainsString('{', $d['title'] . $w['title'] . $d['body'], $loc);
        }
    }
}
