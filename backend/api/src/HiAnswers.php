<?php

declare(strict_types=1);

/**
 * The Hi question, new format (owner, 2026-12-24, docs/mockups/hi-question-world.html).
 *
 * An answer stays what it was: a reply to the city's question of the day, shared in World (HiShare). hi_answers adds
 * one row per player per day (the quick answer chosen, the city and country), so a player answers once and can change
 * it until the day closes (the same chat message is edited). Reactions "Same here" / "No way!" / "I want that" are one
 * per player per answer (hi_answer_reactions), apart from the heart.
 *
 * Every list, count, board and push reads real answers only: never a deleted message, a banned player, a test sign-up
 * or an internal account (admin, review, demo, fake, hidden, testers, @hilads, @jaclette). Nothing is ever seeded.
 */
final class HiAnswers
{
    public const KINDS = ['same', 'noway', 'want'];
    /** Reaction pushes a day per answer author, then the rest fold into one bell row without a push. */
    public const PUSHES_A_DAY = 3;
    /** "Same question in N countries today" shows from this many countries. */
    public const TEASER_FROM = 3;
    /** The board (and the comparison sentence's countries) from this many countries. */
    public const BOARD_FROM = 2;

    /** The real-answer filter on hi_answers a (+ messages m, users u joined by validJoin()). */
    public static function validSql(): string
    {
        return "m.deleted_at IS NULL
            AND (a.user_id IS NULL OR (u.deleted_at IS NULL
                 AND NOT (coalesce(u.is_review, false) OR coalesce(u.is_demo, false) OR coalesce(u.is_fake, false)
                          OR coalesce(u.is_admin, false) OR coalesce(u.hidden_from_rankings, false))
                 AND lower(coalesce(u.username, '')) NOT IN ('hilads', 'jaclette')
                 AND NOT EXISTS (SELECT 1 FROM contest_testers t WHERE t.user_id = u.id)
                 AND NOT EXISTS (SELECT 1 FROM user_signups e WHERE e.user_id = u.id AND e.utm->>'utm_content' = 'test_e2e')))
            AND NOT EXISTS (SELECT 1 FROM bans b WHERE (b.expires_at IS NULL OR b.expires_at > now())
                            AND ((a.user_id IS NOT NULL AND b.user_id = a.user_id) OR (a.guest_id IS NOT NULL AND b.guest_id = a.guest_id)))";
    }

