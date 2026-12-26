<?php

declare(strict_types=1);

/**
 * Admin › Friends › Stats (owner, 2026-12-26): the charts and tables over a date range, with or without @jaclette.
 * Same players as AdminFriends (real players: no test, internal, fake, demo or review accounts, no @hilads). With
 * @jaclette: her friendships and requests count as any player's. Days: Saigon days.
 */
final class AdminFriendsStats
{
    private const TZ = 'Asia/Ho_Chi_Minh';

    public static function stats(string $from, string $to, bool $withJac): array
    {
        [$ex, $jac] = AdminFriends::people();
        $days = AdminMessages::days($from, $to);
        $ds = AdminFriends::dayStart($from);
        $de = AdminFriends::dayStart(gmdate('Y-m-d', strtotime("{$to} 12:00:00 UTC") + 86400));
        $keep = fn (string $kind): bool => $kind === 'real' || ($withJac && $kind === 'jaclette');

        // Friendships per day, by who with whom.
        $mixL = ['new_new' => 'Both new', 'new_old' => 'New with older', 'old_old' => 'Both older'];
        $mix = array_fill_keys(array_values($mixL), array_fill_keys($days, 0));
        foreach (AdminFriends::friendships($ds, $de) as $f) {
            if ($keep($f['kind']) && isset($mix[$mixL[$f['mix3']]][$f['day']])) $mix[$mixL[$f['mix3']]][$f['day']]++;
        }

        // Requests per day (by the day sent; accepted by the day accepted), acceptance by the day sent.
        $rq = array_values(array_filter(AdminFriends::requests($ds, $de), fn ($r) => $keep($r['kind'])));
        $req = ['Sent' => array_fill_keys($days, 0), 'Accepted' => array_fill_keys($days, 0), 'Still pending' => array_fill_keys($days, 0), 'Declined' => array_fill_keys($days, 0)];
        $rate = array_fill_keys($days, null);
        $rateCounts = [];
        $bySource = [];
        foreach ($rq as $r) {
            if ($r['acc_in'] && isset($req['Accepted'][$r['acc_day']])) $req['Accepted'][$r['acc_day']]++;
            if (!$r['sent_in'] || !isset($req['Sent'][$r['sent_day']])) continue;
            $d = $r['sent_day'];
            $req['Sent'][$d]++;
            if ($r['status'] === 'pending') $req['Still pending'][$d]++;
            if ($r['status'] === 'declined') $req['Declined'][$d]++;
            $rateCounts[$d][1] = ($rateCounts[$d][1] ?? 0) + 1;
            $rateCounts[$d][0] = ($rateCounts[$d][0] ?? 0) + ($r['status'] === 'accepted' ? 1 : 0);
            $s = $r['source'];
            $bySource[$s]['sent'] = ($bySource[$s]['sent'] ?? 0) + 1;
            $bySource[$s]['accepted'] = ($bySource[$s]['accepted'] ?? 0) + ($r['status'] === 'accepted' ? 1 : 0);
        }
        $rateBox = [];
        foreach ($rateCounts as $d => [$a, $n]) { $rate[$d] = $n > 0 ? $a / $n : null; $rateBox[$d] = [$a, $n]; }
        uasort($bySource, fn ($x, $y) => $y['sent'] <=> $x['sent']);

        // Players with a friend, by the day of their first friendship; and the share among recent posters.
        $pdo = Database::pdo();
        $firstFriend = [];
        foreach ($pdo->query("SELECT f.user_id, f.friend_id, (min(f.created_at) AT TIME ZONE '" . self::TZ . "')::date::text AS d
                                FROM user_friends f JOIN users u ON u.id = f.user_id AND u.deleted_at IS NULL JOIN users v ON v.id = f.friend_id AND v.deleted_at IS NULL
                               GROUP BY 1, 2")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $u = (string) $r['user_id']; $v = (string) $r['friend_id'];
            if (isset($ex[$u]) || isset($ex[$v])) continue;
            if (!$withJac && ($u === $jac || $v === $jac)) continue;
            if (!isset($firstFriend[$u]) || $r['d'] < $firstFriend[$u]) $firstFriend[$u] = $r['d'];
        }
        $posts = self::posts(gmdate('Y-m-d', strtotime("{$from} 12:00:00 UTC") - 6 * 86400), $to, $ex);
        $withFriend = array_fill_keys($days, 0);
        $shareRecent = array_fill_keys($days, null);
        $shareBox = [];
        foreach ($days as $d) {
            $withFriend[$d] = count(array_filter($firstFriend, fn ($fd) => $fd <= $d));
            $lo = gmdate('Y-m-d', strtotime("{$d} 12:00:00 UTC") - 6 * 86400);
            $recent = [];
            foreach ($posts as $uid => $dates) foreach ($dates as $pd => $_) if ($pd >= $lo && $pd <= $d) { $recent[$uid] = true; break; }
            $with = count(array_filter(array_keys($recent), fn ($uid) => isset($firstFriend[$uid]) && $firstFriend[$uid] <= $d));
            $shareRecent[$d] = $recent ? $with / count($recent) : null;
            $shareBox[$d] = [$with, count($recent)];
        }

        // Active streaks per day (the last 31 days of the range at most: each day is recomputed), and lengths today.
        $streakDays = array_slice($days, -31);
        $active = array_fill_keys($days, null);
        foreach ($streakDays as $d) {
            if ($d > DailyClock::currentDate()) continue;
            $active[$d] = self::activePairs(FriendStreaks::allPairs($d), $ex, $withJac ? null : $jac)[0];
        }
        $lengths = self::activePairs(FriendStreaks::allPairs(DailyClock::currentDate()), $ex, $withJac ? null : $jac)[1];

        return [
            'days' => $days, 'mix' => $mix, 'req' => $req, 'rate' => $rate, 'rateBox' => $rateBox, 'bySource' => $bySource,
            'withFriend' => $withFriend, 'shareRecent' => $shareRecent, 'shareBox' => $shareBox,
            'active' => $active, 'streakFrom' => $streakDays[0] ?? $from, 'lengths' => $lengths,
            'nudges' => self::nudges($from, $to, $days),
            'helps' => self::helps($firstFriend, $ex, $jac, $withJac),
            'newAccounts' => self::newAccounts($from, $to, $ex, $jac, $withJac),
        ];
    }

    /** [active pairs, [length bucket => pairs]]: pairs counted once, the excluded accounts (and @jaclette unless null) out. */
    private static function activePairs(array $pairs, array $ex, ?string $jac): array
    {
        $n = 0;
        $b = ['1 day' => 0, '2-3 days' => 0, '4-6 days' => 0, '7+ days' => 0];
        foreach ($pairs as $uid => $p) {
            if (isset($ex[$uid]) || $uid === $jac) continue;
            foreach ($p['streaks'] as $fid => $len) {
                if (isset($ex[$fid]) || $fid === $jac || strcmp((string) $uid, (string) $fid) > 0 || $len <= 0) continue;
                $n++;
                $b[$len >= 7 ? '7+ days' : ($len >= 4 ? '4-6 days' : ($len >= 2 ? '2-3 days' : '1 day'))]++;
            }
        }
        return [$n, $b];
    }

    /** [user id => [challenge date => true]]: Daily photos of real players between two dates (no seed, demo or suggestion). */
    private static function posts(string $from, string $to, array $ex): array
    {
        $st = Database::pdo()->prepare("SELECT p.user_id, dc.challenge_date::text AS d FROM daily_proofs p JOIN daily_challenges dc ON dc.id = p.challenge_id
                                         WHERE dc.challenge_date BETWEEN ?::date AND ?::date AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false)
                                           AND NOT coalesce(p.is_suggestion, false) AND p.moderation_status <> 'removed'");
        $st->execute([$from, $to]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($ex[(string) $r['user_id']])) $out[(string) $r['user_id']][$r['d']] = true;
        return $out;
    }

    /** Nudges per day: sent, opened (the notification read), followed by a photo of the receiver within 3 hours. */
    private static function nudges(string $from, string $to, array $days): array
    {
        $out = ['Sent' => array_fill_keys($days, 0), 'Opened' => array_fill_keys($days, 0), 'Photo within 3 h' => array_fill_keys($days, 0)];
        try {
            $st = Database::pdo()->prepare("
                SELECT n.day::text AS d, count(*) AS sent,
                       count(*) FILTER (WHERE EXISTS (SELECT 1 FROM notifications x WHERE x.user_id = n.receiver_id AND x.type = 'friend_nudge'
                                                       AND x.created_at >= n.created_at - interval '1 minute' AND x.created_at < n.created_at + interval '10 minutes' AND x.is_read)) AS opened,
                       count(*) FILTER (WHERE EXISTS (SELECT 1 FROM daily_proofs p WHERE p.user_id = n.receiver_id
                                                       AND p.created_at > n.created_at AND p.created_at <= n.created_at + interval '3 hours')) AS photo
                  FROM friend_nudges n WHERE n.day BETWEEN ?::date AND ?::date GROUP BY 1");
            $st->execute([$from, $to]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!isset($out['Sent'][$r['d']])) continue;
                $out['Sent'][$r['d']] = (int) $r['sent']; $out['Opened'][$r['d']] = (int) $r['opened']; $out['Photo within 3 h'][$r['d']] = (int) $r['photo'];
            }
            $out['_total'] = (int) Database::pdo()->query("SELECT count(*) FROM friend_nudges")->fetchColumn();
        } catch (\Throwable) { $out['_total'] = 0; }
        return $out;
    }

    /**
     * Does a friend help: players who posted at least one photo ever, with a friend now against without.
     * Posted today: today's challenge. Still posting a week in: accounts 8 days old or more, a photo 7 days or more
     * after sign-up.
     */
    private static function helps(array $firstFriend, array $ex, ?string $jac, bool $withJac): array
    {
        $today = DailyClock::currentDate();
        $rows = Database::pdo()->query("
            SELECT u.id, u.created_at AS since,
                   bool_or(dc.challenge_date = '{$today}'::date) AS today,
                   bool_or(p.created_at >= to_timestamp(u.created_at) + interval '7 days') AS week
              FROM users u JOIN daily_proofs p ON p.user_id = u.id JOIN daily_challenges dc ON dc.id = p.challenge_id
             WHERE u.deleted_at IS NULL AND NOT u.is_fake AND NOT u.is_demo AND NOT u.is_review AND u.username IS DISTINCT FROM 'hilads'
               AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false) AND NOT coalesce(p.is_suggestion, false)
             GROUP BY u.id, u.created_at")->fetchAll(PDO::FETCH_ASSOC);
        $g = ['with' => ['n' => 0, 'today' => 0, 'old' => 0, 'week' => 0], 'without' => ['n' => 0, 'today' => 0, 'old' => 0, 'week' => 0]];
        foreach ($rows as $r) {
            $id = (string) $r['id'];
            if (isset($ex[$id]) || (!$withJac && $id === $jac)) continue;
            $k = isset($firstFriend[$id]) ? 'with' : 'without';
            $g[$k]['n']++;
            if (DailyProofRepository::bool($r['today'])) $g[$k]['today']++;
            if ((int) $r['since'] <= time() - 8 * 86400) {
                $g[$k]['old']++;
                if (DailyProofRepository::bool($r['week'])) $g[$k]['week']++;
            }
        }
        return $g;
    }

    /** Accounts created in the range: a friend within 24 h, within 7 days (accounts 7 days old or more). */
    private static function newAccounts(string $from, string $to, array $ex, ?string $jac, bool $withJac): array
    {
        $st = Database::pdo()->prepare("
            SELECT u.id, u.created_at AS since,
                   (SELECT min(f.created_at) FROM user_friends f WHERE f.user_id = u.id AND (? OR f.friend_id IS DISTINCT FROM ?)
                      AND NOT (f.friend_id = ANY (string_to_array(?, ',')))) AS first_at
              FROM users u
             WHERE u.deleted_at IS NULL AND NOT u.is_fake AND NOT u.is_demo AND NOT u.is_review AND u.username IS DISTINCT FROM 'hilads'
               AND to_timestamp(u.created_at) >= ?::timestamptz AND to_timestamp(u.created_at) < ?::timestamptz");
        $st->execute([$withJac ? 'true' : 'false', (string) $jac, implode(',', array_keys($ex)),
                      AdminFriends::dayStart($from), AdminFriends::dayStart(gmdate('Y-m-d', strtotime("{$to} 12:00:00 UTC") + 86400))]);
        $o = ['n' => 0, 'd1' => 0, 'n7' => 0, 'd7' => 0];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($ex[(string) $r['id']]) || (string) $r['id'] === $jac) continue;
            $since = (int) $r['since'];
            $first = $r['first_at'] !== null ? strtotime((string) $r['first_at']) : null;
            $o['n']++;
            if ($first !== null && $first <= $since + 86400) $o['d1']++;
            if ($since <= time() - 7 * 86400) { $o['n7']++; if ($first !== null && $first <= $since + 7 * 86400) $o['d7']++; }
        }
        return $o;
    }
}
