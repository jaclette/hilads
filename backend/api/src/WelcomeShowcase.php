<?php

declare(strict_types=1);

/**
 * The welcome screen after sign-up (owner, 2026-12-25, docs/mockups/welcome-after-signup.html), line 2 "See what the
 * world posted": three real photos of the day with their flags, and the real counts. Today's challenge, else
 * yesterday's when nobody has posted yet today. Real players only: approved, never a seed, demo or Hilads suggestion,
 * never from a deleted, banned, review, demo, fake, admin, test or internal account, never from someone blocked
 * either way. One photo per country first, the most liked first.
 */
final class WelcomeShowcase
{
    /** Real authors (u = the author). The same exclusions as the Admin's real-player filter. */
    public static function realAuthor(): string
    {
        return "u.deleted_at IS NULL AND NOT (coalesce(u.is_review, false) OR coalesce(u.is_demo, false) OR coalesce(u.is_fake, false)
                OR coalesce(u.is_admin, false) OR coalesce(u.hidden_from_rankings, false)) AND lower(coalesce(u.username, '')) NOT IN ('hilads', 'jaclette')
                AND NOT EXISTS (SELECT 1 FROM user_signups e WHERE e.user_id = u.id AND e.utm->>'utm_content' = 'test_e2e')
                AND NOT EXISTS (SELECT 1 FROM bans b WHERE b.user_id = u.id AND (b.expires_at IS NULL OR b.expires_at > now()))
                AND NOT EXISTS (SELECT 1 FROM contest_testers t WHERE t.user_id = u.id)";
    }

    /** {date, today: bool, photos: [{thumb, country}], photoCount, countryCount} or null when no day has a photo. */
    public static function forViewer(?string $viewerId): ?array
    {
        $today = DailyClock::currentDate();
        $yesterday = gmdate('Y-m-d', strtotime("$today 12:00:00 UTC") - 86400);
        $blocked = $viewerId !== null ? BlockRepository::getBidirectional($viewerId, null)['user_ids'] : [];
        foreach ([$today, $yesterday] as $date) {
            $ch = DailyChallengeRepository::findPublishedByDate($date);
            if ($ch === null) continue;
            $st = Database::pdo()->prepare("
                SELECT p.id, p.user_id, p.photo_url, p.city_id, coalesce(p.vote_count, 0) AS votes
                  FROM daily_proofs p JOIN users u ON u.id = p.user_id
                 WHERE p.challenge_id = :c AND p.moderation_status = 'approved'
                   AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false) AND NOT coalesce(p.is_suggestion, false)
                   AND " . self::realAuthor() . "
                 ORDER BY coalesce(p.vote_count, 0) DESC, p.created_at DESC LIMIT 300");
            $st->execute([':c' => $ch['id']]);
            $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), static fn($r) => !in_array($r['user_id'], $blocked, true)));
            if ($rows === []) continue;
            $countries = [];
            $picked = [];
            foreach ($rows as $r) {
                $c = CityRepository::countryOf($r['city_id']);
                if ($c) $countries[$c] = true;
                if (count($picked) < 3 && ($c === null || !isset($picked[$c]))) $picked[$c ?? ('x' . $r['id'])] = ['thumb' => R2Uploader::thumbProxy($r['photo_url']), 'country' => $c];
            }
            foreach ($rows as $r) {   // fewer than 3 countries: the next photos
                if (count($picked) >= 3) break;
                if (!isset($picked['p' . $r['id']]) && !in_array(R2Uploader::thumbProxy($r['photo_url']), array_column($picked, 'thumb'), true)) {
                    $picked['p' . $r['id']] = ['thumb' => R2Uploader::thumbProxy($r['photo_url']), 'country' => CityRepository::countryOf($r['city_id'])];
                }
            }
            return ['date' => $date, 'today' => $date === $today, 'photos' => array_values($picked),
                    'photoCount' => count($rows), 'countryCount' => count($countries)];
        }
        return null;
    }
}
