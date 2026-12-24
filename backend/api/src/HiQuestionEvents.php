<?php

declare(strict_types=1);

/**
 * Hi question of the day: "seen" and "answer started" (owner, 2026-12-23, after the Hi questions audit).
 *
 * - seen: the question bar (Hi) or the question card (a city chat, the World chat) really on screen.
 * - started: the reply box opened on the question; entry = where it was opened from.
 *
 * One row per identity, challenge day, kind, place and entry (hi_question_events): the app sends every sighting,
 * the first one of the day counts. The day and the city come from the question itself (its payload date, its city
 * channel), never from the app. The answer says whether it was the first, so the app sends its analytics event
 * (hi_question_seen / hi_answer_started) once, with the same day and city. Admin › Hi questions counts the rows.
 */
final class HiQuestionEvents
{
    // New question format (2026-12-24): the react step shown or skipped, the board opened or shared.
    public const KINDS   = ['seen', 'started', 'react_shown', 'react_skipped', 'board_opened', 'board_shared'];
    public const PLACES  = ['hi_bar', 'city_chat', 'world_chat', 'question_screen'];
    public const ENTRIES = ['hi_bar', 'question_card', 'reply_menu', 'link', 'other'];

    /**
     * Records one sighting. Returns ['first' => bool, 'day', 'cityId', 'city', 'country'], or null when the
     * question is not a question of the day (or is gone).
     */
    public static function record(string $identityKey, ?string $userId, string $kind, string $place, string $entry, string $questionId): ?array
    {
        if (!in_array($kind, self::KINDS, true) || !in_array($place, self::PLACES, true)) return null;
        if ($kind !== 'started') $entry = '';
        elseif (!in_array($entry, self::ENTRIES, true)) $entry = 'other';
        $q = self::question($questionId);
        if ($q === null) return null;
        $st = Database::pdo()->prepare("
            INSERT INTO hi_question_events (identity_key, user_id, day, kind, place, entry, question_id, city_id)
            VALUES (?, ?, ?::date, ?, ?, ?, ?, ?)
            ON CONFLICT (identity_key, day, kind, place, entry) DO NOTHING
        ");
        $st->execute([$identityKey, $userId, $q['day'], $kind, $place, $entry, $questionId, $q['cityId']]);
        return ['first' => $st->rowCount() > 0] + $q;
    }

    /** The question's day and city (a city channel's question), or null. */
    public static function question(string $id): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $id)) return null;
        $st = Database::pdo()->prepare("SELECT channel_id, payload->>'date' AS day FROM messages
                                        WHERE id = ? AND type = 'system' AND event = 'hi_question' AND deleted_at IS NULL");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r['day'])) return null;
        $cityId = str_starts_with((string) $r['channel_id'], 'city_') ? (string) $r['channel_id'] : null;
        $name = null;
        $country = null;
        if ($cityId !== null) {
            $c = CityRepository::findById((int) substr($cityId, 5));
            $name = $c ? (CityNames::short($c['name'] ?? null) ?? ($c['name'] ?? null)) : null;
            $country = $c['country'] ?? null;
        }
        return ['day' => (string) $r['day'], 'cityId' => $cityId, 'city' => $name, 'country' => $country];
    }
}
