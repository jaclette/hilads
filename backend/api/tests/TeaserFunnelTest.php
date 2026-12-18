<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/TeaserFunnel.php';

final class TeaserFunnelTest extends TestCase
{
    private function web(string $k, int $viewed, int $store = 0): array
    {
        return TeaserFunnel::row([$k, $viewed, 1, 1, 0, 0, 0, $store, 0, 0, 0, 0, 0, 0, 12.0, 0]);
    }

    public function testAppCountsGoOnTheRowWithTheSameKeyAndAppOnlyKeysAreAdded(): void
    {
        $rows = TeaserFunnel::withApp([$this->web('IN', 10, 2), $this->web('ig', 40, 2)],
            [['k' => 'IN', 'installs' => 3, 'accounts' => 1], ['k' => TeaserFunnel::NO_SOURCE, 'installs' => 4, 'accounts' => 2]]);
        $this->assertSame([3, 1], [$rows[0]['installs'], $rows[0]['accounts']]);
        $this->assertSame([0, 0], [$rows[1]['installs'], $rows[1]['accounts']]);
        $this->assertSame([TeaserFunnel::NO_SOURCE, 0, 4, 2], [$rows[2]['k'], $rows[2]['viewed'], $rows[2]['installs'], $rows[2]['accounts']]);
        $t = TeaserFunnel::total($rows);
        $this->assertSame([50, 4, 7, 3], [$t['viewed'], $t['store'], $t['installs'], $t['accounts']]);
    }

    public function testNoAppActivityAddsNoRow(): void
    {
        $this->assertCount(1, TeaserFunnel::withApp([$this->web('fb', 5)], []));
    }

    public function testSpendIsTypedLooselyAndStoredInCents(): void
    {
        $this->assertSame(1250, TeaserFunnel::parseAmount('12.50'));
        $this->assertSame(1250, TeaserFunnel::parseAmount('12,5'));
        $this->assertSame(4000, TeaserFunnel::parseAmount('$40'));
        $this->assertNull(TeaserFunnel::parseAmount(' '));
        $this->expectException(InvalidArgumentException::class);
        TeaserFunnel::parseAmount('12.5.1');
    }

    public function testSourcesAreTheirUtmSource(): void
    {
        $this->assertSame('ig', TeaserFunnel::cleanSource(' IG '));
        $this->assertNull(TeaserFunnel::cleanSource('(none)'));
        $this->assertNull(TeaserFunnel::cleanSource(''));
    }

    public function testCostPerUnitNeedsSpendAndUnits(): void
    {
        $this->assertSame(250, TeaserFunnel::per(1000, 4));
        $this->assertNull(TeaserFunnel::per(1000, 0));
        $this->assertNull(TeaserFunnel::per(null, 4));
        $this->assertSame('$2.50', TeaserFunnel::money(250));
    }

    public function testAMissingMedianStaysNull(): void
    {
        $this->assertNull(TeaserFunnel::row(['x', 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, null, 0])['median_s']);
    }

    public function testTheDayIsCheckedBeforeAnyQuery(): void
    {
        $this->assertSame(['error' => 'Bad day'], TeaserFunnel::day("2026-12-11' OR 1=1"));
    }

    public function testStoreOpenedAndNotOpenedAreRead(): void
    {
        $r = TeaserFunnel::row(['tiktok app', 50, 6, 6, 0, 0, 0, 4, 3, 4, 0, 1, 3, 2, 20.0, 1, 2]);
        $this->assertSame([1, 3, 2, 20, 1, 2], [$r['store_opened'], $r['store_failed'], $r['store_sheet'], $r['median_s'], $r['errors'], $r['dead']]);
        $this->assertStringContainsString("'store_sheet_shown'", TeaserFunnel::hogql('2026-12-16', 'browser'));
        $this->assertStringContainsString("'store_open_result'", TeaserFunnel::hogql('2026-12-16', 'browser'));
    }

    /** 16 Dec as PostHog counted it (people per ad, country, Facebook browser). */
    private function dec16(): array
    {
        return [['id_id_v4', 'instagram', 'ID', false, 102], ['id_id_v4', 'instagram', 'ID', true, 202], ['id_id_v4', 'instagram', 'US', false, 2],
                ['mx_es_v4', 'instagram', 'ID', false, 5], ['mx_es_v4', 'instagram', 'ID', true, 223], ['mx_es_v4', 'instagram', 'US', false, 2],
                ['mx_es_v4', 'tiktok', 'MX', false, 626], ['mx_es_v4', 'tiktok', 'US', false, 1],
                ['ph_en_v4', 'instagram', 'ID', false, 30], ['ph_en_v4', 'instagram', 'ID', true, 191], ['ph_en_v4', 'tiktok', 'PH', false, 599],
                ['link_in_bio', 'ig', 'VN', false, 2], [null, '', 'ID', false, 2]];
    }

