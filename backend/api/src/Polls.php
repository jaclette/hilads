<?php

declare(strict_types=1);

/**
 * Player polls (owner, 2026-12-21): one poll at a time, pinned at the top of the Hi World chat for signed-in players
 * while it is on (Admin › Polls). A poll = a question and options, an optional second question whose results are
 * never shown to players, and a push text; every text is a map locale → text (English is the fallback), so a new
 * poll needs no app update. Players see totals only (votes per option, voters, countries), and only once they voted.
 * Each answer is kept on the account with its time (poll_answers); the per-account list is for super admins.
 */
final class Polls
{
    public const PUSH_TYPE = 'hilads_poll';
    /** Where a poll push opens: Hi World, the card on top. */
    public const LINK = '/chat?scope=world&poll=1';

    /** The poll that is on, or null (one at a time: a unique partial index). */
    public static function active(): ?array
    {
        try {
            $row = Database::pdo()->query("SELECT * FROM polls WHERE active LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;   // before migrate
        }
        return $row ? self::decode($row) : null;
    }

    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare("SELECT * FROM polls WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ? self::decode($row) : null;
    }

    private static function decode(array $row): array
    {
        foreach (['question', 'options', 'followup_question', 'followup_options', 'push_title', 'push_body'] as $k) {
            $row[$k] = isset($row[$k]) && $row[$k] !== null ? json_decode((string) $row[$k], true) : null;
        }
        $row['id'] = (int) $row['id'];
        return $row;
    }

    /** A text map in this language: the exact locale, then its base ("pt-br" → "pt"), then English. */
    public static function text(?array $map, ?string $lang): string
    {
        if (!$map) return '';
        $lang = strtolower((string) $lang);
        if ($lang !== '' && isset($map[$lang]) && $map[$lang] !== '') return (string) $map[$lang];
        $base = explode('-', $lang)[0];
        foreach ($map as $k => $v) if ($base !== '' && explode('-', (string) $k)[0] === $base && $v !== '') return (string) $v;
        return (string) ($map['en'] ?? reset($map) ?? '');
    }

    private static function optionKeys(?array $options): array
    {
        return array_map(static fn($o) => (string) $o['key'], $options ?? []);
    }

    /** What a player sees: the texts in their language, their answers, and the totals once they voted. */
    public static function view(array $poll, string $userId, ?string $lang): array
    {
        $st = Database::pdo()->prepare("SELECT option_key, followup_key FROM poll_answers WHERE poll_id = ? AND user_id = ?");
        $st->execute([$poll['id'], $userId]);
        $mine = $st->fetch(\PDO::FETCH_ASSOC) ?: null;
        $out = [
            'id'       => $poll['id'],
            'question' => self::text($poll['question'], $lang),
            'options'  => self::options($poll['options'], $lang),
            'myVote'   => $mine['option_key'] ?? null,
            'followup' => $poll['followup_question'] ? [
                'question' => self::text($poll['followup_question'], $lang),
                'options'  => self::options($poll['followup_options'], $lang),
                'myAnswer' => $mine['followup_key'] ?? null,
            ] : null,
            'results'  => null,
        ];
        // Totals only, and only after my own vote (never who voted what).
        if ($mine !== null) $out['results'] = self::results($poll);
        return $out;
    }

    /** Options in this language; icon = an optional Ionicons name (the first poll's, set in its JSON). */
    private static function options(?array $options, ?string $lang): array
    {
        return array_map(static fn($o) => ['key' => (string) $o['key'], 'label' => self::text($o['label'] ?? null, $lang),
                                            'icon' => isset($o['icon']) && is_string($o['icon']) ? $o['icon'] : null], $options ?? []);
    }

    /** Votes per option, voters and countries (the voter's current city, else home or last seen country). */
    public static function results(array $poll): array
    {
        $pdo = Database::pdo();
        // Real players only: internal and test accounts (admins, testers, review, fake, demo, listed usernames) and
        // deleted ones never count, here (what players see) or in Admin (2026-12-21).
        $st = $pdo->prepare("SELECT a.option_key, count(*) n FROM poll_answers a JOIN users u ON u.id = a.user_id
                             WHERE a.poll_id = ? AND " . self::COUNTED . " GROUP BY a.option_key");
        $st->execute([$poll['id'], self::internalArray()]);
        $by = array_map('intval', $st->fetchAll(\PDO::FETCH_KEY_PAIR));
        $total = array_sum($by);
        // The voters' countries, most voters first (the card's flags show the first three; a count, never who).
        $c = $pdo->prepare("SELECT " . self::COUNTRY . " AS cc, count(*) n FROM poll_answers a JOIN users u ON u.id = a.user_id
                            LEFT JOIN cities ci ON ci.channel_id = u.current_city_id WHERE a.poll_id = ? AND " . self::COUNTED . "
                            GROUP BY 1 HAVING " . self::COUNTRY . " IS NOT NULL ORDER BY 2 DESC, 1");
        $c->execute([$poll['id'], self::internalArray()]);
        $countries = $c->fetchAll(\PDO::FETCH_COLUMN);
        $options = [];
        foreach (self::optionKeys($poll['options']) as $k) {
            $n = $by[$k] ?? 0;
            $options[] = ['key' => $k, 'votes' => $n, 'pct' => $total > 0 ? (int) round($n * 100 / $total) : 0];
        }
        return ['total' => $total, 'countries' => count($countries), 'flags' => array_slice($countries, 0, 3), 'options' => $options];
    }

    /** The answers that count (alias a = poll_answers, u = users); one parameter: internalArray(). */
    private const COUNTED = "u.deleted_at IS NULL AND u.purged_at IS NULL AND NOT coalesce(u.is_fake, false) AND NOT coalesce(u.is_demo, false)
                             AND NOT coalesce(u.is_review, false) AND NOT (a.user_id = ANY(?::text[]))";

    /** Internal and test accounts (AnalyticsService::internalIds, the rule of every Admin count) as a text[] literal. */
    public static function internalArray(): string
    {
        static $arr = null;
        return $arr ??= '{' . implode(',', array_map(static fn($id) => '"' . str_replace(['"', '\\'], '', (string) $id) . '"',
            array_keys(class_exists('AnalyticsService') ? AnalyticsService::internalIds() : []))) . '}';
    }

    /** Internal ids as a set (the per-account list marks them). */
    public static function internalSet(): array
    {
        return class_exists('AnalyticsService') ? AnalyticsService::internalIds() : [];
    }

    /**
     * The Polls badge (AdminSeen): votes received since the page was last opened. A vote or a changed vote counts
     * once (answered_at), an answer to the second question once (followup_at). Counted answers only, any poll.
     */
    public static function countSinceSeen(string $seen): int
    {
        $st = Database::pdo()->prepare("SELECT coalesce(sum((a.answered_at > ?::timestamptz)::int + coalesce((a.followup_at > ?::timestamptz)::int, 0)), 0)
                                        FROM poll_answers a JOIN users u ON u.id = a.user_id WHERE " . self::COUNTED);
        $st->execute([$seen, $seen, self::internalArray()]);
        return (int) $st->fetchColumn();
    }

    public static function unseenCount(): int
    {
        return class_exists('AdminSeen') ? AdminSeen::count('polls') : 0;
    }

    /** The latest counted vote or second answer of a poll (timestamptz text), null if none. */
    public static function latestAnswer(int $pollId): ?string
    {
        $st = Database::pdo()->prepare("SELECT max(greatest(a.answered_at, coalesce(a.followup_at, a.answered_at)))
                                        FROM poll_answers a JOIN users u ON u.id = a.user_id WHERE a.poll_id = ? AND " . self::COUNTED);
        $st->execute([$pollId, self::internalArray()]);
        $v = $st->fetchColumn();
        return $v ? (string) $v : null;
    }

    /** The voter's country: their current city's, else home, else last seen. */
    public const COUNTRY = "upper(coalesce(nullif(ci.country, ''), nullif(trim(u.home_country), ''), nullif(trim(u.last_seen_country), '')))";

    /** A vote, or a changed vote. Returns whether it was the player's first. */
    public static function vote(array $poll, string $userId, string $option): bool
    {
        if (!in_array($option, self::optionKeys($poll['options']), true)) throw new \InvalidArgumentException('Unknown option');
        $st = Database::pdo()->prepare("
            INSERT INTO poll_answers (poll_id, user_id, option_key) VALUES (?, ?, ?)
            ON CONFLICT (poll_id, user_id) DO UPDATE SET option_key = EXCLUDED.option_key, answered_at = now(),
              changes = poll_answers.changes + (CASE WHEN poll_answers.option_key <> EXCLUDED.option_key THEN 1 ELSE 0 END)
            RETURNING (xmax = 0) AS inserted");
        $st->execute([$poll['id'], $userId, $option]);
        return (bool) $st->fetchColumn();
    }

    /** The second question (optional; after the vote). */
    public static function followup(array $poll, string $userId, string $option): void
    {
        if (!in_array($option, self::optionKeys($poll['followup_options']), true)) throw new \InvalidArgumentException('Unknown option');
        $st = Database::pdo()->prepare("UPDATE poll_answers SET followup_key = ?, followup_at = now() WHERE poll_id = ? AND user_id = ?");
        $st->execute([$option, $poll['id'], $userId]);
        if ($st->rowCount() === 0) throw new \InvalidArgumentException('Vote first');
    }

    // ── Admin ────────────────────────────────────────────────────────────────

    /** The sign-up day (user_signups, else the account's creation, epoch seconds). */
    private const D0 = "coalesce(s.signed_up_at, to_timestamp(u.created_at))::date";


    /**
     * The Admin breakdowns of one question ('option_key' or 'followup_key'): rows of [group, option, n].
     * $by: total | country | adset | photo | returned.
     */
    public static function breakdown(int $pollId, string $column, string $by): array
    {
        $col = $column === 'followup_key' ? 'a.followup_key' : 'a.option_key';
        $group = match ($by) {
            'country'  => self::COUNTRY,
            // The Meta ad set: utm_content holds its name (arg_col_es_ig…), utm_term its id.
            'adset'    => "coalesce(nullif(s.utm->>'utm_content', ''), CASE WHEN s.utm->>'utm_campaign' IS NOT NULL THEN '(ad, no ad set)' END, '(no ad)')",
            'photo'    => "CASE WHEN EXISTS (SELECT 1 FROM daily_proofs p WHERE p.user_id = u.id AND NOT p.is_seed AND NOT p.is_suggestion AND p.moderation_status <> 'removed') THEN 'Posted a photo' ELSE 'No photo yet' END",
            // Came back: a trace on a later day than the sign-up day (last seen, a photo, a like or a message; no
            // per-day log exists, and last_seen_at alone misses a third of the accounts).
            'returned' => "CASE WHEN u.last_seen_at::date > " . self::D0 . "
                               OR EXISTS (SELECT 1 FROM daily_proofs p WHERE p.user_id = u.id AND p.created_at::date > " . self::D0 . ")
                               OR EXISTS (SELECT 1 FROM daily_votes v WHERE v.voter_user_id = u.id AND v.created_at::date > " . self::D0 . ")
                               OR EXISTS (SELECT 1 FROM messages m WHERE m.user_id = u.id AND m.created_at::date > " . self::D0 . ")
                          THEN 'Came back another day' ELSE 'Only the sign-up day' END",
            default    => "'All'",
        };
        $st = Database::pdo()->prepare("
            SELECT $group AS g, $col AS o, count(*) AS n
            FROM poll_answers a JOIN users u ON u.id = a.user_id
            LEFT JOIN cities ci ON ci.channel_id = u.current_city_id
            LEFT JOIN user_signups s ON s.user_id = u.id
            WHERE a.poll_id = ? AND " . self::COUNTED . " AND $col IS NOT NULL
            GROUP BY 1, 2 ORDER BY 1, 2");
        $st->execute([$pollId, self::internalArray()]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Every answer with its account (super admins only). */
    public static function answers(int $pollId, int $limit = 1000): array
    {
        $st = Database::pdo()->prepare("
            SELECT a.*, u.username, " . self::COUNTRY . " AS country, s.utm->>'utm_content' AS adset
            FROM poll_answers a JOIN users u ON u.id = a.user_id
            LEFT JOIN cities ci ON ci.channel_id = u.current_city_id
            LEFT JOIN user_signups s ON s.user_id = u.id
            WHERE a.poll_id = ? ORDER BY a.answered_at DESC LIMIT " . max(1, $limit));
        $st->execute([$pollId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Turn a poll on (the others off) or off. */
    public static function setActive(int $id, bool $on): void
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            if ($on) {
                $pdo->prepare("UPDATE polls SET active = false, ended_at = now() WHERE active AND id <> ?")->execute([$id]);
                $pdo->prepare("UPDATE polls SET active = true, started_at = coalesce(started_at, now()), ended_at = NULL WHERE id = ?")->execute([$id]);
            } else {
                $pdo->prepare("UPDATE polls SET active = false, ended_at = now() WHERE id = ?")->execute([$id]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * A poll from the Admin form: English texts plus an optional translations JSON
     * {"fr": {"question": "…", "options": ["…", …], "followup": "…", "followupOptions": ["…"], "pushTitle": "…", "pushBody": "…"}}.
     */
    public static function create(array $f): int
    {
        $lines = static fn(string $s) => array_values(array_filter(array_map('trim', preg_split('/\R/', $s) ?: []), static fn($l) => $l !== ''));
        $question = trim((string) ($f['question'] ?? ''));
        $options  = $lines((string) ($f['options'] ?? ''));
        if ($question === '' || count($options) < 2 || count($options) > 6) throw new \InvalidArgumentException('A question and 2 to 6 options, one per line.');
        $fq   = trim((string) ($f['followup'] ?? ''));
        $fopt = $lines((string) ($f['followup_options'] ?? ''));
        if ($fq !== '' && (count($fopt) < 2 || count($fopt) > 6)) throw new \InvalidArgumentException('The second question needs 2 to 6 options.');
        $tr = trim((string) ($f['translations'] ?? ''));
        $tr = $tr === '' ? [] : json_decode($tr, true);
        if (!is_array($tr)) throw new \InvalidArgumentException('Translations: not valid JSON.');

        $map = static function (string $en, string $field, ?int $i = null) use ($tr): array {
            $m = ['en' => $en];
            foreach ($tr as $loc => $t) {
                $v = $i === null ? ($t[$field] ?? null) : ($t[$field][$i] ?? null);
                if (is_string($v) && trim($v) !== '') $m[strtolower((string) $loc)] = trim($v);
            }
            return $m;
        };
        $opts = static function (array $labels, string $field) use ($map): array {
            $out = [];
            foreach ($labels as $i => $l) $out[] = ['key' => 'o' . ($i + 1), 'label' => $map($l, $field, $i)];
            return $out;
        };
        $st = Database::pdo()->prepare("INSERT INTO polls (key, question, options, followup_question, followup_options, push_title, push_body)
                                        VALUES (?, ?::jsonb, ?::jsonb, ?::jsonb, ?::jsonb, ?::jsonb, ?::jsonb) RETURNING id");
        $j = static fn($v) => $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE);
        $pt = trim((string) ($f['push_title'] ?? ''));
        $pb = trim((string) ($f['push_body'] ?? ''));
        $st->execute([
            'poll_' . date('Ymd_His'),
            $j($map($question, 'question')),
            $j($opts($options, 'options')),
            $fq !== '' ? $j($map($fq, 'followup')) : null,
            $fq !== '' ? $j($opts($fopt, 'followupOptions')) : null,
            $pt !== '' ? $j($map($pt, 'pushTitle')) : null,
            $pb !== '' ? $j($map($pb, 'pushBody')) : null,
        ]);
        return (int) $st->fetchColumn();
    }

    /**
     * The poll's push to every account (opted in to Hilads announcements), each in their language, opening Hi
     * World on the poll. Recorded in Push history. Returns [broadcastId, recipients]; the sending runs after.
     */
    public static function pushAll(array $poll, string $actor, ?string $ip): array
    {
        if (!$poll['push_title'] || !$poll['push_body']) throw new \InvalidArgumentException('This poll has no push text.');
        $ids = PushBroadcastService::resolveAudience('all', []);
        if ($ids === []) throw new \InvalidArgumentException('No account to send to.');
        $id = PushBroadcastService::recordBroadcast($actor, $ip, self::text($poll['push_title'], 'en'), self::text($poll['push_body'], 'en'),
                                                    'all', ['poll' => $poll['id']], self::LINK, count($ids));
        Database::pdo()->prepare("UPDATE polls SET pushed_at = now(), push_broadcast_id = ? WHERE id = ?")->execute([$id, $poll['id']]);
        return [$id, $ids];
    }

    /** The sending loop of pushAll (localized per account). */
    public static function dispatchPush(array $poll, int $broadcastId, array $userIds): void
    {
        $pdo = Database::pdo();
        $loc = $pdo->prepare("SELECT locale FROM users WHERE id = ?");
        $ok = 0; $failed = 0;
        foreach ($userIds as $uid) {
            try {
                $loc->execute([$uid]);
                $lang = DailyI18n::normalize((string) ($loc->fetchColumn() ?: 'en'));
                NotificationRepository::createUnchecked((string) $uid, self::PUSH_TYPE, self::text($poll['push_title'], $lang), self::text($poll['push_body'], $lang),
                    ['pollId' => $poll['id'], 'broadcastId' => $broadcastId, 'link' => self::LINK], $lang, true);
                $ok++;
            } catch (\Throwable $e) {
                error_log('[poll-push] ' . $uid . ': ' . $e->getMessage());
                $failed++;
            }
            if (($ok + $failed) % 100 === 0) {
                $pdo->prepare("UPDATE push_broadcasts SET delivered_count = ?, failed_count = ? WHERE id = ?")->execute([$ok, $failed, $broadcastId]);
            }
        }
        $pdo->prepare("UPDATE push_broadcasts SET status = 'sent', sent_at = now(), delivered_count = ?, failed_count = ? WHERE id = ?")->execute([$ok, $failed, $broadcastId]);
    }
}
