<?php

declare(strict_types=1);

/**
 * Where my photo stands right now in today's World podium (2026-12-03, Today's played hero). The same order as the
 * podium that pays at the end of the day and as the World strip (DailyResults::rankProofs: most likes, ties to who
 * posted first, then id), over the day's approved players' photos (no Hilads suggestion). On the podium = top 3 with
 * at least min_votes_to_win likes (owner 2026-12-03: the headline follows what pays, even below the strip's 5-photo
 * ranking). Points come from the scoring config. One query, the day's photos are few.
 */
final class DailyStanding
{
    /** @return array{rank:int,likes:int,total:int,onPodium:bool,toPodium:int,leader:?array,next:?array,points:array}|null */
    public static function forProof(string $challengeId, string $proofId, string $locale = 'en'): ?array
    {
        $stmt = Database::pdo()->prepare("
            SELECT p.id, p.user_id, p.vote_count, p.created_at, p.city_id, ch.name AS city_name
            FROM daily_proofs p LEFT JOIN channels ch ON ch.id = p.city_id
            WHERE p.challenge_id = ? AND p.moderation_status = 'approved' AND NOT p.is_suggestion");
        $stmt->execute([$challengeId]);
        $ranked = DailyResults::rankProofs($stmt->fetchAll(PDO::FETCH_ASSOC));
        $i = null;
        foreach ($ranked as $k => $r) {
            if ((string) $r['id'] === $proofId) { $i = $k; break; }
        }
        if ($i === null) return null;
        $min   = (int) (Scoring::config()['min_votes_to_win'] ?? 1);
        $me    = $ranked[$i];
        $likes = (int) $me['vote_count'];
        $place = static fn(?array $r): ?array => $r === null ? null
            : ['likes' => (int) $r['vote_count'], 'city' => CityNames::short($r['city_name'] ?? null, $locale) ?: null];
        $onPodium = $i < 3 && $likes >= $min;

        // Likes I need to reach the podium: beat the third (a tie goes to who posted first), at least min_votes_to_win.
        $toPodium = 0;
        if (!$onPodium) {
            $others = array_values(array_filter($ranked, static fn(array $r): bool => (string) $r['id'] !== $proofId));
            $third  = $others[2] ?? null;
            $need   = $min - $likes;
            if ($third !== null) {
                $earlier = strtotime((string) $me['created_at']) < strtotime((string) $third['created_at']);
                $need = max($need, (int) $third['vote_count'] - $likes + ($earlier ? 0 : 1));
            }
            $toPodium = max(1, $need);
        }
        return [
            'rank'     => $i + 1,
            'likes'    => $likes,
            'total'    => count($ranked),
            'onPodium' => $onPodium,
            'toPodium' => $toPodium,
            // The leader (when it isn't me) and the next one behind me on the podium (when I lead).
            'leader'   => $i > 0 ? $place($ranked[0]) : null,
            'next'     => $i === 0 ? $place($ranked[1] ?? null) : null,
            'points'   => ['proof' => Scoring::points('daily_proof'), 'top1' => Scoring::points('daily_top1'),
                           'top2' => Scoring::points('daily_top2'), 'top3' => Scoring::points('daily_top3'),
                           // Places 4 to 10 (2026-12-09): {points, minPhotos}, null when they pay nothing.
                           'top10' => Scoring::top10Info()],
        ];
    }
}
