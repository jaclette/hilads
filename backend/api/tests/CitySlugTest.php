<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** City URL slugs fold accents (SEO audit 2026-12-03); the older slug still names the city. */
final class CitySlugTest extends TestCase
{
    public function testFoldsAccents(): void
    {
        $this->assertSame('san-jose', DailyRules::citySlug('San José'));
        $this->assertSame('sao-paulo', DailyRules::citySlug('São Paulo'));
        $this->assertSame('da-nang', DailyRules::citySlug('Đà Nẵng'));
        $this->assertSame('ho-chi-minh-city', DailyRules::citySlug('Ho Chi Minh City'));
    }

    public function testAcceptsBothSlugs(): void
    {
        $this->assertTrue(DailyRules::citySlugMatches('San José', 'san-jose'));
        $this->assertTrue(DailyRules::citySlugMatches('San José', 'san-jos'));
        $this->assertFalse(DailyRules::citySlugMatches('San José', 'san'));
        $this->assertFalse(DailyRules::citySlugMatches('Berlin', ''));
    }
}
