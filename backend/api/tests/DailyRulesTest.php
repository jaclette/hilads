<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DailyRulesTest extends TestCase
{
    public function testLocalNeedsLocalModeAndOwnCity(): void
    {
        // Declared local, home city matches the proof city (case and punctuation ignored).
        $this->assertTrue(DailyRules::isLocalFor('local', 'Ho Chi Minh City', 'Ho Chi Minh City'));
        $this->assertTrue(DailyRules::isLocalFor('local', ' ho chi minh city ', 'Ho Chi Minh City'));
        // No home city on file: trust the declared mode.
        $this->assertTrue(DailyRules::isLocalFor('local', null, 'Bangkok'));
        $this->assertTrue(DailyRules::isLocalFor('local', '', 'Bangkok'));
        // A Saigon local posting from Bangkok is a traveler there.
        $this->assertFalse(DailyRules::isLocalFor('local', 'Ho Chi Minh City', 'Bangkok'));
        // Not declared local, or no city: never local.
        $this->assertFalse(DailyRules::isLocalFor('exploring', 'Bangkok', 'Bangkok'));
        $this->assertFalse(DailyRules::isLocalFor(null, 'Bangkok', 'Bangkok'));
        $this->assertFalse(DailyRules::isLocalFor('local', 'Bangkok', null));
    }

    public function testTimezoneValidation(): void
    {
        $this->assertTrue(DailyRules::isValidTimezone('Asia/Ho_Chi_Minh'));
        $this->assertTrue(DailyRules::isValidTimezone('UTC'));
        $this->assertFalse(DailyRules::isValidTimezone('GMT+7'));
        $this->assertFalse(DailyRules::isValidTimezone('Mars/Olympus'));
        $this->assertFalse(DailyRules::isValidTimezone(''));
    }

    /**
     * A typed home city compares without accents, case, apostrophes or repeated separators (2026-12-01):
     * "Saïgon" used to compare as "sa-gon" and never matched Saigon. Without a city table (unit tests) the
     * proof city's own name is the only name compared, so each case pairs two spellings of one name.
     */
    public function testTypedHomeCityIgnoresAccentsCaseAndPunctuation(): void
    {
        $this->assertTrue(DailyRules::isLocalFor('local', 'Saïgon', 'Saigon'));
        $this->assertTrue(DailyRules::isLocalFor('local', 'Sài Gòn', 'Sai Gon'));
        $this->assertTrue(DailyRules::isLocalFor('local', 'Hồ Chí Minh', 'Ho Chi Minh'));
        $this->assertTrue(DailyRules::isLocalFor('local', 'Hồ Chí Minh City', 'Ho Chi Minh City'));
        $this->assertTrue(DailyRules::isLocalFor('local', 'Sao Paulo', 'São Paulo'));
        $this->assertTrue(DailyRules::isLocalFor('local', 'São Paulo', 'Sao Paulo'));
        $this->assertTrue(DailyRules::isLocalFor('local', 'Köln', 'Koln'));
        $this->assertTrue(DailyRules::isLocalFor('local', 'ĐÀ NẴNG', 'Da Nang'));
        // Apostrophes, hyphens, double spaces, case.
        $this->assertTrue(DailyRules::isLocalFor('local', "Xi'an", 'Xian'));
        $this->assertTrue(DailyRules::isLocalFor('local', 'Xi’an', "Xi'an"));
        $this->assertTrue(DailyRules::isLocalFor('local', 'saint  étienne', 'Saint-Étienne'));
        $this->assertTrue(DailyRules::isLocalFor('local', '  NEW   YORK ', 'New York'));
        // Other scripts still compare exactly.
        $this->assertTrue(DailyRules::isLocalFor('local', 'กรุงเทพ', 'กรุงเทพ'));
        // Really different cities never match.
        $this->assertFalse(DailyRules::isLocalFor('local', 'Massy', 'Paris'));
        $this->assertFalse(DailyRules::isLocalFor('local', 'Hanoi', 'Ho Chi Minh City'));
        $this->assertFalse(DailyRules::isLocalFor('local', 'Saïgon', 'Bangkok'));
        // A different name of the same city still needs an alias in the city table (no alias here).
        $this->assertFalse(DailyRules::isLocalFor('local', 'Köln', 'Cologne'));
    }

    public function testNameKey(): void
    {
        $this->assertSame('saigon', DailyRules::nameKey('Saïgon'));
        $this->assertSame('sai-gon', DailyRules::nameKey('Sài Gòn'));
        $this->assertSame('ho-chi-minh', DailyRules::nameKey('Hồ Chí Minh'));
        $this->assertSame('sao-paulo', DailyRules::nameKey('São Paulo'));
        $this->assertSame('koln', DailyRules::nameKey('Köln'));
        $this->assertSame('москва', DailyRules::nameKey('Москва'));
    }

    public function testSlugMatchesCityUrls(): void
    {
        $this->assertSame('ho-chi-minh-city', DailyRules::slug('Ho Chi Minh City'));
        $this->assertSame('sao-paulo', DailyRules::slug('Sao Paulo'));
        $this->assertSame('new-york', DailyRules::slug(' New York! '));
    }
}
