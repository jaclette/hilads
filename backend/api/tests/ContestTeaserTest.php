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
require_once __DIR__ . '/../src/ContestTeaserStats.php';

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

    public function testPercentagesFromTenCountedGuessesAddingUpTo100(): void
    {
        self::assertSame(10, ContestTeaser::MIN_FOR_PCT);
        self::assertNull(ContestTeaser::percentages(['a' => 0, 'b' => 0, 'c' => 0]));
        self::assertNull(ContestTeaser::percentages(['a' => 1, 'b' => 1, 'c' => 1]));   // 3 counted: locked, 7 to go
        self::assertNull(ContestTeaser::percentages(['a' => 4, 'b' => 3, 'c' => 2]));
        self::assertSame(100, array_sum(ContestTeaser::percentages(['a' => 4, 'b' => 3, 'c' => 3])));
        $even = ContestTeaser::percentages(['a' => 10, 'b' => 10, 'c' => 10]);
        self::assertSame(100, array_sum($even));
        foreach ($even as $v) self::assertContains($v, [33, 34]);
        $p = ContestTeaser::percentages(['a' => 31, 'b' => 47, 'c' => 22]);
        self::assertSame(['a' => 31, 'b' => 47, 'c' => 22], $p);
        self::assertSame(100, array_sum(ContestTeaser::percentages(['a' => 7, 'b' => 7, 'c' => 7])));
    }

    /** A guess row as contest_guesses has it. */
    private static function g(string $opt, ?string $user = null, ?string $guest = null, ?string $ip = null, string $at = '2026-12-10 10:00:00', string $surface = 'app'): array
    {
        return ['user_id' => $user, 'guest_id' => $user === null ? ($guest ?? 'g-' . bin2hex(random_bytes(4))) : null, 'install_id' => null,
                'ip_hash' => $ip, 'option_key' => $opt, 'updated_at' => $at, 'surface' => $surface, 'platform' => null];
    }

    /**
     * The public percentages and Admin's counted totals come from the same rows: for any mix of real, internal and
     * capped guesses, Admin's counted per option (all sources) equals the public counts, and so do the percentages.
     */
    public function testPublicResultsEqualAdminCountedTotals(): void
    {
        $internal = ['u-admin' => 'internal', 'u-tester' => 'internal'];
        $isInternal = ContestTeaserStats::internalGuess($internal, ['g-linked' => true], ['inst-int' => true]);
        mt_srand(7);
        for ($round = 0; $round < 50; $round++) {
            $rows = [];
            $n = mt_rand(0, 40);
            for ($i = 0; $i < $n; $i++) {
                $opt = ContestTeaser::OPTION_KEYS[mt_rand(0, 2)];
                $ip = mt_rand(0, 3) === 0 ? null : 'net' . mt_rand(1, 4);
                $at = sprintf('2026-12-10 %02d:%02d:00', mt_rand(0, 23), mt_rand(0, 59));
                $rows[] = match (mt_rand(0, 5)) {
                    0 => self::g($opt, 'u-admin', null, $ip, $at),
                    1 => self::g($opt, null, 'g-linked', $ip, $at, 'web'),
                    2 => ['install_id' => 'inst-int'] + self::g($opt, null, null, $ip, $at),
                    3 => self::g($opt, 'u-real' . $i, null, $ip, $at, 'join'),
                    default => self::g($opt, null, null, $ip, $at, 'web'),
                };
            }
            $marked = ContestTeaser::markCounted($rows, $isInternal);
            $public = ContestTeaser::tally($marked);
            $admin = ContestTeaserStats::guessTotals($marked);
            foreach (ContestTeaser::OPTION_KEYS as $k) {
                self::assertSame($public['counts'][$k], array_sum($admin['counted'][$k]), "round {$round}, option {$k}");
            }
            $adminCounts = array_map('array_sum', $admin['counted']);
            self::assertSame(ContestTeaser::percentages($adminCounts), ContestTeaser::percentages($public['counts']));
            self::assertSame($public['raw'], array_sum(array_map('array_sum', $admin['raw'])));
        }
    }

    /** Prod on 2026-12-10: 3 real guesses (one each) + 3 internal ones. The players see 3 counted, locked, 7 to go. */
    public function testInternalGuessesNeverReachThePublicResults(): void
    {
        $isInternal = ContestTeaserStats::internalGuess(['u-jac' => 'internal', 'u-bison' => 'internal', 'u-clem' => 'internal'], [], []);
        $rows = [self::g('a'), self::g('b'), self::g('c', null, null, 'net1'),
                 self::g('a', 'u-bison'), self::g('c', 'u-jac', null, 'net1'), self::g('a', 'u-clem')];
        $t = ContestTeaser::tally(ContestTeaser::markCounted($rows, $isInternal));
        self::assertSame(['a' => 1, 'b' => 1, 'c' => 1], $t['counts']);
        self::assertSame(3, $t['total']);
        self::assertNull(ContestTeaser::percentages($t['counts']));
    }

    /**
     * The answer can't be read off the internal guesses: the team knows it, so their guesses lean to it. Any number of
     * internal guesses on the answer leaves the public counts (and percentages) exactly as without them, and internal
     * guesses never take a network's slot from a real one.
     */
    public function testTheAnswerCannotBeInferredFromInternalGuesses(): void
    {
        $team = [];
        for ($i = 0; $i < 30; $i++) $team['u-team' . $i] = 'internal';
        $isInternal = ContestTeaserStats::internalGuess($team, [], []);
        $real = [];
        foreach (['a', 'b', 'c', 'b', 'c', 'a', 'b', 'c', 'a', 'b', 'c'] as $i => $opt) $real[] = self::g($opt, null, null, $i < 6 ? 'office' : null, sprintf('2026-12-10 09:%02d:00', $i));
        $base = ContestTeaser::tally(ContestTeaser::markCounted($real, $isInternal));
        foreach (ContestTeaser::OPTION_KEYS as $answer) {
            $withTeam = $real;
            // The team guesses the answer, latest, from the same office network as real players.
            for ($i = 0; $i < 30; $i++) $withTeam[] = self::g($answer, 'u-team' . $i, null, 'office', '2026-12-10 23:00:00');
            $t = ContestTeaser::tally(ContestTeaser::markCounted($withTeam, $isInternal));
            self::assertSame($base['counts'], $t['counts'], "answer {$answer} leaked");
            self::assertSame(ContestTeaser::percentages($base['counts']), ContestTeaser::percentages($t['counts']));
        }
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
