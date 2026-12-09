<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The Launch Season start-day email (2026-12-07): its unsubscribe link and headers, in the reader's language. */
final class ContestNotifyTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__);
        foreach (['DailyI18n', 'DailyEmail', 'DailyClock', 'DailyProofRepository', 'Scoring', 'Ordinal', 'Contest', 'ContestNotify'] as $c) {
            if (!class_exists($c)) require_once $root . '/src/' . $c . '.php';
        }
    }

    public function testEmailCarriesOneClickUnsubscribe(): void
    {
        $token = str_repeat('a', 32);
        $m = ContestNotify::emailMessage('me@example.com', 'fr', 'Titre', 'Texte', $token);
        $url = ContestNotify::unsubscribeUrl($token);
        $this->assertStringEndsWith('/api/v1/contest/unsubscribe?t=' . $token, $url);
        $this->assertStringContainsString(htmlspecialchars($url), $m['html']);
        $this->assertStringContainsString($url, $m['text']);
        $this->assertSame('<' . $url . '>', $m['headers']['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $m['headers']['List-Unsubscribe-Post']);
        $this->assertStringContainsString('/fr/trip?', $m['html']);
        $this->assertSame(['me@example.com'], $m['to']);
    }

    public function testUnsubscribeRejectsMalformedTokens(): void
    {
        $this->assertFalse(ContestNotify::unsubscribe('nope'));
        $this->assertFalse(ContestNotify::unsubscribe(str_repeat('z', 32)));
    }

    public function testEveryLocaleHasItsUnsubscribedLine(): void
    {
        foreach (['en', 'fr', 'vi', 'es', 'it', 'pt-br', 'pt-pt', 'de', 'nl', 'zh-hans', 'zh-hant', 'ja', 'ko', 'fil', 'th', 'id', 'hi', 'ru', 'ar'] as $l) {
            $this->assertArrayHasKey($l, ContestNotify::UNSUBSCRIBED, $l);
        }
    }

    public function testStartDayTextCarriesTheDeadlineOnlyWhenThereIsOne(): void
    {
        [$title, $body] = ContestNotify::text('en', 'Launch Trip', '2027-01-15');
        $this->assertSame('The Launch Trip has started ✈️', $title);
        $this->assertSame('Join the race today, then play the daily challenge: finish first in the final week to win the trip. Join by 15 January to be able to win.', $body);
        [, $none] = ContestNotify::text('en', 'Launch Trip', null);
        $this->assertSame('Join the race today, then play the daily challenge: finish first in the final week to win the trip.', $none);
        [, $fr] = ContestNotify::text('fr', null, '2027-01-15');
        $this->assertStringEndsWith("Rejoins la course d'ici le 15 janvier pour pouvoir gagner.", $fr);
    }

    public function testShortDateReadsNaturallyInEachLanguage(): void
    {
        $this->assertSame('15. Januar', ContestNotify::shortDate('2027-01-15', 'de'));
        $this->assertSame('15 de enero', ContestNotify::shortDate('2027-01-15', 'es'));
        $this->assertSame('1月15日', ContestNotify::shortDate('2027-01-15', 'ja'));
        $this->assertSame('ngày 15 tháng 1', ContestNotify::shortDate('2027-01-15', 'vi'));
        $this->assertSame('15 января', ContestNotify::shortDate('2027-01-15', 'ru'));
        foreach (['en', 'fr', 'vi', 'es', 'it', 'pt-br', 'pt-pt', 'de', 'nl', 'zh-hans', 'zh-hant', 'ja', 'ko', 'fil', 'th', 'id', 'hi', 'ru', 'ar'] as $l) {
            [, $b] = ContestNotify::text($l, 'X', '2027-03-09');
            $this->assertStringNotContainsString('{{', $b, $l);
        }
    }

    public function testTheAnnouncementIsInEveryLocaleWithTheSeasonNameAsTitle(): void
    {
        foreach (Contest::LOCALES as $l) {
            [$title, $body] = ContestNotify::resultsText($l, 'Launch Trip');
            $this->assertSame('Launch Trip', $title);
            $this->assertNotSame('', trim($body), $l);
            if ($l !== 'en') $this->assertNotSame(ContestNotify::resultsText('en', 'x')[1], $body, "{$l} is translated");
        }
        $this->assertSame('Spring Trip', ContestNotify::resultsText('fr', 'Spring Trip')[0]);
    }
}
