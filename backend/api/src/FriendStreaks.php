<?php

declare(strict_types=1);

/**
 * Friends today and streaks for two (owner, 2026-12-23, docs/mockups/friends-today.html).
 *
 * - A streak grows by one each challenge day (the Saigon day, DailyClock) on which both friends posted, and goes back
 *   to zero after a challenge day where one of them didn't. It starts counting on the day the friendship was accepted
 *   (user_friends.created_at), no backfill. Today counts once both posted; until then the streak through yesterday is
 *   "the streak we share". Computed on read from daily_proofs (removed and demo photos never count): nothing stored.
 * - No points, nothing to do with the contest.
 * - Pushes: a friend posted (3 a day, then one grouped push), a nudge (one per friend per day), "N streaks end tonight"
 *   two hours before the close. All behind notification_preferences.friend_photo_push (on by default).
 * Reversal: DROP TABLE friend_nudges; DROP COLUMN notification_preferences.friend_photo_push.
 */
final class FriendStreaks
{
    public const POSTED = 'friend_posted';
    public const POSTED_GROUP = 'friend_posted_group';
    public const NUDGE = 'friend_nudge';
    public const ENDING = 'friend_streaks_ending';
    public const POSTED_PUSH_MAX = 3;
    public const ENDING_MIN_STREAK = 3;
    public const ENDING_BEFORE_SECS = 7200;
    public const SUGGESTIONS = 3;

    // ── The streak (pure) ─────────────────────────────────────────────────────

    /**
     * [streak, ever]: $a and $b are the challenge dates each friend posted on (date => true), $days the published
     * challenge dates up to $today (any order), $since the challenge day the friendship was accepted.
     * ever: they both posted the same day at least once since then (a "new" friendship has none).
     */
    public static function streak(array $a, array $b, string $since, string $today, array $days): array
    {
        rsort($days);
        $n = 0; $ever = false; $counting = true;
        foreach ($days as $d) {
            if ($d > $today) continue;
            if ($d < $since) break;
            $both = isset($a[$d]) && isset($b[$d]);
            if ($both) $ever = true;
            if ($d === $today && !$both) continue;   // today is still open
            if ($counting) {
                if ($both) $n++;
                else $counting = false;
            }
            if (!$counting && $ever) break;
        }
        return [$n, $ever];
    }

    /** The challenge day of a moment (the Saigon day of the drop window). */
    private static function dayOf(string $timestamp): string
    {
        return DailyClock::currentDate(new DateTimeImmutable($timestamp));
    }

