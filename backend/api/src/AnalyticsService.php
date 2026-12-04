<?php

declare(strict_types=1);

/**
 * PostHog server-side analytics.
 *
 * Usage:
 *   AnalyticsService::capture('user_registered', $userId, ['city' => 'paris']);
 *   AnalyticsService::defer('joined_city', $guestId, [...]);   // same thing (kept for old call sites)
 *
 * Events are queued during the request and sent in ONE call to PostHog's /batch/ endpoint at
 * shutdown, after the response has been delivered to the client (Response::finishEarly: Render
 * runs mod_php, with no fastcgi_finish_request). Fire-and-forget: failures are logged, never fatal.
 *
 * History: from 16 April to 4 December 2026 nothing arrived. The call had a 300 ms connect / 500 ms
 * total timeout, below the ~0.4 s a TLS handshake to the EU servers takes from Asia, so every send
 * timed out (and, running before the response closed, cost each tracked request ~300 ms).
 */
class AnalyticsService
{
    private const CONNECT_TIMEOUT_MS = 2000;
    private const TIMEOUT_MS         = 3000;

    /** @var list<array{event:string,distinct_id:string,properties:array,timestamp:string}> */
    private static array $queue = [];
    private static bool $shutdownRegistered = false;

    public static function capture(string $event, string $distinctId, array $properties = []): void
    {
        if (!self::apiKey() || $distinctId === '') {
            return;
        }
        // The store review account (users.is_review) is never tracked.
        if (UserRepository::isReview($distinctId)) {
            return;
        }

        self::$queue[] = self::buildEvent($event, $distinctId, $properties, gmdate('Y-m-d\TH:i:s\Z'));

        // CLI scripts (daily_tick, daily_close…) send at exit too; unit tests never send.
        if (!self::$shutdownRegistered && !defined('PHPUNIT_COMPOSER_INSTALL') && !defined('__PHPUNIT_PHAR__')) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'flushAfterResponse']);
        }
    }

    /** Kept for existing call sites: capture() already sends after the response. */
    public static function defer(string $event, string $distinctId, array $properties = []): void
    {
        self::capture($event, $distinctId, $properties);
    }

    /** Shutdown hook: deliver the response to the client first, then send the queue. */
    public static function flushAfterResponse(): void
    {
        if (!self::$queue) {
            return;
        }
        if (PHP_SAPI !== 'cli' && method_exists('Response', 'finishEarly')) {
            Response::finishEarly();
        }
        self::flush();
    }

    /**
     * Send everything queued in one /batch/ call. Returns true when PostHog accepted it.
     * Public for CLI scripts (they have no shutdown-after-response) and for the live test.
     */
    public static function flush(): bool
    {
        $queue = self::$queue;
        self::$queue = [];
        $apiKey = self::apiKey();
        if (!$queue || !$apiKey) {
            return false;
        }

        try {
            $ch = curl_init(self::host() . '/batch/');
            curl_setopt_array($ch, [
                CURLOPT_POST              => true,
                CURLOPT_POSTFIELDS        => json_encode(self::buildBatch($apiKey, $queue), JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER        => ['Content-Type: application/json'],
                // Never let PostHog's reply reach the output: it would be appended to the API response.
                CURLOPT_RETURNTRANSFER    => true,
                CURLOPT_CONNECTTIMEOUT_MS => self::CONNECT_TIMEOUT_MS,
                CURLOPT_TIMEOUT_MS        => self::TIMEOUT_MS,
                CURLOPT_NOSIGNAL          => 1,
            ]);
            $body   = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error  = curl_error($ch);
            curl_close($ch);

            if ($body === false || $status < 200 || $status >= 300) {
                error_log('[analytics] batch of ' . count($queue) . " failed: HTTP {$status} {$error}");
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            error_log('[analytics] batch failed: ' . $e->getMessage());
            return false;
        }
    }

    /** @return array{event:string,distinct_id:string,properties:array,timestamp:string} */
    public static function buildEvent(string $event, string $distinctId, array $properties, string $timestamp): array
    {
        $properties['platform'] = 'backend';
        $properties['$lib']     = 'hilads-backend';
        return [
            'event'       => $event,
            'distinct_id' => $distinctId,
            'properties'  => $properties,
            'timestamp'   => $timestamp,
        ];
    }

    public static function buildBatch(string $apiKey, array $events): array
    {
        return ['api_key' => $apiKey, 'batch' => array_values($events)];
    }

    /** Events waiting to be sent (tests). */
    public static function pending(): array
    {
        return self::$queue;
    }

    /** Drop the queue (tests). */
    public static function reset(): void
    {
        self::$queue = [];
    }

    private static function apiKey(): string
    {
        return (string) (getenv('POSTHOG_API_KEY') ?: '');
    }

    private static function host(): string
    {
        return rtrim(getenv('POSTHOG_HOST') ?: 'https://eu.i.posthog.com', '/');
    }
}