    public function testAnAdInAnotherCountryThanItsNameIsFlagged(): void
    {
        $w = TeaserFunnel::adWarnings($this->dec16());
        $country = array_values(array_filter($w, static fn(array $x): bool => $x['kind'] === 'country'));
        $this->assertSame([['instagram', 'mx_es_v4', 'MX', 'ID', 228, 99], ['instagram', 'ph_en_v4', 'PH', 'ID', 221, 100]],
            array_map(static fn(array $x): array => [$x['source'], $x['ad'], $x['expected'], $x['top'], $x['n'], $x['pct']], $country));
        // The same utm_content on TikTok reached its country: no warning; the Indonesian ad neither.
        $this->assertSame([], array_filter($w, static fn(array $x): bool => $x['source'] === 'tiktok' || ($x['ad'] === 'id_id_v4' && $x['kind'] === 'country')));
    }

    public function testAnInstagramAdMostlyInFacebooksBrowserIsFlagged(): void
    {
        $fb = array_values(array_filter(TeaserFunnel::adWarnings($this->dec16()), static fn(array $x): bool => $x['kind'] === 'facebook'));
        $this->assertSame([['id_id_v4', 202, 66], ['mx_es_v4', 223, 97], ['ph_en_v4', 191, 86]], array_map(static fn(array $x): array => [$x['ad'], $x['n'], $x['pct']], $fb));
    }

    public function testSmallAdsAndNamesWithoutACountryAreLeftAlone(): void
    {
        $this->assertSame([], TeaserFunnel::adWarnings([['mx_es_v4', 'instagram', 'ID', true, 19]]));
        $this->assertNull(TeaserFunnel::adCountry('link_in_bio'));
        $this->assertSame('MX', TeaserFunnel::adCountry('mx_es_v4'));
        $this->assertSame([], TeaserFunnel::adWarnings([['video2_en', 'instagram', 'ID', false, 50]]));
    }

    public function testAppRowsNameTheSheetSteps(): void
    {
        $r = TeaserFunnel::appRow(['ig', 4, 1, 3, 9, 6, 2, 1, 1, 2, 0, 3, 0, 3, 1, 2, 1, 1, 2, 1, 5, 2]);
        $this->assertSame(['k' => 'ig', 'installs' => 4, 'second' => 1, 'accounts' => 3, 'bonuses' => 0, 'sheet' => 9, 'sheet_email' => 6,
            'acc_unconf' => 2, 'acc_conf' => 1, 'later' => 1, 'nn_email' => 2, 'nn_code' => 0, 'acc_sheet' => 3, 'acc_screen' => 0,
            'cel' => 3, 'cel_user' => 1, 'cel_notify' => 2, 'cel_push' => 1, 'cel_play' => 1, 'cel_share' => 2, 'cel_none' => 1,
            'wh' => 5, 'wh_play' => 2], $r);
    }

    public function testFirstLaunchRows(): void
    {
        $this->assertSame(['platform' => 'Android', 'version' => '2.2.3', 'country' => 'ID', 'launches' => 2, 'built_in' => 2, 'update' => 0, 'median_ms' => null, 'p90_ms' => null, 'measured' => 0],
            TeaserFunnel::launchRow(['Android', '2.2.3', 'ID', 2, 2, 0, NAN, null, 0]));
        $this->assertSame(3120, TeaserFunnel::launchRow(['iOS', '2.2.4', 'FR', 1, 0, 1, 3120.4, 3120.4, 1])['median_ms']);
    }

    public function testTheOwnersTestsAreLeftOutOfEveryQuery(): void
    {
        foreach ([TeaserFunnel::hogql('2026-12-17', 'source'), TeaserFunnel::appHogql('2026-12-17', 'source'), TeaserFunnel::adHogql('2026-12-17'), TeaserFunnel::launchHogql('2026-12-17')] as $q) {
            $this->assertStringContainsString("properties.utm_content IN ('test_e2e')", $q);
        }
    }
}
