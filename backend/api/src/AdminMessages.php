<?php

declare(strict_types=1);

/**
 * Admin › Messages (owner, 2026-12-26): the feed of the latest public messages across every chat (the page opens on
 * it), and the numbers of its Stats tab. Public = the World chat, city chats, Hi answers (replies to a city's question
 * of the day, in any chat), Hi plans and Hi now. Photo comments are on the Comments page. Private messages: counts
 * only, their text never leaves the database here.
 *
 * Kinds (each message in one): hi (a reply to a hi_question), world, city, plan (Hi plan or Hi now). Old challenge
 * chats are left out. Deleted messages are out; test, seed and store review accounts always out. "Without the team"
 * (the default) also hides the team (AdminComments::team(): @jaclette, internal and tester accounts) and @hilads.
 * Days: Saigon days (UTC+7), the Dashboard's window.
 */
final class AdminMessages
{
    public const KINDS = ['world' => 'World', 'city' => 'City chats', 'hi' => 'Hi answers', 'plan' => 'Hi plan & Hi now'];
    public const PER_PAGE = 50;
    private const TZ = 'Asia/Ho_Chi_Minh';

    /** The kind of a message row, in SQL (m = the message, ch = its channel). */
    public const KIND_SQL = "CASE WHEN EXISTS (SELECT 1 FROM messages qm WHERE qm.id = m.reply_to_id AND qm.type = 'system' AND qm.event = 'hi_question') THEN 'hi'
        WHEN ch.type = 'world' THEN 'world' WHEN ch.type = 'city' THEN 'city' ELSE 'plan' END";

    /** [team ids => username], @hilads included (its automatic messages). */
    public static function team(): array
    {
        static $t = null;
        if ($t !== null) return $t;
        $t = AdminComments::team();
        $id = Database::pdo()->query("SELECT id FROM users WHERE username = 'hilads' LIMIT 1")->fetchColumn();
        if ($id) $t[(string) $id] = 'hilads';
        return $t;
    }

    /**
     * The WHERE of the public messages of a range and its binds. $f: from, to (Y-m-d), kind, city, q, noTeam.
     * @return array{0: string, 1: array}
     */
    public static function where(array $f, bool $withKind = true): array
    {
        $w = ["m.type IN ('text', 'image')", 'm.deleted_at IS NULL', "ch.type IN ('city', 'world', 'event', 'topic')",
              'm.created_at >= :ds::timestamptz', 'm.created_at < :de::timestamptz',
              "(m.user_id IS NULL OR NOT EXISTS (SELECT 1 FROM users tu WHERE tu.id = m.user_id AND (coalesce(tu.is_fake, false) OR coalesce(tu.is_demo, false) OR coalesce(tu.is_review, false))))"];
        [$ds, $de] = self::bounds($f['from'], $f['to']);
        $b = [':ds' => $ds, ':de' => $de];
        if (!empty($f['noTeam']) && ($team = self::team()) !== []) {
            $w[] = "(m.user_id IS NULL OR NOT (m.user_id = ANY (string_to_array(:team, ','))))";
            $b[':team'] = implode(',', array_keys($team));
        }
        if ($withKind && isset(self::KINDS[$f['kind'] ?? ''])) {
            $w[] = '(' . self::KIND_SQL . ') = :kind';
            $b[':kind'] = $f['kind'];
        }
        if (($f['city'] ?? '') !== '') {
            $w[] = "((ch.type = 'city' AND ch.name ILIKE :city) OR EXISTS (SELECT 1 FROM users cu JOIN channels cc ON cc.id = cu.current_city_id WHERE cu.id = m.user_id AND cc.name ILIKE :city))";
            $b[':city'] = '%' . self::likeEscape($f['city']) . '%';
        }
        if (($f['q'] ?? '') !== '') {
            $w[] = "(m.content ILIKE :q OR m.nickname ILIKE :q OR EXISTS (SELECT 1 FROM users qu WHERE qu.id = m.user_id AND (qu.username ILIKE :q OR qu.display_name ILIKE :q)))";
            $b[':q'] = '%' . self::likeEscape(ltrim((string) $f['q'], '@')) . '%';
        }
        return [implode(' AND ', $w), $b];
    }

