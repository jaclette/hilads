<?php

declare(strict_types=1);

/**
 * Server-side PostHog events for the game's real steps (owner, 2026-12-04, tracking item 5): the
 * database knows them, the clients don't (a photo is approved by a moderator, or at once for a
 * trusted author). Sent with AnalyticsService (after the response; never fatal).
 *
 *   photo_posted          {proof_id, challenge_date, city, country, status, posted_count}
 *   photo_approved        {proof_id, challenge_date, city, country, approved_count, first_photo}
 *   photos_10_approved    {approved_count: 10}: the "really plays" threshold (Launch Season goal)
 *   contest_joined        {season_id, season_test, country, tester}
 *
 * Counts: the player's own photos, never demo / seed / suggestion ones.
 */
class PlayerAnalytics
{
    public const THRESHOLD = 10;

    public static function photoPosted(array $proof): void
    {
        try {
            $userId = (string) ($proof['user_id'] ?? '');
            if ($userId === '') return;
            $status = (string) ($proof['moderation_status'] ?? 'pending');
            AnalyticsService::capture('photo_posted', $userId, self::proofProps($proof) + [
                'status'       => $status,
                'posted_count' => self::count($userId, false),
            ]);
            // A trusted author's photo is approved at once: no moderation step will send it.
            if ($status === 'approved') self::photoApproved($proof);
        } catch (\Throwable $e) {
            error_log('[analytics] photo_posted: ' . $e->getMessage());
        }
    }

    public static function photoApproved(array $proof): void
    {
        try {
            $userId = (string) ($proof['user_id'] ?? '');
            if ($userId === '' || !empty($proof['is_demo']) || !empty($proof['is_seed']) || !empty($proof['is_suggestion'])) return;
            $n = self::count($userId, true);
            AnalyticsService::capture('photo_approved', $userId, self::proofProps($proof) + [
                'approved_count' => $n,
                'first_photo'    => $n === 1,
            ]);
            if (self::crossedThreshold($n)) {
                AnalyticsService::capture('photos_10_approved', $userId, ['approved_count' => $n]);
            }
        } catch (\Throwable $e) {
            error_log('[analytics] photo_approved: ' . $e->getMessage());
        }
    }

    /** Exactly at the threshold: an approval after an edit or a re-approval never sends it twice. */
    public static function crossedThreshold(int $approvedCount): bool
    {
        return $approvedCount === self::THRESHOLD;
    }

    public static function contestJoined(array $season, string $userId, ?string $country): void
    {
        try {
            $st = Database::pdo()->prepare("SELECT EXISTS (SELECT 1 FROM contest_testers WHERE season_id = ? AND user_id = ?)");
            $st->execute([$season['id'], $userId]);
            AnalyticsService::capture('contest_joined', $userId, [
                'season_id'   => (int) $season['id'],
                'season_test' => !empty($season['is_test']),
                'country'     => $country,
                'tester'      => (bool) $st->fetchColumn(),
            ]);
        } catch (\Throwable $e) {
            error_log('[analytics] contest_joined: ' . $e->getMessage());
        }
    }

    private static function proofProps(array $proof): array
    {
        return [
            'proof_id'       => (string) ($proof['id'] ?? ''),
            'challenge_date' => $proof['challenge_date'] ?? null,
            'city'           => $proof['city_name'] ?? null,
            'country'        => $proof['city_country'] ?? ($proof['country'] ?? null),
        ];
    }

    private static function count(string $userId, bool $approvedOnly): int
    {
        $st = Database::pdo()->prepare("
            SELECT count(*) FROM daily_proofs
            WHERE user_id = ? AND NOT coalesce(is_demo, false) AND NOT coalesce(is_seed, false) AND NOT coalesce(is_suggestion, false)
              AND moderation_status " . ($approvedOnly ? "= 'approved'" : "<> 'removed'"));
        $st->execute([$userId]);
        return (int) $st->fetchColumn();
    }
}