    /** @return array<string, array<string, true>> user id => challenge dates posted on, since $from. */
    private static function postedDates(array $userIds, string $from): array
    {
        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) return [];
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $st = Database::pdo()->prepare("
            SELECT p.user_id, c.challenge_date::text AS d
            FROM daily_proofs p JOIN daily_challenges c ON c.id = p.challenge_id
            WHERE p.user_id IN ({$in}) AND c.challenge_date >= ?::date
              AND p.moderation_status <> 'removed' AND NOT p.is_demo");
        $st->execute([...$userIds, $from]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string) $r['user_id']][(string) $r['d']] = true;
        return $out;
    }

    /** Published challenge dates from $from to $to. */
    private static function challengeDays(string $from, string $to): array
    {
        $st = Database::pdo()->prepare("SELECT challenge_date::text FROM daily_challenges
            WHERE challenge_date BETWEEN ?::date AND ?::date AND status = 'published'");
        $st->execute([$from, $to]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** My friends (shown ones only: not blocked, banned or deleted) with the day the friendship began. */
    private static function friendRows(string $me): array
    {
        $st = Database::pdo()->prepare("
            SELECT u.id, u.username, u.display_name, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo,
                   coalesce(u.current_city_id, u.last_seen_city_id, u.home_city_id) AS city_id, f.created_at::text AS since_at
            FROM user_friends f JOIN users u ON u.id = f.friend_id
            WHERE f.user_id = :uid AND " . FriendRequestRepository::shownSql(':uid') . "
            LIMIT 300");
        $st->execute([':uid' => $me]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string) $r['id']] = $r + ['since' => self::dayOf((string) $r['since_at'])];
        return $out;
    }

    /** One user's friends with their streaks: [friendId => [streak, ever, posted today]] (+ my own "posted today"). */
    public static function streaksOf(string $me, ?string $today = null, ?array $friends = null): array
    {
        $today ??= DailyClock::currentDate();
        $friends ??= self::friendRows($me);
        if ($friends === []) return ['mePosted' => self::hasPosted($me, $today), 'friends' => []];
        $from  = min(array_column($friends, 'since'));
        $posts = self::postedDates([$me, ...array_keys($friends)], $from);
        $days  = self::challengeDays($from, $today);
        $mine  = $posts[$me] ?? [];
        $out = [];
        foreach ($friends as $id => $f) {
            [$n, $ever] = self::streak($mine, $posts[$id] ?? [], $f['since'], $today, $days);
            $out[$id] = ['streak' => $n, 'ever' => $ever, 'posted' => isset($posts[$id][$today])];
        }
        return ['mePosted' => isset($mine[$today]), 'friends' => $out];
    }

    private static function hasPosted(string $userId, string $date): bool
    {
        $st = Database::pdo()->prepare("SELECT 1 FROM daily_proofs p JOIN daily_challenges c ON c.id = p.challenge_id
            WHERE p.user_id = ? AND c.challenge_date = ?::date AND p.moderation_status <> 'removed' AND NOT p.is_demo LIMIT 1");
        $st->execute([$userId, $date]);
        return (bool) $st->fetchColumn();
    }

    // ── GET /me/friends/today ─────────────────────────────────────────────────

    /**
     * The friends bar: {date, challengeId, me: {posted, proof}, friends: [{user, posted, streak, isNew, canNudge,
     * nudged, proof (only once I posted too), shareable}], posted, waiting, suggestions (no friend yet)}.
     */
    public static function today(array $viewer): array
    {
        $me    = (string) $viewer['id'];
        $today = DailyClock::currentDate();
        $ch    = DailyChallengeRepository::findPublishedByDate($today);
        $rows  = self::friendRows($me);
        $s     = self::streaksOf($me, $today, $rows);
        $mineProof = $ch ? DailyProofRepository::findMine((string) $ch['id'], $me) : null;
        $mePosted  = $mineProof !== null || $s['mePosted'];
        $nudged    = self::nudgedToday($me, $today);
        $blockers  = self::nudgeBlocked($me, array_keys($rows));
        $friends = [];
        foreach ($rows as $id => $r) {
            $st = $s['friends'][$id];
            $proof = null; $shareable = false; $photo = null;
            if ($st['posted'] && $ch) {
                $p = DailyProofRepository::findMine((string) $ch['id'], $id);
                // No lock any more (owner, 2026-12-26): a friend's public photo shows before I post too, in the usual
                // photo format (`photo`: caption, city, time, likes, comments). `proof` keeps its old rule (only once I
                // posted): older apps decide the side-by-side on it.
                $approved = $p !== null && ($p['moderation_status'] ?? '') === 'approved';
                if ($p !== null && $mePosted) {
                    $proof = self::proofView($p, $me);
                    $shareable = $approved;
                }
                if ($approved) $photo = DailyProofRepository::format($p, $me);
            }
            $friends[] = [
                'user'      => self::person($r),
                'posted'    => $st['posted'],
                'streak'    => $st['streak'],
                'isNew'     => !$st['ever'],
                'nudged'    => isset($nudged[$id]),
                'canNudge'  => !$st['posted'] && !isset($nudged[$id]) && !isset($blockers[$id]),
                'proof'     => $proof,
                'photo'     => $photo,
                'shareable' => $shareable,
            ];
        }
        usort($friends, static fn($x, $y) => [$y['posted'], $y['streak'], strtolower($x['user']['displayName'])]
                                          <=> [$x['posted'], $x['streak'], strtolower($y['user']['displayName'])]);
        $waiting = $mePosted ? 0 : count(array_filter($friends, static fn($f) => $f['streak'] > 0));
        return [
            'date'        => $today,
            'challengeId' => $ch['id'] ?? null,
            'me'          => ['posted' => $mePosted, 'proof' => $mineProof ? self::proofView($mineProof, $me) : null],
            'friends'     => $friends,
            'posted'      => count(array_filter($friends, static fn($f) => $f['posted'])),
            'waiting'     => $waiting,
            'suggestions' => $friends === [] ? self::suggestions($me) : [],
        ];
    }

    /** A photo as the bar and the side-by-side need it (the usual proof format, trimmed). */
    private static function proofView(array $p, string $viewer): array
    {
        $f = DailyProofRepository::format($p, $viewer);
        return [
            'id' => $f['id'] ?? null, 'photoUrl' => $f['photoUrl'] ?? null, 'thumbUrl' => $f['thumbUrl'] ?? null,
            'selfieUrl' => $f['selfieUrl'] ?? null, 'selfieThumbUrl' => $f['selfieThumbUrl'] ?? null,
            'cityName' => $f['city']['name'] ?? null, 'country' => $f['city']['country'] ?? null,
        ];
    }

    private static function person(array $r): array
    {
        $num = preg_match('/^city_(\d+)$/', (string) ($r['city_id'] ?? ''), $m) ? (int) $m[1] : null;
        $name = $num !== null ? (CityRepository::findById($num)['name'] ?? null) : null;
        return [
            'id' => (string) $r['id'], 'username' => $r['username'] ?? null,
            'displayName' => ($r['username'] ?? '') ?: (string) ($r['display_name'] ?? ''),
            'photo' => $r['photo'] ?? null,
            'country' => $num !== null ? CityRepository::countryOf($num) : null,
            'cityName' => $name !== null ? CityNames::short($name, DailyI18n::current()) : null,
        ];
    }

    /** My friends' ids (shown ones only). */
    public static function friendIds(string $me): array
    {
        return array_map('strval', array_keys(self::friendRows($me)));
    }

    /** A users row (id, username, display_name, photo, city_id) as the app's person. */
    public static function publicPerson(array $r): array
    {
        return self::person($r);
    }

    // ── Suggestions (no friend yet; also the friends ranking's empty state) ──

    /**
     * Up to SUGGESTIONS real players to add, in this order: who liked or commented on my photos, whose photos I liked,
     * who is active today. Never me, a friend, someone with a request open either way, a blocked, banned, deleted,
     * test or internal account. Each: {user, reason: liked_you | commented | you_liked | active_today}.
     */
    public static function suggestions(string $me, int $max = self::SUGGESTIONS): array
    {
        $pdo = Database::pdo();
        $today = DailyClock::currentDate();
        $sources = [
            'liked_you'    => "SELECT v.voter_user_id AS id, max(v.created_at) AS at FROM daily_votes v JOIN daily_proofs p ON p.id = v.proof_id
                               WHERE p.user_id = :uid GROUP BY 1 ORDER BY 2 DESC LIMIT 40",
            'commented'    => "SELECT c.user_id AS id, max(c.created_at) AS at FROM photo_comments c JOIN daily_proofs p ON p.id = c.photo_id
                               WHERE p.user_id = :uid AND c.deleted_at IS NULL GROUP BY 1 ORDER BY 2 DESC LIMIT 40",
            'you_liked'    => "SELECT p.user_id AS id, max(v.created_at) AS at FROM daily_votes v JOIN daily_proofs p ON p.id = v.proof_id
                               WHERE v.voter_user_id = :uid GROUP BY 1 ORDER BY 2 DESC LIMIT 40",
            'active_today' => "SELECT p.user_id AS id, max(p.created_at) AS at FROM daily_proofs p JOIN daily_challenges c ON c.id = p.challenge_id
                               WHERE c.challenge_date = :day::date AND p.moderation_status = 'approved' AND NOT p.is_demo
                                 AND p.user_id <> :uid GROUP BY 1 ORDER BY 2 DESC LIMIT 60",
        ];
        $picked = [];
        foreach ($sources as $reason => $sql) {
            try {
                $st = $pdo->prepare($sql);
                $st->execute($reason === 'active_today' ? [':uid' => $me, ':day' => $today] : [':uid' => $me]);
                $ids = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
            } catch (\Throwable $e) {
                error_log('[friend-streaks] suggestions ' . $reason . ': ' . $e->getMessage());
                continue;
            }
            foreach (self::eligible($me, $ids) as $row) {
                if (isset($picked[$row['id']])) continue;
                $picked[$row['id']] = ['user' => self::person($row), 'reason' => $reason];
                if (count($picked) >= $max) break 2;
            }
        }
        return array_values($picked);
    }

    /**
     * Who of $ids may be suggested to $me, in $ids' order: a real, visible player, not a friend, no request open
     * either way. $extra: more SQL on u (feature-specific).
     */
    public static function eligible(string $me, array $ids, string $extra = '', array $extraArgs = []): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn($x) => $x !== $me && !(class_exists('HiddenAccounts') && HiddenAccounts::is($x)))));
        if ($ids === []) return [];
        [$internal] = class_exists('AdminFriends') ? AdminFriends::people() : [[]];
        $ids = array_values(array_filter($ids, static fn($x) => !isset($internal[$x])));
        $jac = class_exists('AdminFriends') ? (AdminFriends::people()[1] ?? null) : null;
        if ($jac !== null) $ids = array_values(array_filter($ids, static fn($x) => $x !== $jac));   // internal too
        if ($ids === []) return [];
        $in = implode(',', array_map(static fn($i) => ':i' . $i, array_keys($ids)));
        $args = [':uid' => $me];
        foreach ($ids as $i => $id) $args[':i' . $i] = $id;
        $st = Database::pdo()->prepare("
            SELECT u.id, u.username, u.display_name, coalesce(u.profile_thumb_photo_url, u.profile_photo_url) AS photo,
                   coalesce(u.current_city_id, u.last_seen_city_id, u.home_city_id) AS city_id
            FROM users u
            WHERE u.id IN ({$in}) AND " . FriendRequestRepository::shownSql(':uid') . "
              AND NOT coalesce(u.is_fake, false) AND NOT coalesce(u.is_demo, false) AND NOT coalesce(u.is_review, false)
              AND NOT coalesce(u.is_admin, false) AND u.username IS DISTINCT FROM 'hilads'
              AND NOT EXISTS (SELECT 1 FROM user_friends f WHERE f.user_id = :uid AND f.friend_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM friend_requests r WHERE r.status IN ('pending', 'declined')
                              AND ((r.sender_id = :uid AND r.receiver_id = u.id) OR (r.sender_id = u.id AND r.receiver_id = :uid)))
              {$extra}");
        $st->execute($args + $extraArgs);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(string) $r['id']] = $r;
        return array_values(array_filter(array_map(static fn($id) => $rows[$id] ?? null, $ids)));
    }

    // ── Nudge ─────────────────────────────────────────────────────────────────

    private static function nudgesReady(): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        try { return $ok = (bool) Database::pdo()->query("SELECT to_regclass('public.friend_nudges')")->fetchColumn(); }
        catch (\Throwable) { return $ok = false; }
    }

    /** @return array<string, true> friends I nudged today. */
    private static function nudgedToday(string $me, string $day): array
    {
        if (!self::nudgesReady()) return [];
        $st = Database::pdo()->prepare("SELECT receiver_id FROM friend_nudges WHERE sender_id = ? AND day = ?::date");
        $st->execute([$me, $day]);
        return array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** @return array<string, true> friends a nudge can't reach: they muted our chat, or turned these pushes off. */
    private static function nudgeBlocked(string $me, array $ids): array
    {
        if ($ids === []) return [];
        $out = [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        try {
            $st = Database::pdo()->prepare("SELECT user_id FROM notification_preferences WHERE user_id IN ({$in}) AND NOT friend_photo_push");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(string) $id] = true;
        } catch (\Throwable) { /* before migrate.php: everyone on */ }
        try {
            $st = Database::pdo()->prepare("
                SELECT cp2.user_id FROM conversation_participants cp1
                JOIN conversation_participants cp2 ON cp2.conversation_id = cp1.conversation_id AND cp2.user_id IN ({$in})
                JOIN chat_mutes m ON m.identity_key = 'u:' || cp2.user_id AND m.target = 'dm:' || cp1.conversation_id
                WHERE cp1.user_id = ?");
            $st->execute([...$ids, $me]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(string) $id] = true;
        } catch (\Throwable $e) {
            error_log('[friend-streaks] mutes: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Nudge a friend who hasn't posted today: one per friend per day. [ok, code]: code not_friends, already_posted,
     * already_nudged, unavailable (muted me or pushes off), not_ready (before migrate.php).
     */
    public static function nudge(array $viewer, string $friendId): array
    {
        $me = (string) $viewer['id'];
        if (!self::nudgesReady()) return [false, 'not_ready'];
        $rows = self::friendRows($me);
        if (!isset($rows[$friendId])) return [false, 'not_friends'];
        $today = DailyClock::currentDate();
        $s = self::streaksOf($me, $today, [$friendId => $rows[$friendId]]);
        $st = $s['friends'][$friendId];
        if ($st['posted']) return [false, 'already_posted'];
        if (isset(self::nudgeBlocked($me, [$friendId])[$friendId])) return [false, 'unavailable'];
        $ins = Database::pdo()->prepare("INSERT INTO friend_nudges (sender_id, receiver_id, day) VALUES (?, ?, ?::date) ON CONFLICT DO NOTHING");
        $ins->execute([$me, $friendId, $today]);
        if ($ins->rowCount() === 0) return [false, 'already_nudged'];
        $name = ($viewer['username'] ?? '') ?: (string) ($viewer['display_name'] ?? '');
        self::notify($friendId, self::NUDGE, ['actorId' => $me, 'actorName' => $name, 'n' => $st['streak'], 'date' => $today]);
        return [true, null];
    }

    // ── Pushes ────────────────────────────────────────────────────────────────

    /** A notification row (and its push unless $push is false) in the receiver's language. */
    private static function notify(string $userId, string $type, array $data, bool $push = true): void
    {
        $loc = self::localeOf($userId);
        [$title, $body] = self::text($type, $loc, $data);
        NotificationRepository::create($userId, $type, $title, $body, $data, $push);
    }

    private static function localeOf(string $userId): string
    {
        try {
            $st = Database::pdo()->prepare("SELECT locale FROM users WHERE id = ?");
            $st->execute([$userId]);
            $l = (string) ($st->fetchColumn() ?: 'en');
            return isset(self::TEXT[$l]) ? $l : 'en';
        } catch (\Throwable) {
            return 'en';
        }
    }

    /**
     * After a photo (POST /daily/proofs, after the answer): each friend hears it. "[name] just posted today's challenge",
     * and "Your N-day streak is waiting for your photo." when they haven't posted and a streak exists. The first
     * POSTED_PUSH_MAX of a day push; the next one sends a single "N friends posted today"; the rest are bell rows only.
     */
    public static function notifyPosted(array $proof): void
    {
        $author = (string) ($proof['user_id'] ?? '');
        if ($author === '' || !empty($proof['is_demo'])) return;
        $today = (string) ($proof['challenge_date'] ?? DailyClock::currentDate());
        $st = Database::pdo()->prepare("SELECT username, display_name FROM users WHERE id = ?");
        $st->execute([$author]);
        $u = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $name = ($u['username'] ?? '') ?: (string) ($u['display_name'] ?? '');
        $friends = self::friendRows($author);
        if ($friends === []) return;
        $s = self::streaksOf($author, $today, $friends);
        $count = Database::pdo()->prepare("SELECT count(*) FROM notifications WHERE user_id = ? AND type = ? AND data->>'date' = ?");
        foreach ($s['friends'] as $fid => $x) {
            try {
                $count->execute([$fid, self::POSTED, $today]);
                $already = (int) $count->fetchColumn();
                $data = ['actorId' => $author, 'actorName' => $name, 'proofId' => $proof['id'] ?? null, 'date' => $today,
                         'n' => !$x['posted'] && $x['streak'] > 0 ? $x['streak'] : 0];
                self::notify($fid, self::POSTED, $data, $already < self::POSTED_PUSH_MAX);
                if ($already === self::POSTED_PUSH_MAX) {
                    self::notify($fid, self::POSTED_GROUP, ['date' => $today, 'n' => $already + 1]);
                }
            } catch (\Throwable $e) {
                error_log('[friend-streaks] posted push: ' . $e->getMessage());
            }
        }
    }

    /**
     * Two hours before the close (a daily tick job): each player who hasn't posted and has a streak of
     * ENDING_MIN_STREAK days or more at stake gets one push, "N streaks end tonight" (N: all their streaks at stake).
     * Once a day (app_settings marker). Never throws.
     */
    public static function sendEndingDue(DateTimeImmutable $now): array
    {
        try {
            $left = DailyClock::secondsLeft($now);
            if ($left <= 0 || $left > self::ENDING_BEFORE_SECS) return ['status' => 'not_due'];
            $today = DailyClock::currentDate($now);
            $pdo = Database::pdo();
            $mark = $pdo->prepare("SELECT value FROM app_settings WHERE key = 'friend_streaks_ending_day'");
            $mark->execute();
            if ((string) $mark->fetchColumn() === $today) return ['status' => 'done'];
            $pdo->prepare("INSERT INTO app_settings (key, value) VALUES ('friend_streaks_ending_day', ?)
                           ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value")->execute([$today]);
            $sent = 0;
            foreach (self::allPairs($today) as $uid => $list) {
                if ($list['posted']) continue;
                $atStake = array_filter($list['streaks'], static fn($n) => $n > 0);
                if ($atStake === [] || max($atStake) < self::ENDING_MIN_STREAK) continue;
                self::notify((string) $uid, self::ENDING, ['date' => $today, 'n' => count($atStake)]);
                $sent++;
            }
            return ['status' => 'sent', 'sent' => $sent];
        } catch (\Throwable $e) {
            error_log('[friend-streaks] ending: ' . $e->getMessage());
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }

    /**
     * Every friendship's streak, by user: [userId => ['posted' => bool today, 'streaks' => [friendId => n],
     * 'friendPosted' => bool]]. Blocked, banned and deleted accounts left out. For the evening push and Admin.
     */
    public static function allPairs(string $today): array
    {
        $rows = Database::pdo()->query("
            SELECT f.user_id, f.friend_id, f.created_at::text AS since_at
            FROM user_friends f JOIN users a ON a.id = f.user_id JOIN users b ON b.id = f.friend_id
            WHERE a.deleted_at IS NULL AND b.deleted_at IS NULL
              AND NOT EXISTS (SELECT 1 FROM blocks k WHERE (k.blocker_user_id = f.user_id AND k.blocked_user_id = f.friend_id)
                                                    OR (k.blocker_user_id = f.friend_id AND k.blocked_user_id = f.user_id))
              AND NOT EXISTS (SELECT 1 FROM bans x WHERE (x.user_id IN (f.user_id, f.friend_id) OR x.guest_id IN (a.guest_id, b.guest_id))
                                                     AND (x.expires_at IS NULL OR x.expires_at > now()))")->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) return [];
        $since = [];
        foreach ($rows as $r) $since[$r['user_id']][$r['friend_id']] = self::dayOf((string) $r['since_at']);
        $from = min(array_map('min', $since));
        $posts = self::postedDates(array_keys($since), $from);
        $days = self::challengeDays($from, $today);
        $out = [];
        foreach ($since as $uid => $fs) {
            $out[$uid] = ['posted' => isset($posts[$uid][$today]), 'streaks' => [], 'friendPosted' => false, 'postedFriends' => []];
            foreach ($fs as $fid => $d) {
                [$n] = self::streak($posts[$uid] ?? [], $posts[$fid] ?? [], $d, $today, $days);
                $out[$uid]['streaks'][$fid] = $n;
                if (isset($posts[$fid][$today])) { $out[$uid]['friendPosted'] = true; $out[$uid]['postedFriends'][$fid] = true; }
            }
        }
        return $out;
    }

    /** Admin › Friends: active streaks (pairs), the longest, nudges sent today, players with a friend who posted today. */
    public static function adminStats(): array
    {
        $today = DailyClock::currentDate();
        // The same players as "Players with a friend" (AdminFriends::playersWithFriend, 2026-12-26): real players with
        // a real friend; a friendship with @jaclette or an internal account doesn't count.
        [$internal, $jac] = AdminFriends::people();
        $pairs = self::allPairs($today);
        $active = 0; $longest = 0; $withFriends = 0; $friendPosted = 0;
        $out = fn ($id): bool => isset($internal[$id]) || ($jac !== null && (string) $id === $jac);
        foreach ($pairs as $uid => $p) {
            if ($out($uid)) continue;
            $real = array_filter(array_keys($p['streaks']), fn ($fid) => !$out($fid));
            if ($real === []) continue;
            $withFriends++;
            if (array_filter(array_keys($p['postedFriends'] ?? []), fn ($fid) => !$out($fid))) $friendPosted++;
            foreach ($p['streaks'] as $fid => $n) {
                if ($out($fid) || strcmp((string) $uid, (string) $fid) > 0) continue;   // each pair once
                if ($n > 0) $active++;
                $longest = max($longest, $n);
            }
        }
        $nudges = 0;
        if (self::nudgesReady()) {
            $st = Database::pdo()->prepare("SELECT count(*) FROM friend_nudges WHERE day = ?::date");
            $st->execute([$today]);
            $nudges = (int) $st->fetchColumn();
        }
        return ['date' => $today, 'activeStreaks' => $active, 'longest' => $longest, 'nudgesToday' => $nudges,
                'withFriends' => $withFriends, 'friendPostedToday' => $friendPosted];
    }

    // ── Texts (the receiver's language) ───────────────────────────────────────

    /** [title, body]. Plurals: _one / _other where the language needs them ({n} the number). */
    public static function text(string $type, string $locale, array $data): array
    {
        $T = self::TEXT[$locale] ?? self::TEXT['en'];
        $n = (int) ($data['n'] ?? 0);
        $pl = static fn(string $k) => $T[$k . ($n === 1 && isset($T[$k . '_one']) ? '_one' : '_other')] ?? $T[$k . '_other'] ?? self::TEXT['en'][$k . '_other'];
        $p = ['{name}' => (string) ($data['actorName'] ?? ''), '{n}' => (string) $n, '{country}' => (string) ($data['countryName'] ?? '')];
        return match ($type) {
            self::POSTED       => [strtr($T['posted'], $p), $n > 0 ? strtr($pl('posted_body'), $p) : null],
            self::POSTED_GROUP => [strtr($pl('group'), $p), null],
            self::NUDGE        => [strtr($T['nudge'], $p), $n > 0 ? strtr($pl('nudge_body'), $p) : null],
            self::ENDING       => [strtr($pl('ending'), $p), null],
            'friend_stamp'     => [strtr($T['stamp'], $p), strtr($T['stamp_body'], $p)],
            default            => ['', null],
        };
    }

    private const TEXT = [
        'en' => ['posted' => "{name} just posted today's challenge", 'posted_body_one' => 'Your 1-day streak is waiting for your photo.', 'posted_body_other' => 'Your {n}-day streak is waiting for your photo.',
                 'group_other' => '{n} friends posted today', 'nudge' => '{name} is waiting for your photo.', 'nudge_body_one' => 'You\'re on a 1-day streak together.', 'nudge_body_other' => 'You\'re on a {n}-day streak together.',
                 'ending_one' => '1 streak ends tonight.', 'ending_other' => '{n} streaks end tonight.', 'stamp' => 'New stamp: {country}', 'stamp_body' => 'You and {name} both posted today.'],
        'fr' => ['posted' => "{name} vient de poster le défi du jour", 'posted_body_one' => "Ta série d'1 jour attend ta photo.", 'posted_body_other' => 'Ta série de {n} jours attend ta photo.',
                 'group_one' => '{n} ami a posté aujourd’hui', 'group_other' => '{n} amis ont posté aujourd’hui', 'nudge' => '{name} attend ta photo.', 'nudge_body_one' => 'Vous avez une série d\'1 jour ensemble.', 'nudge_body_other' => 'Vous avez une série de {n} jours ensemble.',
                 'ending_one' => '1 série se termine ce soir.', 'ending_other' => '{n} séries se terminent ce soir.', 'stamp' => 'Nouveau tampon : {country}', 'stamp_body' => '{name} et toi avez posté le même jour.'],
        'es' => ['posted' => '{name} acaba de publicar el reto de hoy', 'posted_body_one' => 'Tu racha de 1 día espera tu foto.', 'posted_body_other' => 'Tu racha de {n} días espera tu foto.',
                 'group_one' => '{n} amigo publicó hoy', 'group_other' => '{n} amigos publicaron hoy', 'nudge' => '{name} espera tu foto.', 'nudge_body_one' => 'Tienen una racha de 1 día juntos.', 'nudge_body_other' => 'Tienen una racha de {n} días juntos.',
                 'ending_one' => '1 racha termina esta noche.', 'ending_other' => '{n} rachas terminan esta noche.', 'stamp' => 'Nuevo sello: {country}', 'stamp_body' => 'Tú y {name} publicaron el mismo día.'],
        'it' => ['posted' => '{name} ha appena pubblicato la sfida di oggi', 'posted_body_one' => 'La tua serie di 1 giorno aspetta la tua foto.', 'posted_body_other' => 'La tua serie di {n} giorni aspetta la tua foto.',
                 'group_one' => '{n} amico ha pubblicato oggi', 'group_other' => '{n} amici hanno pubblicato oggi', 'nudge' => '{name} aspetta la tua foto.', 'nudge_body_one' => 'Avete una serie di 1 giorno insieme.', 'nudge_body_other' => 'Avete una serie di {n} giorni insieme.',
                 'ending_one' => '1 serie finisce stasera.', 'ending_other' => '{n} serie finiscono stasera.', 'stamp' => 'Nuovo timbro: {country}', 'stamp_body' => 'Tu e {name} avete pubblicato lo stesso giorno.'],
        'pt-br' => ['posted' => '{name} acabou de postar o desafio de hoje', 'posted_body_one' => 'Sua sequência de 1 dia está esperando sua foto.', 'posted_body_other' => 'Sua sequência de {n} dias está esperando sua foto.',
                 'group_one' => '{n} amigo postou hoje', 'group_other' => '{n} amigos postaram hoje', 'nudge' => '{name} está esperando sua foto.', 'nudge_body_one' => 'Vocês estão numa sequência de 1 dia juntos.', 'nudge_body_other' => 'Vocês estão numa sequência de {n} dias juntos.',
                 'ending_one' => '1 sequência termina hoje à noite.', 'ending_other' => '{n} sequências terminam hoje à noite.', 'stamp' => 'Novo carimbo: {country}', 'stamp_body' => 'Você e {name} postaram no mesmo dia.'],
        'pt-pt' => ['posted' => '{name} acabou de publicar o desafio de hoje', 'posted_body_one' => 'A tua sequência de 1 dia está à espera da tua foto.', 'posted_body_other' => 'A tua sequência de {n} dias está à espera da tua foto.',
                 'group_one' => '{n} amigo publicou hoje', 'group_other' => '{n} amigos publicaram hoje', 'nudge' => '{name} está à espera da tua foto.', 'nudge_body_one' => 'Estão numa sequência de 1 dia juntos.', 'nudge_body_other' => 'Estão numa sequência de {n} dias juntos.',
                 'ending_one' => '1 sequência acaba esta noite.', 'ending_other' => '{n} sequências acabam esta noite.', 'stamp' => 'Novo carimbo: {country}', 'stamp_body' => 'Tu e {name} publicaram no mesmo dia.'],
        'de' => ['posted' => '{name} hat gerade die Challenge von heute gepostet', 'posted_body_one' => 'Deine 1-Tages-Serie wartet auf dein Foto.', 'posted_body_other' => 'Deine {n}-Tage-Serie wartet auf dein Foto.',
                 'group_one' => '{n} Freund hat heute gepostet', 'group_other' => '{n} Freunde haben heute gepostet', 'nudge' => '{name} wartet auf dein Foto.', 'nudge_body_one' => 'Ihr habt zusammen eine Serie von 1 Tag.', 'nudge_body_other' => 'Ihr habt zusammen eine Serie von {n} Tagen.',
                 'ending_one' => '1 Serie endet heute Abend.', 'ending_other' => '{n} Serien enden heute Abend.', 'stamp' => 'Neuer Stempel: {country}', 'stamp_body' => 'Du und {name} habt am selben Tag gepostet.'],
        'nl' => ['posted' => '{name} heeft net de challenge van vandaag gepost', 'posted_body_one' => 'Je reeks van 1 dag wacht op je foto.', 'posted_body_other' => 'Je reeks van {n} dagen wacht op je foto.',
                 'group_one' => '{n} vriend postte vandaag', 'group_other' => '{n} vrienden postten vandaag', 'nudge' => '{name} wacht op je foto.', 'nudge_body_one' => 'Jullie zitten samen op een reeks van 1 dag.', 'nudge_body_other' => 'Jullie zitten samen op een reeks van {n} dagen.',
                 'ending_one' => '1 reeks eindigt vanavond.', 'ending_other' => '{n} reeksen eindigen vanavond.', 'stamp' => 'Nieuwe stempel: {country}', 'stamp_body' => 'Jij en {name} postten op dezelfde dag.'],
        'vi' => ['posted' => '{name} vừa đăng thử thách hôm nay', 'posted_body_other' => 'Chuỗi {n} ngày của bạn đang chờ ảnh của bạn.',
                 'group_other' => '{n} người bạn đã đăng hôm nay', 'nudge' => '{name} đang chờ ảnh của bạn.', 'nudge_body_other' => 'Hai bạn đang có chuỗi {n} ngày cùng nhau.',
                 'ending_other' => '{n} chuỗi sẽ kết thúc tối nay.', 'stamp' => 'Con dấu mới: {country}', 'stamp_body' => 'Bạn và {name} cùng đăng trong ngày.'],
        'zh-hans' => ['posted' => '{name} 刚刚发布了今日挑战', 'posted_body_other' => '你的 {n} 天连续记录在等你的照片。',
                 'group_other' => '今天有 {n} 位好友发布了', 'nudge' => '{name} 在等你的照片。', 'nudge_body_other' => '你们已经一起连续 {n} 天了。',
                 'ending_other' => '今晚有 {n} 个连续记录将结束。', 'stamp' => '新印章：{country}', 'stamp_body' => '你和 {name} 在同一天发布了。'],
        'zh-hant' => ['posted' => '{name} 剛剛發布了今日挑戰', 'posted_body_other' => '你的 {n} 天連續紀錄在等你的照片。',
                 'group_other' => '今天有 {n} 位好友發布了', 'nudge' => '{name} 在等你的照片。', 'nudge_body_other' => '你們已經一起連續 {n} 天了。',
                 'ending_other' => '今晚有 {n} 個連續紀錄將結束。', 'stamp' => '新印章：{country}', 'stamp_body' => '你和 {name} 在同一天發布了。'],
        'ja' => ['posted' => '{name}さんが今日のチャレンジを投稿しました', 'posted_body_other' => 'あなたの{n}日連続記録があなたの写真を待っています。',
                 'group_other' => '今日は友だち{n}人が投稿しました', 'nudge' => '{name}さんがあなたの写真を待っています。', 'nudge_body_other' => 'ふたりで{n}日連続中です。',
                 'ending_other' => '今夜{n}つの連続記録が終わります。', 'stamp' => '新しいスタンプ：{country}', 'stamp_body' => 'あなたと{name}さんが同じ日に投稿しました。'],
        'ko' => ['posted' => '{name}님이 오늘의 챌린지를 올렸어요', 'posted_body_other' => '{n}일 연속 기록이 내 사진을 기다리고 있어요.',
                 'group_other' => '오늘 친구 {n}명이 올렸어요', 'nudge' => '{name}님이 내 사진을 기다리고 있어요.', 'nudge_body_other' => '함께 {n}일 연속 기록 중이에요.',
                 'ending_other' => '오늘 밤 연속 기록 {n}개가 끝나요.', 'stamp' => '새 스탬프: {country}', 'stamp_body' => '나와 {name}님이 같은 날 올렸어요.'],
        'fil' => ['posted' => 'Kaka-post lang ni {name} ng challenge ngayon', 'posted_body_one' => 'Naghihintay ng photo mo ang 1-day streak mo.', 'posted_body_other' => 'Naghihintay ng photo mo ang {n}-day streak mo.',
                 'group_one' => '{n} kaibigan ang nag-post ngayon', 'group_other' => '{n} kaibigan ang nag-post ngayon', 'nudge' => 'Hinihintay ni {name} ang photo mo.', 'nudge_body_one' => 'Magkasama kayo sa 1-araw na streak.', 'nudge_body_other' => 'Magkasama kayo sa {n}-araw na streak.',
                 'ending_one' => '1 streak ang matatapos ngayong gabi.', 'ending_other' => '{n} streak ang matatapos ngayong gabi.', 'stamp' => 'Bagong stamp: {country}', 'stamp_body' => 'Pareho kayong nag-post ngayon ni {name}.'],
        'th' => ['posted' => '{name} เพิ่งโพสต์ชาเลนจ์วันนี้', 'posted_body_other' => 'สถิติต่อเนื่อง {n} วันของคุณกำลังรอรูปของคุณ',
                 'group_other' => 'วันนี้เพื่อน {n} คนโพสต์แล้ว', 'nudge' => '{name} กำลังรอรูปของคุณ', 'nudge_body_other' => 'คุณสองคนมีสถิติต่อเนื่องด้วยกัน {n} วัน',
                 'ending_other' => 'สถิติต่อเนื่อง {n} รายการจะจบคืนนี้', 'stamp' => 'ตราใหม่: {country}', 'stamp_body' => 'คุณกับ {name} โพสต์วันเดียวกัน'],
        'id' => ['posted' => '{name} baru saja memposting tantangan hari ini', 'posted_body_other' => 'Streak {n} harimu menunggu fotomu.',
                 'group_other' => '{n} teman memposting hari ini', 'nudge' => '{name} menunggu fotomu.', 'nudge_body_other' => 'Kalian sedang punya streak {n} hari bersama.',
                 'ending_other' => '{n} streak berakhir malam ini.', 'stamp' => 'Stempel baru: {country}', 'stamp_body' => 'Kamu dan {name} memposting di hari yang sama.'],
        'hi' => ['posted' => '{name} ने अभी आज का चैलेंज पोस्ट किया', 'posted_body_one' => 'तुम्हारी 1 दिन की स्ट्रीक तुम्हारी फ़ोटो का इंतज़ार कर रही है।', 'posted_body_other' => 'तुम्हारी {n} दिन की स्ट्रीक तुम्हारी फ़ोटो का इंतज़ार कर रही है।',
                 'group_one' => 'आज {n} दोस्त ने पोस्ट किया', 'group_other' => 'आज {n} दोस्तों ने पोस्ट किया', 'nudge' => '{name} तुम्हारी फ़ोटो का इंतज़ार कर रहे हैं।', 'nudge_body_one' => 'तुम दोनों साथ में 1 दिन की स्ट्रीक पर हो।', 'nudge_body_other' => 'तुम दोनों साथ में {n} दिन की स्ट्रीक पर हो।',
                 'ending_one' => 'आज रात 1 स्ट्रीक ख़त्म होगी।', 'ending_other' => 'आज रात {n} स्ट्रीक ख़त्म होंगी।', 'stamp' => 'नया स्टैम्प: {country}', 'stamp_body' => 'तुमने और {name} ने एक ही दिन पोस्ट किया।'],
        'ru' => ['posted' => '{name} только что выложил(а) челлендж дня', 'posted_body_one' => 'Твоя серия (1 день) ждёт твоё фото.', 'posted_body_other' => 'Твоя серия ({n} дн.) ждёт твоё фото.',
                 'group_other' => 'Сегодня выложили друзей: {n}', 'nudge' => '{name} ждёт твоё фото.', 'nudge_body_other' => 'У вас общая серия, дней подряд: {n}.',
                 'ending_one' => 'Сегодня вечером закончится 1 серия.', 'ending_other' => 'Сегодня вечером закончатся серии: {n}.', 'stamp' => 'Новый штамп: {country}', 'stamp_body' => 'Вы с {name} выложили фото в один день.'],
        'ar' => ['posted' => '{name} نشر تحدي اليوم للتو', 'posted_body_other' => 'سلسلتك ({n} يوم) تنتظر صورتك.',
                 'group_other' => 'عدد الأصدقاء الذين نشروا اليوم: {n}', 'nudge' => '{name} ينتظر صورتك.', 'nudge_body_other' => 'سلسلتكما معًا، أيام متتالية: {n}.',
                 'ending_other' => 'سلاسل تنتهي الليلة: {n}.', 'stamp' => 'ختم جديد: {country}', 'stamp_body' => 'نشرت أنت و{name} في اليوم نفسه.'],
    ];
}
