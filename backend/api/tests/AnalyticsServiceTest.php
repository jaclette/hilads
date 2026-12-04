<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/UserRepository.php';
require_once __DIR__ . '/../src/AnalyticsService.php';

/**
 * Server-side PostHog events (fix 2026-12-04): queued during the request, sent in one /batch/ call
 * after the response. Nothing here touches the network: tests never register the shutdown send.
 */
final class AnalyticsServiceTest extends TestCase
{
    private string|false $prevKey;

    protected function setUp(): void
    {
        $this->prevKey = getenv('POSTHOG_API_KEY');
        putenv('POSTHOG_API_KEY=phc_test');
        AnalyticsService::reset();
    }

    protected function tearDown(): void
    {
        AnalyticsService::reset();
        putenv($this->prevKey === false ? 'POSTHOG_API_KEY' : 'POSTHOG_API_KEY=' . $this->prevKey);
    }

    public function testCaptureQueuesInsteadOfSendingInline(): void
    {
        AnalyticsService::capture('user_registered', 'u1', ['city' => 'paris']);
        AnalyticsService::defer('joined_city', 'g1', ['channel' => 20]);

        $q = AnalyticsService::pending();
        $this->assertCount(2, $q);
        $this->assertSame('user_registered', $q[0]['event']);
        $this->assertSame('u1', $q[0]['distinct_id']);
        $this->assertSame('paris', $q[0]['properties']['city']);
        $this->assertSame('backend', $q[0]['properties']['platform']);
        $this->assertSame('hilads-backend', $q[0]['properties']['$lib']);
        $this->assertTrue($q[0]['properties']['$geoip_disable'], 'never the server\'s own location');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $q[0]['timestamp']);
        $this->assertSame('joined_city', $q[1]['event']);
    }

    public function testNothingIsQueuedWithoutAKeyOrAnId(): void
    {
        putenv('POSTHOG_API_KEY');
        AnalyticsService::capture('user_registered', 'u1');
        putenv('POSTHOG_API_KEY=phc_test');
        AnalyticsService::capture('user_registered', '');
        $this->assertSame([], AnalyticsService::pending());
    }

    public function testTheBatchPayloadHasPostHogsShape(): void
    {
        $e = AnalyticsService::buildEvent('photo_posted', 'u9', ['n' => 3], '2026-12-04T10:00:00Z');
        $b = AnalyticsService::buildBatch('phc_x', [$e]);
        $this->assertSame('phc_x', $b['api_key']);
        $this->assertSame([[
            'event' => 'photo_posted', 'distinct_id' => 'u9',
            'properties' => ['n' => 3, 'platform' => 'backend', '$lib' => 'hilads-backend', '$geoip_disable' => true],
            'timestamp' => '2026-12-04T10:00:00Z',
        ]], $b['batch']);
    }

    public function testTheReviewAccountIsDroppedAndInternalAccountsAreMarked(): void
    {
        $ev = fn ($id) => AnalyticsService::buildEvent('joined_city', $id, [], '2026-12-04T10:00:00Z');
        $out = AnalyticsService::markInternal([$ev('rev'), $ev('owner'), $ev('player')], ['rev' => 'review', 'owner' => 'internal']);
        $this->assertSame(['owner', 'player'], array_column($out, 'distinct_id'));
        $this->assertSame(['$internal_or_test_user' => true], $out[0]['properties']['$set']);
        $this->assertArrayNotHasKey('$set', $out[1]['properties']);
    }

    public function testAnExistingSetIsKept(): void
    {
        $e = AnalyticsService::buildEvent('x', 'owner', ['$set' => ['plan' => 'a']], '2026-12-04T10:00:00Z');
        $out = AnalyticsService::markInternal([$e], ['owner' => 'internal']);
        $this->assertSame(['plan' => 'a', '$internal_or_test_user' => true], $out[0]['properties']['$set']);
    }

    public function testInternalUsernamesComeFromTheEnvironment(): void
    {
        putenv('ANALYTICS_INTERNAL_USERNAMES= Jaclette, qa_rich,,QA iOS ,jaclette');
        $this->assertSame(['jaclette', 'qa_rich', 'qa ios'], AnalyticsService::internalUsernames());
        putenv('ANALYTICS_INTERNAL_USERNAMES');
        $this->assertSame([], AnalyticsService::internalUsernames());
    }

    public function testSignUpMergesTheGuestIntoTheAccount(): void
    {
        AnalyticsService::mergeGuest('u1', 'g1');
        AnalyticsService::mergeGuest('u1', null);
        AnalyticsService::mergeGuest('u1', 'u1');
        $q = AnalyticsService::pending();
        $this->assertCount(1, $q);
        $this->assertSame('$merge_dangerously', $q[0]['event']);
        $this->assertSame('u1', $q[0]['distinct_id']);
        $this->assertSame('g1', $q[0]['properties']['alias']);
    }

    public function testFlushWithAnEmptyQueueSendsNothing(): void
    {
        $this->assertFalse(AnalyticsService::flush());
    }

    public function testThePostHogReplyCanNeverReachTheApiResponse(): void
    {
        // The 16 April version had CURLOPT_RETURNTRANSFER => false: a successful send would have
        // printed {"status":"Ok"} after the API's JSON. Guard the source against that coming back.
        $src = file_get_contents(__DIR__ . '/../src/AnalyticsService.php');
        $this->assertStringContainsString('CURLOPT_RETURNTRANSFER    => true', $src);
        $this->assertStringNotContainsString('CURLOPT_RETURNTRANSFER => false', $src);
    }
}
