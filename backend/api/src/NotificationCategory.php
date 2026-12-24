<?php

declare(strict_types=1);

/**
 * V6 notification taxonomy: the category of each type (stored on the row,
 * drives the inbox filters, counts and preferences), its dedupe key (one row
 * per event), its grouping key (similar rows within a day become one inbox
 * item: "Lan and 3 others liked your photo"), and the bits of `data` the
 * inbox needs (actor, object, deep link). Pure functions, no database.
 */
final class NotificationCategory
{
    public const SOCIAL = 'social';
    public const GAME   = 'game';
    public const PLANS  = 'plans';
    public const CITY   = 'city';
    public const HILADS = 'hilads';
    public const ALL    = [self::SOCIAL, self::GAME, self::PLANS, self::CITY, self::HILADS];

    /** Window in which similar notifications fold into one inbox item. */
    public const GROUP_WINDOW_SECONDS = 86400;

    public static function of(string $type): string
    {
        return match (true) {
            in_array($type, [
                'mention', 'city_here', 'photo_comment', 'photo_mention', 'daily_vote',
                'friend_request_received', 'friend_request_accepted', 'friend_added',
                'vibe_received', 'profile_view', 'rating_received', 'wave', 'wave_back', 'welcome',
                'hi_answer_like', 'hi_answer_reply', 'hi_answer_react', 'hi_world_answered',
                // Friends today and streaks (2026-12-23), the friends' country stamps.
                'friend_posted', 'friend_posted_group', 'friend_nudge', 'friend_streaks_ending', 'friend_stamp',
            ], true) => self::SOCIAL,
            in_array($type, ['new_event', 'event_join', 'event_message', 'join_request', 'join_request_accepted',
                             'topic_message', 'new_topic'], true) => self::PLANS,
            in_array($type, ['city_join', 'world_arrival', 'channel_message'], true) => self::CITY,
            in_array($type, ['admin_announcement', 'daily_admin'], true) => self::HILADS,
            str_starts_with($type, 'daily_') || str_starts_with($type, 'challenge_')
                || $type === 'new_challenge' => self::GAME,
            default => self::HILADS,
        };
    }

    /** SQL CASE expression mapping `type` to its category (the backfill, and rows written before V6). */
    public static function caseSql(string $column = 'type'): string
    {
        $types = [
            'mention', 'city_here', 'photo_comment', 'photo_mention', 'daily_vote', 'friend_request_received',
            'friend_request_accepted', 'friend_added', 'vibe_received', 'profile_view', 'rating_received', 'wave', 'wave_back', 'welcome',
            'hi_answer_like', 'hi_answer_reply', 'hi_answer_react', 'hi_world_answered', 'new_event', 'event_join', 'event_message', 'join_request', 'join_request_accepted', 'topic_message',
            'new_topic', 'city_join', 'world_arrival', 'channel_message', 'admin_announcement', 'daily_admin',
            'new_challenge',
        ];
        $when = [];
        foreach ($types as $t) {
            $when[] = "WHEN '{$t}' THEN '" . self::of($t) . "'";
        }
        return "CASE {$column} " . implode(' ', $when)
            . " ELSE CASE WHEN {$column} LIKE 'daily\\_%' OR {$column} LIKE 'challenge\\_%' THEN 'game' ELSE 'hilads' END END";
    }

