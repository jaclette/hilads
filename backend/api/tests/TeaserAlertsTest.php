<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Contest.php';
require_once __DIR__ . '/../src/ContestTeaser.php';
require_once __DIR__ . '/../src/CountryNames.php';
require_once __DIR__ . '/../src/AdminSeen.php';
require_once __DIR__ . '/../src/TeaserAlerts.php';

/** The owner's teaser alerts (2026-12-10): push texts, the feed's pairs, the digest line. Pure. */
final class TeaserAlertsTest extends TestCase
{
    private const SEASON = ['id' => 1, 'teaser' => ['options' => [
        ['emoji' => '🇻🇳', 'label' => ['en' => 'Vietnam']], ['emoji' => '🇯🇵', 'label' => ['en' => 'Japan']], ['emoji' => '🇲🇽', 'label' => ['en' => 'Mexico']],
    ]]];

    private static function row(array $o): array
    {
        return $o + ['kind' => 'guess', 'option_key' => null, 'user_id' => null, 'guest_id' => 'g1', 'country' => null,
                     'surface' => null, 'utm_source' => null, 'utm_content' => null, 'at' => 1000];
    }

    public function testPushTexts(): void
    {
        $t = TeaserAlerts::eventText(self::SEASON, self::row(['option_key' => 'b', 'country' => 'IN', 'surface' => 'join']));
        $this->assertSame('New guess: Japan · India · /join', $t);
        $this->assertSame('New I\'m in · guest · app', TeaserAlerts::eventText(self::SEASON, self::row(['kind' => 'in', 'surface' => 'app'])));
        $this->assertSame('New I\'m in · account · web home · reddit',
            TeaserAlerts::eventText(self::SEASON, self::row(['kind' => 'in', 'user_id' => 'u1', 'surface' => 'web', 'utm_source' => 'reddit'])));
        $this->assertStringStartsWith('Guess changed: Mexico', TeaserAlerts::eventText(self::SEASON, self::row(['kind' => 'change', 'option_key' => 'c'])));
        $this->assertSame('New email · /join', TeaserAlerts::eventText(self::SEASON, self::row(['kind' => 'email', 'surface' => 'join'])));
    }

    public function testAGuessAndAnInOfTheSamePersonAreOneLine(): void
    {
        $rows = [
            self::row(['kind' => 'in', 'guest_id' => 'g1', 'at' => 2000, 'surface' => 'app']),
            self::row(['kind' => 'guess', 'guest_id' => 'g2', 'at' => 1990, 'option_key' => 'a']),
            self::row(['kind' => 'guess', 'guest_id' => 'g1', 'at' => 1900, 'option_key' => 'b']),
            self::row(['kind' => 'guess', 'guest_id' => 'g1', 'at' => 1000 - TeaserAlerts::PAIR_WINDOW, 'option_key' => 'c']),
        ];
        $lines = TeaserAlerts::pair($rows);
        $this->assertCount(3, $lines);
        $this->assertSame(['in', 'guess'], $lines[0]['kinds']);
        $this->assertSame('b', $lines[0]['option_key']);
        $this->assertSame(['guess'], $lines[1]['kinds']);
        $this->assertSame(['guess'], $lines[2]['kinds']);   // too long before: its own line
    }

    public function testTwoGuessesOfOnePersonStayTwoLines(): void
    {
        $lines = TeaserAlerts::pair([self::row(['kind' => 'change', 'at' => 2000]), self::row(['kind' => 'guess', 'at' => 1990])]);
        $this->assertCount(2, $lines);
    }

    public function testDigestLine(): void
    {
        $d = ['events' => 12, 'guesses' => 9, 'guessesPrev' => 6, 'in' => 4, 'inPrev' => 4, 'emails' => 1, 'emailsPrev' => 3,
              'options' => ['a' => ['label' => 'Vietnam', 'n' => 5, 'prev' => 2], 'b' => ['label' => 'Japan', 'n' => 4, 'prev' => 4], 'c' => ['label' => 'Mexico', 'n' => 0, 'prev' => 0]],
              'sources' => ['reddit' => 6, '/join' => 3]];
        $this->assertSame('Guesses 9 (+3): Vietnam 5 · Japan 4 · I\'m in 4 (=) · Emails 1 (−2) · Top: reddit 6, /join 3', TeaserAlerts::digestText($d));
    }

    public function testSaigonDay(): void
    {
        // 2026-12-10 17:30 UTC = Dec 11, 00:30 in Saigon.
        $this->assertSame('2026-12-11', TeaserAlerts::today(gmmktime(17, 30, 0, 12, 10, 2026)));
        $this->assertSame(gmmktime(17, 0, 0, 12, 10, 2026), TeaserAlerts::dayStart('2026-12-11'));
    }
}
