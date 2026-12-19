<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/ProfileNudge.php';

final class ProfileNudgeTest extends TestCase
{
    public function testIncompleteWithoutPhotoOrBio(): void
    {
        $this->assertTrue(ProfileNudge::incomplete(null, 'Hi'));
        $this->assertTrue(ProfileNudge::incomplete('https://x/y.jpg', '  '));
        $this->assertFalse(ProfileNudge::incomplete('https://x/y.jpg', 'Coffee lover'));
    }

    public function testNewAccountIsDueADayAfterSignUp(): void
    {
        $created = (int) strtotime('2026-12-20 08:00:00 UTC');
        $this->assertSame($created + 86400, ProfileNudge::dueAt('abc', $created));
    }

    public function testOlderAccountsAreSpreadOverThreeDaysFromLaunch(): void
    {
        $launch = (int) strtotime(ProfileNudge::LAUNCH);
        $old = (int) strtotime('2026-11-01 00:00:00 UTC');
        $slots = [];
        foreach (['a1', 'b2', 'c3', 'd4', 'e5', 'f6'] as $id) {
            $due = ProfileNudge::dueAt($id, $old);
            $this->assertGreaterThanOrEqual($launch, $due);
            $this->assertLessThan($launch + ProfileNudge::SPREAD_HOURS * 3600, $due);
            $slots[$due] = true;
        }
        $this->assertGreaterThan(1, count($slots));
        $this->assertSame(ProfileNudge::dueAt('a1', $old), ProfileNudge::dueAt('a1', $old));
    }
}
