<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Contest.php';
require_once __DIR__ . '/../src/ContestTeaser.php';
require_once __DIR__ . '/../src/PromoSeed.php';
require_once __DIR__ . '/../src/PromoPlanner.php';

/** The promo planner's guard rail, variables and link (2026-12-10). Pure. */
final class PromoPlannerTest extends TestCase
{
    private const OPTS = [['key' => 'a', 'label' => 'Vietnam'], ['key' => 'b', 'label' => 'Japan'], ['key' => 'c', 'label' => 'Mexico']];

    public function testVietnamAloneIsFlaggedNotTheListOfThree(): void
    {
        $this->assertSame([], PromoPlanner::vietnamAlone("I'm not saying where yet. Vietnam, Japan or Mexico. What's your guess?"));
        $this->assertSame([], PromoPlanner::vietnamAlone('Vietnam for the food, Japan for the trains, Mexico for the colours.'));
        $this->assertSame(['Pack for Vietnam!'], PromoPlanner::vietnamAlone('Big news. Pack for Vietnam! See you.'));
        $this->assertSame(['Việt Nam is calling'], PromoPlanner::vietnamAlone("Việt Nam is calling\nGuess now"));
    }

    public function testNoSeedPostNamesVietnamAlone(): void
    {
        foreach (PromoSeed::POSTS as $p) $this->assertSame([], PromoPlanner::vietnamAlone($p[5] . "\n" . ($p[6] ?? '')), $p[0]);
    }

    public function testAVariableNamingVietnamIsCaught(): void
    {
        $p = ['short_id' => 't7', 'channel' => 'threads', 'planned_at' => '2026-12-16 12:00:00+00', 'status' => 'ready', 'angle' => 'results',
              'body' => '{{guesses}} of you have guessed so far, and {{leader}} is winning.', 'reply' => null];
        $vars = ['guesses' => '60', 'leader' => 'Vietnam', 'start_date' => 'February 1', 'goal' => '500', 'revealAt' => '2027-01-01 14:00:00+00'];
        $w = PromoPlanner::warnings($p, $vars, [], strtotime('2026-12-10 00:00:00 UTC'));
        $this->assertCount(1, $w);
        $this->assertStringContainsString('and Vietnam is winning', $w[0]);
        $this->assertSame([], PromoPlanner::warnings($p, ['leader' => 'Japan'] + $vars, [], strtotime('2026-12-10 00:00:00 UTC')));
        // After the reveal, naming it is the point.
        $this->assertSame([], PromoPlanner::warnings(['planned_at' => '2027-01-02 12:00:00+00'] + $p, $vars, [], strtotime('2026-12-10 00:00:00 UTC')));
    }

    public function testLeaderNeverOnATieNorWithoutGuesses(): void
    {
        $this->assertSame('Vietnam', PromoPlanner::leader(['a' => 6, 'b' => 2, 'c' => 2], self::OPTS));
        // Under ContestTeaser::MIN_FOR_PCT counted guesses (10 since 2026-12-12) no leader, as the app shows no percentages.
        $this->assertNull(PromoPlanner::leader(['a' => 3, 'b' => 1, 'c' => 1], self::OPTS));
        $this->assertNull(PromoPlanner::leader(['a' => 0, 'b' => 0, 'c' => 0], self::OPTS));
        $this->assertSame('Japan', PromoPlanner::leader(['a' => 5, 'b' => 12, 'c' => 4], self::OPTS));
        $this->assertNull(PromoPlanner::leader(['a' => 10, 'b' => 10, 'c' => 4], self::OPTS));
    }

    public function testDaysLeftCountsSaigonDays(): void
    {
        // The reveal: January 1 14:00 UTC = 21:00 in Saigon.
        $this->assertSame(22, PromoPlanner::daysLeft('2027-01-01 14:00:00+00', '2026-12-10'));
        $this->assertSame(9, PromoPlanner::daysLeft('2027-01-01 14:00:00+00', '2026-12-23'));
        $this->assertSame(0, PromoPlanner::daysLeft('2027-01-01 14:00:00+00', '2027-01-02'));
        $this->assertNull(PromoPlanner::daysLeft(null, '2026-12-10'));
    }

    public function testFillAndLink(): void
    {
        $p = ['short_id' => 't12', 'channel' => 'threads', 'planned_at' => '2026-12-23 12:00:00+00'];
        $vars = ['guesses' => '57', 'leader' => 'Japan', 'start_date' => 'February 1', 'goal' => '500', 'revealAt' => '2027-01-01 14:00:00+00'];
        $out = PromoPlanner::fill('{{leader}} ahead, {{days_left}} days. {{link}} · {{goal}} · {{nope}}', $p, $vars, '2026-12-10');
        $this->assertSame('Japan ahead, 9 days. https://hilads.live/join?utm_source=threads&utm_campaign=dec_mystery&utm_content=t12 · 500 · {{nope}}', $out['text']);
        $this->assertSame(['nope'], $out['missing']);
        $this->assertSame(['leader'], PromoPlanner::fill('{{leader}}', $p, ['leader' => null] + $vars, '2026-12-10')['missing']);
    }

    public function testSeedIdsAreUniqueAndTimesParse(): void
    {
        $ids = array_column(PromoSeed::POSTS, 0);
        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertSame('2026-12-10 12:00:00+00:00', PromoPlanner::fromLocal('2026-12-10T19:00'));
    }

    // ── 2026-12-10 adjustments: wording, languages, Threads length ─────────────

