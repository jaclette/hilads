<?php

declare(strict_types=1);

/**
 * Per-viewer Daily caches (Today / the sheet): the streak and the Local Pass per user per challenge day,
 * and Today's header reused by the sheet that the app prefetches right after it.
 *
 * Every key holds the viewer (user id, or 'guest' where nothing in the value is personal), the challenge
 * date (DailyClock::currentDate: it rolls over at the daily drop, not at midnight UTC) and the user's
 * generation. Anything that changes a user's photos, passes or votes calls bump($userId): the user's keys
 * change at once and the old entries are never read again (they expire on their own).
 *
 * File cache (Cache), one per server: a bump reaches the server that handled the write. Production runs
 * one API server (render.yaml); with several, a bump would need a shared store.
 */
final class DailyViewerCache
{
    /** Today's header kept for the sheet's prefetch (seconds). */
    public const HEADER_TTL = 60;

    /** A new generation for this user: their per-day caches and the reused header are recomputed. */
    public static function bump(?string $userId): void
    {
        if ($userId === null || $userId === '') return;
        Cache::set(self::genKey($userId), ['g' => bin2hex(random_bytes(6))], 2 * 86400);
    }

    public static function generation(string $userId): string
    {
        return (string) (Cache::get(self::genKey($userId))['g'] ?? 'g0');
    }

    private static function genKey(string $userId): string
    {
        return 'daily_viewer_gen_v1:' . $userId;
    }

    /** Key of a per-user, per-day value: kind, user, generation, challenge date [, extra]. */
    public static function key(string $kind, string $userId, string $extra = ''): string
    {
        return 'daily_viewer_v1:' . $kind . ':' . $userId . ':' . self::generation($userId) . ':' . DailyClock::currentDate()
             . ($extra !== '' ? ':' . $extra : '');
    }

    /** Until the next drop (+ a minute): a per-day value never outlives its day. */
    public static function dayTtl(): int
    {
        return max(60, DailyClock::secondsLeft(DailyClock::now()) + 60);
    }

    /** A per-user, per-day value: computed once per day, recomputed after a bump(). */
    public static function day(string $kind, string $userId, string $extra, callable $producer): mixed
    {
        $hit = Cache::remember(self::key($kind, $userId, $extra), self::dayTtl(), static fn(): array => ['v' => $producer()]);
        return $hit['v'] ?? $producer();
    }

    /**
     * The key of Today's header for this viewer (signed in: theirs; a guest's header has nothing personal),
     * city and language, plus what else shapes the JSON for this client: the theme keys it knows (older
     * apps get older keys) and the host and scheme its thumbnail links are built on.
     */
    public static function headerKey(string $date, ?string $cityId, ?string $userId, string $locale): string
    {
        $who    = $userId !== null ? $userId . ':' . self::generation($userId) : 'guest';
        $host   = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $client = 't' . DailyThemes::clientVersion() . ':' . ($host !== '' ? R2Uploader::requestScheme($host) . '://' . $host : 'cli');
        return 'daily_header_v1:' . $who . ':' . $date . ':' . ($cityId ?? '-') . ':' . $locale . ':' . md5($client);
    }
}
