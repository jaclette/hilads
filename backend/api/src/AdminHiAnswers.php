<?php

declare(strict_types=1);

/**
 * Admin › Hi questions (owner, 2026-12-23): today's answers from real players, a line per day, and the menu badge.
 *
 * Real players: accounts that are not deleted, not test, internal, fake, demo or store-review accounts, not the test
 * sign-ups, not @hilads, not @jaclette and not banned (AdminFriends::people(), the Friends rule, plus @jaclette and
 * bans). An answer: a text or photo reply to a city's question of the day, not deleted. Days: challenge days (UTC+7,
 * from the 09:00 drop), the question's own date.
 *
 * Per day: saw / started = players with a "seen" / "started" row that day (hi_question_events, recorded from
 * 2026-12-23: earlier days show none); answered = players who answered; rate = answered / saw; replies and likes
 * received on that day's answers (replies from anyone but the author, likes = ❤️ from someone else).
 */
final class AdminHiAnswers
{
    /** The excluded ids as one text param ({a,b,…}) for "<> ALL(?::text[])". */
    private static function excluded(): string
    {
        static $out = null;
        if ($out !== null) return $out;
        [$ex, $jac] = AdminFriends::people();
        if ($jac !== null) $ex[$jac] = true;
        try {
            foreach (Database::pdo()->query("SELECT DISTINCT user_id FROM bans WHERE user_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $id) $ex[(string) $id] = true;
        } catch (\Throwable) { /* no bans table */ }
        return $out = '{' . implode(',', array_map(static fn ($id) => '"' . str_replace('"', '', (string) $id) . '"', array_keys($ex))) . '}';
    }

    /** SQL: an answer row m (joined to its question q and its author u) by a real player. */
    private const ANSWER = "m.type IN ('text', 'image') AND m.deleted_at IS NULL
        AND q.type = 'system' AND q.event = 'hi_question' AND q.channel_id LIKE 'city\\_%'
        AND u.deleted_at IS NULL AND NOT (u.id = ANY (CAST(:ex AS text[])))";

    /** New answers since the page was last opened (the menu badge, AdminSeen 'hi'). */
    public static function countSinceSeen(string $seen): int
    {
        $st = Database::pdo()->prepare("SELECT count(*) FROM messages m JOIN messages q ON q.id = m.reply_to_id JOIN users u ON u.id = m.user_id
                                        WHERE " . self::ANSWER . " AND m.created_at > CAST(:seen AS timestamptz)");
        $st->execute([':ex' => self::excluded(), ':seen' => $seen]);
        return (int) $st->fetchColumn();
    }

    /** A day's answers, latest first: id, user, flag country, city, text, photo, likes, replies, first day, link, at. */
    public static function answers(string $day, int $limit = 200): array
    {
        $st = Database::pdo()->prepare("
            SELECT m.id, m.content, m.type, m.image_url, m.world_thread, m.channel_id, m.country AS msg_country,
                   EXTRACT(EPOCH FROM m.created_at)::bigint AS at, u.id AS user_id, u.username, u.created_at AS signed_up,
                   (SELECT count(*) FROM message_reactions r WHERE r.message_id = m.id AND r.emoji = '❤️'
                      AND r.user_id IS DISTINCT FROM m.user_id) AS likes,
                   (SELECT count(*) FROM messages x WHERE (x.reply_to_id = m.id OR x.world_thread = m.id) AND x.id <> m.id
                      AND x.deleted_at IS NULL AND x.user_id IS DISTINCT FROM m.user_id) AS replies
            FROM messages m JOIN messages q ON q.id = m.reply_to_id JOIN users u ON u.id = m.user_id
            WHERE " . self::ANSWER . " AND q.payload->>'date' = :day
            ORDER BY m.created_at DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute([':ex' => self::excluded(), ':day' => $day]);
        $out = [];
        $cities = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cid = (string) $r['channel_id'];
            if (!array_key_exists($cid, $cities)) {
                $c = CityRepository::findById((int) substr($cid, 5));
                $cities[$cid] = $c ? [CityNames::short($c['name'] ?? null) ?? ($c['name'] ?? ''), $c['country'] ?? null] : ['', null];
            }
            $signupDay = is_numeric($r['signed_up']) ? DailyClock::currentDate(new DateTimeImmutable('@' . (int) $r['signed_up'])) : null;
            $world = !empty($r['world_thread']);
            $out[] = [
                'id' => (string) $r['id'], 'userId' => (string) $r['user_id'], 'username' => $r['username'],
                'city' => $cities[$cid][0], 'country' => $cities[$cid][1] ?? $r['msg_country'],
                'text' => (string) ($r['content'] ?? ''), 'photo' => $r['type'] === 'image' ? $r['image_url'] : null,
                'likes' => (int) $r['likes'], 'replies' => (int) $r['replies'], 'firstDay' => $signupDay === $day,
                // Opens the answer in the app (the World chat, where every shared answer is; an older one: the city chat).
                'link' => 'hilads://channel?' . http_build_query(['scope' => $world ? 'world' : 'city', 'message' => (string) $r['id']]),
                'at' => (int) $r['at'],
            ];
        }
        return $out;
    }

    /** One line per day, latest first, the last $days days: saw, started, answered, rate, replies, likes. */
    public static function days(int $days = 14): array
    {
        $today = DailyClock::currentDate();
        $from  = gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - ($days - 1) * 86400);
        $pdo = Database::pdo();
        $ev = [];
        try {
            $st = $pdo->prepare("SELECT e.day::text AS day, e.kind, count(DISTINCT e.user_id) AS n FROM hi_question_events e JOIN users u ON u.id = e.user_id
                                 WHERE e.day >= CAST(:from AS date) AND u.deleted_at IS NULL AND NOT (u.id = ANY (CAST(:ex AS text[]))) GROUP BY 1, 2");
            $st->execute([':from' => $from, ':ex' => self::excluded()]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $ev[$r['day']][$r['kind']] = (int) $r['n'];
        } catch (\Throwable) { /* before the migration */ }
        $st = $pdo->prepare("
            SELECT q.payload->>'date' AS day, count(DISTINCT m.user_id) AS answered, count(*) AS answers,
                   coalesce(sum((SELECT count(*) FROM messages x WHERE (x.reply_to_id = m.id OR x.world_thread = m.id) AND x.id <> m.id
                      AND x.deleted_at IS NULL AND x.user_id IS DISTINCT FROM m.user_id)), 0) AS replies,
                   coalesce(sum((SELECT count(*) FROM message_reactions r WHERE r.message_id = m.id AND r.emoji = '❤️'
                      AND r.user_id IS DISTINCT FROM m.user_id)), 0) AS likes
            FROM messages m JOIN messages q ON q.id = m.reply_to_id JOIN users u ON u.id = m.user_id
            WHERE " . self::ANSWER . " AND q.payload->>'date' >= :from GROUP BY 1");
        $st->execute([':ex' => self::excluded(), ':from' => $from]);
        $ans = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $ans[$r['day']] = $r;
        // The new question format (2026-12-24): the day's type, reactions given, answers nobody reacted to, the next day's
        // return of the day's answerers (user_active_days), from hi_answers / hi_answer_reactions.
        $fmt = [];
        try {
            $st = $pdo->prepare("SELECT payload->>'date' AS day, max(payload->>'kind') AS kind FROM messages
                                 WHERE type = 'system' AND event = 'hi_question' AND payload->>'date' >= :from GROUP BY 1");
            $st->execute([':from' => $from]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $fmt[$r['day']]['kind'] = $r['kind'];
            $st = $pdo->prepare("SELECT a.day::text AS day,
                       (SELECT count(*) FROM hi_answer_reactions r JOIN users ru ON ru.id = r.user_id WHERE r.message_id = ANY (array_agg(a.message_id))
                          AND NOT (r.user_id = ANY (CAST(:ex AS text[])))) AS reactions,
                       count(*) FILTER (WHERE NOT EXISTS (SELECT 1 FROM hi_answer_reactions r WHERE r.message_id = a.message_id)) AS unreacted,
                       count(DISTINCT a.user_id) FILTER (WHERE EXISTS (SELECT 1 FROM user_active_days ad WHERE ad.user_id = a.user_id AND ad.day = a.day + 1)) AS returned,
                       count(DISTINCT a.user_id) AS accounts
                  FROM hi_answers a " . "JOIN messages m ON m.id = a.message_id LEFT JOIN users u ON u.id = a.user_id" . "
                 WHERE a.day >= CAST(:from AS date) AND " . HiAnswers::validSql() . " GROUP BY 1");
            $st->execute([':from' => $from, ':ex' => self::excluded()]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $fmt[$r['day']] += ['reactions' => (int) $r['reactions'], 'unreacted' => (int) $r['unreacted'],
                                                                                 'returned' => (int) $r['returned'], 'accounts' => (int) $r['accounts']];
        } catch (\Throwable) { /* before the migration */ }
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = gmdate('Y-m-d', strtotime("{$today} 12:00:00 UTC") - $i * 86400);
            $saw = $ev[$d]['seen'] ?? null;
            $answered = (int) ($ans[$d]['answered'] ?? 0);
            $out[] = [
                'day' => $d, 'saw' => $saw, 'started' => $ev[$d]['started'] ?? null, 'answered' => $answered,
                'answers' => (int) ($ans[$d]['answers'] ?? 0),
                'rate' => $saw ? (int) round(100 * $answered / $saw) : null,
                'replies' => (int) ($ans[$d]['replies'] ?? 0), 'likes' => (int) ($ans[$d]['likes'] ?? 0),
                'kind' => $fmt[$d]['kind'] ?? null, 'reactions' => $fmt[$d]['reactions'] ?? null, 'unreacted' => $fmt[$d]['unreacted'] ?? null,
                'boardOpened' => $ev[$d]['board_opened'] ?? null, 'reactShown' => $ev[$d]['react_shown'] ?? null,
                // The next day's return: known once that day is over.
                'returned' => $d < $today ? ($fmt[$d]['returned'] ?? null) : null, 'answererAccounts' => $fmt[$d]['accounts'] ?? null,
            ];
        }
        return $out;
    }
}
