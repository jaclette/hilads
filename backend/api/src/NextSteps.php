<?php

declare(strict_types=1);

/**
 * "Your next step" (owner, 2026-12-24, docs/mockups/next-step.html): three steps for a signed-in player, in order:
 *   1. a first photo posted (any Daily photo),
 *   2. the profile finished: a profile photo, a home city (Back home's, one of ours or a typed one) and a line of bio,
 *   3. an invite sent (recorded when the app's share says done; a click on the player's link or a friend who joined
 *      with it counts too, for invites sent before this was recorded).
 * Steps 1 and 2 are read from the account; step 3 and every completion from the card are kept in
 * next_step_completions (one row per step, the first time). The card's closes stay on the phone.
 */
class NextSteps
{
    /** The account's steps: {photo, profile: {photo, home, bio}, invite}, each done or not. */
    public static function state(string $userId): array
    {
        $stmt = Database::pdo()->prepare("
            SELECT EXISTS (SELECT 1 FROM daily_proofs p WHERE p.user_id = u.id) AS photo,
                   coalesce(u.profile_photo_url, '') <> '' AS face,
                   (u.home_city_id IS NOT NULL OR coalesce(trim(u.home_city_name), '') <> '') AS home,
                   coalesce(trim(u.about_me), '') <> '' AS bio,
                   (EXISTS (SELECT 1 FROM next_step_completions n WHERE n.user_id = u.id AND n.step = 3)
                    OR EXISTS (SELECT 1 FROM invite_clicks c WHERE c.inviter_user_id = u.id)
                    OR EXISTS (SELECT 1 FROM users f WHERE f.invited_by_user_id = u.id)) AS invite
            FROM users u WHERE u.id = ?
        ");
        $stmt->execute([$userId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $b = static fn($v): bool => $v === true || $v === 't' || $v === 1 || $v === '1';
        return [
            'photo'   => $b($r['photo'] ?? false),
            'profile' => ['photo' => $b($r['face'] ?? false), 'home' => $b($r['home'] ?? false), 'bio' => $b($r['bio'] ?? false)],
            'invite'  => $b($r['invite'] ?? false),
        ];
    }

    /** A step finished: kept once (the first time), with whether the card led to it. */
    public static function complete(string $userId, int $step, bool $fromCard): void
    {
        if ($step < 1 || $step > 3) {
            throw new InvalidArgumentException('step must be 1, 2 or 3');
        }
        Database::pdo()->prepare("
            INSERT INTO next_step_completions (user_id, step, from_card) VALUES (?, ?, ?)
            ON CONFLICT (user_id, step) DO NOTHING
        ")->execute([$userId, $step, $fromCard ? 'true' : 'false']);
    }

    /**
     * Admin › Dashboard: real accounts by their next step (the first not done: 1, 2, 3, or all done), and per day
     * (Saigon day) the steps completed from the card, the last $days days.
     */
    public static function adminSummary(int $days = 14): array
    {
        $pdo = Database::pdo();
        $real = "u.deleted_at IS NULL AND NOT COALESCE(u.is_review, false) AND NOT COALESCE(u.is_admin, false)
            AND NOT COALESCE(u.is_fake, false) AND NOT COALESCE(u.is_demo, false) AND lower(coalesce(u.username, '')) NOT IN ('hilads', 'jaclette')
            AND NOT EXISTS (SELECT 1 FROM contest_testers ct WHERE ct.user_id = u.id)
            AND NOT EXISTS (SELECT 1 FROM user_signups e2e WHERE e2e.user_id = u.id AND e2e.utm->>'utm_content' = 'test_e2e')";
        $at = $pdo->query("
            SELECT CASE
                     WHEN NOT EXISTS (SELECT 1 FROM daily_proofs p WHERE p.user_id = u.id) THEN 1
                     WHEN coalesce(u.profile_photo_url, '') = '' OR coalesce(trim(u.about_me), '') = ''
                          OR (u.home_city_id IS NULL AND coalesce(trim(u.home_city_name), '') = '') THEN 2
                     WHEN NOT (EXISTS (SELECT 1 FROM next_step_completions n WHERE n.user_id = u.id AND n.step = 3)
                               OR EXISTS (SELECT 1 FROM invite_clicks c WHERE c.inviter_user_id = u.id)
                               OR EXISTS (SELECT 1 FROM users f WHERE f.invited_by_user_id = u.id)) THEN 3
                     ELSE 4 END AS at, count(*) AS n
            FROM users u WHERE {$real} GROUP BY 1
        ")->fetchAll(PDO::FETCH_KEY_PAIR);
        $stmt = $pdo->prepare("
            SELECT to_char(n.created_at AT TIME ZONE 'Asia/Ho_Chi_Minh', 'YYYY-MM-DD') AS day, n.step, count(*) AS n
            FROM next_step_completions n JOIN users u ON u.id = n.user_id
            WHERE n.from_card AND n.created_at > now() - make_interval(days => ?) AND {$real}
            GROUP BY 1, 2 ORDER BY 1 DESC
        ");
        $stmt->execute([$days]);
        $perDay = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $perDay[$r['day']][(int) $r['step']] = (int) $r['n'];
        }
        return [
            'at'     => [1 => (int) ($at[1] ?? 0), 2 => (int) ($at[2] ?? 0), 3 => (int) ($at[3] ?? 0), 4 => (int) ($at[4] ?? 0)],
            'perDay' => $perDay,
        ];
    }
}