    /**
     * The key that makes the same event write one row only (a unique index per
     * recipient), or null for types that can legitimately repeat (messages).
     */
    public static function dedupeKey(string $type, array $data, ?DateTimeImmutable $now = null): ?string
    {
        $day = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
        $s   = static fn($v): string => mb_strtolower(trim((string) $v));
        return match ($type) {
            // One arrival per person, city and day ("kitty_3 just landed" twice).
            'city_join'     => 'arrival:' . $s($data['arriverName'] ?? '') . ':' . ($data['channelId'] ?? '') . ':' . $day,
            'world_arrival' => 'arrival:' . $s($data['nickname'] ?? '') . ':' . $s($data['cityName'] ?? '') . ':' . $day,
            'daily_vote'    => isset($data['proofId'], $data['voterId']) ? "vote:{$data['proofId']}:{$data['voterId']}" : null,
            // Hi answers shared in World (2026-12-20): one like per person and answer; every reply.
            'hi_answer_like'  => isset($data['messageId'], $data['actorId']) ? "hilike:{$data['messageId']}:{$data['actorId']}" : null,
            'hi_answer_reply' => isset($data['replyId']) ? "hireply:{$data['replyId']}" : null,
            // The Hi question's reactions (2026-12-24): one per person and answer; the world-answered push once a day.
            'hi_answer_react'   => isset($data['messageId'], $data['actorId']) ? "hireact:{$data['messageId']}:{$data['actorId']}" : null,
            'hi_world_answered' => "hiworld:" . ($data['day'] ?? $day),
            'photo_comment', 'photo_mention' => isset($data['commentId']) ? "comment:{$data['commentId']}" : null,
            'profile_view'  => isset($data['viewerId']) ? "view:{$data['viewerId']}:{$day}" : null,
            // One wave (or wave back) per person and day: the waves table has the same rule.
            'wave', 'wave_back', 'welcome' => isset($data['actorId']) ? "{$type}:{$data['actorId']}:{$day}" : null,
            'friend_request_received' => isset($data['requestId']) ? "freq:{$data['requestId']}" : null,
            'friend_request_accepted' => isset($data['accepterUserId']) ? "facc:{$data['accepterUserId']}" : null,
            'event_join'    => isset($data['eventId'], $data['senderUserId']) ? "join:{$data['eventId']}:{$data['senderUserId']}" : null,
            'daily_result'  => isset($data['date']) ? "result:{$data['date']}" : null,
            'daily_local_pass' => isset($data['cityId']) ? "localpass:{$data['cityId']}" : null,
            'daily_rank'    => isset($data['date'], $data['scope']) ? "rank:{$data['date']}:{$data['scope']}" : null,
            // Scoring v2.
            'daily_season_result' => isset($data['season']) ? "season:{$data['season']}" : null,
            'daily_season_ending' => isset($data['season']) ? "season_end:{$data['season']}" : null,
            'daily_perfect_week'  => isset($data['week']) ? "week:{$data['week']}" : null,
            'daily_friend_joined' => isset($data['friendId']) ? "friend_joined:{$data['friendId']}" : null,
            'daily_friend_signed_up' => isset($data['friendId']) ? "friend_signed_up:{$data['friendId']}" : null,
            'daily_crew_bonus'    => isset($data['season']) ? "crew:{$data['season']}" : null,
            'friend_posted'       => isset($data['actorId'], $data['date']) ? "fposted:{$data['actorId']}:{$data['date']}" : null,
            'friend_posted_group' => isset($data['date']) ? "fposted_group:{$data['date']}" : null,
            'friend_nudge'        => isset($data['actorId'], $data['date']) ? "fnudge:{$data['actorId']}:{$data['date']}" : null,
            'friend_streaks_ending' => isset($data['date']) ? "fending:{$data['date']}" : null,
            'friend_stamp'        => isset($data['country']) ? "fstamp:{$data['country']}" : null,
            'profile_incomplete'  => 'profile_incomplete',
            'email_unconfirmed'   => 'email_unconfirmed',
            default         => null,
        };
    }

    /** Rows sharing this key (and type) within GROUP_WINDOW_SECONDS fold into one inbox item; null = never grouped. */
    public static function groupKey(string $type, array $data): ?string
    {
        return match ($type) {
            'daily_vote'                 => isset($data['proofId']) ? "vote:{$data['proofId']}" : null,
            'hi_answer_like'             => isset($data['messageId']) ? "hilike:{$data['messageId']}" : null,
            'hi_answer_reply'            => isset($data['messageId']) ? "hireply:{$data['messageId']}" : null,
            // After the day's 3rd reaction push, the rest fold into one bell row ("N more people reacted").
            'hi_answer_react'            => !empty($data['more']) ? "hireactmore:{$data['more']}" : null,
            'photo_comment'              => isset($data['proofId']) ? "comment:{$data['proofId']}" : null,
            'city_join', 'world_arrival' => 'arrival:' . ($data['channelId'] ?? mb_strtolower((string) ($data['cityName'] ?? ''))),
            'profile_view'               => 'views',
            'event_join'                 => isset($data['eventId']) ? "join:{$data['eventId']}" : null,
            'vibe_received'              => 'vibes',
            // Friends who joined with my link, one item a day (critique fix 4, 2026-12-03: six identical rows in a row).
            'daily_friend_signed_up'     => 'signups',
            default                      => null,
        };
    }

    /** The person behind a row: [id|null, name|null], from the keys the writers use. */
    public static function actor(array $data): array
    {
        $id = null;
        foreach (['actorId', 'voterId', 'senderUserId', 'accepterUserId', 'viewerId', 'arriverUserId', 'userId'] as $k) {
            if (!empty($data[$k]) && is_string($data[$k])) { $id = $data[$k]; break; }
        }
        $name = null;
        foreach (['actorName', 'voterName', 'senderName', 'accepterName', 'viewerName', 'requesterName', 'arriverName', 'nickname', 'name'] as $k) {
            if (!empty($data[$k]) && is_string($data[$k])) { $name = $data[$k]; break; }
        }
        return [$id, $name];
    }

