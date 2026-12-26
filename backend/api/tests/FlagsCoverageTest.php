<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Every country a city can have needs a flag in each set the apps draw (owner, 2026-12-26: Kara, Togo, showed none).
 * Cities are created from GeoNames in any country, so every current ISO code the backend knows (CountryNames) must have
 * an SVG in the app (apps/mobile/assets/flags + src/ui/flags.ts), its map PNGs (assets/map/flags) and the web
 * (apps/web/public/flags). Only old or reserved codes, which no city has, may lack one (the apps show the emoji then).
 */
final class FlagsCoverageTest extends TestCase
{
    private const NO_FLAG = ['AC', 'AN', 'BU', 'CQ', 'CS', 'DD', 'DY', 'EA', 'EZ', 'FX', 'HV', 'NH', 'QO', 'RH', 'SU', 'TA', 'TP', 'UK', 'VD', 'XA', 'XB', 'YD', 'YU', 'ZR'];

    private static function root(): string { return dirname(__DIR__, 3); }

    /** @return string[] */
    private static function cityCountries(): array
    {
        $codes = array_keys(CountryNames::EN);
        foreach (require dirname(__DIR__) . '/src/cities_data.php' as $c) $codes[] = strtoupper((string) $c['country']);
        return array_values(array_diff(array_unique($codes), self::NO_FLAG));
    }

    public function testEveryCityCountryHasAFlagInEachSet(): void
    {
        $r = self::root();
        if (!is_dir("$r/apps/mobile/assets/flags")) $this->markTestSkipped('apps not checked out');
        $ts = (string) file_get_contents("$r/apps/mobile/src/ui/flags.ts");
        $missing = [];
        foreach (self::cityCountries() as $cc) {
            $lc = strtolower($cc);
            if (!is_file("$r/apps/mobile/assets/flags/$lc.svg")) $missing[] = "$cc app svg";
            if (!str_contains($ts, "  $cc: require('../../assets/flags/$lc.svg')")) $missing[] = "$cc app flags.ts";
            if (!is_file("$r/apps/mobile/assets/map/flags/$lc@2x.png")) $missing[] = "$cc app map png";
            if (!is_file("$r/apps/web/public/flags/$lc.svg")) $missing[] = "$cc web svg";
        }
        $this->assertSame([], $missing, 'Countries without a flag: ' . implode(', ', $missing));
    }

    public function testTogoAndHondurasAreThere(): void
    {
        $this->assertContains('TG', self::cityCountries());
        $this->assertContains('HN', self::cityCountries());
    }
}
