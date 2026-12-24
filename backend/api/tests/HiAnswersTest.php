<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The Hi question, new format (2026-12-24): the chat text, the quick answer lookup and the comparison sentence. */
final class HiAnswersTest extends TestCase
{
    private const PAYLOAD = ['choices' => [
        ['key' => '7pm', 'label' => ['en' => '7 pm', 'fr' => '19 h'], 'sort' => true],
        ['key' => '9pm', 'label' => ['en' => '9 pm', 'fr' => '21 h'], 'sort' => true],
        ['key' => 'home', 'label' => ['en' => 'I work from home'], 'sort' => false],
    ]];

    public function testContentIsTheQuickAnswerInThePostersLanguageThenTheWords(): void
    {
        $c = HiAnswers::choice(self::PAYLOAD, '9pm');
        $this->assertSame('21 h', HiAnswers::content($c, '', 'fr'));
        $this->assertSame('21 h · en famille', HiAnswers::content($c, 'en famille', 'fr'));
        $this->assertSame('I work from home', HiAnswers::content(HiAnswers::choice(self::PAYLOAD, 'home'), '', 'ja'));   // English fallback
        $this->assertSame('just words', HiAnswers::content(null, 'just words', 'en'));
        $this->assertNull(HiAnswers::choice(self::PAYLOAD, 'nope'));
    }

    private static function line(string $country, string $choice, int $total, bool $sorted = true, bool $mine = false): array
    {
        return ['country' => $country, 'choice' => $choice, 'n' => $total, 'total' => $total, 'sorted' => $sorted, 'index' => 0, 'mine' => $mine];
    }

    public function testSentenceNamesTheEarliestAndLatestOtherCountry(): void
    {
        $board = [self::line('ID', '7pm', 3), self::line('FR', '9pm', 2, true, true), self::line('MX', '9pm', 1), self::line('ES', '10pm', 1),
                  self::line('DE', 'home', 4, false)];
        $s = HiAnswers::sentence($board, '9pm', 'FR');
        $this->assertSame(['country' => 'ID', 'choice' => '7pm', 'one' => false], $s['low']);
        $this->assertSame(['country' => 'ES', 'choice' => '10pm', 'one' => true], $s['high']);
        $this->assertSame('9pm', $s['mine']);
    }

    public function testNoSentenceWithFewerThanTwoOtherCountries(): void
    {
        $this->assertNull(HiAnswers::sentence([self::line('FR', '9pm', 2, true, true), self::line('ES', '10pm', 1)], '9pm', 'FR'));
        // An answer outside the sort is not a country to compare with.
        $this->assertNull(HiAnswers::sentence([self::line('FR', '9pm', 2, true, true), self::line('ES', '10pm', 1), self::line('DE', 'home', 1, false)], '9pm', 'FR'));
    }

    public function testReactionPushTexts(): void
    {
        $this->assertSame('{name} from {country} said No way! to your answer', HiAnswersI18n::react('en', 'noway', true, false));
        $this->assertSame('{name} said Same here to your answer', HiAnswersI18n::react('en', 'same', false, false));
        $this->assertSame('1 more person reacted to your answer', HiAnswersI18n::react('en', 'want', true, true, 1));
        $this->assertSame('{n} more people reacted to your answer', HiAnswersI18n::react('en', 'want', true, true, 4));
        $this->assertStringContainsString('Je veux ça', HiAnswersI18n::react('fr', 'want', false, false));
        $this->assertCount(19, HiAnswersI18n::REACTIONS);
    }
}
