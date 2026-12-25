<?php

declare(strict_types=1);

/**
 * Hi questions shared in World (owner, 2026-12-20, docs/mockups/hi-questions-world.html).
 *
 * An answer to a city's question of the day stays ONE row of its city channel; messages.world_thread = its id
 * (and world_day = the question's date, for a later one-card-a-day digest) makes the World chat read it too.
 * A reply to a shared answer joins the same thread: stored in the answer's city channel, world_thread = the
 * answer's id, so it shows under the answer in both chats. Likes (❤️ reactions), edits, deletes and reports act
 * on that one row, so they are the same in both places. World no longer gets a question of its own: its readers
 * see their city's question (?city=<n>) and an answer from World is posted in that city.
 */
final class HiShare
{
    /** The day sharing started; backfilled answers go back to SINCE (migrate.php). */
    public const SINCE = '2026-12-18';

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        $r = Cache::remember('schema_hi_share_v1', 300, static function (): array {
            try {
                $n = Database::pdo()->query("SELECT count(*) FROM information_schema.columns WHERE table_name = 'messages' AND column_name IN ('world_thread', 'world_day')")->fetchColumn();
                return ['ok' => (int) $n === 2];
            } catch (\Throwable) {
                return ['ok' => false];
            }
        });
        return $ok = (bool) ($r['ok'] ?? false);
    }

    /**
     * What a new reply to $replyToId joins: ['thread' => answer id|null (null = it is a new answer), 'day' => date,
     * 'channel' => 'city_<n>'], or null when it is neither an answer to today's city question nor a reply to a shared
     * answer (then nothing is shared).
     */
    public static function target(?string $replyToId): ?array
    {
        if ($replyToId === null || $replyToId === '' || !self::ready()) return null;
        try {
            $st = Database::pdo()->prepare("SELECT id, channel_id, type, event, payload->>'date' AS qdate, world_thread, world_day::text AS world_day
                                            FROM messages WHERE id = ? AND deleted_at IS NULL");
            $st->execute([$replyToId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }
        if (!$r || !str_starts_with((string) $r['channel_id'], 'city_')) return null;
        if (!empty($r['world_thread'])) return ['thread' => (string) $r['world_thread'], 'day' => $r['world_day'], 'channel' => (string) $r['channel_id']];
        if ($r['type'] === 'system' && $r['event'] === 'hi_question' && $r['qdate'] === DailyClock::currentDate()) {
            return ['thread' => null, 'day' => $r['qdate'], 'channel' => (string) $r['channel_id']];
        }
        return null;
    }

    /** Marks a just-posted text row as shared (an answer: its own thread; a reply: the answer's). */
    public static function mark(string $messageId, array $target, string $where = 'city'): void
    {
        // written_in (2026-12-25): 'world' for a row typed in World, so it counts unread there, not in its city chat.
        if (class_exists('HiUnread') && HiUnread::ready()) {
            Database::pdo()->prepare("UPDATE messages SET world_thread = ?, world_day = ?::date, written_in = ? WHERE id = ?")
                ->execute([$target['thread'] ?? $messageId, $target['day'], $where === 'world' ? 'world' : null, $messageId]);
            return;
        }
        Database::pdo()->prepare("UPDATE messages SET world_thread = ?, world_day = ?::date WHERE id = ?")
            ->execute([$target['thread'] ?? $messageId, $target['day'], $messageId]);
    }

    /**
     * Adds the card data to shared rows (both chats, ?chat=1 reads and live broadcasts):
     * an answer: hiAnswer {questionId, question, questionI18n, city, country, cityId, replies};
     * a reply under one: threadOf = the answer's id. Rows need 'worldThread' (format()).
     */
    public static function decorate(array &$messages): void
    {
        $answers = [];
        $qids = [];
        foreach ($messages as $m) {
            $t = $m['worldThread'] ?? null;
            if ($t === null || !isset($m['id'])) continue;
            if ($t === $m['id']) {
                $answers[] = $m['id'];
                if (!empty($m['replyTo']['id'])) $qids[] = $m['replyTo']['id'];
            }
        }
        $questions = [];
        $replies = [];
        try {
            if ($qids !== []) {
                $in = implode(',', array_fill(0, count($qids), '?'));
                $st = Database::pdo()->prepare("SELECT id, content, payload FROM messages WHERE id IN ({$in})");
                $st->execute(array_values(array_unique($qids)));
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $q) $questions[$q['id']] = $q;
            }
            if ($answers !== []) {
                $in = implode(',', array_fill(0, count($answers), '?'));
                $st = Database::pdo()->prepare("SELECT world_thread, count(*) FROM messages WHERE world_thread IN ({$in}) AND id <> world_thread
                                                AND deleted_at IS NULL GROUP BY world_thread");
                $st->execute($answers);
                $replies = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            }
        } catch (\Throwable $e) {
            error_log('[hi-share] decorate: ' . $e->getMessage());
        }
        // The new question format (2026-12-24): the quick answer chosen and the three reactions of each answer.
        $deco = [];
        try {
            if ($answers !== [] && class_exists('HiAnswers')) $deco = HiAnswers::decorations($answers, AuthService::currentUser()['id'] ?? null);
        } catch (\Throwable $e) {
            error_log('[hi-share] decorations: ' . $e->getMessage());
        }
        foreach ($messages as &$m) {
            $t = $m['worldThread'] ?? null;
            unset($m['worldThread']);
            if ($t === null || !isset($m['id'])) continue;
            if ($t !== $m['id']) { $m['threadOf'] = $t; continue; }
            $cityNum = preg_match('/^city_(\d+)$/', (string) ($m['channelId'] ?? ''), $mm) ? (int) $mm[1] : (is_int($m['channelId'] ?? null) ? $m['channelId'] : null);
            $city = $cityNum !== null ? CityRepository::findById($cityNum) : null;
            $cityName = $city ? (CityNames::short($city['name'] ?? null) ?? ($city['name'] ?? null)) : null;
            $q = $questions[$m['replyTo']['id'] ?? ''] ?? null;
            $payload = $q ? (is_array($q['payload']) ? $q['payload'] : (json_decode((string) $q['payload'], true) ?: [])) : [];
            $text = $q ? (string) $q['content'] : (string) ($m['replyTo']['content'] ?? '');
            $template = HiQuestionsI18n::templateOf($payload, $text, $cityName);
            $m['hiAnswer'] = [
                'questionId'   => $m['replyTo']['id'] ?? null,
                'question'     => $text,
                'questionI18n' => !empty($payload['questionI18n']) ? $payload['questionI18n'] : ($template !== null ? HiQuestionsI18n::all($template, $cityName) : (object) []),
                'city'         => $cityName,
                'country'      => $city['country'] ?? null,
                'cityId'       => $cityNum,
                'replies'      => (int) ($replies[$m['id']] ?? 0),
            ];
            if (isset($deco[$m['id']])) {
                $d = $deco[$m['id']];
                $c = HiAnswers::choice($payload, $d['choice']);
                $m['hiAnswer'] += ['kind' => $payload['kind'] ?? null, 'choice' => $d['choice'], 'choiceLabel' => $c['label'] ?? null,
                                   'hiReactions' => $d['reactions'], 'myHiReaction' => $d['myReaction']];
            }
        }
        unset($m);
    }

    /** Whether a row shows in World too (an edit or a delete then reaches the World chat live). */
    public static function shared(string $messageId): bool
    {
        if (!self::ready()) return false;
        try {
            $st = Database::pdo()->prepare("SELECT world_thread IS NOT NULL FROM messages WHERE id = ?");
            $st->execute([$messageId]);
            return (bool) $st->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    /** The thread's answer row (the author to notify, the city), or null. */
    public static function answer(string $threadId): ?array
    {
        $st = Database::pdo()->prepare("SELECT id, channel_id, user_id, nickname, content FROM messages WHERE id = ? AND world_thread = id AND deleted_at IS NULL");
        $st->execute([$threadId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * The author's bell row + push for a like or a reply on their shared answer (never for their own).
     * $where: 'world' | 'city', where it happened (the tap opens the answer there).
     */
    public static function notify(string $kind, string $threadId, ?string $actorUserId, string $actorName, string $where, ?string $replyId = null, string $preview = ''): void
    {
        try {
            $a = self::answer($threadId);
            if (!$a || empty($a['user_id']) || $a['user_id'] === $actorUserId) return;
            $type = $kind === 'like' ? 'hi_answer_like' : 'hi_answer_reply';
            $title = $kind === 'like' ? "{$actorName} liked your answer" : "{$actorName} replied to your answer";
            $body = $kind === 'like' ? mb_substr((string) $a['content'], 0, 100) : mb_substr($preview, 0, 100);
            NotificationRepository::create((string) $a['user_id'], $type, $title, $body, [
                'messageId' => $threadId, 'replyId' => $replyId, 'channelId' => (string) $a['channel_id'], 'scope' => $where,
                'actorId' => $actorUserId, 'actorName' => $actorName, 'senderUserId' => $actorUserId,
            ]);
        } catch (\Throwable $e) {
            error_log('[hi-share] notify: ' . $e->getMessage());
        }
    }
}