    public function testWordingCatchesPaidByMeAndSevenDayTrip(): void
    {
        foreach (["I'm sending one person on a trip, all paid by me.", "Instead of ads, I'm paying for one player's trip.",
                  "the best player wins a trip that I am paying for", 'Why would I pay for a stranger’s holiday?',
                  'Un voyage payé par moi.', 'Je paie le voyage.'] as $t) {
            $this->assertCount(1, PromoPlanner::wording($t), $t);
        }
        foreach (['A 7-day trip for the best player.', 'a seven day trip', 'Un voyage de 7 jours.'] as $t) {
            $this->assertSame(['“7-day trip”: say “7 days” or “a week”.'], PromoPlanner::wording($t), $t);
        }
        $this->assertSame([], PromoPlanner::wording('Hilads is offering one player a week away: 7 days in a mystery destination.'));
    }

    public function testNoSeedTextBreaksTheWordingOrTheVietnamRule(): void
    {
        foreach (PromoSeed::POSTS as $p) $this->assertSame([], PromoPlanner::wording($p[5] . "\n" . ($p[6] ?? '')), $p[0]);
        foreach (PromoSeed::FR as $id => [$body, $reply]) {
            $this->assertSame([], PromoPlanner::wording($body . "\n" . $reply), $id . '-fr');
            $this->assertSame([], PromoPlanner::vietnamAlone($body), $id . '-fr');
        }
        // Every reworded post had an old text that the rule catches (so the pass replaces what it should).
        foreach (PromoSeed::REWORDED as $id => $olds) foreach ($olds as $old) $this->assertNotSame([], PromoPlanner::wording($old), $id);
    }

    public function testFrenchVietnamAloneAndTheListOfThree(): void
    {
        $this->assertSame([], PromoPlanner::vietnamAlone('Vietnam, Japon ou Mexique. Ton pronostic ?'));
        $this->assertSame(['Direction le Viêt Nam !'], PromoPlanner::vietnamAlone('Direction le Viêt Nam ! À bientôt.'));
    }

    public function testATranslatedPostLinksToItsLanguageAndFillsItsLeader(): void
    {
        $p = ['short_id' => 't7-fr', 'channel' => 'threads', 'lang' => 'fr', 'planned_at' => null];
        $this->assertSame('https://hilads.live/fr/join?utm_source=threads&utm_campaign=dec_mystery&utm_content=t7-fr', PromoPlanner::link($p));
        $vars = ['guesses' => '9', 'leader' => 'Mexico', 'leader_i18n' => ['en' => 'Mexico', 'fr' => 'Mexique'],
                 'start_date' => 'February 1', 'start_date_i18n' => ['fr' => '1er février'], 'goal' => '500', 'revealAt' => null];
        $this->assertSame('Mexique, 1er février', PromoPlanner::fill('{{leader}}, {{start_date}}', $p, $vars, '2026-12-10')['text']);
        $this->assertSame('Mexico, February 1', PromoPlanner::fill('{{leader}}, {{start_date}}', ['lang' => 'en'] + $p, $vars, '2026-12-10')['text']);
        $this->assertSame('1er février', PromoPlanner::frDate(new DateTimeImmutable('2027-02-01')));
        $this->assertSame('14 décembre', PromoPlanner::frDate(new DateTimeImmutable('2026-12-14')));
    }

    public function testThreadsOver500AndAnUntranslatedCopyWarn(): void
    {
        $base = ['short_id' => 't9', 'channel' => 'threads', 'lang' => 'en', 'planned_at' => null, 'status' => 'idea', 'angle' => 'x', 'reply' => null];
        $vars = ['revealAt' => null];
        $long = PromoPlanner::warnings($base + ['body' => str_repeat('a', 501)], $vars, [], 1_800_000_000);
        $this->assertContains('The text has 501 characters: Threads takes 500 at most.', $long);
        $this->assertSame([], PromoPlanner::warnings($base + ['body' => str_repeat('a', 500)], $vars, [], 1_800_000_000));
        $fb = ['channel' => 'facebook_group'] + $base + ['body' => str_repeat('a', 900)];
        $this->assertSame([], PromoPlanner::warnings($fb, $vars, [], 1_800_000_000));
        $copy = ['lang' => 'fr', 'short_id' => 't9-fr', 'source_short' => 't9', 'source_body' => 'Hello'] + $base + ['body' => 'Hello'];
        $this->assertContains('Still the text of T9: translate it.', PromoPlanner::warnings($copy, $vars, [], 1_800_000_000));
    }

    public function testEveryThreadsSeedPostFitsIn500(): void
    {
        $vars = ['guesses' => '99999', 'leader' => 'Vietnam', 'leader_i18n' => ['fr' => 'Vietnam'], 'start_date' => 'February 1', 'goal' => '500', 'revealAt' => '2027-01-01 14:00:00+00'];
        foreach (PromoSeed::POSTS as $p) {
            if ($p[1] !== 'threads') continue;
            foreach (['en' => [$p[5], $p[6]], 'fr' => PromoSeed::FR[$p[0]]] as $lang => [$body, $reply]) {
                $post = ['short_id' => $p[0] . ($lang === 'en' ? '' : '-fr'), 'channel' => 'threads', 'lang' => $lang, 'planned_at' => null];
                $this->assertLessThanOrEqual(500, mb_strlen(PromoPlanner::fill($body, $post, $vars, '2026-12-10')['text']), $post['short_id']);
                $this->assertLessThanOrEqual(500, mb_strlen(PromoPlanner::fill((string) $reply, $post, $vars, '2026-12-10')['text']), $post['short_id'] . ' reply');
            }
        }
    }
}
