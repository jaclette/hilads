<?php

declare(strict_types=1);

/**
 * A player's public passport (2026-12-03, the passport share card's link): what the shared card shows and
 * nothing more, readable without an account (hilads.live/pp/{username}). Only players who can be listed at all
 * (Members::VISIBLE: not deleted, not hidden from member lists, not fake / demo / review, not banned). The photos
 * are the player's approved public ones (ProfileCard: no demo, seed or suggestion), the most liked first; the
 * stamps are the city's theme stamps. Cached 5 minutes per username and locale.
 */
final class PublicPassport
{
    public static function byUsername(string $username, string $locale = 'en'): ?array
    {
        $username = strtolower(trim($username));
        if (!preg_match('/^[a-z0-9_.-]{2,30}$/', $username)) {
            return null;
        }
        return Cache::remember('public_passport_' . $username . '_' . $locale, 300, static function () use ($username, $locale): ?array {
            $stmt = Database::pdo()->prepare("
                SELECT u.id, u.username, u.mode, u.current_city_id,
                       coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo
                FROM users u WHERE lower(u.username) = ? AND " . Members::VISIBLE . " LIMIT 1");
            $stmt->execute([$username]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$u) {
                return null;
            }
            $userId = (string) $u['id'];

            // The card's city: the player's current city, else the city with the most stamps.
            $progress = DailyLocalPass::forUser($userId)['progress'];
            $page = null;
            foreach ($progress as $p) {
                if ('city_' . ($p['city']['id'] ?? '') === (string) $u['current_city_id']) { $page = $p; break; }
            }
            $cityId = $u['current_city_id'] !== null && preg_match('/^city_(\d+)$/', (string) $u['current_city_id'], $m) ? (int) $m[1] : null;
            $city = $cityId !== null ? CityRepository::findById($cityId) : null;
            if ($city === null && $progress !== []) {
                $page = $progress[0];
                $city = CityRepository::findById((int) $page['city']['id']);
            }

            $n = Database::pdo()->prepare("
                SELECT count(*) AS photos, coalesce(sum(p.vote_count), 0) AS likes
                FROM daily_proofs p WHERE p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_demo AND NOT p.is_seed AND NOT p.is_suggestion");
            $n->execute([$userId]);
            $counts = $n->fetch(PDO::FETCH_ASSOC) ?: ['photos' => 0, 'likes' => 0];

            $photos = [];
            foreach (ProfileCard::photos($userId, null, 0, 3)['items'] as $it) {
                $p = $it['proof'];
                $theme = $p['context']['theme'] ?? null;
                $photos[] = ['id' => $p['id'], 'thumbUrl' => $p['thumbUrl'] ?? null, 'photoUrl' => $p['photoUrl'],
                             'likes' => (int) ($p['voteCount'] ?? 0),
                             'theme' => $theme ? ['key' => $theme['key'] ?? null, 'name' => $theme['name'] ?? null] : null];
            }

            $stamps = $page ? array_values($page['themes']) : [];
            return [
                'user'   => ['id' => $userId, 'username' => $u['username'], 'photoUrl' => $u['photo'], 'local' => $u['mode'] === 'local'],
                'city'   => $city ? ['id' => (int) $city['id'], 'name' => $city['name'], 'short' => CityNames::short($city['name'] ?? null, $locale),
                                     'country' => $city['country'] ?? null, 'slug' => DailyRules::citySlug((string) $city['name'])] : null,
                'stats'  => ['photos' => (int) $counts['photos'], 'likes' => (int) $counts['likes'], 'stamps' => count($stamps)],
                'stamps' => $stamps,
                'earned' => (bool) ($page['earned'] ?? false),
                'photos' => $photos,
                // "Early player · joined before {season}" (Contest::earlyPlayer: a photo before the first real season; no points).
                'early'  => class_exists('Contest') ? Contest::earlyPlayer($userId) : null,
                // "Guessed it · {season}" (2026-12-10).
                'guessedIt' => class_exists('ContestTeaser') ? ContestTeaser::guessedIt($userId) : null,
            ];
        });
    }
}