    /**
     * Where a tap goes, as an app path (the web maps the same paths). Mirrors
     * the app's former per-type routing (notifications.tsx), now in one place.
     */
    public static function deepLink(string $type, array $data): ?string
    {
        $q = static fn(array $p): string => http_build_query(array_filter($p, static fn($v) => $v !== null && $v !== ''));
        return match (true) {
            !empty($data['conversationId'])                       => '/dm/' . $data['conversationId'],
            !empty($data['topicId'])                              => '/topic/' . $data['topicId'],
            !empty($data['eventId'])                              => '/event/' . $data['eventId'],
            !empty($data['challengeId'])                          => '/challenge/' . $data['challengeId'],
            in_array($type, ['photo_comment', 'photo_mention'], true) && !empty($data['proofId'])
                => '/daily/' . ($data['date'] ?? 'today') . '?' . $q(['proof' => $data['proofId'], 'comment' => $data['commentId'] ?? null]),
            in_array($type, ['daily_vote', 'daily_twist_completed'], true) && !empty($data['proofId'])
                => '/daily/' . ($data['date'] ?? 'today') . '?' . $q(['proof' => $data['proofId']]),
            $type === 'daily_twist_picked'                        => '/daily/twist',
            // The admin's "New photo published": a Daily photo opens on it; anything else in the inbox.
            $type === 'daily_admin' && !empty($data['proofId'])   => '/daily/photos?' . $q(['proof' => $data['proofId']]),
            $type === 'daily_result'                              => '/ranks?' . $q(['tab' => 'photos', 'period' => 'yesterday']),
            // A city rank-up opens that city's weekly players (scope city + its id); a world one, the World.
            $type === 'daily_rank'                                => '/ranks?' . $q(['tab' => 'players', 'period' => ($data['period'] ?? 'week') === 'season' ? 'season' : 'week',
                'scope' => ($data['scope'] ?? 'world') === 'world' ? 'world' : 'city',
                'cityId' => isset($data['cityId']) && preg_match('/^city_(\d+)$/', (string) $data['cityId'], $m) ? $m[1] : null]),
            $type === 'daily_local_pass'                          => '/(tabs)/passport',
            // Scoring v2: season notifications open this season's players; rewards the Passport
            // (the season results screen opens by itself from /me/season-result).
            in_array($type, ['daily_season_ending', 'daily_season_result'], true)
                => '/ranks?' . $q(['tab' => 'players', 'period' => $type === 'daily_season_result' ? 'alltime' : 'season']),
            $type === 'daily_perfect_week' => '/(tabs)/passport',
            // A photo a moderator removed: the Photo rules page (2026-12-21).
            $type === 'daily_photo_removed' => '/photo-rules?source=notification',
            // A removed photo put back (RemovedPhotos::restore): the photo.
            $type === 'daily_photo_restored' && !empty($data['proofId']) => '/daily/' . ($data['date'] ?? 'today') . '?' . $q(['proof' => $data['proofId']]),
            // A player poll (Polls, 2026-12-21): Hi World, the poll on top.
            $type === 'hilads_poll' => '/chat?scope=world&poll=1',
            // Finish your passport: the Profile edit screen (ProfileNudge).
            $type === 'profile_incomplete' => '/settings/profile?source=notification',
            // Confirm your email (EmailNudge): the Trip tab, where the code card is.
            $type === 'email_unconfirmed' => '/(tabs)/trip',
            // The invite steps open "Bring your crew" (its friends list and statuses).
            in_array($type, ['daily_friend_signed_up', 'daily_friend_joined', 'daily_crew_bonus'], true) => '/invite',
            in_array($type, ['channel_message', 'city_join', 'city_here'], true) => '/(tabs)/chat',
            // A like or a reply on my shared answer: the chat where it happened, on the answer.
            in_array($type, ['hi_answer_like', 'hi_answer_reply', 'hi_answer_react'], true)
                => '/channel?' . $q(['scope' => ($data['scope'] ?? 'world') === 'city' ? 'city' : 'world', 'message' => $data['messageId'] ?? null,
                    'reply' => $data['replyId'] ?? null]),
            // "Mexico and Indonesia answered": the city chat (the app opens the question screen itself).
            $type === 'hi_world_answered'                         => '/channel?scope=city',
            $type === 'friend_request_received'                   => '/friend-requests',
            // Friends today (2026-12-23): Today (the friends bar), also for apps older than the friend screen;
            // the app opens a friend's photo itself (NotificationHandler: friend_posted).
            in_array($type, ['friend_posted', 'friend_posted_group', 'friend_nudge', 'friend_streaks_ending'], true) => '/(tabs)/today',
            $type === 'friend_stamp'                              => '/(tabs)/passport?tab=friends',
            in_array($type, ['friend_request_accepted', 'friend_added', 'profile_view'], true)
                => !empty($data['accepterUserId'] ?? $data['viewerId'] ?? $data['senderUserId'] ?? null)
                    ? '/user/' . ($data['accepterUserId'] ?? $data['viewerId'] ?? $data['senderUserId']) : null,
            $type === 'vibe_received'                             => '/(tabs)/me',
            in_array($type, ['wave', 'wave_back', 'welcome'], true) && !empty($data['actorId']) => '/user/' . $data['actorId'],
            $type === 'world_arrival'                             => '/(tabs)/chat',
            default                                               => null,
        };
    }
}
