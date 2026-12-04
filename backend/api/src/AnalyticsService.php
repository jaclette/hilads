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

        self::$queue[] = self::buildEvent($event, $distinctId, $properties, gmdate('Y-m-d\TH:i:s\Z'));

        // CLI scripts (daily_tick, daily_close…) send at exit too; unit tests never send.
        if (!self::$shutdownRegistered && !defined('PHPUNIT_COMPOSER_INSTALL') && !defined('__PHPUNIT_PHAR__')) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'flushAfterResponse']);
        }
    }

    /**
     * Merge a guest's PostHog person into the account's (sign-up only): the guest's server events
     * (distinct id = the public guest id) and the web / app events identified with it become the
     * account's history. PostHog's $merge_dangerously merges even an identified guest person, which
     * a client identify() can't. Not at sign-in: two accounts used on one device would merge.
     */
    public static function mergeGuest(string $userId, ?string $guestId): void
    {
        if ($guestId === null || $guestId === '' || $guestId === $userId) {
            return;
        }
        self::capture('$merge_dangerously', $userId, ['alias' => $guestId]);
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
        // After the response: the store review account is dropped, internal accounts are marked.
        $queue = self::markInternal($queue, self::internalIds());
        if (!$queue) {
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
        // Sent from Render's servers (Singapore): PostHog must not geolocate that address, or every
        // server event would move the player's country and city to Singapore (2026-12-04).
        $properties['$geoip_disable'] = true;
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

    /**
     * The review account's events are dropped (it is never tracked). Events of internal accounts
     * set the person property $internal_or_test_user = true, the property the project's
     * "Internal / Test users" cohort (95542, the test-account filter) checks.
     *
     * @param array<string,string> $internal user id → 'review' | 'internal'
     */
    public static function markInternal(array $queue, array $internal): array
    {
        $out = [];
        foreach ($queue as $e) {
            $kind = $internal[$e['distinct_id']] ?? null;
            if ($kind === 'review') {
                continue;
            }
            if ($kind === 'internal') {
                $e['properties']['$set'] = ($e['properties']['$set'] ?? []) + ['$internal_or_test_user' => true];
            }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * Accounts that are not real players (one query, only when something is sent):
     * admins, the review account, fake and demo accounts, contest testers, and the usernames
     * listed in ANALYTICS_INTERNAL_USERNAMES (comma-separated: the owner, QA accounts, friends).
     *
     * @return array<string,string> user id → 'review' | 'internal'
     */
    public static function internalIds(): array
    {
        $names = self::internalUsernames();
        try {
            $ph = $names ? implode(',', array_fill(0, count($names), '?')) : "''";
            $st = Database::pdo()->prepare(
                "SELECT id, is_review FROM users
                  WHERE is_review OR is_admin OR is_fake OR is_demo
                     OR id IN (SELECT user_id FROM contest_testers)
                     OR lower(username) IN ($ph)"
            );
            $st->execute($names);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string) $r['id']] = $r['is_review'] ? 'review' : 'internal';
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[analytics] internal accounts lookup failed: ' . $e->getMessage());
            return [];
        }
    }

    /** @return list<string> lower-case usernames from ANALYTICS_INTERNAL_USERNAMES */
    public static function internalUsernames(): array
    {
        $raw = (string) (getenv('ANALYTICS_INTERNAL_USERNAMES') ?: '');
        return array_values(array_unique(array_filter(array_map(
            static fn ($n) => strtolower(trim($n)), explode(',', $raw)
        ), static fn ($n) => $n !== '')));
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
