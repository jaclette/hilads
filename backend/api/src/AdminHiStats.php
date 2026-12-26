<?php

declare(strict_types=1);

/**
 * Admin › Hi questions › Stats (owner, 2026-12-26): rates, charts and tables over a date range.
 *
 * Days are challenge days (UTC+7, from the 09:00 drop): the question's own date. Players are accounts (guests have no
 * id to follow from day to day). Without the team (default): AdminHiAnswers' real players. With the team: the team's
 * accounts are counted too (admins, contest testers, ANALYTICS_INTERNAL_USERNAMES, hidden from rankings, @jaclette);
 * store-review, demo, fake and test sign-ups, @hilads and banned accounts are always out.
 *
 * - active: accounts with a user_active_days row that day (a Saigon calendar day, not from 09:00: close enough).
 * - saw / started / board / shown: players with a hi_question_events row of that kind that day. Started also counts
 *   everyone who answered: the new question screen (26 Dec) answers in one tap and never opens the reply box.
 * - an answer: a text or photo reply to a city's question of the day (all formats); hi_answers (from 26 Dec) adds
 *   the quick answer. Reactions: Same here / No way! / I want that (hi_answer_reactions) and the ❤️ likes of the old
 *   format (message_reactions), from someone other than the author; replies counted apart.
 */
final class AdminHiStats
{
    public const NEW_FORMAT = '2026-12-26';
    private const DAY = 86400;

    private static function addDays(string $d, int $n): string
    {
        return gmdate('Y-m-d', strtotime("{$d} 12:00:00 UTC") + $n * self::DAY);
    }

