<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/NotificationRepository.php';

/** "A friend landed" only on a real move: GPS, matching IP country, a just-changed here-city (2026-12-10). */
final class FriendArrivalRuleTest extends TestCase
{
    private const NOW = 1_797_000_000;

    private function user(?string $current, ?int $setAgo = null, ?string $pending = null): array
    {
        return ['current_city_id' => $current, 'pending_city_id' => $pending,
                'set_at' => $setAgo === null ? null : self::NOW - $setAgo];
    }

    private function rule(?string $how, ?string $ip, ?string $cityCc, string $city, array $user): bool
    {
        return NotificationRepository::realMoveRule($how, $ip, $cityCc, $city, $user, self::NOW);
    }

    public function testReopenAtHomeIsNotAnArrival(): void
    {
        // Every morning in Berlin: 'saved', the city long set.
        $this->assertFalse($this->rule('saved', 'DE', 'DE', 'city_17', $this->user('city_17', 86400 * 30)));
    }

    public function testBrowsedCityIsNotAnArrival(): void
    {
        // bigfatbison, 2026-12-08: Kolkata tapped in Switch city from Berlin, then reopened on it.
        $this->assertFalse($this->rule('picked', 'DE', 'IN', 'city_206', $this->user('city_17', 86400 * 30)));
        $this->assertFalse($this->rule('saved', 'DE', 'IN', 'city_206', $this->user('city_17', 86400 * 30)));
    }

    public function testLinkIpAndUnknownAreNotArrivals(): void
    {
        foreach (['link', 'ip', null] as $how) {
            $this->assertFalse($this->rule($how, 'FR', 'FR', 'city_1', $this->user('city_1', 10)), (string) $how);
        }
    }

    public function testGpsMovedTheCityJustNow(): void
    {
        // /location/resolve replaced a guess with Paris a minute ago, the app joins Paris by GPS.
        $this->assertTrue($this->rule('gps', 'FR', 'FR', 'city_1', $this->user('city_1', 60)));
    }

    public function testGpsBackToALongHeldCityIsNotAnArrival(): void
    {
        // bigfatbison, 2026-12-09: GPS puts the app back on Berlin, his city all along.
        $this->assertFalse($this->rule('gps', 'DE', 'DE', 'city_17', $this->user('city_17', 86400 * 30)));
    }

    public function testAcceptedSwitchBeforeMeCity(): void
    {
        // "Switch?" accepted: the app joins Paris before POST /me/city; GPS left Paris pending.
        $this->assertTrue($this->rule('gps', 'FR', 'FR', 'city_1', $this->user('city_17', 86400 * 30, 'city_1')));
        // No GPS trace of Paris: no.
        $this->assertFalse($this->rule('gps', 'FR', 'FR', 'city_1', $this->user('city_17', 86400 * 30, null)));
    }

    public function testIpCountryMustMatchWhenKnown(): void
    {
        $this->assertFalse($this->rule('gps', 'DE', 'IN', 'city_206', $this->user('city_206', 60)));
        $this->assertTrue($this->rule('gps', 'de', 'DE', 'city_17', $this->user('city_17', 60)));
        $this->assertTrue($this->rule('gps', null, 'IN', 'city_206', $this->user('city_206', 60)));
        $this->assertTrue($this->rule('gps', 'IN', null, 'city_206', $this->user('city_206', 60)));
    }

    public function testWindowEdge(): void
    {
        $this->assertTrue($this->rule('gps', 'FR', 'FR', 'city_1', $this->user('city_1', 900)));
        $this->assertFalse($this->rule('gps', 'FR', 'FR', 'city_1', $this->user('city_1', 901)));
        $this->assertFalse($this->rule('gps', 'FR', 'FR', 'city_1', $this->user('city_1', null)));
    }
}
