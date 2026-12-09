<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Launch Season isolation: the contest code only READS the permanent score (score_events),
 * never writes it, never sends
 * a push or a notification (two exceptions in ContestNotify: the single "season is live" push to the
 * Notify-me taps, and since 2026-12-09 the winner announcement to the participants), and only writes contest_* tables. A source check, so a later change that
 * breaks the rule fails here.
 */
final class ContestIsolationTest extends TestCase
{
    private static function sources(bool $withNotify = false): array
    {
        $root = __DIR__ . '/..';
        $files = [$root . '/src/Contest.php'];
        foreach (glob($root . '/admin/contest*.php') ?: [] as $f) $files[] = $f;
        if ($withNotify) $files[] = $root . '/src/ContestNotify.php';
        // Code only: the comments may name what the contest never touches.
        $code = static function (string $f): string {
            $out = '';
            foreach (token_get_all((string) file_get_contents($f)) as $t) {
                if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
                $out .= is_array($t) ? $t[1] : $t;
            }
            return $out;
        };
        return array_combine($files, array_map($code, $files));
    }

    public function testNoPermanentScoreWriteNoPushNoNotification(): void
    {
        foreach (self::sources() as $file => $src) {
            // The campaign READS the regular points (score_events) since 2026-11-26; writing them is
            // caught by testWritesOnlyContestTables, and any other use of the table here fails below.
            preg_match_all('/\bscore_events\b/', $src, $all);
            preg_match_all('/\b(?:FROM|JOIN)\s+score_events\b/i', $src, $reads);
            self::assertSame(count($all[0]), count($reads[0]), basename($file) . ' only reads score_events (FROM / JOIN)');
            foreach (['MonthlyRankService', 'PushService', 'MobilePushService', 'PushBroadcastService',
                      'NotificationRepository', 'DailyNotify', 'DailyPushes', 'Invites::notify', 'score_alltime', 'score_month'] as $needle) {
                self::assertFalse(str_contains($src, $needle), basename($file) . " must not use {$needle}");
            }
        }
    }

    public function testTheOnlyPushIsTheLiveNotice(): void
    {
        $src = self::sources(true)[__DIR__ . '/../src/ContestNotify.php'];
        // The same live notice reaches app guests (no account, so no bell row): their device tokens, once.
        self::assertSame(1, substr_count($src, 'MobilePushService::'), 'ContestNotify pushes guests in one place');
        self::assertSame(1, substr_count($src, 'MobilePushService::sendToTokens('), 'ContestNotify pushes guests by token only');
        // 2026-12-10: the same guest push carries the live notice or the reveal ($type is one of the two, nothing else).
        self::assertMatchesRegularExpression('/sendToTokens\([^;]*\$type\)/s', $src, 'the guest push is a contest notice');
        self::assertStringContainsString("\$type = \$reveal === null ? self::TYPE : self::REVEAL_TYPE;", $src);
        $src = str_replace('MobilePushService::sendToTokens(', '', $src);
        foreach (['score_events', 'MonthlyRankService', 'PushService', 'MobilePushService', 'PushBroadcastService',
                  'DailyNotify', 'DailyPushes', 'score_alltime', 'score_month'] as $needle) {
            self::assertFalse(str_contains($src, $needle), "ContestNotify.php must not use {$needle}");
        }
        self::assertSame(1, substr_count($src, 'NotificationRepository::'), 'ContestNotify writes notifications in one place');
        self::assertStringContainsString("TYPE = 'contest_live'", $src);
        // 2026-12-09, the owner's second exception: the winner announcement. The one writer only takes the two notices.
        self::assertStringContainsString("RESULTS_TYPE = 'contest_results'", $src);
        // 2026-12-10, the owner's third exception: the teaser's reveal, to the "I'm in" taps.
        self::assertStringContainsString("REVEAL_TYPE = 'contest_reveal'", $src);
        self::assertMatchesRegularExpression('/in_array\(\$type, \[self::TYPE, self::RESULTS_TYPE, self::REVEAL_TYPE\], true\)/', $src, 'only the three contest notices');
        preg_match_all('/self::bell\([^,]+, self::([A-Z_]+),/', $src, $m);
        self::assertSame(['TYPE', 'REVEAL_TYPE', 'RESULTS_TYPE'], array_values(array_unique($m[1])), 'the live notice, the reveal and the announcement, nothing else');
    }

    public function testTheAnnouncementGoesToTheParticipantsOnceAfterTheWinnerIsAnnounced(): void
    {
        $src = self::sources(true)[__DIR__ . '/../src/ContestNotify.php'];
        preg_match('/function dispatchResults\(\).*?\n    \}/s', $src, $fn);
        self::assertNotEmpty($fn);
        $fn = $fn[0];
        self::assertStringContainsString('FROM contest_participants cp', $fn, 'participants only');
        self::assertStringContainsString('NOT cp.disqualified', $fn);
        self::assertStringContainsString('Contest::announced(', $fn, 'never before the winner is announced');
        self::assertStringContainsString('results_notified_at IS NULL RETURNING id', $fn, 'claimed once');
        self::assertStringContainsString('results_at IS NOT NULL', $fn, 'a season without an announcement time never pushes');
    }

    public function testTheRevealGoesOnceToTheImInTapsAfterTheConfirmedAnswer(): void
    {
        $src = self::sources(true)[__DIR__ . '/../src/ContestNotify.php'];
        preg_match('/function dispatchReveal\(\).*?\n    \}/s', $src, $fn);
        self::assertNotEmpty($fn);
        $fn = $fn[0];
        self::assertStringContainsString('FROM contest_interest ci', $fn, '"I\'m in" taps only');
        self::assertStringContainsString('teaser_answer_confirmed_at IS NOT NULL AND teaser_reveal_at <= now()', $fn, 'never before the confirmed reveal');
        self::assertStringContainsString("status = 'running'", $fn, 'a published season only');
        self::assertStringContainsString('reveal_notified_at IS NULL RETURNING id', $fn, 'claimed once');
        self::assertStringContainsString('reveal_email_sent_at IS NULL RETURNING 1', $fn, 'one email per row');
        self::assertStringContainsString('ci.email_ok AND ci.email_unsubscribed_at IS NULL', $fn, 'the email only under the consent, not unsubscribed');
    }

    public function testWritesOnlyContestTables(): void
    {
        foreach (self::sources(true) as $file => $src) {
            preg_match_all('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+([a-z_]+)/i', $src, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                if (strtoupper($hit[1]) === 'UPDATE' && in_array(strtolower($hit[2]), ['set'], true)) continue;   // ON CONFLICT DO UPDATE SET
                self::assertStringStartsWith('contest_', strtolower($hit[2]), basename($file) . ' writes ' . $hit[2]);
            }
        }
    }
}