    /** [always out ids => true, team ids => true]. */
    public static function people(): array
    {
        static $out = null;
        if ($out !== null) return $out;
        $pdo = Database::pdo();
        $out0 = [];
        $team = [];
        foreach ($pdo->query("SELECT id, (coalesce(is_review, false) OR coalesce(is_demo, false) OR coalesce(is_fake, false) OR lower(coalesce(username, '')) = 'hilads') AS gone
                              FROM users WHERE coalesce(is_review, false) OR coalesce(is_demo, false) OR coalesce(is_fake, false) OR coalesce(is_admin, false)
                                 OR coalesce(hidden_from_rankings, false) OR lower(coalesce(username, '')) IN ('hilads', 'jaclette')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['gone'] === true || $r['gone'] === 't' || $r['gone'] === 1) $out0[(string) $r['id']] = true; else $team[(string) $r['id']] = true;
        }
        $tries = [
            "SELECT user_id FROM contest_testers" => &$team,
            "SELECT user_id FROM user_signups WHERE utm->>'utm_content' = 'test_e2e'" => &$out0,
            "SELECT DISTINCT user_id FROM bans WHERE user_id IS NOT NULL AND (expires_at IS NULL OR expires_at > now())" => &$out0,
        ];
        foreach ($tries as $sql => &$into) {
            try { foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $id) $into[(string) $id] = true; } catch (\Throwable) { /* table absent */ }
        }
        unset($into);
        $names = AnalyticsService::internalUsernames();
        if ($names) {
            $st = $pdo->prepare("SELECT id FROM users WHERE lower(username) IN (" . implode(',', array_fill(0, count($names), '?')) . ")");
            $st->execute($names);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $team[(string) $id] = true;
        }
        foreach ($out0 as $id => $_) unset($team[$id]);
        return $out = [$out0, $team];
    }

    /** Everything the Stats pane shows, for $from..$to; $prev = the same numbers for the range just before. */
    public static function stats(string $from, string $to, bool $withTeam): array
    {
        [$gone, $team] = self::people();
        $ex = $withTeam ? $gone : $gone + $team;
        $len = (int) round((strtotime($to) - strtotime($from)) / self::DAY) + 1;
        $pFrom = self::addDays($from, -$len);
        $pTo = self::addDays($from, -1);
        $load = min($pFrom, self::addDays($from, -6));
        $today = DailyClock::currentDate();
        $pdo = Database::pdo();
        $ok = static fn ($id): bool => $id !== null && !isset($ex[(string) $id]);

        // Active players and next-day returns (one day past $to).
        $active = [];
        $st = $pdo->prepare("SELECT user_id, day::text AS d FROM user_active_days WHERE day BETWEEN ?::date AND ?::date");
        $st->execute([$load, self::addDays($to, 1)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($ok($r['user_id'])) $active[$r['d']][(string) $r['user_id']] = true;

        // Question events: [day][kind][user] (accounts only).
        $ev = [];
        try {
            $st = $pdo->prepare("SELECT DISTINCT day::text AS d, kind, user_id FROM hi_question_events WHERE day BETWEEN ?::date AND ?::date AND user_id IS NOT NULL");
            $st->execute([$load, $to]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($ok($r['user_id'])) $ev[$r['d']][$r['kind']][(string) $r['user_id']] = true;
        } catch (\Throwable) { /* before the migration */ }

        // The day's question: kind (comparable / tip / null = old), its template and quick answers.
        $qs = [];
        $st = $pdo->prepare("SELECT DISTINCT ON (payload->>'date') payload->>'date' AS d, payload->>'kind' AS kind, coalesce(payload->>'template', payload->>'text') AS tpl,
                                    payload->>'questionId' AS qid, payload->'choices' AS choices
                             FROM messages WHERE type = 'system' AND event = 'hi_question' AND channel_id LIKE 'city\\_%' AND payload->>'date' BETWEEN ? AND ?
                             ORDER BY payload->>'date', created_at");
        $st->execute([$load, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $labels = [];
            foreach (json_decode((string) $r['choices'], true) ?: [] as $c) $labels[(string) $c['key']] = (string) ($c['label']['en'] ?? $c['en'] ?? $c['key']);
            $qs[$r['d']] = ['kind' => $r['kind'] ?: 'old', 'tpl' => (string) $r['tpl'], 'qid' => $r['qid'], 'labels' => $labels];
        }

        // Answers (all formats), with the quick answer, the drop time, the city and the author's time zone.
        $st = $pdo->prepare("
            SELECT m.id, m.user_id, m.type, m.content, m.channel_id, q.payload->>'date' AS d,
                   EXTRACT(EPOCH FROM m.created_at)::bigint AS at, EXTRACT(EPOCH FROM q.created_at)::bigint AS drop_at,
                   u.username, u.timezone, a.choice_key, a.country AS a_country
            FROM messages m JOIN messages q ON q.id = m.reply_to_id JOIN users u ON u.id = m.user_id
            LEFT JOIN hi_answers a ON a.message_id = m.id
            WHERE m.type IN ('text', 'image') AND m.deleted_at IS NULL AND u.deleted_at IS NULL
              AND q.type = 'system' AND q.event = 'hi_question' AND q.channel_id LIKE 'city\\_%'
              AND q.payload->>'date' BETWEEN ? AND ?");
        try { $st->execute([$load, $to]); $rows = $st->fetchAll(PDO::FETCH_ASSOC); }
        catch (\Throwable) {   // no hi_answers yet
            $st = $pdo->prepare(str_replace(['a.choice_key, a.country AS a_country', 'LEFT JOIN hi_answers a ON a.message_id = m.id'], ['NULL AS choice_key, NULL AS a_country', ''], $st->queryString));
            $st->execute([$load, $to]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        $answers = [];
        foreach ($rows as $r) if ($ok($r['user_id'])) $answers[(string) $r['id']] = $r;
        $ids = array_keys($answers);

        // Reactions on those answers, and replies, from someone other than the author (and not an excluded account).
        $reacts = [];   // [answer id] => [kind => n]
        $reactors = []; // [day][user] => true
        $given = [];    // [user] => n (in the range)
        if ($ids) {
            $arr = '{' . implode(',', array_map(static fn ($id) => '"' . str_replace('"', '', (string) $id) . '"', $ids)) . '}';
            $q = [
                "SELECT message_id, user_id, kind FROM hi_answer_reactions WHERE message_id = ANY (CAST(? AS text[]))",
                "SELECT message_id, user_id, 'like' AS kind FROM message_reactions WHERE emoji = '❤️' AND message_id = ANY (CAST(? AS text[]))",
                "SELECT CASE WHEN world_thread = ANY (CAST(? AS text[])) THEN world_thread ELSE reply_to_id END AS message_id, user_id, 'reply' AS kind FROM messages
                  WHERE deleted_at IS NULL AND (reply_to_id = ANY (CAST(? AS text[])) OR world_thread = ANY (CAST(? AS text[])))
                    AND NOT (id = ANY (CAST(? AS text[]))) AND type IN ('text', 'image')",
            ];
            foreach ($q as $i => $sql) {
                try {
                    $s = $pdo->prepare($sql);
                    $s->execute($i === 2 ? [$arr, $arr, $arr, $arr] : [$arr]);
                    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $a = $answers[(string) $r['message_id']] ?? null;
                        if ($a === null || (string) $r['user_id'] === (string) $a['user_id'] || (string) $r['message_id'] === '' || !$ok($r['user_id'])) continue;
                        $reacts[(string) $r['message_id']][$r['kind']] = ($reacts[(string) $r['message_id']][$r['kind']] ?? 0) + 1;
                        if ($r['kind'] !== 'reply') {
                            $reactors[$a['d']][(string) $r['user_id']] = true;
                            if ($a['d'] >= $from && $a['d'] <= $to) $given[(string) $r['user_id']] = ($given[(string) $r['user_id']] ?? 0) + 1;
                        }
                    }
                } catch (\Throwable) { /* table absent */ }
            }
        }

        // First answer ever per author (first-time answerers, new vs returning).
        $first = [];
        $authors = array_values(array_unique(array_map(static fn ($a) => (string) $a['user_id'], $answers)));
        if ($authors) {
            $arr = '{' . implode(',', array_map(static fn ($id) => '"' . str_replace('"', '', $id) . '"', $authors)) . '}';
            $s = $pdo->prepare("SELECT m.user_id, min(q.payload->>'date') AS d FROM messages m JOIN messages q ON q.id = m.reply_to_id
                                WHERE m.user_id = ANY (CAST(? AS text[])) AND m.type IN ('text', 'image') AND m.deleted_at IS NULL
                                  AND q.type = 'system' AND q.event = 'hi_question' AND q.channel_id LIKE 'city\\_%' GROUP BY 1");
            $s->execute([$arr]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $first[(string) $r['user_id']] = (string) $r['d'];
        }

        // Per day.
        $byDay = [];
        foreach ($answers as $id => $a) $byDay[$a['d']][$id] = $a;
        $dayRow = function (string $d) use ($active, $ev, $byDay, $reacts, $reactors, $first, $qs, $today): array {
            $ans = $byDay[$d] ?? [];
            $authors = [];
            foreach ($ans as $a) $authors[(string) $a['user_id']] = true;
            $saw = $ev[$d]['seen'] ?? [];
            $started = ($ev[$d]['started'] ?? []) + $authors;
            $how = ['quick' => 0, 'text' => 0, 'both' => 0];
            $kinds = ['same' => 0, 'noway' => 0, 'want' => 0, 'like' => 0, 'reply' => 0];
            $reacted = 0; $none = 0; $firstTime = 0;
            foreach ($ans as $id => $a) {
                $words = $a['choice_key'] !== null ? str_contains((string) $a['content'], ' · ') : true;
                $how[$a['choice_key'] === null ? 'text' : ($words ? 'both' : 'quick')]++;
                $k = $reacts[$id] ?? [];
                foreach ($k as $kk => $n) $kinds[$kk] += $n;
                if (($k['same'] ?? 0) + ($k['noway'] ?? 0) + ($k['want'] ?? 0) + ($k['like'] ?? 0) > 0) $reacted++; else $none++;
            }
            foreach ($authors as $u => $_) if (($first[$u] ?? null) === $d) $firstTime++;
            $next = self::addDays($d, 1);
            $over = $d < $today;
            $back = static function (array $who) use ($active, $next): int { $n = 0; foreach ($who as $u => $_) if (isset($active[$next][$u])) $n++; return $n; };
            $sawNo = array_diff_key($saw, $authors);
            return [
                'day' => $d, 'kind' => $qs[$d]['kind'] ?? null,
                'active' => count($active[$d] ?? []), 'activeSaw' => count(array_intersect_key($saw, $active[$d] ?? [])),
                'saw' => count($saw), 'started' => count($started), 'startedBox' => count($ev[$d]['started'] ?? []),
                'answered' => count($authors), 'answers' => count($ans),
                'reactors' => count($reactors[$d] ?? []), 'shown' => count($ev[$d]['react_shown'] ?? []), 'board' => count($ev[$d]['board_opened'] ?? []),
                'answersReacted' => $reacted, 'unreacted' => $none, 'how' => $how, 'kinds' => $kinds,
                'firstTime' => $firstTime, 'returning' => count($authors) - $firstTime,
                'backAns' => $over ? $back($authors) : null, 'backAnsN' => $over ? count($authors) : null,
                'backNo' => $over ? $back($sawNo) : null, 'backNoN' => $over ? count($sawNo) : null,
                'events' => isset($ev[$d]['seen']),
            ];
        };
        $days = [];
        for ($d = $load; $d <= $to; $d = self::addDays($d, 1)) $days[$d] = $dayRow($d);

        $sum = static function (array $rows): array {
            $t = ['active' => 0, 'activeSaw' => 0, 'saw' => 0, 'answered' => 0, 'answers' => 0, 'answersReacted' => 0, 'reactors' => 0, 'shown' => 0,
                  'board' => 0, 'firstTime' => 0, 'backAns' => 0, 'backAnsN' => 0, 'backNo' => 0, 'backNoN' => 0, 'eventDays' => 0, 'shownDays' => 0, 'days' => count($rows)];
            foreach ($rows as $r) {
                foreach (['answers', 'answersReacted', 'firstTime', 'backAns', 'backAnsN', 'backNo', 'backNoN'] as $k) $t[$k] += (int) $r[$k];
                if (!$r['events']) continue;   // rates on days with events only (from 23 Dec)
                $t['eventDays']++;
                foreach (['active', 'activeSaw', 'saw', 'answered', 'board'] as $k) $t[$k] += $r[$k];
                if ($r['shown'] > 0) { $t['shownDays']++; $t['shown'] += $r['shown']; $t['reactors'] += min($r['reactors'], $r['shown']); }
            }
            return $t;
        };
        $range = array_filter($days, static fn ($r) => $r['day'] >= $from);
        $prev = array_filter($days, static fn ($r) => $r['day'] >= $pFrom && $r['day'] <= $pTo);

        // The 7-day answer rate (answered / saw over the 7 days up to each day, days with events).
        $rate7 = [];
        foreach ($range as $d => $r) {
            $a = 0; $s = 0;
            for ($i = 0; $i < 7; $i++) { $x = $days[self::addDays($d, -$i)] ?? null; if ($x && $x['events']) { $a += $x['answered']; $s += $x['saw']; } }
            $rate7[$d] = $s > 0 ? $a / $s : null;
        }

        // Time from the drop, the player's local hour, cities and countries, per question, per type, top answerers.
        $afterDrop = ['Under 1 h' => 0, '1–3 h' => 0, '3–6 h' => 0, '6–12 h' => 0, '12–24 h' => 0];
        $localHour = array_fill(0, 24, 0);
        $noTz = 0;
        $byCity = []; $byCountry = [];
        $perQ = []; $top = [];
        $cityNames = [];
        foreach ($range as $d => $_) foreach ($byDay[$d] ?? [] as $id => $a) {
            $h = max(0, (int) $a['at'] - (int) $a['drop_at']) / 3600;
            $afterDrop[$h < 1 ? 'Under 1 h' : ($h < 3 ? '1–3 h' : ($h < 6 ? '3–6 h' : ($h < 12 ? '6–12 h' : '12–24 h')))]++;
            try {
                if (!$a['timezone']) throw new \RuntimeException();
                $localHour[(int) (new DateTimeImmutable('@' . (int) $a['at']))->setTimezone(new DateTimeZone((string) $a['timezone']))->format('G')]++;
            } catch (\Throwable) { $noTz++; }
            $cid = (string) $a['channel_id'];
            if (!array_key_exists($cid, $cityNames)) {
                $c = CityRepository::findById((int) substr($cid, 5));
                $cityNames[$cid] = $c ? [CityNames::short($c['name'] ?? null) ?? ($c['name'] ?? $cid), $c['country'] ?? null] : [$cid, null];
            }
            [$cn, $cc] = $cityNames[$cid];
            $cc = $cc ?? $a['a_country'];
            $byCity[$cn . ($cc ? ' · ' . strtoupper((string) $cc) : '')] = ($byCity[$cn . ($cc ? ' · ' . strtoupper((string) $cc) : '')] ?? 0) + 1;
            if ($cc) $byCountry[strtoupper((string) $cc)] = ($byCountry[strtoupper((string) $cc)] ?? 0) + 1;
            $u = (string) $a['user_id'];
            $rc = $reacts[$id] ?? [];
            $top[$u] ??= ['username' => $a['username'], 'answers' => 0, 'received' => 0, 'replies' => 0];
            $top[$u]['answers']++;
            $top[$u]['received'] += ($rc['same'] ?? 0) + ($rc['noway'] ?? 0) + ($rc['want'] ?? 0) + ($rc['like'] ?? 0);
            $top[$u]['replies'] += $rc['reply'] ?? 0;
        }
        arsort($byCity); arsort($byCountry);
        $totalAns = array_sum($byCity);
        $top3 = array_sum(array_slice($byCity, 0, 3));

        foreach ($range as $d => $r) {
            $q = $qs[$d] ?? null;
            if ($q === null) continue;
            $key = $q['qid'] ? 'q' . $q['qid'] : 't' . md5($q['tpl']);
            $p = &$perQ[$key];
            $p ??= ['text' => $q['tpl'], 'kind' => $q['kind'], 'days' => 0, 'saw' => 0, 'answered' => 0, 'answers' => 0, 'reactions' => 0, 'board' => 0, 'choices' => [], 'eventDays' => 0, 'labels' => $q['labels']];
            $p['days']++;
            $p['answers'] += $r['answers'];
            $p['reactions'] += $r['kinds']['same'] + $r['kinds']['noway'] + $r['kinds']['want'] + $r['kinds']['like'];
            $p['board'] += $r['board'];
            if ($r['events']) { $p['eventDays']++; $p['saw'] += $r['saw']; $p['answered'] += $r['answered']; }
            foreach ($byDay[$d] ?? [] as $a) if ($a['choice_key'] !== null) $p['choices'][$a['choice_key']] = ($p['choices'][$a['choice_key']] ?? 0) + 1;
            unset($p);
        }
        foreach ($perQ as &$p) {
            arsort($p['choices']);
            $k = array_key_first($p['choices']);
            $p['topChoice'] = $k === null ? null : [($p['labels'][$k] ?? $k), $p['choices'][$k], array_sum($p['choices'])];
        }
        unset($p);

        // Per type: the per-day rates, averaged (days with events for the rates that need "saw").
        $perType = [];
        foreach ($range as $r) {
            $k = $r['kind'] ?? 'none';
            if ($k === 'none') continue;
            $t = &$perType[$k];
            $t ??= ['days' => 0, 'rate' => [], 'rpa' => [], 'board' => [], 'answers' => 0];
            $t['days']++;
            $t['answers'] += $r['answers'];
            if ($r['events'] && $r['saw'] > 0) { $t['rate'][] = $r['answered'] / $r['saw']; $t['board'][] = $r['board'] / $r['saw']; }
            if ($r['answers'] > 0) $t['rpa'][] = ($r['kinds']['same'] + $r['kinds']['noway'] + $r['kinds']['want'] + $r['kinds']['like']) / $r['answers'];
            unset($t);
        }

        // Top 20 answerers, with reactions given and whether they post Daily photos (in the range).
        uasort($top, static fn ($a, $b) => [$b['answers'], $b['received']] <=> [$a['answers'], $a['received']]);
        $top = array_slice($top, 0, 20, true);
        $photos = [];
        if ($top) {
            $arr = '{' . implode(',', array_map(static fn ($id) => '"' . str_replace('"', '', (string) $id) . '"', array_keys($top))) . '}';
            $s = $pdo->prepare("SELECT p.user_id, count(*) FROM daily_proofs p JOIN daily_challenges dc ON dc.id = p.challenge_id
                                WHERE p.user_id = ANY (CAST(? AS text[])) AND dc.challenge_date BETWEEN ?::date AND ?::date
                                  AND NOT coalesce(p.is_seed, false) AND NOT coalesce(p.is_demo, false) AND NOT coalesce(p.is_suggestion, false) AND p.moderation_status <> 'removed'
                                GROUP BY 1");
            $s->execute([$arr, $from, $to]);
            foreach ($s->fetchAll(PDO::FETCH_NUM) as [$u, $n]) $photos[(string) $u] = (int) $n;
        }
        foreach ($top as $u => &$t) { $t['given'] = $given[$u] ?? 0; $t['photos'] = $photos[$u] ?? 0; }
        unset($t);

        // Saw on 3 days or more in the range, never answered in it.
        $sawDays = []; $answeredIn = [];
        foreach ($range as $d => $_) {
            foreach ($ev[$d]['seen'] ?? [] as $u => $__) $sawDays[$u][] = $d;
            foreach ($byDay[$d] ?? [] as $a) $answeredIn[(string) $a['user_id']] = true;
        }
        $silent = [];
        foreach ($sawDays as $u => $ds) if (count($ds) >= 3 && !isset($answeredIn[$u])) $silent[$u] = ['days' => count($ds), 'last' => max($ds)];
        if ($silent) {
            $arr = '{' . implode(',', array_map(static fn ($id) => '"' . str_replace('"', '', (string) $id) . '"', array_keys($silent))) . '}';
            $s = $pdo->prepare("SELECT id, username, last_seen_country, created_at FROM users WHERE id = ANY (CAST(? AS text[]))");
            $s->execute([$arr]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $silent[(string) $r['id']] += ['username' => $r['username'], 'country' => $r['last_seen_country']];
            uasort($silent, static fn ($a, $b) => [$b['days'], $b['last']] <=> [$a['days'], $a['last']]);
        }

        return [
            'days' => array_keys($range), 'rows' => $range, 'rate7' => $rate7,
            'now' => $sum($range), 'prev' => $sum($prev), 'prevFrom' => $pFrom, 'prevTo' => $pTo,
            'afterDrop' => $afterDrop, 'localHour' => $localHour, 'noTz' => $noTz,
            'byCity' => array_slice($byCity, 0, 10, true), 'byCountry' => array_slice($byCountry, 0, 10, true),
            'totalAnswers' => $totalAns, 'top3' => $top3, 'top3Names' => array_keys(array_slice($byCity, 0, 3, true)),
            'perQ' => $perQ, 'perType' => $perType, 'top' => $top, 'silent' => $silent,
        ];
    }
}
