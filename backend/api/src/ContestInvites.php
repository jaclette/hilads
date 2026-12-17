<?php

declare(strict_types=1);

/**
 * The contest's invite bonus (2026-12-17, owner): an advance bonus like the early guess bonus (ContestBonus), kept in its
 * own records (contest_invite_credits), never in the regular points.
 *
 * - The inviter earns invite_bonus_points (10) when a friend who signed up with their link has their FIRST photo approved,
 *   whatever the date, before the contest starts too. Recorded at the approval (Invites::onApprovedPhoto), one record per
 *   friend and season, with the points of that moment.
 * - The window closes when the final week starts: nothing is recorded on or after final_week_start (the challenge date
 *   of the approval moment). Ended or archived seasons record nothing.
 * - At most invite_bonus_cap (5) friends count for the whole contest (no calendar month), the first credited first, and
 *   invite_crew_points (50) more once that many count: at most 5 x 10 + 50 = 100.
 * - Every check of the regular rule still applies. At the approval (Invites): the friend's first approved real photo,
 *   their phone not one of the inviter's and no older account on it. When the points are counted (forSeason): the friend
 *   is a qualified account (Contest::qualifiedSql: a confirmed email, 3 days old, a first device id no other account
 *   has, not excluded), not from an excluded country, and not cancelled in Admin (contest_invalidations kind 'invite',
 *   target = the friend's id). A shared network is only reported (Admin › Scoring, fair-play signals).
 * - A photo removed by moderation takes its record with it (revoke).
 * - Counted like the early guess bonus (Contest::load / rank): in the points before the final week only, for every
 *   participant (a confirmed email or not), a player ranked only after their first approved photo, never in "first to
 *   reach". The regular friend_joined / crew_bonus points are unchanged and no longer counted by the contest.
 * - Off (invite_bonus_on false): nothing is recorded and nothing counts or shows (payload() is null).
 */
final class ContestInvites
{
    public const DEFAULT_POINTS = 10;
    public const DEFAULT_CAP = 5;
    public const DEFAULT_CREW = 50;

    public static function on(array $s): bool
    {
        return !empty($s['invite_bonus_on']);
    }

    public static function points(array $s): int
    {
        return max(0, (int) ($s['invite_bonus_points'] ?? self::DEFAULT_POINTS));
    }

    public static function cap(array $s): int
    {
        return max(1, (int) ($s['invite_bonus_cap'] ?? self::DEFAULT_CAP));
    }

    public static function crewPoints(array $s): int
    {
        return max(0, (int) ($s['invite_crew_points'] ?? self::DEFAULT_CREW));
    }

    /** The most a player can earn from invites. */
    public static function max(array $s): int
    {
        return self::cap($s) * self::points($s) + self::crewPoints($s);
    }

    /** Can a friend be credited now? On, the season not ended or archived, and before its final week. */
    public static function open(array $s, ?string $today = null): bool
    {
        $today ??= DailyClock::currentDate();
        return self::on($s) && !in_array($s['status'] ?? '', ['ended', 'archived'], true)
            && !empty($s['final_week_start']) && $today < (string) $s['final_week_start'];
    }