    /** The feed: [rows, count per kind (and 'all')]. Rows newest first, $limit of them. */
    public static function feed(array $f, int $limit): array
    {
        $pdo = Database::pdo();
        [$where, $b] = self::where($f);
        $st = $pdo->prepare("
            SELECT m.id, m.channel_id, ch.type AS ch_type, ch.name AS ch_name, m.user_id, m.guest_id, m.nickname, m.content, m.image_url,
                   EXTRACT(EPOCH FROM m.created_at)::BIGINT AS ts, (" . self::KIND_SQL . ") AS kind,
                   u.username, u.current_city_id, u.created_at AS user_created,
                   (SELECT count(*) FROM message_reactions r WHERE r.message_id = m.id) AS reactions,
                   (SELECT count(*) FROM messages rp WHERE rp.reply_to_id = m.id AND rp.deleted_at IS NULL AND rp.type IN ('text', 'image')) AS replies
              FROM messages m JOIN channels ch ON ch.id = m.channel_id LEFT JOIN users u ON u.id = m.user_id
             WHERE {$where}
             ORDER BY m.created_at DESC, m.id DESC LIMIT " . max(1, min(1000, $limit)));
        $st->execute($b);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        [$where, $b] = self::where($f, false);
        $st = $pdo->prepare("SELECT (" . self::KIND_SQL . ") AS k, count(*) FROM messages m JOIN channels ch ON ch.id = m.channel_id WHERE {$where} GROUP BY 1");
        $st->execute($b);
        $counts = array_fill_keys(array_keys(self::KINDS), 0);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$k, $n]) if (isset($counts[$k])) $counts[$k] = (int) $n;
        $counts['all'] = array_sum($counts);
        return [$rows, $counts];
    }

    /** [flag emoji, short city] of a player's current city ("city_12"), or ['', null]. */
    public static function place(?string $cityId): array
    {
        if ($cityId === null || !preg_match('/^city_(\d+)$/', $cityId, $m)) return ['', null];
        $c = CityRepository::findById((int) $m[1]);
        if ($c === null) return ['', null];
        return [AdminNewPlayers::flag(isset($c['country']) ? strtoupper((string) $c['country']) : null), CityNames::short((string) $c['name'])];
    }

    // ── Stats ────────────────────────────────────────────────────────────────

    /** Everything the Stats tab shows, for a range (Saigon days) and the team switch. */
    public static function stats(string $from, string $to, bool $noTeam): array
    {
        $pdo = Database::pdo();
        $f = ['from' => $from, 'to' => $to, 'noTeam' => $noTeam];
        [$where, $b] = self::where($f, false);
        $days = self::days($from, $to);
        $tz = self::TZ;
        $pub = "SELECT m.id, m.channel_id, ch.name AS ch_name, ch.type AS ch_type, (" . self::KIND_SQL . ") AS kind,
                       coalesce(m.user_id, 'g:' || m.guest_id) AS who, m.created_at, (m.created_at AT TIME ZONE '{$tz}')::date::text AS day,
                       coalesce(u.timezone, ci.timezone, 'UTC') AS tz
                  FROM messages m JOIN channels ch ON ch.id = m.channel_id LEFT JOIN users u ON u.id = m.user_id
                  LEFT JOIN cities ci ON ci.channel_id = coalesce(u.current_city_id, CASE WHEN ch.type = 'city' THEN ch.id END)
                 WHERE {$where}";

        $q = function (string $sql) use ($pdo, $b, $pub): array {
            $st = $pdo->prepare("WITH pub AS ({$pub}) " . $sql);
            $st->execute($b);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        };

        $t = $q("SELECT count(*) AS msgs, count(DISTINCT who) AS writers, count(DISTINCT channel_id) AS chats,
                        count(*) FILTER (WHERE EXISTS (SELECT 1 FROM messages rp WHERE rp.reply_to_id = pub.id AND rp.deleted_at IS NULL)
                                          OR EXISTS (SELECT 1 FROM message_reactions r WHERE r.message_id = pub.id)) AS answered
                   FROM pub")[0];
        $top3 = (int) ($q("SELECT coalesce(sum(n), 0) AS n FROM (SELECT count(*) AS n FROM pub GROUP BY who ORDER BY n DESC LIMIT 3) x")[0]['n'] ?? 0);

        $perKind = array_fill_keys(array_values(self::KINDS), array_fill_keys($days, 0));
        foreach ($q("SELECT day, kind, count(*) AS n FROM pub GROUP BY 1, 2") as $r) {
            if (isset(self::KINDS[$r['kind']], $perKind[self::KINDS[$r['kind']]][$r['day']])) $perKind[self::KINDS[$r['kind']]][$r['day']] = (int) $r['n'];
        }
        $writers = array_fill_keys($days, 0);
        foreach ($q("SELECT day, count(DISTINCT who) AS n FROM pub GROUP BY 1") as $r) if (isset($writers[$r['day']])) $writers[$r['day']] = (int) $r['n'];
        // New writers: the writer's first public message ever (any chat, before the range too) is on that day.
        $newWriters = array_fill_keys($days, 0);
        foreach ($q("SELECT (f.first_at AT TIME ZONE '{$tz}')::date::text AS day, count(*) AS n FROM (
                        SELECT coalesce(m2.user_id, 'g:' || m2.guest_id) AS who, min(m2.created_at) AS first_at
                          FROM messages m2 JOIN channels c2 ON c2.id = m2.channel_id
                         WHERE c2.type IN ('city', 'world', 'event', 'topic') AND m2.type IN ('text', 'image') AND m2.created_at < :de::timestamptz
                         GROUP BY 1) f
                     WHERE f.who IN (SELECT who FROM pub) GROUP BY 1") as $r) {
            if (isset($newWriters[$r['day']])) $newWriters[$r['day']] = (int) $r['n'];
        }
        $hours = array_fill(0, 24, 0);
        foreach ($q("SELECT EXTRACT(HOUR FROM created_at AT TIME ZONE tz)::int AS h, count(*) AS n FROM pub GROUP BY 1") as $r) $hours[(int) $r['h']] = (int) $r['n'];
        $busiest = $q("SELECT channel_id, ch_name, ch_type, count(*) AS n, count(DISTINCT who) AS writers FROM pub GROUP BY 1, 2, 3 ORDER BY n DESC LIMIT 10");

        return [
            'days' => $days,
            'tiles' => ['msgs' => (int) $t['msgs'], 'writers' => (int) $t['writers'], 'chats' => (int) $t['chats'],
                        'answered' => (int) $t['answered'], 'top3' => $top3],
            'perKind' => $perKind, 'writers' => $writers, 'newWriters' => $newWriters, 'hours' => $hours, 'busiest' => $busiest,
            'newPlayers' => self::newPlayers($from, $to, $noTeam),
            'private' => self::privateStats($from, $to, $days),
        ];
    }

    /** New accounts of the range: who wrote a public message on day one (24 h) and within 7 days. */
    private static function newPlayers(string $from, string $to, bool $noTeam): array
    {
        [$ds, $de] = self::bounds($from, $to);
        $team = $noTeam ? array_keys(self::team()) : [];
        $st = Database::pdo()->prepare("
            WITH nu AS (SELECT u.id, to_timestamp(u.created_at) AS at FROM users u
                         WHERE u.deleted_at IS NULL AND to_timestamp(u.created_at) >= ?::timestamptz AND to_timestamp(u.created_at) < ?::timestamptz
                           AND NOT u.is_fake AND NOT u.is_demo AND NOT u.is_review AND u.username IS DISTINCT FROM 'hilads'
                           AND NOT (u.id = ANY (string_to_array(?, ','))))
            SELECT count(*) AS n,
                   count(*) FILTER (WHERE fm <= at + interval '1 day') AS d1,
                   count(*) FILTER (WHERE at <= now() - interval '7 days') AS n7,
                   count(*) FILTER (WHERE at <= now() - interval '7 days' AND fm <= at + interval '7 days') AS d7
              FROM (SELECT nu.id, nu.at, (SELECT min(m.created_at) FROM messages m JOIN channels ch ON ch.id = m.channel_id
                                           WHERE m.user_id = nu.id AND m.type IN ('text', 'image') AND ch.type IN ('city', 'world', 'event', 'topic')) AS fm
                      FROM nu) x");
        $st->execute([$ds, $de, implode(',', $team)]);
        return array_map('intval', $st->fetch(PDO::FETCH_ASSOC));
    }

    /**
     * Private messages, counts only: per day split welcome (the automatic welcome from @jaclette) / team / players;
     * conversations whose first message is in the range, the share that got an answer (someone else wrote after the
     * first message), and the median wait for that first answer. Test, seed and review accounts out.
     */
    private static function privateStats(string $from, string $to, array $days): array
    {
        $pdo = Database::pdo();
        [$ds, $de] = self::bounds($from, $to);
        $team = implode(',', array_keys(self::team()));
        $tz = self::TZ;
        $real = "NOT EXISTS (SELECT 1 FROM users su WHERE su.id = cm.sender_id AND (coalesce(su.is_fake, false) OR coalesce(su.is_demo, false) OR coalesce(su.is_review, false)))";
        $st = $pdo->prepare("
            SELECT (cm.created_at AT TIME ZONE '{$tz}')::date::text AS day,
                   CASE WHEN cm.payload->>'kind' = 'welcome' THEN 'welcome' WHEN cm.sender_id = ANY (string_to_array(?, ',')) THEN 'team' ELSE 'players' END AS k,
                   count(*) AS n
              FROM conversation_messages cm
             WHERE cm.deleted_at IS NULL AND cm.created_at >= ?::timestamptz AND cm.created_at < ?::timestamptz AND {$real}
             GROUP BY 1, 2");
        $st->execute([$team, $ds, $de]);
        $labels = ['welcome' => 'Welcome message', 'team' => 'Sent by the team', 'players' => 'Between players'];
        $per = array_fill_keys(array_values($labels), array_fill_keys($days, 0));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($per[$labels[$r['k']]][$r['day']])) $per[$labels[$r['k']]][$r['day']] = (int) $r['n'];

        $st = $pdo->prepare("
            WITH firsts AS (
                SELECT DISTINCT ON (cm.conversation_id) cm.conversation_id, cm.sender_id, cm.created_at, (cm.payload->>'kind' = 'welcome') AS welcome
                  FROM conversation_messages cm WHERE cm.deleted_at IS NULL AND {$real}
                 ORDER BY cm.conversation_id, cm.created_at),
            started AS (SELECT * FROM firsts WHERE created_at >= ?::timestamptz AND created_at < ?::timestamptz),
            answered AS (SELECT s.conversation_id, s.welcome, (SELECT min(a.created_at) FROM conversation_messages a
                                          WHERE a.conversation_id = s.conversation_id AND a.sender_id <> s.sender_id AND a.deleted_at IS NULL) - s.created_at AS wait
                           FROM started s)
            SELECT welcome, count(*) AS n, count(wait) AS answered,
                   EXTRACT(EPOCH FROM percentile_cont(0.5) WITHIN GROUP (ORDER BY wait))::bigint AS median_s
              FROM answered GROUP BY welcome");
        $st->execute([$ds, $de]);
        $conv = ['welcome' => ['n' => 0, 'answered' => 0, 'median_s' => null], 'other' => ['n' => 0, 'answered' => 0, 'median_s' => null]];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $conv[DailyProofRepository::bool($r['welcome']) ? 'welcome' : 'other'] = ['n' => (int) $r['n'], 'answered' => (int) $r['answered'],
                                                                                        'median_s' => $r['median_s'] !== null ? (int) $r['median_s'] : null];
        }
        return ['perDay' => $per, 'conversations' => $conv];
    }

    /** [start, end) of Saigon days, timestamptz text. */
    public static function bounds(string $from, string $to): array
    {
        $de = (new DateTime($to . ' 00:00:00', new DateTimeZone(self::TZ)))->modify('+1 day')->format('Y-m-d H:i:s') . '+07:00';
        return [$from . ' 00:00:00+07:00', $de];
    }

    /** @return list<string> */
    public static function days(string $from, string $to): array
    {
        $out = [];
        for ($d = $from; $d <= $to; $d = gmdate('Y-m-d', strtotime("{$d} 12:00:00 UTC") + 86400)) $out[] = $d;
        return $out;
    }

    private static function likeEscape(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }
}
