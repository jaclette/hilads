<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/UserRepository.php';
require_once __DIR__ . '/../src/AnalyticsService.php';
require_once __DIR__ . '/../src/PlayerAnalytics.php';

/** Tracking item 5 (2026-12-04): the game's real steps as server events. */
final class PlayerAnalyticsTest extends TestCase
{
    public function testTheThresholdFiresOnceAtTen(): void
    {
        $this->assertFalse(PlayerAnalytics::crossedThreshold(9));
        $this->assertTrue(PlayerAnalytics::crossedThreshold(10));
        $this->assertFalse(PlayerAnalytics::crossedThreshold(11), 'never again after an edit re-approved');
    }

    public function testDemoSeedAndSuggestionPhotosAreNeverCounted(): void
    {
        putenv('POSTHOG_API_KEY=phc_test');
        AnalyticsService::reset();
        foreach (['is_demo', 'is_seed', 'is_suggestion'] as $flag) {
            PlayerAnalytics::photoApproved(['id' => 'p1', 'user_id' => 'u1', $flag => true]);
        }
        $this->assertSame([], AnalyticsService::pending());
        putenv('POSTHOG_API_KEY');
    }
}