    private static function validJoin(): string
    {
        return "JOIN messages m ON m.id = a.message_id LEFT JOIN users u ON u.id = a.user_id";
    }

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        $r = Cache::remember('schema_hi_answers_v1', 300, static function (): array {
            try {
                $n = Database::pdo()->query("SELECT count(*) FROM information_schema.tables WHERE table_name IN ('hi_answers', 'hi_answer_reactions')")->fetchColumn();
                return ['ok' => (int) $n === 2];
            } catch (\Throwable) {
                return ['ok' => false];
            }
        });
        return $ok = (bool) ($r['ok'] ?? false);
    }

    /** Today's question message (a city channel's, new format or not): {id, channel_id, city_id, payload} or null. */
    public static function questionMessage(string $messageId): ?array
    {
        $st = Database::pdo()->prepare("SELECT id, channel_id, payload FROM messages WHERE id = ? AND type = 'system' AND event = 'hi_question' AND deleted_at IS NULL");
        $st->execute([$messageId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || !preg_match('/^city_(\d+)$/', (string) $r['channel_id'], $mm)) return null;
        $p = is_array($r['payload']) ? $r['payload'] : (json_decode((string) $r['payload'], true) ?: []);
        if (($p['date'] ?? null) !== DailyClock::currentDate()) return null;
        return ['id' => (string) $r['id'], 'channel_id' => (string) $r['channel_id'], 'city_id' => (int) $mm[1], 'payload' => $p];
    }

    /** The question message of a city today (posting it first if needed), or null. */
    public static function questionOfCity(int $cityId): ?array
    {
        $st = Database::pdo()->prepare("SELECT id FROM messages WHERE channel_id = ? AND type = 'system' AND event = 'hi_question'
                                        AND payload->>'date' = ? AND deleted_at IS NULL LIMIT 1");
        $st->execute(["city_{$cityId}", DailyClock::currentDate()]);
        $id = $st->fetchColumn();
        return $id ? self::questionMessage((string) $id) : null;
    }

    /** My answer today (any city): the hi_answers row + its content, or null. */
    public static function mine(?string $userId, ?string $guestId): ?array
    {
        if ($userId === null && $guestId === null) return null;
        [$who, $param] = $userId !== null ? ['a.user_id = ?', $userId] : ['a.user_id IS NULL AND a.guest_id = ?', $guestId];
        $st = Database::pdo()->prepare("SELECT a.*, m.content FROM hi_answers a JOIN messages m ON m.id = a.message_id
                                        WHERE a.day = ?::date AND {$who} AND m.deleted_at IS NULL LIMIT 1");
        $st->execute([DailyClock::currentDate(), $param]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** A quick answer of a question payload, or null. */
    public static function choice(array $payload, ?string $key): ?array
    {
        if ($key === null) return null;
        foreach ((array) ($payload['choices'] ?? []) as $c) {
            if (($c['key'] ?? null) === $key) return $c;
        }
        return null;
    }

    /** The chat text of an answer, in the poster's language: the quick answer, then the words. */
    public static function content(?array $choice, string $words, string $locale): string
    {
        $label = $choice !== null ? (string) ($choice['label'][$locale] ?? $choice['label']['en'] ?? '') : '';
        if ($label === '') return $words;
        return $words === '' ? $label : $label . ' · ' . $words;
    }

    /**
     * Records a just-posted answer (the new screen, or an older app's free text). Answers who had nothing to react to
     * are remembered (was_alone) for the "the world answered" push. Older apps may post twice: the first one counts.
     */
    public static function record(array $question, string $messageId, ?string $userId, ?string $guestId, ?string $choiceKey): void
    {
        $city = CityRepository::findById($question['city_id']);
        $alone = self::othersCount($userId, $guestId) === 0;
        Database::pdo()->prepare("INSERT INTO hi_answers (day, question_id, question_msg_id, message_id, user_id, guest_id, city_id, country, choice_key, was_alone)
                                  VALUES (?::date, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING")
            ->execute([DailyClock::currentDate(), isset($question['payload']['questionId']) ? (int) $question['payload']['questionId'] : null,
                       $question['id'], $messageId, $userId, $userId === null ? $guestId : null, $question['city_id'],
                       $city['country'] ?? null, $choiceKey, $alone ? 'true' : 'false']);
    }

    /** A changed answer: the quick answer (the chat message is edited by the caller). */
    public static function change(int $answerId, ?string $choiceKey): void
    {
        Database::pdo()->prepare("UPDATE hi_answers SET choice_key = ?, updated_at = now() WHERE id = ?")->execute([$choiceKey, $answerId]);
    }

    /** Real answers today by others than me. */
    private static function othersCount(?string $userId, ?string $guestId): int
    {
        [$notMe, $params] = self::notMe($userId, $guestId);
        $st = Database::pdo()->prepare("SELECT count(*) FROM hi_answers a " . self::validJoin() . " WHERE a.day = ?::date AND {$notMe} AND " . self::validSql());
        $st->execute(array_merge([DailyClock::currentDate()], $params));
        return (int) $st->fetchColumn();
    }

    private static function notMe(?string $userId, ?string $guestId): array
    {
        if ($userId !== null) return ['(a.user_id IS NULL OR a.user_id <> ?)', [$userId]];
        if ($guestId !== null) return ['(a.user_id IS NOT NULL OR a.guest_id IS DISTINCT FROM ?)', [$guestId]];
        return ['true', []];
    }

    /** Countries with a real answer today ("Same question in N countries today"). */
    public static function countriesToday(): int
    {
        $st = Database::pdo()->prepare("SELECT count(DISTINCT a.country) FROM hi_answers a " . self::validJoin() . " WHERE a.day = ?::date AND a.country IS NOT NULL AND " . self::validSql());
        $st->execute([DailyClock::currentDate()]);
        return (int) $st->fetchColumn();
    }

    /**
     * Everything the question screen needs after (or before) answering, for one player and city:
     * question, mine, countries, react (others' answers, the one with the fewest reactions first, oldest first),
     * board (comparable, from 2 countries) and sentence.
     */
    public static function screen(int $cityId, ?string $userId, ?string $guestId): ?array
    {
        $q = self::questionOfCity($cityId);
        if ($q === null) return null;
        $p = $q['payload'];
        $kind = $p['kind'] ?? null;
        if ($kind === null) return null;   // posted with the switch off: the old flow
        $mine = self::mine($userId, $guestId);
        $qi18n = $p['questionI18n'] ?? null;
        if (empty($qi18n)) {
            $city = CityRepository::findById($cityId);
            $qi18n = HiQuestionsI18n::all((string) ($p['template'] ?? ''), $city ? (CityNames::short($city['name'] ?? null) ?? ($city['name'] ?? null)) : null);
        }
        $out = [
            'question' => [
                'messageId' => $q['id'], 'kind' => $kind, 'text' => $p['text'] ?? '', 'questionI18n' => $qi18n ?: (object) [],
                'choices' => $p['choices'] ?? [], 'date' => $p['date'] ?? null,
            ],
            'mine' => $mine ? ['messageId' => (string) $mine['message_id'], 'choice' => $mine['choice_key'], 'content' => (string) $mine['content'],
                               'country' => $mine['country'], 'cityId' => (int) $mine['city_id']] : null,
            'countries' => self::countriesToday(),
            'teaserFrom' => self::TEASER_FROM,
        ];
        if ($mine === null) return $out;
        $myCountry = $mine['country'];
        $blocks = BlockRepository::getBidirectional($userId, $guestId);
        $out['react'] = self::reactList($userId, $guestId, $myCountry, $blocks);
        if ($kind === 'comparable') {
            $board = self::board((array) ($p['choices'] ?? []), $myCountry);
            $out['board'] = count($board) >= self::BOARD_FROM ? $board : null;
            $out['sentence'] = $out['board'] ? self::sentence($board, $mine['choice_key'], $myCountry) : null;
        }
        return $out;
    }

    /** Others' real answers for the react step: other countries first; only my country's when no other country answered. */
    private static function reactList(?string $userId, ?string $guestId, ?string $myCountry, array $blocks): array
    {
        [$notMe, $params] = self::notMe($userId, $guestId);
        $notBlocked = '';
        if ($blocks['user_ids'] !== []) {
            $notBlocked .= ' AND (a.user_id IS NULL OR a.user_id NOT IN (' . implode(',', array_fill(0, count($blocks['user_ids']), '?')) . '))';
            $params = array_merge($params, $blocks['user_ids']);
        }
        if ($blocks['guest_ids'] !== []) {
            $notBlocked .= ' AND (a.guest_id IS NULL OR a.guest_id NOT IN (' . implode(',', array_fill(0, count($blocks['guest_ids']), '?')) . '))';
            $params = array_merge($params, $blocks['guest_ids']);
        }
        $viewer = $userId ?? '';
        $st = Database::pdo()->prepare("
            SELECT a.message_id, a.choice_key, a.country, a.city_id, a.user_id, m.nickname, m.content, a.created_at,
                   u.profile_thumb_photo_url, u.profile_photo_url, u.username,
                   (SELECT count(*) FROM hi_answer_reactions r WHERE r.message_id = a.message_id) AS n,
                   (SELECT count(*) FILTER (WHERE r.kind = 'same') FROM hi_answer_reactions r WHERE r.message_id = a.message_id) AS same,
                   (SELECT count(*) FILTER (WHERE r.kind = 'noway') FROM hi_answer_reactions r WHERE r.message_id = a.message_id) AS noway,
                   (SELECT count(*) FILTER (WHERE r.kind = 'want') FROM hi_answer_reactions r WHERE r.message_id = a.message_id) AS want,
                   (SELECT r.kind FROM hi_answer_reactions r WHERE r.message_id = a.message_id AND r.user_id = ?) AS mine
              FROM hi_answers a " . self::validJoin() . "
             WHERE a.day = ?::date AND {$notMe}{$notBlocked} AND " . self::validSql() . "
             ORDER BY n ASC, a.created_at ASC
             LIMIT 200
        ");
        $st->execute(array_merge([$viewer, DailyClock::currentDate()], $params));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $other = array_values(array_filter($rows, static fn($r) => $myCountry === null || $r['country'] !== $myCountry));
        $own = $other === [];
        $list = $own ? $rows : $other;
        return [
            'ownCountryOnly' => $own && $list !== [],
            'first'          => $rows === [],
            'answers'        => array_map(static function (array $r): array {
                $city = CityRepository::findById((int) $r['city_id']);
                return [
                    'messageId' => (string) $r['message_id'], 'choice' => $r['choice_key'], 'content' => (string) $r['content'],
                    'nickname' => (string) $r['nickname'], 'username' => $r['username'], 'userId' => $r['user_id'],
                    'avatar' => $r['profile_thumb_photo_url'] ?: ($r['profile_photo_url'] ?: null),
                    'country' => $r['country'], 'city' => $city ? (CityNames::short($city['name'] ?? null) ?? ($city['name'] ?? null)) : null,
                    'cityId' => (int) $r['city_id'],
                    'reactions' => ['same' => (int) $r['same'], 'noway' => (int) $r['noway'], 'want' => (int) $r['want']],
                    'myReaction' => $r['mine'],
                ];
            }, array_slice($list, 0, 40)),
        ];
    }

    /**
     * The world board: one line per country with a quick answer today, its most common answer (a tie goes to the
     * earlier one), the count of that answer and the country's answers; sorted in quick-answer order, answers outside
     * the sort (sort:false) last.
     */
    public static function board(array $choices, ?string $myCountry): array
    {
        $order = [];
        foreach ($choices as $i => $c) $order[(string) $c['key']] = [$i, ($c['sort'] ?? true) !== false];
        $st = Database::pdo()->prepare("SELECT a.country, a.choice_key, count(*) AS n FROM hi_answers a " . self::validJoin() . "
                                        WHERE a.day = ?::date AND a.country IS NOT NULL AND a.choice_key IS NOT NULL AND " . self::validSql() . "
                                        GROUP BY a.country, a.choice_key");
        $st->execute([DailyClock::currentDate()]);
        $by = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($order[$r['choice_key']])) continue;
            $by[$r['country']][$r['choice_key']] = (int) $r['n'];
        }
        $lines = [];
        foreach ($by as $country => $counts) {
            $best = null;
            foreach ($counts as $k => $n) {
                if ($best === null || $n > $counts[$best] || ($n === $counts[$best] && $order[$k][0] < $order[$best][0])) $best = $k;
            }
            $lines[] = ['country' => (string) $country, 'choice' => $best, 'n' => $counts[$best], 'total' => array_sum($counts),
                        'sorted' => $order[$best][1], 'index' => $order[$best][0], 'mine' => $country === $myCountry];
        }
        usort($lines, static fn($a, $b) => [$a['sorted'] ? 0 : 1, $a['index'], -$a['total'], $a['country']] <=> [$b['sorted'] ? 0 : 1, $b['index'], -$b['total'], $b['country']]);
        return $lines;
    }

    /**
     * The comparison sentence's facts: the earliest and the latest other country on the board (sorted answers only)
     * and my answer; null with fewer than 2 other countries. The app writes "Most answers from A say X" (or "One answer
     * from A says X" when A has one), the same for B, then "You said Z".
     */
    public static function sentence(array $board, ?string $myChoice, ?string $myCountry): ?array
    {
        $others = array_values(array_filter($board, static fn($l) => $l['sorted'] && $l['country'] !== $myCountry));
        if (count($others) < 2) return null;
        $low = $others[0];
        $high = $others[count($others) - 1];
        $pick = static fn(array $l): array => ['country' => $l['country'], 'choice' => $l['choice'], 'one' => $l['total'] === 1];
        return ['low' => $pick($low), 'high' => $pick($high), 'mine' => $myChoice];
    }

    /** Read the answers: one country's real answers today (or every country with null), for the board's list. */
    public static function list(?string $country, ?string $userId, ?string $guestId, int $limit = 100): array
    {
        $blocks = BlockRepository::getBidirectional($userId, $guestId);
        $params = [DailyClock::currentDate()];
        $where = '';
        if ($country !== null) { $where .= ' AND a.country = ?'; $params[] = $country; }
        foreach (['user_ids' => 'user_id', 'guest_ids' => 'guest_id'] as $k => $col) {
            if ($blocks[$k] === []) continue;
            $where .= " AND (a.{$col} IS NULL OR a.{$col} NOT IN (" . implode(',', array_fill(0, count($blocks[$k]), '?')) . '))';
            $params = array_merge($params, $blocks[$k]);
        }
        $st = Database::pdo()->prepare("SELECT a.message_id, a.choice_key, a.country, a.city_id, a.user_id, m.nickname, m.content, u.username,
                                               u.profile_thumb_photo_url, u.profile_photo_url
                                          FROM hi_answers a " . self::validJoin() . "
                                         WHERE a.day = ?::date{$where} AND " . self::validSql() . " ORDER BY a.created_at DESC LIMIT " . max(1, min(200, $limit)));
        $st->execute($params);
        return array_map(static function (array $r): array {
            $city = CityRepository::findById((int) $r['city_id']);
            return ['messageId' => (string) $r['message_id'], 'choice' => $r['choice_key'], 'content' => (string) $r['content'],
                    'nickname' => (string) $r['nickname'], 'username' => $r['username'], 'userId' => $r['user_id'],
                    'avatar' => $r['profile_thumb_photo_url'] ?: ($r['profile_photo_url'] ?: null), 'country' => $r['country'],
                    'city' => $city ? (CityNames::short($city['name'] ?? null) ?? ($city['name'] ?? null)) : null, 'cityId' => (int) $r['city_id']];
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * My reaction to an answer (null = take it back). One per player per answer; never on my own answer.
     * Returns the answer's counts and my reaction; a first reaction (not a change) tells the author.
     */
    public static function react(string $messageId, string $userId, ?string $kind, string $actorName): array
    {
        if ($kind !== null && !in_array($kind, self::KINDS, true)) throw new InvalidArgumentException('kind');
        $st = Database::pdo()->prepare("SELECT a.*, m.channel_id FROM hi_answers a JOIN messages m ON m.id = a.message_id WHERE a.message_id = ? AND m.deleted_at IS NULL");
        $st->execute([$messageId]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) throw new RuntimeException('not_found');
        if ($a['user_id'] === $userId) throw new RuntimeException('own');
        if (BlockRepository::isBlockedBetween($userId, null, $a['user_id'], $a['user_id'] ? null : $a['guest_id'])) throw new RuntimeException('not_found');
        $pdo = Database::pdo();
        $was = $pdo->prepare("SELECT kind FROM hi_answer_reactions WHERE message_id = ? AND user_id = ?");
        $was->execute([$messageId, $userId]);
        $before = $was->fetchColumn() ?: null;
        if ($kind === null) {
            $pdo->prepare("DELETE FROM hi_answer_reactions WHERE message_id = ? AND user_id = ?")->execute([$messageId, $userId]);
        } else {
            $pdo->prepare("INSERT INTO hi_answer_reactions (message_id, user_id, kind) VALUES (?, ?, ?)
                           ON CONFLICT (message_id, user_id) DO UPDATE SET kind = EXCLUDED.kind, updated_at = now()")->execute([$messageId, $userId, $kind]);
        }
        if ($kind !== null && $before === null && !empty($a['user_id'])) {
            self::notifyReaction((string) $a['user_id'], $messageId, (string) $a['channel_id'], $userId, $actorName, $kind);
        }
        return ['reactions' => self::counts([$messageId])[$messageId] ?? ['same' => 0, 'noway' => 0, 'want' => 0], 'myReaction' => $kind];
    }

    /** Reaction counts per answer message: [id => {same, noway, want}]. */
    public static function counts(array $messageIds): array
    {
        if ($messageIds === [] || !self::ready()) return [];
        $in = implode(',', array_fill(0, count($messageIds), '?'));
        $st = Database::pdo()->prepare("SELECT message_id, kind, count(*) FROM hi_answer_reactions WHERE message_id IN ({$in}) GROUP BY message_id, kind");
        $st->execute(array_values($messageIds));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $k, $n]) {
            $out[$id] ??= ['same' => 0, 'noway' => 0, 'want' => 0];
            $out[$id][$k] = (int) $n;
        }
        return $out;
    }

    /** For HiShare::decorate: [message id => {choice, reactions, mine}] of answers among these ids. */
    public static function decorations(array $messageIds, ?string $viewerUserId): array
    {
        if ($messageIds === [] || !self::ready()) return [];
        $in = implode(',', array_fill(0, count($messageIds), '?'));
        $st = Database::pdo()->prepare("SELECT message_id, choice_key FROM hi_answers WHERE message_id IN ({$in})");
        $st->execute(array_values($messageIds));
        $choices = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($choices === []) return [];
        $counts = self::counts(array_keys($choices));
        $mine = [];
        if ($viewerUserId !== null) {
            $in2 = implode(',', array_fill(0, count($choices), '?'));
            $st = Database::pdo()->prepare("SELECT message_id, kind FROM hi_answer_reactions WHERE user_id = ? AND message_id IN ({$in2})");
            $st->execute(array_merge([$viewerUserId], array_keys($choices)));
            $mine = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $out = [];
        foreach ($choices as $id => $k) {
            $out[$id] = ['choice' => $k, 'reactions' => $counts[$id] ?? ['same' => 0, 'noway' => 0, 'want' => 0], 'myReaction' => $mine[$id] ?? null];
        }
        return $out;
    }

    /** The reaction push: "[name] from [country] said No way! to your answer"; after 3 a day, a bell row only, folded. */
    private static function notifyReaction(string $authorId, string $messageId, string $channelId, string $actorId, string $actorName, string $kind): void
    {
        try {
            if (!self::pushOn($authorId)) return;   // likes and replies switched off: nothing, as for a like
            $st = Database::pdo()->prepare("SELECT count(*) FROM notifications WHERE user_id = ? AND type = 'hi_answer_react'
                                            AND data->>'day' = ? AND coalesce(data->>'more', '') = ''");
            $st->execute([$authorId, DailyClock::currentDate()]);
            $more = (int) $st->fetchColumn() >= self::PUSHES_A_DAY;
            // The reacting player's country: their own answer's today (they react after answering).
            $c = Database::pdo()->prepare("SELECT country FROM hi_answers WHERE day = ?::date AND user_id = ? LIMIT 1");
            $c->execute([DailyClock::currentDate(), $actorId]);
            $country = $c->fetchColumn() ?: null;
            $loc = self::locale($authorId);
            $cname = $country ? CountryNamesI18n::name((string) $country, $loc) : null;
            $n = 0;
            if ($more) {
                $m = Database::pdo()->prepare("SELECT count(*) FROM notifications WHERE user_id = ? AND type = 'hi_answer_react' AND data->>'more' = ?");
                $m->execute([$authorId, DailyClock::currentDate()]);
                $n = (int) $m->fetchColumn() + 1;
            }
            $tpl = HiAnswersI18n::react($loc, $kind, $cname !== null, $more, $n);
            $title = strtr($tpl, ['{name}' => $actorName, '{country}' => (string) $cname, '{n}' => (string) $n]);
            NotificationRepository::createUnchecked($authorId, 'hi_answer_react', $title, null, [
                'messageId' => $messageId, 'channelId' => $channelId, 'scope' => 'world', 'actorId' => $actorId, 'actorName' => $actorName,
                'senderUserId' => $actorId, 'kind' => $kind, 'day' => DailyClock::currentDate(), 'more' => $more ? DailyClock::currentDate() : '',
            ], $loc, !$more);
        } catch (\Throwable $e) {
            error_log('[hi-answers] react notify: ' . $e->getMessage());
        }
    }

    /**
     * "Mexico and Indonesia answered today's question. See how they do it.": one push to a player who answered first
     * (nothing to react to), once answers from 2 other countries are in. Runs after every new answer.
     */
    public static function notifyWorldAnswered(): void
    {
        try {
            $st = Database::pdo()->prepare("SELECT id, user_id, country, city_id FROM hi_answers WHERE day = ?::date AND was_alone
                                            AND world_notified_at IS NULL AND user_id IS NOT NULL LIMIT 50");
            $st->execute([DailyClock::currentDate()]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
                $o = Database::pdo()->prepare("SELECT a.country, min(a.created_at) AS t FROM hi_answers a " . self::validJoin() . "
                                               WHERE a.day = ?::date AND a.country IS NOT NULL AND a.country IS DISTINCT FROM ? AND a.user_id IS DISTINCT FROM ?
                                                 AND " . self::validSql() . " GROUP BY a.country ORDER BY t LIMIT 2");
                $o->execute([DailyClock::currentDate(), $w['country'], $w['user_id']]);
                $cs = $o->fetchAll(PDO::FETCH_COLUMN);
                if (count($cs) < 2) continue;
                if (!self::pushOn((string) $w['user_id'])) continue;
                $upd = Database::pdo()->prepare("UPDATE hi_answers SET world_notified_at = now() WHERE id = ? AND world_notified_at IS NULL");
                $upd->execute([$w['id']]);
                if ($upd->rowCount() === 0) continue;
                $loc = self::locale((string) $w['user_id']);
                $title = strtr(HiAnswersI18n::world($loc), ['{a}' => CountryNamesI18n::name($cs[0], $loc), '{b}' => CountryNamesI18n::name($cs[1], $loc)]);
                NotificationRepository::createUnchecked((string) $w['user_id'], 'hi_world_answered', $title, null, [
                    'channelId' => 'city_' . $w['city_id'], 'scope' => 'city', 'day' => DailyClock::currentDate(),
                ], $loc, true);
            }
        } catch (\Throwable $e) {
            error_log('[hi-answers] world notify: ' . $e->getMessage());
        }
    }

    private static function locale(string $userId): string
    {
        try {
            $st = Database::pdo()->prepare("SELECT locale FROM users WHERE id = ?");
            $st->execute([$userId]);
            return (string) ($st->fetchColumn() ?: 'en');
        } catch (\Throwable) {
            return 'en';
        }
    }

    /** The likes/replies switch ("mention_push", on by default) gates these pushes too. */
    private static function pushOn(string $userId): bool
    {
        try {
            $st = Database::pdo()->prepare("SELECT mention_push FROM notification_preferences WHERE user_id = ?");
            $st->execute([$userId]);
            $v = $st->fetchColumn();
            return $v === false || $v === null ? true : (bool) $v;
        } catch (\Throwable) {
            return true;
        }
    }
}