    /**
     * A friend's first photo was approved (Invites::onApprovedPhoto, after its own checks): one record per open season.
     * Returns the season ids it was recorded in. Never throws.
     */
    public static function credit(string $inviterId, string $friendId, ?string $proofId, ?string $today = null): array
    {
        $done = [];
        try {
            $pdo = Database::pdo();
            foreach (Contest::seasons() as $s) {
                if (!self::open($s, $today)) continue;
                $ins = $pdo->prepare("INSERT INTO contest_invite_credits (season_id, inviter_id, friend_id, proof_id, points)
                                      VALUES (?, ?, ?, ?, ?) ON CONFLICT (season_id, friend_id) DO NOTHING");
                $ins->execute([$s['id'], $inviterId, $friendId, $proofId, self::points($s)]);
                if ($ins->rowCount() === 0) continue;
                $done[] = (int) $s['id'];
                Contest::forget((int) $s['id']);
                AnalyticsService::capture('invite_bonus_credited', $inviterId, ['season_id' => (int) $s['id'], 'points' => self::points($s)]);
            }
        } catch (\Throwable $e) {
            error_log('[contest-invites] credit failed: ' . $e->getMessage());
        }
        return $done;
    }

    /** Moderation removed or rejected the friend's photo: its records go. */
    public static function revoke(string $friendId, ?string $proofId): void
    {
        // Called inside moderation's transaction: a savepoint, so a failure here (before the migration) never aborts it.
        $pdo = Database::pdo();
        $tx = $pdo->inTransaction();
        try {
            if ($tx) $pdo->exec('SAVEPOINT contest_invites_revoke');
            $st = $pdo->prepare("DELETE FROM contest_invite_credits WHERE friend_id = ? AND (proof_id = ?::text OR ?::text IS NULL) RETURNING season_id");
            $st->execute([$friendId, $proofId, $proofId]);
            $sids = array_unique($st->fetchAll(PDO::FETCH_COLUMN));
            if ($tx) $pdo->exec('RELEASE SAVEPOINT contest_invites_revoke');
            foreach ($sids as $sid) Contest::forget((int) $sid);
        } catch (\Throwable $e) {
            if ($tx) {
                try { $pdo->exec('ROLLBACK TO SAVEPOINT contest_invites_revoke'); } catch (\Throwable) {}
            }
            error_log('[contest-invites] revoke failed: ' . $e->getMessage());
        }
    }

    /**
     * The friends that count: qualified, not from an excluded country, not cancelled, the cap's first by credit time.
     * One row per inviter: inviter_id, n (friends counted), pts (their points), pending (credited, not qualified yet).
     */
    private static function counted(array $s, ?string $inviterId = null): array
    {
        $qf = Contest::qualifiedSql('fu') . Contest::countryOkSql($s, Contest::friendCountrySql($s, 'fu'));
        $one = $inviterId !== null ? ' AND c.inviter_id = ?' : '';
        $st = Database::pdo()->prepare("
            WITH c AS (
                SELECT c.inviter_id, c.points, c.credited_at, c.id, ({$qf}) AS ok
                FROM contest_invite_credits c JOIN users fu ON fu.id = c.friend_id
                WHERE c.season_id = ?{$one}
                  AND NOT EXISTS (SELECT 1 FROM contest_invalidations ci WHERE ci.season_id = c.season_id AND ci.kind = 'invite'
                                  AND ci.target_id = c.friend_id AND ci.undone_at IS NULL)
            ),
            k AS (
                SELECT c.*, row_number() OVER (PARTITION BY c.inviter_id ORDER BY c.credited_at, c.id) AS rk FROM c WHERE c.ok
            )
            SELECT i.inviter_id,
                   (SELECT count(*) FROM k WHERE k.inviter_id = i.inviter_id AND k.rk <= ?) AS n,
                   (SELECT coalesce(sum(k.points), 0) FROM k WHERE k.inviter_id = i.inviter_id AND k.rk <= ?) AS pts,
                   (SELECT count(*) FROM c WHERE c.inviter_id = i.inviter_id AND NOT c.ok) AS pending
            FROM (SELECT DISTINCT inviter_id FROM c) i
        ");
        $cap = self::cap($s);
        $st->execute(array_merge([(int) $s['id']], $inviterId !== null ? [$inviterId] : [], [$cap, $cap]));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $n = (int) $r['n'];
            $out[(string) $r['inviter_id']] = ['friends' => $n, 'crew' => $n >= $cap, 'pending' => (int) $r['pending'],
                'points' => (int) $r['pts'] + ($n >= $cap ? self::crewPoints($s) : 0)];
        }
        return $out;
    }

    /** inviter id => points, for the standings (an empty list while off). */
    public static function forSeason(array $s): array
    {
        if (!self::on($s)) return [];
        try {
            return array_filter(array_map(static fn(array $r): int => $r['points'], self::counted($s)));
        } catch (\Throwable $e) {
            error_log('[contest-invites] forSeason failed: ' . $e->getMessage());   // before the migration
            return [];
        }
    }

    /**
     * What the apps and the web show: null while off, else the rule (points, cap, crew, max, the last day a friend can be
     * credited, still open) and, for an account, its progress (friends counted, points, crew bonus won, pending).
     */
    public static function payload(array $s, ?string $userId): ?array
    {
        if (!self::on($s) || empty($s['final_week_start'])) return null;
        $mine = ['friends' => 0, 'crew' => false, 'pending' => 0, 'points' => 0];
        if ($userId !== null) {
            try {
                $mine = self::counted($s, $userId)[$userId] ?? $mine;
            } catch (\Throwable) { /* before the migration */ }
        }
        $last = (new DateTimeImmutable((string) $s['final_week_start'] . ' 12:00:00', new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
        return [
            'points' => self::points($s), 'cap' => self::cap($s), 'crewPoints' => self::crewPoints($s), 'max' => self::max($s),
            'lastDay' => $last, 'open' => self::open($s),
            'friends' => $userId !== null ? $mine['friends'] : null, 'earned' => $userId !== null ? $mine['points'] : null,
            'crewDone' => $userId !== null ? $mine['crew'] : null, 'pending' => $userId !== null ? $mine['pending'] : null,
        ];
    }

    /** Admin: every record with both accounts, whether it counts, and whether Admin cancelled it. */
    public static function adminRows(array $s): array
    {
        $qf = Contest::qualifiedSql('fu') . Contest::countryOkSql($s, Contest::friendCountrySql($s, 'fu'));
        $st = Database::pdo()->prepare("
            SELECT c.inviter_id, iu.username AS inviter, c.friend_id, fu.username AS friend, c.points, c.credited_at,
                   ({$qf}) AS qualified,
                   EXISTS (SELECT 1 FROM contest_invalidations ci WHERE ci.season_id = c.season_id AND ci.kind = 'invite'
                           AND ci.target_id = c.friend_id AND ci.undone_at IS NULL) AS cancelled
            FROM contest_invite_credits c
            JOIN users fu ON fu.id = c.friend_id
            LEFT JOIN users iu ON iu.id = c.inviter_id
            WHERE c.season_id = ?
            ORDER BY c.credited_at DESC LIMIT 500");
        $st->execute([(int) $s['id']]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
