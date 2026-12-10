<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/DailyClock.php';
require_once __DIR__ . '/../src/DailyProofRepository.php';
require_once __DIR__ . '/../src/DailyI18n.php';
require_once __DIR__ . '/../src/Scoring.php';
require_once __DIR__ . '/../src/Ordinal.php';
require_once __DIR__ . '/../src/Contest.php';
require_once __DIR__ . '/../src/ContestTeaser.php';

/** The guessing teaser (2026-12-09): when it runs, the reveal, the banner, the percentages, and that the answer never leaks. */
final class ContestTeaserTest extends TestCase
{
    private const TEXTS = '{"headline": {"en": "One Hilads player wins a 7-day trip", "fr": "Un joueur Hilads gagne un voyage de 7 jours"},
        "question": {"en": "Where to?"},
        "options": [{"emoji": "🇻🇳", "label": {"en": "Vietnam"}}, {"emoji": "🇯🇵", "label": {"en": "Japan", "fr": "Japon"}}, {"emoji": "🇲🇽", "label": {"en": "Mexico"}}]}';

    private static function season(array $over = []): array
    {
        return $over + ['id' => 9, 'name' => 'Launch Trip', 'status' => 'draft', 'is_test' => false, 'paused' => false,
            'start_date' => '2027-02-01', 'final_week_start' => '2027-02-22', 'end_date' => '2027-02-28',
            'teaser_on' => true, 'teaser' => ContestTeaser::parse(self::TEXTS), 'teaser_answer' => 'a',
            'teaser_reveal_at' => '2027-01-01 14:00:00+00', 'teaser_answer_confirmed_at' => null, 'teaser_on_at' => '2026-12-10 10:00:00+00',
            'tab' => [], 'prize_i18n' => ['en' => ['title' => 'Win a week in Vietnam']], 'excluded_countries' => []];
    }

    public function testTheTeaserRunsUntilTheConfirmedRevealTime(): void
    {
        $before = strtotime('2026-12-20 12:00:00 UTC');
        $after = strtotime('2027-01-01 14:00:00 UTC');
        self::assertTrue(ContestTeaser::active(self::season(), $before));
        self::assertSame('teaser', Contest::phase(self::season(), '2026-12-20'));
        // Past the time but not confirmed: still the teaser, "Answer coming soon", nothing revealed.
        self::assertTrue(ContestTeaser::active(self::season(), $after));
        self::assertTrue(ContestTeaser::comingSoon(self::season(), $after));
        self::assertFalse(ContestTeaser::revealed(self::season(), $after));
        // Confirmed: revealed exactly at the time, not a second before.
        $ok = self::season(['teaser_answer_confirmed_at' => '2026-12-30 09:00:00+00']);
        self::assertTrue(ContestTeaser::active($ok, $after - 1));
        self::assertTrue(ContestTeaser::revealed($ok, $after));
        self::assertFalse(ContestTeaser::active($ok, $after));
        // Off, or incomplete texts: no teaser (the season is its normal self).
        self::assertFalse(ContestTeaser::active(self::season(['teaser_on' => false]), $before));
        self::assertFalse(ContestTeaser::active(self::season(['teaser' => ['headline' => ['en' => 'x']]]), $before));
        self::assertSame('draft', Contest::phase(self::season(['teaser_on' => false]), '2026-12-20'));
    }

    public function testAdminTextsAreValidated(): void
    {
        $t = ContestTeaser::parse(self::TEXTS);
        self::assertSame(['a', 'b', 'c'], array_column($t['options'], 'key'), 'keys are positions, never names');
        self::assertSame('Japon', $t['options'][1]['label']['fr']);
        foreach (['{}', '{"headline": {"fr": "x"}, "question": {"en": "q"}, "options": []}',
                  '{"headline": {"en": "h"}, "question": {"en": "q"}, "options": [{"label": {"en": "a"}}, {"label": {"en": "b"}}]}'] as $bad) {
            try { ContestTeaser::parse($bad); self::fail('accepted ' . $bad); } catch (InvalidArgumentException) { self::assertTrue(true); }
        }
    }

    public function testThePayloadsNeverCarryTheAnswerNorThePrize(): void
    {
        $s = self::season();
        $p = ContestTeaser::payload($s, 'fr', null);
        self::assertSame('Un joueur Hilads gagne un voyage de 7 jours', $p['headline']);
        self::assertSame('Where to?', $p['question'], 'a missing language shows English');
        self::assertSame(['key' => 'b', 'emoji' => '🇯🇵', 'label' => 'Japon'], $p['options'][1]);
        self::assertNull($p['results'], 'no results before guessing');
        $json = json_encode([$p, ContestTeaser::bannerState($p['headline'], null, false, false, null)]);
        foreach (['"answer"', 'teaser_answer', '"correct"', '"isRight"', 'Win a week'] as $leak) self::assertStringNotContainsString($leak, $json);
        // The key word marked "*word*" in Admin (2026-12-10): plain in headline and the banner's text, kept in the marked ones.
        $m = self::season();
        $m['teaser']['headline']['en'] = 'Win 7 days in a *mystery* destination';
        $mp = ContestTeaser::payload($m, 'en', null);
        self::assertSame('Win 7 days in a mystery destination', $mp['headline']);
        self::assertSame('Win 7 days in a *mystery* destination', $mp['headlineMarked']);
        $mb = ContestTeaser::bannerState($mp['headline'], null, false, false, null, false, $mp['headlineMarked']);
        self::assertSame(['text' => 'Win 7 days in a mystery destination', 'marked' => 'Win 7 days in a *mystery* destination'], $mb['params']);
        // The season itself: an allowlist, no prize, photo, itinerary, destination, founder or souvenir.
        $sp = Contest::teaserSeasonPayload($s + ['tab' => ['destination' => ['en' => 'Vietnam'], 'label' => ['en' => 'Vietnam'], 'icon' => 'boat', 'prize_cta' => ['en' => 'See Vietnam']]], 'en');
        $this->assertSame('Trip', $sp['tab']['label']);
        $this->assertSame('airplane', $sp['tab']['icon']);
        $this->assertArrayNotHasKey('prizeCta', $sp['tab']);
        foreach (['itinerary', 'founder', 'destination'] as $k) self::assertArrayNotHasKey($k, $sp);
        self::assertArrayNotHasKey('destination', $sp['tab']);
        self::assertNull($sp['prize']);
        self::assertSame([], $sp['photos']);
        self::assertStringNotContainsString('Vietnam', json_encode($sp));
    }

    public function testTheBanner(): void
    {
        $b = ContestTeaser::bannerState('One Hilads player wins a 7-day trip', null, false, false, '2026-12-10T10:00:00Z');
        self::assertSame(['teaserGuess', 'text', 'answerIn', 'guess', 'reveal'], [$b['state'], $b['title'], $b['sub'], $b['action'], $b['countdown']]);
        self::assertSame(['kind' => 'time', 'to' => 'reveal', 'from' => '2026-12-10T10:00:00Z'], $b['progress']);
        $g = ContestTeaser::bannerState('h', '🇯🇵 Japan', false, false, null);
        self::assertSame(['teaserGuessed', 'yourGuess', 'notify'], [$g['state'], $g['title'], $g['action']]);
        self::assertSame(['guess' => '🇯🇵 Japan'], $g['params']);
        $in = ContestTeaser::bannerState('h', '🇯🇵 Japan', true, false, null);
        self::assertSame(['teaserIn', 'youreIn', 'invite'], [$in['state'], $in['title'], $in['action']]);
        // Past the reveal time, not confirmed: no countdown, no progress.
        $soon = ContestTeaser::bannerState('h', '🇯🇵 Japan', true, true, '2026-12-10T10:00:00Z');
        self::assertSame(['answerSoon', null, null], [$soon['sub'], $soon['countdown'], $soon['progress']]);
    }

    public function testPercentagesFromTheFirstGuessAddingUpTo100(): void
    {
        self::assertNull(ContestTeaser::percentages(['a' => 0, 'b' => 0, 'c' => 0]));
        self::assertSame(['a' => 100, 'b' => 0, 'c' => 0], ContestTeaser::percentages(['a' => 1, 'b' => 0, 'c' => 0]));
        self::assertSame(100, array_sum(ContestTeaser::percentages(['a' => 2, 'b' => 1, 'c' => 2])));
        $even = ContestTeaser::percentages(['a' => 10, 'b' => 10, 'c' => 10]);
        self::assertSame(100, array_sum($even));
        foreach ($even as $v) self::assertContains($v, [33, 34]);
        $p = ContestTeaser::percentages(['a' => 31, 'b' => 47, 'c' => 22]);
        self::assertSame(['a' => 31, 'b' => 47, 'c' => 22], $p);
        self::assertSame(100, array_sum(ContestTeaser::percentages(['a' => 7, 'b' => 7, 'c' => 7])));
    }

    /** Clues (2026-12-10): sorted, one per date, out from their date (the daily drop), never the text of one to come. */
    public function testCluesComeOutOnTheirDayOnly(): void
    {
        $clues = ContestTeaser::parseClues('[{"date": "2026-12-22", "text": {"en": "Two wheels rule the streets."}},
            {"date": "2026-12-15", "text": {"en": "Comfortable sandals.", "fr": "Des sandales confortables."}}]');
        self::assertSame(['2026-12-15', '2026-12-22'], array_column($clues, 'date'));
        $s = ['teaser_clues' => $clues];
        $before = ContestTeaser::cluesPayload($s, 'en', '2026-12-14');
        self::assertSame([], $before['clues']);
        self::assertSame('2026-12-15', $before['nextClue']);
        self::assertFalse($before['newClue']);
        $day = ContestTeaser::cluesPayload($s, 'fr', '2026-12-15');
        self::assertSame([['n' => 1, 'date' => '2026-12-15', 'text' => 'Des sandales confortables.']], $day['clues']);
        self::assertTrue($day['newClue']);
        self::assertStringNotContainsString('wheels', json_encode($day), 'a clue to come is never sent');
        $later = ContestTeaser::cluesPayload($s, 'fr', '2026-12-23');
        self::assertSame('Two wheels rule the streets.', $later['clues'][1]['text'], 'a missing language shows English');
        self::assertNull($later['nextClue']);
        self::assertFalse($later['newClue']);
        self::assertSame('newClue', ContestTeaser::bannerState('H', null, false, false, null, true)['sub']);
        self::assertSame('answerSoon', ContestTeaser::bannerState('H', null, false, true, null, true)['sub']);
        foreach (['[{"date": "2026-13-01", "text": {"en": "x"}}]', '[{"date": "2026-12-15", "text": {"fr": "x"}}]',
                  '[{"date": "2026-12-15", "text": {"en": "a"}}, {"date": "2026-12-15", "text": {"en": "b"}}]', '{"date": "x"}'] as $bad) {
            try { ContestTeaser::parseClues($bad); self::fail('accepted: ' . $bad); } catch (InvalidArgumentException) { self::assertTrue(true); }
        }
        self::assertSame([], ContestTeaser::parseClues(''));
    }
}
