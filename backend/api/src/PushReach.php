<?php

declare(strict_types=1);

/**
 * Push reach (owner, 2026-12-24): the first like on my photos (the app's "[name] liked your photo. Get told next
 * time?" card), and Admin › Push's table of accounts with a device token against all accounts, per platform, per day.
 */
class PushReach
{
    /** Real accounts only (alias u): no deleted, review, admin, fake, demo, tester, end-to-end or house accounts. */
    private const REAL = "u.deleted_at IS NULL AND NOT COALESCE(u.is_review, false) AND NOT COALESCE(u.is_admin, false)
        AND NOT COALESCE(u.is_fake, false) AND NOT COALESCE(u.is_demo, false) AND lower(coalesce(u.username, '')) NOT IN ('hilads', 'jaclette')
        AND NOT EXISTS (SELECT 1 FROM contest_testers ct WHERE ct.user_id = u.id)
        AND NOT EXISTS (SELECT 1 FROM user_signups e2e WHERE e2e.user_id = u.id AND e2e.utm->>'utm_content' = 'test_e2e')";

    /**
     * The first like anyone gave one of my photos: {name, at} (the liker's username, else display name), or null.
     * Left out: my own likes, deleted accounts and people blocked either way.
     */
    public static function firstLike(string $userId, array $blockedUserIds = []): ?array
    {
        $stmt = Database::pdo()->prepare("
            SELECT u.id, u.username, u.display_name, v.created_at
            FROM daily_votes v
            JOIN daily_proofs p ON p.id = v.proof_id
            JOIN users u ON u.id = v.voter_user_id
            WHERE p.user_id = ? AND v.voter_user_id <> ? AND u.deleted_at IS NULL
            ORDER BY v.created_at ASC
            LIMIT 20
        ");
        $stmt->execute([$userId, $userId]);
        $blocked = array_map('strval', $blockedUserIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (in_array((string) $r['id'], $blocked, true)) continue;
            $name = trim((string) ($r['username'] ?? '')) !== '' ? (string) $r['username'] : (string) ($r['display_name'] ?? '');
            if ($name === '') continue;
            return ['name' => $name, 'at' => (string) $r['created_at']];
        }
        return null;
    }

    /**
     * Admin: real accounts by sign-up day (Saigon day, as the other Admin pages) and platform, with how many have a
     * device token now; plus every real account today. Platform: the sign-up's, else the latest token's.
     * Returns ['days' => [day => [platform => [accounts, withToken]]], 'now' => [platform => [accounts, withToken]]].
     */
    public static function adminTable(int $days = 30): array
    {
        $rows = Database::pdo()->query("
            SELECT to_char(to_timestamp(u.created_at) AT TIME ZONE 'Asia/Ho_Chi_Minh', 'YYYY-MM-DD') AS day,
                   coalesce(nullif(s.platform, ''), (SELECT t.platform FROM mobile_push_tokens t WHERE t.user_id = u.id
                                                     ORDER BY t.last_used_at DESC NULLS LAST LIMIT 1), 'unknown') AS platform,
                   EXISTS (SELECT 1 FROM mobile_push_tokens t WHERE t.user_id = u.id) AS has_token
            FROM users u LEFT JOIN user_signups s ON s.user_id = u.id
            WHERE " . self::REAL . "
        ")->fetchAll(PDO::FETCH_ASSOC);
        $since = gmdate('Y-m-d', time() + 7 * 3600 - ($days - 1) * 86400);
        $out = ['days' => [], 'now' => []];
        foreach ($rows as $r) {
            $p = in_array($r['platform'], ['android', 'ios', 'web'], true) ? $r['platform'] : 'unknown';
            $tok = $r['has_token'] === true || $r['has_token'] === 't' || $r['has_token'] === 1 || $r['has_token'] === '1';
            $out['now'][$p][0] = ($out['now'][$p][0] ?? 0) + 1;
            $out['now'][$p][1] = ($out['now'][$p][1] ?? 0) + ($tok ? 1 : 0);
            if ($r['day'] < $since) continue;
            $out['days'][$r['day']][$p][0] = ($out['days'][$r['day']][$p][0] ?? 0) + 1;
            $out['days'][$r['day']][$p][1] = ($out['days'][$r['day']][$p][1] ?? 0) + ($tok ? 1 : 0);
        }
        krsort($out['days']);
        return $out;
    }
}
