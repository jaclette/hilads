<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** @hilads's winner messages (WinnerAnnounce): every language, every placeholder; the World filter for old apps. */
final class WinnerAnnounceTest extends TestCase
{
    private const LOCALES = ['en', 'fr', 'vi', 'es', 'it', 'pt-br', 'pt-pt', 'de', 'nl', 'zh-hans', 'zh-hant', 'ja', 'ko', 'fil', 'th', 'id', 'hi', 'ru', 'ar'];

    public function testEveryLocaleHasBothMessagesWithEveryPlaceholder(): void
    {
        $t = WinnerAnnounce::catalog();
        $this->assertSame(self::LOCALES, array_keys($t));
        foreach ($t as $l => $m) {
            foreach (['win', 'runner'] as $k) {
                $this->assertArrayHasKey($k, $m, $l);
                foreach (['{day}', '{target}', '{deadline}'] as $ph) {
                    $this->assertStringContainsString($ph, $m[$k], "$l.$k $ph");
                }
            }
        }
    }

    public function testOldAppsNeverGetWinnerNews(): void
    {
        $this->assertStringContainsString("'winner_news'", MessageRepository::LEGACY_FILTER);
        $this->assertStringNotContainsString('winner_news', MessageRepository::CHAT_FILTER);
        $_GET['wn'] = '1';
        $this->assertStringContainsString("'winner_news'", MessageRepository::chatFilter());
        unset($_GET['wn']);
        $this->assertSame(MessageRepository::CHAT_FILTER, MessageRepository::chatFilter());
    }
}
