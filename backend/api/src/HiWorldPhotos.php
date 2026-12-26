<?php

declare(strict_types=1);

/**
 * A player's photo of the day shared in Hi World (owner, 2026-12-26, docs/mockups/played-share-hi-world.html).
 *
 * One World chat row per player and day: type 'text', its content the photo's caption (what an older app shows as a
 * plain line), payload {dailyPhoto: proof id}. Apps that draw it get `dailyPhoto` (the photo as the viewer sees it, the
 * challenge, the rank at the moment of sharing, the cities that played today); Like and Comment are the photo's own
 * (same counts, a like counts for the ranking). hi_world_photos keeps the share (one per player and challenge, the
 * rank and likes at that moment) for the card's "N new likes since" and Admin › Messages › Stats. The row is left out
 * of every World read once the photo is no longer approved or its player is banned (filterSql). No push: it follows
 * the World chat's unread rules. hi_world_readers: who read World each day (Saigon), for the same Stats.
 */
final class HiWorldPhotos
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) return self::$ready;
        try {
            $n = Database::pdo()->query("SELECT count(*) FROM information_schema.tables WHERE table_name IN ('hi_world_photos', 'hi_world_readers')")->fetchColumn();
            return self::$ready = (int) $n === 2;
        } catch (\Throwable) {
            return self::$ready = false;
        }
    }

    /** For MessageRepository's World read: no shared photo that was removed, or whose player is banned. */
    public static function filterSql(): string
    {
        return " AND NOT (payload->>'dailyPhoto' IS NOT NULL AND (
                    NOT EXISTS (SELECT 1 FROM daily_proofs dp WHERE dp.id = payload->>'dailyPhoto' AND dp.moderation_status = 'approved')
                    OR EXISTS (SELECT 1 FROM bans bn WHERE bn.user_id = messages.user_id AND (bn.expires_at IS NULL OR bn.expires_at > now()))))";
    }

    /** One reader of World today (an account or a guest), from the read mark. */
    public static function noteReader(string $identityKey): void
    {
        if (!self::ready()) return;
        try {
            Database::pdo()->prepare("INSERT INTO hi_world_readers (day, identity_key) VALUES ((now() AT TIME ZONE 'Asia/Ho_Chi_Minh')::date, ?)
                                      ON CONFLICT DO NOTHING")->execute([$identityKey]);
        } catch (\Throwable $e) {
            error_log('[hi-world-photos] reader: ' . $e->getMessage());
        }
    }

    /**
     * Share my photo of today. Returns [status, body]: 201 {message, state}, or an error the app shows as is.
     * Only my own approved photo of today's challenge, once per day, accounts only.
     */
    public static function share(array $user, string $proofId): array
    {
        if (!self::ready()) return [503, ['error' => 'Not available yet', 'code' => 'not_ready']];
        $pdo   = Database::pdo();
        $proof = DailyProofRepository::findById($proofId);
        if ($proof === null || (string) $proof['user_id'] !== (string) $user['id']) {
            return [404, ['error' => 'Photo not found', 'code' => 'not_found']];
        }
        if ($proof['moderation_status'] !== 'approved' || !empty($proof['is_suggestion'])) {
            return [409, ['error' => 'Only an approved photo can be shared', 'code' => 'not_approved']];
        }
        $challenge = DailyChallengeRepository::findPublishedByDate(DailyClock::currentDate());
        if ($challenge === null || (string) $challenge['id'] !== (string) $proof['challenge_id']) {
            return [409, ['error' => "Only today's photo can be shared", 'code' => 'not_today']];
        }
        if (BanRepository::isBanned($user['guest_id'] ?? null, null, (string) $user['id'])) {
            return [403, ['error' => 'banned']];
        }
        $done = $pdo->prepare("SELECT message_id FROM hi_world_photos WHERE user_id = ? AND challenge_id = ?");
        $done->execute([$user['id'], $proof['challenge_id']]);
        if ($done->fetchColumn() !== false) {
            return [409, ['error' => 'Already shared today', 'code' => 'already_shared', 'state' => self::state($user, $proof)]];
        }

        $standing = null;
        try { $standing = DailyStanding::forProof((string) $proof['challenge_id'], $proofId); } catch (\Throwable) {}
        $nickname = mb_substr((string) ($user['username'] ?? '') ?: (string) ($user['display_name'] ?? '') ?: 'Hilads', 0, 20);
        $caption  = trim((string) ($proof['caption'] ?? ''));
        $content  = $caption !== '' ? mb_substr($caption, 0, 1000) : '📸 ' . self::challengeTitle($challenge, 'en');

        $pdo->beginTransaction();
        try {
            $msg = MessageRepository::add(WorldRepository::WORLD_ID, (string) ($user['guest_id'] ?? ''), $nickname, $content, (string) $user['id']);
            $pdo->prepare("UPDATE messages SET payload = jsonb_build_object('dailyPhoto', ?::text) WHERE id = ?")->execute([$proofId, $msg['id']]);
            // ON CONFLICT: a second tap at the same moment loses, its message goes with the transaction.
            $ins = $pdo->prepare("INSERT INTO hi_world_photos (proof_id, user_id, challenge_id, message_id, rank_at_share, total_at_share, likes_at_share)
                                  VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING");
            $ins->execute([$proofId, $user['id'], $proof['challenge_id'], $msg['id'], $standing['rank'] ?? null, $standing['total'] ?? null,
                           (int) $proof['vote_count']]);
            if ($ins->rowCount() === 0) {
                $pdo->rollBack();
                return [409, ['error' => 'Already shared today', 'code' => 'already_shared', 'state' => self::state($user, $proof)]];
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $msg['payload'] = null;
        $msg['dailyPhotoId'] = $proofId;
        $rows = [$msg];
        self::decorate($rows, (string) $user['id']);
        return [201, ['message' => $rows[0], 'state' => self::state($user, $proof)]];
    }

    /**
     * The played card's block (GET /daily/today `hiWorld`): shared or not, the message, the likes since, and the real
     * number of people in Hi World (the World header's count). Null for guests or without an approved photo.
     */
    public static function state(?array $user, ?array $proof): ?array
    {
        if ($user === null || $proof === null || !self::ready()) return null;
        $st = Database::pdo()->prepare("SELECT w.message_id, w.likes_at_share, EXTRACT(EPOCH FROM w.shared_at)::bigint AS at, p.vote_count
                                          FROM hi_world_photos w JOIN daily_proofs p ON p.id = w.proof_id
                                         WHERE w.user_id = ? AND w.challenge_id = ?");
        $st->execute([$user['id'], $proof['challenge_id'] ?? $proof['challengeId'] ?? '']);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $members = 0;
        try { $members = (int) (Members::worldHeaderLine()['members'] ?? 0); } catch (\Throwable) {}
        return [
            'shared'    => $r !== null,
            'messageId' => $r['message_id'] ?? null,
            'sharedAt'  => $r !== null ? (int) $r['at'] : null,
            'newLikes'  => $r !== null ? max(0, (int) $r['vote_count'] - (int) $r['likes_at_share']) : 0,
            'members'   => $members,
        ];
    }

    /** Messages carrying `dailyPhotoId` get `dailyPhoto` (the photo for this viewer, the challenge, the rank then). */
    public static function decorate(array &$messages, ?string $viewerId = null): void
    {
        $ids = [];
        foreach ($messages as $m) if (!empty($m['dailyPhotoId'])) $ids[] = (string) $m['dailyPhotoId'];
        if ($ids === [] || !self::ready()) return;
        try {
            $pdo  = Database::pdo();
            $rows = DailyVotes::annotate(DailyProofRepository::findApprovedMany(array_values(array_unique($ids))), $viewerId);
            $proofs = [];
            foreach ($rows as $r) $proofs[(string) $r['id']] = DailyProofRepository::format($r, $viewerId);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT w.proof_id, w.rank_at_share, w.total_at_share, c.id AS cid, c.text_i18n, c.headline_i18n
                                   FROM hi_world_photos w JOIN daily_challenges c ON c.id = w.challenge_id WHERE w.proof_id IN ({$in})");
            $st->execute($ids);
            $meta = [];
            $cities = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $meta[(string) $r['proof_id']] = $r;
                $cities[(string) $r['cid']] = null;
            }
            if ($cities !== []) {
                $cin = implode(',', array_fill(0, count($cities), '?'));
                $cs = $pdo->prepare("SELECT challenge_id, count(DISTINCT city_id) FROM daily_proofs
                                      WHERE challenge_id IN ({$cin}) AND moderation_status = 'approved' AND NOT is_suggestion AND city_id IS NOT NULL
                                      GROUP BY 1");
                $cs->execute(array_keys($cities));
                $cities = array_map('intval', $cs->fetchAll(PDO::FETCH_KEY_PAIR)) + $cities;
            }
            foreach ($messages as &$m) {
                $pid = (string) ($m['dailyPhotoId'] ?? '');
                if ($pid === '' || !isset($proofs[$pid], $meta[$pid])) continue;
                $x = $meta[$pid];
                $m['dailyPhoto'] = [
                    'proof'       => $proofs[$pid],
                    'rank'        => $x['rank_at_share'] !== null ? (int) $x['rank_at_share'] : null,
                    'total'       => $x['total_at_share'] !== null ? (int) $x['total_at_share'] : null,
                    'challengeI18n' => self::titles($x),
                    'citiesToday' => (int) ($cities[(string) $x['cid']] ?? 0),
                ];
            }
            unset($m);
        } catch (\Throwable $e) {
            error_log('[hi-world-photos] decorate: ' . $e->getMessage());
        }
    }

    /** The challenge's short title per locale: its headline when it has one, else its text. */
    private static function titles(array $c): array
    {
        $h = json_decode((string) ($c['headline_i18n'] ?? ''), true) ?: [];
        $t = json_decode((string) ($c['text_i18n'] ?? ''), true) ?: [];
        $out = [];
        foreach ($t + $h as $loc => $_) {
            $v = trim((string) ($h[$loc] ?? '')) ?: trim((string) ($t[$loc] ?? ''));
            if ($v !== '') $out[$loc] = $v;
        }
        return $out;
    }

    private static function challengeTitle(array $challenge, string $loc): string
    {
        $c = ['headline_i18n' => is_array($challenge['headline_i18n'] ?? null) ? json_encode($challenge['headline_i18n']) : ($challenge['headline_i18n'] ?? null),
              'text_i18n' => is_array($challenge['text_i18n'] ?? null) ? json_encode($challenge['text_i18n']) : ($challenge['text_i18n'] ?? null)];
        $all = self::titles($c);
        return $all[$loc] ?? (string) (reset($all) ?: '');
    }

    /**
     * Admin › Messages › Stats (challenge dates of the range): shares per day, the share of players who played and
     * shared, the likes in the hour after sharing against photos not shared, and Hi World's readers per day.
     * Likes of a photo not shared: in the hour starting as long after its approval as the day's shared photos were
     * shared after theirs (the median delay), so both counts cover the same moment of a photo's life.
     * Players: accounts, no demo / seed / suggestion / fake / review; without the team when $noTeam.
     */
    public static function adminStats(string $from, string $to, bool $noTeam): array
    {
        $pdo  = Database::pdo();
        $days = AdminMessages::days($from, $to);
        $team = $noTeam ? implode(',', array_keys(AdminMessages::team())) : '';
        $players = "p.moderation_status = 'approved' AND NOT p.is_suggestion AND NOT p.is_demo AND NOT p.is_seed
                    AND NOT coalesce(u.is_fake, false) AND NOT coalesce(u.is_review, false) AND NOT coalesce(u.is_demo, false)
                    AND NOT (p.user_id = ANY (string_to_array(:team, ',')))";
        $st = $pdo->prepare("
            SELECT c.challenge_date::text AS day, count(DISTINCT p.user_id) AS played, count(DISTINCT w.user_id) AS shared
              FROM daily_challenges c JOIN daily_proofs p ON p.challenge_id = c.id JOIN users u ON u.id = p.user_id
              LEFT JOIN hi_world_photos w ON w.proof_id = p.id
             WHERE c.challenge_date BETWEEN :f AND :t AND {$players}
             GROUP BY 1");
        $st->execute([':f' => $from, ':t' => $to, ':team' => $team]);
        $played = array_fill_keys($days, 0);
        $shared = array_fill_keys($days, 0);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($played[$r['day']])) continue;
            $played[$r['day']] = (int) $r['played'];
            $shared[$r['day']] = (int) $r['shared'];
        }

        // Likes in the hour after sharing, and the same hour of a photo not shared that day.
        $st = $pdo->prepare("
            WITH ph AS (
                SELECT p.id, p.challenge_id, p.approved_at, w.shared_at
                  FROM daily_challenges c JOIN daily_proofs p ON p.challenge_id = c.id JOIN users u ON u.id = p.user_id
                  LEFT JOIN hi_world_photos w ON w.proof_id = p.id
                 WHERE c.challenge_date BETWEEN :f AND :t AND p.approved_at IS NOT NULL AND {$players}),
            delay AS (
                SELECT challenge_id, percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM shared_at - approved_at)) AS d
                  FROM ph WHERE shared_at IS NOT NULL GROUP BY 1),
            ref AS (
                SELECT ph.id, ph.shared_at IS NOT NULL AS is_shared,
                       coalesce(ph.shared_at, ph.approved_at + make_interval(secs => greatest(delay.d, 0))) AS at
                  FROM ph JOIN delay ON delay.challenge_id = ph.challenge_id)
            SELECT is_shared, count(*) AS photos,
                   coalesce(sum((SELECT count(*) FROM daily_votes v WHERE v.proof_id = ref.id AND v.created_at >= ref.at AND v.created_at < ref.at + interval '1 hour')), 0) AS likes,
                   count(*) FILTER (WHERE ref.at + interval '1 hour' > now()) AS open_hour
              FROM ref GROUP BY 1");
        $st->execute([':f' => $from, ':t' => $to, ':team' => $team]);
        $hour = ['shared' => ['photos' => 0, 'likes' => 0, 'open' => 0], 'not' => ['photos' => 0, 'likes' => 0, 'open' => 0]];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hour[$r['is_shared'] ? 'shared' : 'not'] = ['photos' => (int) $r['photos'], 'likes' => (int) $r['likes'], 'open' => (int) $r['open_hour']];
        }

        // Hi World's readers (accounts and guests who opened it), counted from 2026-12-26 on.
        $readers = array_fill_keys($days, 0);
        $st = $pdo->prepare("SELECT day::text, count(*) FROM hi_world_readers
                              WHERE day BETWEEN :f AND :t AND NOT (substr(identity_key, 3) = ANY (string_to_array(:team, ','))) GROUP BY 1");
        $st->execute([':f' => $from, ':t' => $to, ':team' => $team]);
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $d => $n) if (isset($readers[$d])) $readers[$d] = (int) $n;
        $since = $pdo->query("SELECT min(day)::text FROM hi_world_readers")->fetchColumn() ?: null;
        $first = $pdo->query("SELECT (min(shared_at) AT TIME ZONE 'Asia/Ho_Chi_Minh')::date::text FROM hi_world_photos")->fetchColumn() ?: null;
        $avg = function (bool $after) use ($readers, $since, $first): ?float {
            $v = [];
            foreach ($readers as $d => $n) {
                if ($since === null || $d < $since || $d >= substr(gmdate('Y-m-d H:i:s', time() + 7 * 3600), 0, 10)) continue;   // whole days only
                if ($first === null ? $after : (($d >= $first) !== $after)) continue;
                $v[] = $n;
            }
            return $v === [] ? null : array_sum($v) / count($v);
        };
        return ['days' => $days, 'played' => $played, 'shared' => $shared, 'hour' => $hour, 'readers' => $readers,
                'readersSince' => $since, 'firstShare' => $first, 'readersBefore' => $avg(false), 'readersAfter' => $avg(true)];
    }
}
