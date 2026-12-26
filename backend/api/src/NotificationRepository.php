<?php

declare(strict_types=1);

class NotificationRepository
{
    // ── Write ─────────────────────────────────────────────────────────────────

    public static function create(
        string  $userId,
        string  $type,
        string  $title,
        ?string $body,
        array   $data = [],
        bool    $push = true
    ): array {
        // Skip if recipient has disabled this notification type
        if (!self::isEnabledForUser($userId, $type)) {
            return [];
        }
        return self::createUnchecked($userId, $type, $title, $body, $data, null, $push);
    }

    /**
     * Insert a notification and fire pushes without re-checking preferences.
     * Use this when preferences have already been batch-resolved externally.
     * Public so PushBroadcastService can hit it after a single audience JOIN.
     */
    /** The chat a notification comes from, as a Hi mute target ('dm:…', 'event:…', 'city_N', 'world'), else null. */
    public static function muteTarget(string $type, array $data): ?string
    {
        $chan = $data['channelId'] ?? null;
        $city = is_numeric($chan) ? 'city_' . (int) $chan : (is_string($chan) && preg_match('/^city_\d+$/', $chan) ? $chan : null);
        return match ($type) {
            'dm_message'                  => isset($data['conversationId']) ? 'dm:' . $data['conversationId'] : null,
            'event_message'               => isset($data['eventId']) ? 'event:' . $data['eventId'] : null,
            'channel_message', 'city_here' => $city,
            'mention'                     => isset($data['eventId']) ? 'event:' . $data['eventId']
                                             : ($chan === 'world' ? 'world' : (isset($data['challengeId']) || isset($data['topicId']) ? null : $city)),
            default                       => null,
        };
    }

    public static function createUnchecked(
        string  $userId,
        string  $type,
        string  $title,
        ?string $body,
        array   $data = [],
        ?string $locale = null,
        bool    $push = true
    ): array {
        // Hi: a chat this person muted never notifies them (no row, no push; 2026-11-30).
        $muteTarget = self::muteTarget($type, $data);
        if ($muteTarget !== null && class_exists('Hi') && Hi::isMutedForUser($userId, $muteTarget)) {
            return [];
        }
        // Crawler / bot accounts: drop EVERYTHING they would trigger as an actor
        // - no bell row written, no web push, no native push. Recipients of
        // their actions (mentions, DMs from them, profile-view of them, …) see
        // nothing. Reads / crawl are unaffected (gate is here on the write/push
        // side, not on the request). Common actor keys are inspected via
        // BotAccountService::isBotActor; arrivals are gated separately upstream
        // in emitCityArrival because they don't go through this path.
        if (BotAccountService::isBotActor($data)) {
            return [];
        }
        // The review, demo and test accounts (HiddenAccounts, 2026-12-26): nothing they do reaches a real player.
        if (class_exists('HiddenAccounts') && HiddenAccounts::is(HiddenAccounts::actorOf($data)) && !HiddenAccounts::is($userId)) {
            return [];
        }

        // Localize per recipient - covers the stored bell row AND both push
        // channels below, since they all read $title/$body from here. English /
        // unknown locales and untranslated fields fall back to the caller's text.
        if (NotificationI18n::isTranslatable($type)) {
            $loc = $locale ?? self::userLocale($userId);
            if ($loc !== 'en') {
                [$lt, $lb] = NotificationI18n::render($type, $loc, $data);
                if ($lt !== null) $title = $lt;
                if ($lb !== null) $body  = $lb;
            }
        }

        // V6: the category (inbox filters, counts) and the dedupe key: the same
        // event writes one row per recipient (a unique index), and a duplicate
        // writes nothing and pushes nothing.
        $returning = "RETURNING id, user_id, type, title, body, data::text, is_read,
                      to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at";
        $category  = NotificationCategory::of($type);
        $dedupeKey = NotificationCategory::dedupeKey($type, $data);
        try {
            $stmt = Database::pdo()->prepare("
                INSERT INTO notifications (user_id, type, title, body, data, category, dedupe_key)
                VALUES (?, ?, ?, ?, ?::jsonb, ?, ?)
                ON CONFLICT (user_id, dedupe_key) WHERE dedupe_key IS NOT NULL DO NOTHING
                $returning
            ");
            $stmt->execute([$userId, $type, $title, $body, json_encode($data), $category, $dedupeKey]);
        } catch (\PDOException $e) {
            // Before the V6 migration (no category / dedupe_key yet): the old insert.
            if (!in_array($e->getCode(), ['42703', '42P10'], true)) throw $e;
            $stmt = Database::pdo()->prepare("
                INSERT INTO notifications (user_id, type, title, body, data)
                VALUES (?, ?, ?, ?, ?::jsonb)
                $returning
            ");
            $stmt->execute([$userId, $type, $title, $body, json_encode($data)]);
        }
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return [];   // a duplicate of a row already written
        }
        $notif = self::normalise($row);

        // Push is suppressed for the actor's own reveal (e.g. the challenger who
        // just validated): they get the celebration modal directly via the WS
        // ping + reveal refetch, so a push would be redundant/confusing. The bell
        // row above is still written (the reveal gate reads it, ack on close).
        // Arrivals (someone landed in my city, a friend landed somewhere) push only to a few
        // accounts for now; everyone else keeps the row in the inbox, without a push.
        if ($push && in_array($type, self::ARRIVAL_TYPES, true) && !self::arrivalPushAllowed($userId)) {
            $push = false;
        }
        if ($push) {
            // Web push (browser VAPID) - fire-and-forget
            PushService::send($userId, $type, $title, $body, self::pushUrl($type, $data), self::pushTag($type, $data), $data);

            // Native push (iOS/Android via Expo) - fire-and-forget. `link`: the inbox's in-app deep link,
            // so the app can open any type it has no route of its own for (an older app ignores it).
            $link = NotificationCategory::deepLink($type, $data);
            MobilePushService::send($userId, $type, $title, $body, $link !== null && !isset($data['link']) ? $data + ['link' => $link] : $data);
        }

        return $notif;
    }

    /** Arrival notifications: their push goes only to ARRIVAL_PUSH_USERNAMES (2026-11-06). */
    private const ARRIVAL_TYPES = ['city_join', 'world_arrival'];
    private const ARRIVAL_PUSH_USERNAMES = ['jaclette', 'kitty_3'];

    private static function arrivalPushAllowed(string $userId): bool
    {
        static $byUser = [];
        if (!array_key_exists($userId, $byUser)) {
            $stmt = Database::pdo()->prepare("SELECT LOWER(username) FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $byUser[$userId] = in_array((string) $stmt->fetchColumn(), self::ARRIVAL_PUSH_USERNAMES, true);
        }
        return $byUser[$userId];
    }

    private static function typeToColumn(string $type): ?string
    {
        return match ($type) {
            'dm_message'                                                => 'dm_push',
            'event_message'                                             => 'event_message_push',
            'event_join'                                                => 'event_join_push',
            'new_event'                                                 => 'new_event_push',
            'new_challenge'                                             => 'new_challenge_push',
            'mention'                                                   => 'mention_push',
            // Hi answers shared in World: a like or a reply, gated like @mentions (on by default).
            'hi_answer_like', 'hi_answer_reply', 'hi_answer_react', 'hi_world_answered' => 'mention_push',
            'channel_message'                                           => 'channel_message_push',
            // @here is a "mention everyone" - gate it by mention_push (default
            // ON), NOT channel_message_push (default OFF, so it reached almost
            // nobody). Muting @mentions also mutes being @here'd.
            'city_here'                                                 => 'mention_push',
            'city_join'                                                 => 'city_join_push',
            // World channel: a genuinely-new user arrived from another city.
            // Opt-in (default OFF) so only people who want global-arrival noise
            // get it - keeps city_join (current city only) clean.
            'world_arrival'                                             => 'friend_arrival_push',
            // friend_request_received + friend_request_accepted are the new
            // request-flow types; friend_added is kept as a legacy alias so
            // historical rows from before the refactor still display correctly.
            'friend_request_received',
            'friend_request_accepted',
            'friend_added'                                              => 'friend_request_push',
            'vibe_received'                                             => 'vibe_received_push',
            'profile_view'                                              => 'profile_view_push',
            'topic_message'                                             => 'topic_reply_push',
            'new_topic'                                                 => 'new_topic_push',
            // Hangout join-request flow: notify participants of a request, and
            // notify the requester when accepted. Both gated by one pref.
            'join_request',
            'join_request_accepted'                                     => 'join_request_push',
            // Admin-triggered broadcasts (from /admin/push). Default-on so
            // users get product announcements unless they opt out.
            'admin_announcement'                                        => 'admin_announcement_push',
            'photo_comment'                                             => 'comment_push',
            'photo_mention'                                             => 'mention_push',
            // V6 game and likes toggles
            'daily_vote'                                                => 'like_push',
            'daily_result'                                              => 'results_push',
            'daily_rank'                                                => 'rank_push',
            // Scoring v2: seasons and rewards follow the ranks toggle.
            'daily_season_ending', 'daily_season_result', 'daily_perfect_week',
            'daily_friend_joined', 'daily_crew_bonus', 'daily_friend_signed_up' => 'rank_push',
            'daily_local_pass'                                          => 'stamp_push',
            // Friends today and streaks (2026-12-23): one switch, "Friends' photos and streaks".
            'friend_posted', 'friend_posted_group', 'friend_nudge', 'friend_streaks_ending', 'friend_stamp' => 'friend_photo_push',
            default                                                     => null,
        };
    }

    private static function prefDefaults(): array
    {
        return [
            'dm_push'              => true,
            'event_message_push'   => true,
            'event_join_push'      => false,
            'new_event_push'       => true,
            'new_challenge_push'   => true,
            'mention_push'         => true,
            'channel_message_push' => false,
            'city_join_push'       => false,
            'world_arrival_push'   => false,
            'friend_arrival_push'  => true,
            'friend_request_push'  => true,
            'vibe_received_push'   => true,
            'profile_view_push'    => true,
            'topic_reply_push'     => true,
            'new_topic_push'       => false,
            'join_request_push'    => true,
            'admin_announcement_push' => true,
            'daily_challenge_push' => true,
            'comment_push'         => true,
            'like_push'            => true,
            'results_push'         => true,
            'rank_push'            => true,
            'stamp_push'           => true,
            'reminder_push'        => true,
            'friend_photo_push'    => true,
        ];
    }

    /** Whether $userId wants $type (callers that write with createUnchecked check it first). */
    public static function enabledFor(string $userId, string $type): bool
    {
        return self::isEnabledForUser($userId, $type);
    }

    private static function isEnabledForUser(string $userId, string $type): bool
    {
        $col = self::typeToColumn($type);
        if ($col === null) return true;

        $defaults = self::prefDefaults();
        try {
            $stmt = Database::pdo()->prepare(
                "SELECT {$col} FROM notification_preferences WHERE user_id = ?"
            );
            $stmt->execute([$userId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return $row ? (bool) $row[$col] : ($defaults[$col] ?? true);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Batch-load notification preferences for multiple users - 1 query instead of N.
     * Returns [ userId => bool ] indicating whether the given type is enabled for each user.
     */
    private static function batchIsEnabled(array $userIds, string $type): array
    {
        $col = self::typeToColumn($type);
        if ($col === null) {
            // Unknown type - always enabled for everyone
            return array_fill_keys($userIds, true);
        }

        $defaults = self::prefDefaults();
        $default  = $defaults[$col] ?? true;

        if (empty($userIds)) return [];

        try {
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));
            $stmt = Database::pdo()->prepare(
                "SELECT user_id, {$col} AS enabled FROM notification_preferences WHERE user_id IN ({$placeholders})"
            );
            $stmt->execute($userIds);
            $rows = array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'enabled', 'user_id');
        } catch (\Throwable) {
            // On DB error, default to enabled so notifications aren't silently dropped
            return array_fill_keys($userIds, true);
        }

        $result = [];
        foreach ($userIds as $uid) {
            $result[$uid] = isset($rows[$uid]) ? (bool) $rows[$uid] : $default;
        }
        return $result;
    }

    // Per-request cache so a user who gets several notifications in one request
    // (e.g. channel_message + mention) is only looked up once.
    private static array $localeCache = [];

    /** Recipient's UI language (en/fr/vi). Defaults to 'en' on miss/error. */
    private static function userLocale(string $userId): string
    {
        if (isset(self::$localeCache[$userId])) return self::$localeCache[$userId];
        try {
            $stmt = Database::pdo()->prepare("SELECT locale FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $loc = $stmt->fetchColumn();
        } catch (\Throwable) {
            $loc = false;
        }
        return self::$localeCache[$userId] = ($loc ?: 'en');
    }

    /** Batch-load locales for a fan-out - 1 query instead of N. Returns [uid => locale]. */
    private static function batchLocale(array $userIds): array
    {
        if (empty($userIds)) return [];
        try {
            $ph   = implode(',', array_fill(0, count($userIds), '?'));
            $stmt = Database::pdo()->prepare("SELECT id, locale FROM users WHERE id IN ({$ph})");
            $stmt->execute($userIds);
            $rows = array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'locale', 'id');
        } catch (\Throwable) {
            $rows = [];
        }
        $out = [];
        foreach ($userIds as $uid) {
            $out[$uid] = self::$localeCache[$uid] = ($rows[$uid] ?? 'en');
        }
        return $out;
    }

    private static function pushUrl(string $type, array $data): string
    {
        return match ($type) {
            'dm_message'                      => '/conversations',
            'event_message', 'event_join',
            'new_event'                       => isset($data['eventId']) ? "/event/{$data['eventId']}" : '/',
            'new_challenge',
            'campaign_challenge'              => isset($data['challengeId']) ? "/challenge/{$data['challengeId']}" : '/',
            // Mention deep-links to the message's context: challenge, Hi plan
            // (event), Hi now (topic), or - for a city/world mention (channelId +
            // scope, no per-message route) - the app home / current city chat.
            'mention'                         => isset($data['challengeId']) ? "/challenge/{$data['challengeId']}"
                                                : (isset($data['eventId']) ? "/event/{$data['eventId']}"
                                                : (isset($data['topicId']) ? "/topic/{$data['topicId']}" : '/')),
            'channel_message', 'city_join'    => '/',
            'friend_request_received'         => '/friend-requests',
            'friend_request_accepted'         => isset($data['accepterUserId']) ? "/user/{$data['accepterUserId']}" : '/me',
            // Legacy friend_added rows (pre-refactor) keep deep-linking to the
            // adder's profile so old notifications still work after upgrade.
            'friend_added'                    => isset($data['senderUserId']) ? "/user/{$data['senderUserId']}" : '/notifications',
            'vibe_received'                   => '/me',
            // "Your photo was removed" (PhotoRemovedNotify, 2026-12-21): the Photo rules page.
            'daily_photo_removed'             => '/photo-rules',
            'daily_photo_restored'            => isset($data['proofId']) ? "/p/{$data['proofId']}" : '/notifications',
            // A comment on a Daily photo: its public page (the web opens the comments there).
            'photo_comment', 'photo_mention'  => isset($data['proofId']) ? "/p/{$data['proofId']}" : '/notifications',
            'profile_view'                    => isset($data['viewerId']) ? "/user/{$data['viewerId']}" : '/notifications',
            'topic_message', 'new_topic',
            'join_request', 'join_request_accepted' => isset($data['topicId']) ? "/topic/{$data['topicId']}" : '/',
            // Admin broadcasts can include a custom deepLink; falls back to
            // the notifications screen so the row is at least viewable.
            'admin_announcement'              => $data['deepLink'] ?? '/notifications',
            // The Launch Season is live (ContestNotify, to its Notify-me taps): the Prize screen.
            'contest_live'                    => $data['deepLink'] ?? '/contest-prize',
            // The winner is announced (ContestNotify, to the participants, 2026-12-09): the Trip tab.
            'contest_results'                 => $data['deepLink'] ?? '/contest',
            // The teaser's answer is out (ContestNotify, to the "I'm in" taps, 2026-12-10): the Trip tab.
            'contest_reveal'                  => $data['deepLink'] ?? '/trip',
            // Tap → open the challenge. Push action buttons (Accept / Ignore)
            // close the loop on the invitation directly without the user
            // having to land in the app.
            'challenge_invitation'            => isset($data['challengeId']) ? "/challenge/{$data['challengeId']}" : '/notifications',
            // Cross-city heads-up - tap lands the user on the challenge so
            // they can decide whether to take it on.
            'challenge_international_target'  => isset($data['challengeId']) ? "/challenge/{$data['challengeId']}" : '/(tabs)/now',
            // New message in a challenge channel - fan-out to creator,
            // active takers, and explicit spectators. Tap lands in the
            // challenge chat just like an event message lands in the
            // event chat.
            'challenge_message'               => isset($data['challengeId']) ? "/challenge/{$data['challengeId']}" : '/notifications',
            // Group result reveal (winner picked / presence validated) - tap
            // opens the challenge; the ChallengeResultLaunchGate surfaces the
            // role-specific reveal modal off the unread notification's data.
            'challenge_group_result_photo',
            'challenge_group_result_meet'     => isset($data['challengeId']) ? "/challenge/{$data['challengeId']}" : '/notifications',
            'challenge_group_join'            => isset($data['challengeId']) ? "/challenge/{$data['challengeId']}" : '/notifications',
            default                           => '/',
        };
    }

    private static function pushTag(string $type, array $data): string
    {
        return match ($type) {
            'dm_message'              => 'dm-'           . ($data['conversationId'] ?? 'dm'),
            'event_message',
            'event_join'              => 'event-'         . ($data['eventId'] ?? 'event'),
            'new_event'               => 'new-event-'     . ($data['eventId'] ?? 'event'),
            'mention'                 => 'mention-'       . ($data['messageId'] ?? 'm'),
            'channel_message'         => 'channel-'       . ($data['channelId'] ?? 'city'),
            'city_join'               => 'cityjoin-'      . ($data['channelId'] ?? 'city'),
            'friend_request_received' => 'friend-req-'    . ($data['senderUserId'] ?? 'user'),
            'friend_request_accepted' => 'friend-acc-'    . ($data['accepterUserId'] ?? 'user'),
            'friend_added'            => 'friend-'        . ($data['senderUserId'] ?? 'user'),
            'vibe_received'           => 'vibe-'          . ($data['actorId'] ?? 'user'),
            'profile_view'            => 'profile-view-'  . ($data['viewerId'] ?? 'user'),
            'topic_message'           => 'topic-'         . ($data['topicId'] ?? 'topic'),
            'new_topic'               => 'new-topic-'     . ($data['topicId'] ?? 'topic'),
            'join_request'            => 'joinreq-'       . ($data['requestId'] ?? 'r'),
            'join_request_accepted'   => 'joinacc-'       . ($data['topicId'] ?? 'topic'),
            'admin_announcement'      => 'admin-'         . ($data['broadcastId'] ?? 'b'),
            'challenge_invitation'    => 'chinv-'         . ($data['invitationId'] ?? 'x'),
            // Tag per (challenge, conversation) so a burst of messages
            // collapses into one push group on the device (mirrors how
            // dm_message / event_message tag by their channel).
            'challenge_message'       => 'chmsg-'        . ($data['challengeId'] ?? 'c'),
            'challenge_group_result_photo',
            'challenge_group_result_meet' => 'chresult-' . ($data['challengeId'] ?? 'c'),
            'challenge_group_join'    => 'chjoin-'       . ($data['challengeId'] ?? 'c'),
            default                   => 'hilads-' . $type,
        };
    }

    // ── Bell vs envelope split ────────────────────────────────────────────────
    //
    // The bell icon's badge / list / mark-all action is for "general" activity:
    // friend requests, vibes, profile views, pulses, event-roster activity, etc.
    // DM / event-chat / city-channel-chat notifications are tracked separately
    // by the envelope icon (its unread comes from conversation_participants
    // last_read_at + the per-event chat unread state on the client). Listing
    // those rows in the bell would double-count them and inflate the badge.
    //
    // Centralised here so listForUser / unreadCount / markAllRead all stay in
    // sync - adding a new "envelope-only" type only requires editing this list.
    private const BELL_EXCLUDED_TYPES = ['dm_message', 'event_message', 'channel_message', 'challenge_message'];

    private static function bellExclusionSql(): string
    {
        // Inlined - types are hardcoded constants, no injection surface.
        $quoted = array_map(fn($t) => "'" . $t . "'", self::BELL_EXCLUDED_TYPES);
        // V6: worldwide arrivals only from friends ("New arrival in Omaha" for a
        // Saigon player was noise); older rows without the flag stay out too.
        return 'type NOT IN (' . implode(',', $quoted) . ")"
            . " AND (type <> 'world_arrival' OR data->>'friend' = 'true')"
            . self::hiddenActorSql();
    }

    /**
     * The review, demo and test accounts (HiddenAccounts, 2026-12-26): rows they caused stay out of a player's bell,
     * counts and "While you were away", the ones written before the gate in createUnchecked included. Applied to every
     * reader (a hidden account's own bell just loses rows from other hidden accounts: nothing a real player made).
     */
    private static function hiddenActorSql(): string
    {
        if (!class_exists('HiddenAccounts') || !HiddenAccounts::ids()) return '';
        $actor = "coalesce(data->>'actorId', data->>'senderUserId', data->>'voterId', data->>'viewerId', data->>'friendId', data->>'accepterUserId')";
        return " AND NOT coalesce($actor = ANY('" . HiddenAccounts::pgArray() . "'::text[]), false)";
    }

    // ── Read ──────────────────────────────────────────────────────────────────

    public static function listForUser(string $userId, int $limit = 50, int $offset = 0): array
    {
        $exclude = self::bellExclusionSql();
        $stmt = Database::pdo()->prepare("
            SELECT id, user_id, type, title, body, data::text, is_read,
                   to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at
            FROM notifications
            WHERE user_id = ? AND $exclude
            ORDER BY created_at DESC
            LIMIT ?
            OFFSET ?
        ");
        $stmt->execute([$userId, $limit, $offset]);
        return array_map([self::class, 'normalise'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public static function unreadCount(string $userId): int
    {
        $exclude = self::bellExclusionSql();
        $stmt = Database::pdo()->prepare("
            SELECT COUNT(*) FROM notifications
            WHERE user_id = ? AND is_read = FALSE AND $exclude
        ");
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    // ── Mark read ─────────────────────────────────────────────────────────────

    public static function markRead(string $userId, array $ids): void
    {
        if (empty($ids)) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([$userId], array_map('intval', $ids));
        Database::pdo()->prepare("
            UPDATE notifications SET is_read = TRUE
            WHERE user_id = ? AND id IN ($placeholders) AND is_read = FALSE
        ")->execute($params);
    }

    public static function markAllRead(string $userId): void
    {
        // Only marks bell-visible rows. DM/event/channel chat notifications are
        // tracked separately by the envelope icon and their read state is
        // governed by per-conversation / per-event last_read_at, not by this
        // table - touching them here would silently break the envelope's badge.
        $exclude = self::bellExclusionSql();
        Database::pdo()->prepare("
            UPDATE notifications SET is_read = TRUE
            WHERE user_id = ? AND is_read = FALSE AND $exclude
        ")->execute([$userId]);
    }

    // ── V6 inbox: categories, grouping, seen / unread / delete ────────────────

    /**
     * The inbox, newest first: similar rows within a day folded into one item
     * ("Lan and 3 others liked your photo"), with actors (max 3), count, object,
     * deep link. $categories: filter (empty = all); $unseenOnly: what the user
     * hasn't seen yet ("While you were away"). Cursor: "createdAt|id" of the
     * last row read. Needs the V6 columns (migrate.php).
     * Returns {items, nextCursor}.
     */
    public static function inbox(string $userId, array $categories = [], ?string $cursor = null, int $limit = 30,
                                 bool $unseenOnly = false, array $blockedUserIds = [], array $types = []): array
    {
        $where = ['user_id = ?', self::bellExclusionSql()];
        $args  = [$userId];
        if ($types !== []) {
            $where[] = 'type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
            array_push($args, ...$types);
        }
        $categories = array_values(array_intersect($categories, NotificationCategory::ALL));
        if ($categories !== []) {
            $where[] = 'category IN (' . implode(',', array_fill(0, count($categories), '?')) . ')';
            array_push($args, ...$categories);
        }
        if ($unseenOnly) {
            $where[] = 'seen_at IS NULL AND is_read = FALSE';
        }
        if ($cursor !== null && preg_match('/^(\d{4}-\d\d-\d\dT[\d:.]+Z)\|(\d+)$/', $cursor, $m)) {
            $where[] = '(created_at, id) < (?::timestamptz, ?)';
            array_push($args, $m[1], (int) $m[2]);
        }
        // Enough raw rows for $limit items once grouped.
        $stmt = Database::pdo()->prepare("
            SELECT id, type, category, title, body, data::text AS data, is_read, seen_at IS NOT NULL AS seen,
                   to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS created_at,
                   extract(epoch FROM created_at)::bigint AS ts
            FROM notifications
            WHERE " . implode(' AND ', $where) . "
            ORDER BY created_at DESC, id DESC
            LIMIT " . (int) min(400, $limit * 8) . "
        ");
        $stmt->execute($args);
        $rows    = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $blocked = array_flip($blockedUserIds);

        $items = [];
        $open  = [];   // type|groupKey => index in $items
        $last  = null; // the last row read (the cursor)
        $full  = false;
        foreach ($rows as $r) {
            $data = json_decode($r['data'] ?? '{}', true) ?: [];
            [$actorId, $actorName] = NotificationCategory::actor($data);
            $gk    = NotificationCategory::groupKey($r['type'], $data);
            $key   = $gk !== null ? $r['type'] . '|' . $gk : null;
            $joins = $key !== null && isset($open[$key])
                && $items[$open[$key]]['ts'] - (int) $r['ts'] <= NotificationCategory::GROUP_WINDOW_SECONDS;
            // A full page stops before the row that would start a new item (the next page starts there).
            if (!$joins && count($items) >= $limit) { $full = true; break; }
            $last = $r;
            if ($actorId !== null && isset($blocked[$actorId])) continue;
            if ($joins) {
                $it = &$items[$open[$key]];
                $it['ids'][] = (int) $r['id'];
                $it['read']  = $it['read'] && DailyProofRepository::bool($r['is_read']);
                $it['seen']  = $it['seen'] && DailyProofRepository::bool($r['seen']);
                if ($actorName !== null && !isset($it['actorKeys'][$actorId ?? $actorName])) {
                    $it['actorKeys'][$actorId ?? $actorName] = true;
                    $it['actors'][] = ['id' => $actorId, 'name' => $actorName];
                }
                unset($it);
                continue;
            }
            if ($key !== null) $open[$key] = count($items);
            $items[] = [
                'id'        => (int) $r['id'],
                'ids'       => [(int) $r['id']],
                'category'  => $r['category'] ?: NotificationCategory::of($r['type']),
                'type'      => $r['type'],
                'title'     => $r['title'],
                'body'      => $r['body'],
                'data'      => $data,
                'actors'    => $actorName !== null ? [['id' => $actorId, 'name' => $actorName]] : [],
                'actorKeys' => $actorName !== null ? [($actorId ?? $actorName) => true] : [],
                'deep_link' => NotificationCategory::deepLink($r['type'], $data),
                'created_at' => $r['created_at'],
                'ts'        => (int) $r['ts'],
                'read'      => DailyProofRepository::bool($r['is_read']),
                'seen'      => DailyProofRepository::bool($r['seen']),
            ];
        }

        // Actor avatars and photo thumbnails, one query each.
        $userIds = $proofIds = [];
        foreach ($items as $it) {
            foreach ($it['actors'] as $a) if ($a['id'] !== null) $userIds[$a['id']] = true;
            if (!empty($it['data']['proofId'])) $proofIds[(string) $it['data']['proofId']] = true;
        }
        $avatars = $thumbs = [];
        if ($userIds !== []) {
            $ids  = array_keys($userIds);
            $stmt = Database::pdo()->prepare('SELECT id, profile_photo_url FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $u) $avatars[$u['id']] = R2Uploader::thumbProxy($u['profile_photo_url'] ?? null);
        }
        if ($proofIds !== []) {
            $ids  = array_keys($proofIds);
            $stmt = Database::pdo()->prepare('SELECT id, photo_url FROM daily_proofs WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $p) $thumbs[$p['id']] = R2Uploader::thumbProxy($p['photo_url'] ?? null);
        }

        // A city named by its id only (Local Pass rows written before 2026-12-03 had no cityName): its name, one query.
        $cityIds = [];
        foreach ($items as $it) {
            if (empty($it['data']['cityName']) && !empty($it['data']['cityId']) && str_starts_with($it['type'], 'daily_')) $cityIds[(string) $it['data']['cityId']] = true;
        }
        $cityNames = [];
        if ($cityIds !== []) {
            $ids  = array_keys($cityIds);
            $stmt = Database::pdo()->prepare('SELECT id::text AS id, name FROM channels WHERE id::text IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $ch) $cityNames[$ch['id']] = $ch['name'];
        }

        $out = [];
        foreach ($items as $it) {
            $d = $it['data'];
            if (empty($d['cityName']) && isset($d['cityId'], $cityNames[(string) $d['cityId']])) $d['cityName'] = $cityNames[(string) $d['cityId']];
            $object = null;
            if (!empty($d['proofId'])) {
                $object = ['kind' => 'photo', 'id' => (string) $d['proofId'], 'date' => $d['date'] ?? null,
                           'thumbUrl' => $thumbs[(string) $d['proofId']] ?? ($d['photoThumb'] ?? null)];
            } elseif (!empty($d['eventId']) || !empty($d['topicId'])) {
                $object = ['kind' => 'plan', 'id' => (string) ($d['eventId'] ?? $d['topicId']),
                           'title' => $d['eventTitle'] ?? $d['topicTitle'] ?? null];
            } elseif (!empty($d['date']) && str_starts_with($it['type'], 'daily_')) {
                $object = ['kind' => 'challenge', 'date' => (string) $d['date']];
            }
            $actors = array_map(static fn(array $a): array => $a + ['photoUrl' => $a['id'] !== null ? ($avatars[$a['id']] ?? null) : null], $it['actors']);
            $out[] = [
                'id'         => $it['id'],
                'ids'        => $it['ids'],
                'category'   => $it['category'],
                'type'       => $it['type'],
                'title'      => $it['title'],
                'body'       => $it['body'],
                'data'       => $d,
                'actors'     => array_slice($actors, 0, 3),
                'count'      => max(count($it['actors']), count($it['ids'])),
                'object'     => $object,
                'deep_link'  => $it['deep_link'],
                'created_at' => $it['created_at'],
                'read'       => $it['read'],
                'seen'       => $it['seen'],
            ];
        }
        $more = $full || count($rows) >= min(400, $limit * 8);
        return [
            'items'      => $out,
            'nextCursor' => $more && $last !== null ? $last['created_at'] . '|' . $last['id'] : null,
        ];
    }

    /** Unread rows per category, and unseen ones (the bell, the tab badges, the filters). */
    public static function counts(string $userId): array
    {
        $unread = array_fill_keys(NotificationCategory::ALL, 0);
        $unseen = $unread;
        $stmt = Database::pdo()->prepare("
            SELECT category, count(*) AS unread, count(*) FILTER (WHERE seen_at IS NULL) AS unseen
            FROM notifications
            WHERE user_id = ? AND is_read = FALSE AND " . self::bellExclusionSql() . "
            GROUP BY category
        ");
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $c = in_array($r['category'], NotificationCategory::ALL, true) ? $r['category'] : NotificationCategory::HILADS;
            $unread[$c] += (int) $r['unread'];
            $unseen[$c] += (int) $r['unseen'];
        }
        // Tab badges (V6): Hi = unread chat mentions, Passport = Passport news (a new Local Pass, a season
        // medal: a dot, the tab's own; unread notifications are the bell), Ranks = results not opened yet.
        $stmt = Database::pdo()->prepare("
            SELECT count(*) FILTER (WHERE type IN ('mention', 'city_here')) AS chat,
                   count(*) FILTER (WHERE type = 'daily_local_pass'
                                       OR (type = 'daily_season_result' AND data->>'variant' = 'medal')) AS passport,
                   count(*) FILTER (WHERE type IN ('daily_result', 'daily_rank')) AS ranks
            FROM notifications
            WHERE user_id = ? AND is_read = FALSE
              AND type IN ('mention', 'city_here', 'daily_local_pass', 'daily_season_result', 'daily_result', 'daily_rank')
        ");
        $stmt->execute([$userId]);
        $b = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $badges = ['chat' => (int) ($b['chat'] ?? 0), 'passport' => (int) ($b['passport'] ?? 0), 'ranks' => (int) ($b['ranks'] ?? 0)];
        return ['total' => array_sum($unread), 'unread' => $unread, 'unseen' => $unseen, 'badges' => $badges];
    }

    /** Seen (not read): the "While you were away" card was dismissed. $ids or every unseen row of $categories. */
    public static function markSeen(string $userId, array $ids = [], array $categories = []): void
    {
        $ids        = array_values(array_filter(array_map('intval', $ids)));
        $categories = array_values(array_intersect($categories, NotificationCategory::ALL));
        if ($ids === [] && $categories === []) return;
        $sql  = "UPDATE notifications SET seen_at = now() WHERE user_id = ? AND seen_at IS NULL";
        $args = [$userId];
        if ($ids !== []) {
            $sql .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($args, ...$ids);
        } else {
            $sql .= ' AND category IN (' . implode(',', array_fill(0, count($categories), '?')) . ')';
            array_push($args, ...$categories);
        }
        Database::pdo()->prepare($sql)->execute($args);
    }

    /** Mark read every unread row of these types (a tab's badge, V6). */
    public static function markReadTypes(string $userId, array $types): void
    {
        $types = array_values(array_filter(array_map('strval', $types), static fn($t) => preg_match('/^[a-z_]{1,50}$/', $t)));
        if ($types === []) return;
        Database::pdo()->prepare('UPDATE notifications SET is_read = TRUE WHERE user_id = ? AND is_read = FALSE AND type IN ('
            . implode(',', array_fill(0, count($types), '?')) . ')')->execute([$userId, ...$types]);
    }

    /** Mark read every unread row of these categories ("Mark all read" on a filter, V6). */
    public static function markReadCategories(string $userId, array $categories): void
    {
        $categories = array_values(array_intersect($categories, NotificationCategory::ALL));
        if ($categories === []) return;
        Database::pdo()->prepare('UPDATE notifications SET is_read = TRUE WHERE user_id = ? AND is_read = FALSE AND '
            . self::bellExclusionSql() . ' AND category IN (' . implode(',', array_fill(0, count($categories), '?')) . ')')
            ->execute([$userId, ...$categories]);
    }

    /** Back to unread (swipe right on a read row). */
    public static function markUnread(string $userId, array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) return;
        Database::pdo()->prepare('UPDATE notifications SET is_read = FALSE WHERE user_id = ? AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')')->execute([$userId, ...$ids]);
    }

    /** Delete rows from the user's inbox (swipe left). */
    public static function deleteFor(string $userId, array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) return;
        Database::pdo()->prepare('DELETE FROM notifications WHERE user_id = ? AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')')->execute([$userId, ...$ids]);
    }

    // ── Bulk notification helpers ─────────────────────────────────────────────

    /**
     * Notify all registered participants of an event, excluding one user.
     * Used when a new message arrives in an event chat.
     */
    public static function notifyEventParticipants(
        string  $eventId,
        ?string $excludeUserId,
        string  $type,
        string  $title,
        ?string $body,
        array   $data,
        array   $excludeUserIds = []
    ): void {
        // CAST(? AS text) tells Postgres the type of the nullable param so it
        // can resolve $2 even when the value is NULL (avoids "indeterminate datatype").
        $stmt = Database::pdo()->prepare("
            SELECT DISTINCT user_id FROM event_participants
            WHERE channel_id = ?
              AND user_id IS NOT NULL
              AND (CAST(? AS text) IS NULL OR user_id::text != CAST(? AS text))
        ");
        $stmt->execute([$eventId, $excludeUserId, $excludeUserId]);
        $userIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if (!empty($excludeUserIds)) $userIds = array_values(array_diff($userIds, $excludeUserIds));
        if (empty($userIds)) return;

        // Batch-load preferences + locales - 1 query each regardless of count
        $enabled = self::batchIsEnabled($userIds, $type);
        $locales = self::batchLocale($userIds);
        foreach ($userIds as $uid) {
            if ($enabled[$uid] ?? true) {
                self::createUnchecked($uid, $type, $title, $body, $data, $locales[$uid] ?? 'en');
            }
        }
    }

    /**
     * Notify everyone watching a challenge's chat - creator + active takers +
     * explicit spectators - when a new message lands. Mirrors
     * notifyEventParticipants for events, gated by the per-(challenge, user)
     * preference written by the in-channel toggle pill.
     *
     * Recipient set is the UNION of:
     *   - creator                          (channel_challenges.created_by)
     *   - active takers                    (challenge_acceptances where phase <> 'rejected')
     *   - explicit joiners / spectators    (challenge_participants where user_id IS NOT NULL)
     *   - anyone who has TALKED here       (messages where user_id IS NOT NULL)
     *
     * The last leg is what makes a spectator "involved": public challenges let
     * any registered user post WITHOUT a challenge_participants row (the
     * isParticipant gate only fires on non-public visibility), so people who
     * had a whole conversation in the channel were getting zero pushes. If you
     * spoke here, you follow the thread. Rides idx_messages_channel_type_time.
     *
     * Per-channel toggle: challenge_participants.notification_preference. 'off'
     * suppresses; anything else (default 'milestones', 'all') allows the push.
     * Users without a participation row default to enabled - important for the
     * creator (who never gets a row written for them) and for active takers
     * whose acceptance landed before they had a chance to toggle anything.
     */
    public static function notifyChallengeChannelMessage(
        string  $challengeId,
        ?string $excludeUserId,
        string  $type,
        string  $title,
        ?string $body,
        array   $data,
        array   $excludeUserIds = []
    ): void {
        // One round-trip: list every distinct user_id in any of the four
        // roles whose challenge_participants.notification_preference is not
        // 'off'. LEFT JOIN so a missing row falls back to the default via
        // COALESCE. $challengeId is bound five times - once for the
        // participants JOIN and once per UNION leg.
        $stmt = Database::pdo()->prepare("
            SELECT DISTINCT u.id
            FROM users u
            LEFT JOIN challenge_participants cp
              ON cp.channel_id = ? AND cp.user_id = u.id
            WHERE u.deleted_at IS NULL
              AND u.id IN (
                  SELECT created_by FROM channel_challenges
                  WHERE channel_id = ? AND created_by IS NOT NULL
                  UNION
                  SELECT acceptor_user_id FROM challenge_acceptances
                  WHERE challenge_id = ? AND phase <> 'rejected' AND acceptor_user_id IS NOT NULL
                  UNION
                  SELECT user_id FROM challenge_participants
                  WHERE channel_id = ? AND user_id IS NOT NULL
                  UNION
                  SELECT user_id FROM messages
                  WHERE channel_id = ? AND user_id IS NOT NULL
                    AND type IN ('text', 'image')
              )
              AND COALESCE(cp.notification_preference, 'milestones') <> 'off'
              AND (CAST(? AS text) IS NULL OR u.id::text != CAST(? AS text))
        ");
        $stmt->execute([
            $challengeId, $challengeId, $challengeId, $challengeId, $challengeId,
            $excludeUserId, $excludeUserId,
        ]);
        $userIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if (!empty($excludeUserIds)) $userIds = array_values(array_diff($userIds, $excludeUserIds));
        if (empty($userIds)) return;

        // batchIsEnabled is a no-op for 'challenge_message' (no typeToColumn
        // entry → null → enabled for everyone). Per-channel preference above
        // is the only gate for this type.
        $enabled = self::batchIsEnabled($userIds, $type);
        $locales = self::batchLocale($userIds);
        foreach ($userIds as $uid) {
            if ($enabled[$uid] ?? true) {
                self::createUnchecked($uid, $type, $title, $body, $data, $locales[$uid] ?? 'en');
            }
        }
    }

    /**
     * Notify all registered acceptors of a challenge, excluding one user.
     * Used when the creator validates the challenge (fan-out to acceptors).
     *
     * Reads from challenge_acceptances (the new model - one row per take-on).
     * The legacy challenge_participants table is no longer the source of truth
     * for take-on relationships; reading it here meant nobody got a push when
     * the creator marked the challenge accomplished.
     */
    public static function notifyChallengeParticipants(
        string  $challengeId,
        ?string $excludeUserId,
        string  $type,
        string  $title,
        ?string $body,
        array   $data,
        array   $excludeUserIds = []
    ): void {
        $stmt = Database::pdo()->prepare("
            SELECT DISTINCT acceptor_user_id AS user_id
            FROM challenge_acceptances
            WHERE challenge_id = ?
              AND acceptor_user_id IS NOT NULL
              AND phase <> 'rejected'
              AND (CAST(? AS text) IS NULL OR acceptor_user_id::text != CAST(? AS text))
        ");
        $stmt->execute([$challengeId, $excludeUserId, $excludeUserId]);
        $userIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if (!empty($excludeUserIds)) $userIds = array_values(array_diff($userIds, $excludeUserIds));
        if (empty($userIds)) return;

        $enabled = self::batchIsEnabled($userIds, $type);
        $locales = self::batchLocale($userIds);
        foreach ($userIds as $uid) {
            if ($enabled[$uid] ?? true) {
                self::createUnchecked($uid, $type, $title, $body, $data, $locales[$uid] ?? 'en');
            }
        }
    }

    /**
     * One "group result reveal" notification to a single participant: push +
     * bell + the data the reveal modal reads. The title/body CONCEAL the outcome
     * ("tap to see"); the winner and the recipient's OWN role/points live in
     * $data for the modal. Always enabled (typeToColumn default → null). Caller
     * loops every participant with role-specific $data. $format = 'photo'|'meet'.
     */
    public static function notifyGroupResult(
        string $userId,
        string $challengeId,
        string $format,
        string $challengerName,
        array  $data,
        bool   $push = true
    ): void {
        $type  = $format === 'meet' ? 'challenge_group_result_meet' : 'challenge_group_result_photo';
        $title = $format === 'meet'
            ? "{$challengerName} validated the meet"
            : "{$challengerName} chose the winning photo";
        // Lead the body with the challenge name so the recipient knows WHICH
        // challenge resolved (was missing - just said "Tap to see who won").
        $ctitle = isset($data['challengeTitle']) ? trim((string) $data['challengeTitle']) : '';
        $tail   = $format === 'meet' ? 'Tap to see how it went' : 'Tap to see who won';
        $body   = $ctitle !== '' ? "{$ctitle} · {$tail}" : $tail;
        // $push=false for the actor (host) - they get the modal directly, no push.
        self::create($userId, $type, $title, $body, array_merge($data, [
            'challengeId'    => $challengeId,
            'challengerName' => $challengerName,
            'name'           => $challengerName,   // {name} fallback for NotificationI18n
            'title'          => $ctitle,           // {title} for NotificationI18n bodies
        ]), $push);
    }

    /**
     * Notify registered users associated with a city channel, excluding one user.
     *
     * Recipient set depends on $type:
     *
     *   - 'new_event' / 'city_join': users whose current_city_id matches, active
     *     in the last 30 days. current_city_id is the canonical membership signal
     *     (the user's current/last city), so this reaches city members even when
     *     their app is closed - the whole point of a push. Mirrors how an event
     *     owner is notified of a join regardless of being online. Rate-limited to
     *     1 per (user, city) per 10 min.
     *
     *   - Anything else: users with a presence heartbeat in the last 3 minutes.
     *     Appropriate for transient signals like 'channel_message' where you
     *     only want to ping users actively engaged in the channel right now.
     */
    // "Someone arrived" re-notification cooldown for the SAME arriver (keyed
    // u:<userId> / g:<guestId> per city). Within this window a returning person
    // re-announces NOTHING - no feed "just landed" line, no in-app notification,
    // no push. A foreground/reconnect/quick-return all land inside it. Different
    // arrivers are NOT affected by this (each has its own key); they're throttled
    // only by the lighter per-recipient window in notifyCityOnlineUsers. Tune here.
    private const ARRIVAL_COOLDOWN_SECONDS = 3600; // 1 hour (same arriver, per city)

    // Cap the city-wide push fan-out (city_join / new_event) to the N most
    // recently-active city members. Bounds the per-arrival work - which runs
    // IN-REQUEST on non-FPM (see deploy notes) - so a large/active city can't
    // pin a worker with an unbounded synchronous push loop. Members past the cap
    // (the most dormant tail) don't get this push. Tune here.
    private const CITY_PUSH_FANOUT_CAP = 200;

    /**
     * Emit a genuine city arrival across BOTH surfaces - the feed "X just landed"
     * system message AND the "Someone arrived" push - behind a SINGLE atomic
     * cooldown claim, so the two can never duplicate or diverge. This is the ONLY
     * entry point the join/bootstrap paths should use for arrivals.
     *
     * $arriverUserId - the arriver's registered id, or null. Lean bootstrap (web)
     *   skips auth so it arrives null here; we resolve it from guest_id so the
     *   arriver is reliably excluded from their own push.
     *
     * The feed message is a channel message everyone polls; the arriver's own
     * client self-filters it so they never see their own arrival line.
     */
    public static function emitCityArrival(
        int     $channelId,
        ?string $arriverUserId,
        string  $arriverGuestId,
        string  $arriverNickname,
        ?string $cityName,
        ?string $how = null,
        ?string $net = null
    ): void {
        $cityChannelId = 'city_' . $channelId;
        // A data-centre / cloud / proxy network (the web's /api/geo verdict, sent as net=dc): no person lives there
        // (link previewers, headless crawlers, rotating proxies). No arrival: no feed line, no push, not counted.
        if ($net === 'dc') {
            return;
        }

        // Resolve the arriver's registered id when the caller didn't (lean path),
        // so self-exclusion works and the cooldown keys on a stable identity.
        // The arriver's account comes only from a live session (the caller's, else this request's: the web's lean
        // bootstrap skips auth). Never from a guest id alone (2026-12-01): a logged-out browser that still held an old
        // account's guest id showed up in Arrivals as that account, touched its last-seen and links, and told its
        // friends it had arrived. The guest-id lookup now only keeps the device's owner out of their own push.
        if ($arriverUserId === null && class_exists('AuthService')) {
            $arriverUserId = AuthService::currentUser()['id'] ?? null;
        }
        $pushExcludeUserId = $arriverUserId;
        if ($pushExcludeUserId === null && $arriverGuestId !== '') {
            $stmt = Database::pdo()->prepare("SELECT id FROM users WHERE guest_id = ?");
            $stmt->execute([$arriverGuestId]);
            $pushExcludeUserId = $stmt->fetchColumn() ?: null;
        }

        // Crawlers (by User-Agent) and bot accounts: their reads still work (POST /bootstrap
        // upstream already wrote presence), we just don't want them to
        // generate the visible noise of an arrival - no feed "X just landed"
        // line, no WS broadcast, no city-wide push fan-out. Check both the
        // resolved user_id and the nickname so a guest-mode bot is caught too.
        if (Request::isBot() || BotAccountService::isBotUserId($pushExcludeUserId) || BotAccountService::isBotNickname($arriverNickname)
            || (class_exists('HiddenAccounts') && HiddenAccounts::is($pushExcludeUserId))) {
            return;
        }
        $arriverKey = $arriverUserId !== null ? ('u:' . $arriverUserId) : ('g:' . $arriverGuestId);

        // Single genuine-arrival gate for BOTH surfaces. Atomic + DB-backed, so it
        // holds across PHP-FPM workers and even if both join paths fire for one
        // arrival: only the first claim inside the cooldown window emits anything.
        $fresh = self::tryMarkArrival($arriverKey, $cityChannelId, self::ARRIVAL_COOLDOWN_SECONDS);

        // ALWAYS-on nickname gate as a secondary lock. Catches the cross-device /
        // lean-mode case for registered users: web /bootstrap in lean mode skips
        // AuthService::currentUser(), so $arriverUserId is null at the call site;
        // emitCityArrival then falls back to a `SELECT users WHERE guest_id = ?`,
        // which only matches if the request's guest_id equals the one stamped on
        // users at signup. A registered user on a different device (different
        // guest_id) falls through to arriverKey = 'g:<newGuestId>' - a brand-new
        // primary key that the 1h gate has never seen, so it fires even though
        // the same person arrived an hour earlier on another device under
        // 'u:<userId>'. The nickname gate (now run unconditionally) catches that
        // collision because the user's displayed nickname is the same in both
        // calls, locking them into the same secondary row.
        //
        // Edge cost: two distinct accounts choosing the SAME display nickname
        // arriving within the same hour - one of their arrival pings is muted.
        // Auto-generated handles (kitty_3-style) are unique per account so this
        // never happens for them; for hand-picked display names it's rare and the
        // worst-case symptom is a missed feed line, not over-spam.
        $nick = mb_strtolower(trim($arriverNickname));
        if ($nick !== '') {
            $nameFresh = self::tryMarkArrival('nm:' . $nick, $cityChannelId, self::ARRIVAL_COOLDOWN_SECONDS);
            $fresh = $fresh && $nameFresh;
        }

        if (!$fresh) {
            return;
        }

        // Feed system message ("X just landed"). Others see it; the arriver's own
        // client self-filters it. One per genuine arrival (gated above).
        try {
            // Origin country from Cloudflare's CF-IPCountry header (free) so the
            // BO can show where an arriving guest is connecting from.
            $country = Request::country();
            // Placed "by IP" in a city of another country than the one this very request comes from: the IP lookup
            // and the join came from two different connections (a rotating proxy, a VPN switching exits). Kept, but
            // flagged: Admin › Arrivals says so and the dashboard doesn't count it (2026-11-30, BR guest → New York).
            $flag = null;
            if ($how === 'ip' && $country !== null) {
                $cityCc = CityRepository::findById($channelId)['country'] ?? null;
                if (is_string($cityCc) && $cityCc !== '' && strtoupper($cityCc) !== $country) {
                    $flag = 'ip_mismatch';
                }
            }
            $joinMsg = MessageRepository::addJoinEvent($channelId, $arriverGuestId, $arriverNickname, $arriverUserId, $country, Request::ip(), Request::platform(), $how, $flag);
            // The owner's push for a new arrival (Admin › Arrivals, off by default; internal and flagged never).
            if (class_exists('ArrivalAlerts')) {
                ArrivalAlerts::record($arriverUserId, $arriverGuestId, $arriverNickname, $cityName ?? (CityRepository::findById($channelId)['name'] ?? null), Request::platform(), $flag);
            }
            // Arrival avatar for the live row, same as the fetched ones carry -
            // without it a real-time arrival showed a letter avatar in the
            // arrivals sheet until the feed was refetched.
            $joinMsgWrap = [$joinMsg];
            MessageRepository::attachJoinAvatars($joinMsgWrap);
            $joinMsg = $joinMsgWrap[0];
            // Broadcast over WS so clients already in the city see the line live.
            // Without this the join row is only written to the DB and appears for
            // others on their NEXT fetch (app restart) - chat messages broadcast,
            // arrivals didn't.
            self::broadcastMessageToWs($channelId, $joinMsg);
        } catch (\Throwable $e) {
            error_log('[arrival] join feed write/broadcast failed: ' . $e->getMessage());
        }

        // ── World: announce a genuinely-new user's arrival (throttled) ──────────
        // First time we ever see this guest, capped globally per day (default 10),
        // so World gains cold-start density without spam. Best-effort.
        try {
            if (!WorldRepository::hasNewUserForGuest($arriverGuestId)
                && WorldRepository::newUserCountToday() < 10) {
                $cityName = CityRepository::findById($channelId)['name'] ?? null;
                if ($cityName) {
                    WorldRepository::emitSystem('new_user',
                        "{$arriverNickname}: {$cityName}",
                        ['guest_id' => $arriverGuestId, 'nickname' => $arriverNickname, 'city' => $cityName]);
                }
            }
        } catch (\Throwable $e) {
            error_log('[world] new_user hook failed (non-fatal): ' . $e->getMessage());
        }

        // V6: friends anywhere hear that a friend landed (not the whole world:
        // "New arrival in Omaha" for a Saigon player was noise). Members of the
        // city get the city push below instead.
        // Only a real move (2026-12-10): reopening the app at home ('saved') or browsing a city ('picked')
        // told friends "X just landed in <their own city>" every day, and a browsed Kolkata became
        // "bigfatbison just landed in Kolkata" for a Berlin player.
        if ($arriverUserId !== null && $cityName && self::isRealMove($arriverUserId, $channelId, $how)) {
            self::notifyWorldArrival($arriverUserId, $arriverNickname, $cityName, $cityChannelId);
        }

        // Push to opted-in city members, excluding the arriver. The Hilads name
        // ("Saigon"), other locales get theirs from NotificationI18n.
        self::notifyCityOnlineUsers(
            $cityChannelId,
            $pushExcludeUserId,
            'city_join',
            'Someone arrived in ' . ($cityName ? CityNames::short($cityName) : 'your city'),
            $arriverNickname . ' just landed',
            ['channelId' => $cityChannelId, 'arriverName' => $arriverNickname, 'cityName' => $cityName ?? 'your city'],
        );
    }

    /** How recent a GPS change of the account's city must be to count as this arrival. */
    private const REAL_MOVE_WINDOW_SECONDS = 900;

    /** Reads what the rule needs (the account's city row, the city's and the request's country) and applies it. */
    private static function isRealMove(string $userId, int $channelId, ?string $how): bool
    {
        if ($how !== 'gps') return false; // the cheap no first: no query for reopens and picks
        try {
            $stmt = Database::pdo()->prepare("
                SELECT current_city_id, pending_city_id,
                       EXTRACT(EPOCH FROM current_city_set_at)::bigint AS set_at
                FROM users WHERE id = ?
            ");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('[arrival] real-move check failed: ' . $e->getMessage());
            return false;
        }
        if (!$row) return false;
        $cityCc = CityRepository::findById($channelId)['country'] ?? null;
        return self::realMoveRule($how, Request::country(), is_string($cityCc) ? $cityCc : null, 'city_' . $channelId, $row, time());
    }

    /**
     * A friend "landed" only when GPS put them in a new city (2026-12-10):
     * - the join comes from a GPS fix ($how 'gps'): never a reopen ('saved'), a browsed city ('picked'),
     *   a link or an IP guess;
     * - the request's IP country is the city's, when both are known (a VPN, a rotating proxy);
     * - and GPS just changed the account's here-city to this one (/location/resolve replaced a guess,
     *   current_city_set_at within the window), or GPS saw them here while their city is still
     *   elsewhere (pending_city_id: the "Switch?" sheet accepted, the app joins before POST /me/city).
     *
     * @param array{current_city_id: ?string, pending_city_id: ?string, set_at: int|string|null} $user
     */
    public static function realMoveRule(?string $how, ?string $ipCountry, ?string $cityCountry, string $cityChannelId, array $user, int $now): bool
    {
        if ($how !== 'gps') return false;
        if ($ipCountry !== null && $ipCountry !== '' && $cityCountry !== null && $cityCountry !== ''
            && strtoupper($ipCountry) !== strtoupper($cityCountry)) {
            return false;
        }
        $current = $user['current_city_id'] ?? null;
        $setAt   = isset($user['set_at']) ? (int) $user['set_at'] : null;
        if ($current === $cityChannelId) {
            return $setAt !== null && $setAt >= $now - self::REAL_MOVE_WINDOW_SECONDS;
        }
        return ($user['pending_city_id'] ?? null) === $cityChannelId;
    }

    /**
     * Atomic "claim the arrival slot" for (arriver, city). Returns true exactly once
     * per cooldown window - concurrent join requests race here, only one wins.
     * Backed by the DB (not APCu) so the cooldown survives across PHP-FPM workers
     * and APCu being disabled; this is the server-side source of truth.
     */
    private static function tryMarkArrival(string $arriverKey, string $channelId, int $cooldownSeconds): bool
    {
        $stmt = Database::pdo()->prepare("
            INSERT INTO arrival_cooldown (arriver_key, channel_id, last_notified_at)
            VALUES (?, ?, now())
            ON CONFLICT (arriver_key, channel_id) DO UPDATE SET last_notified_at = now()
                WHERE arrival_cooldown.last_notified_at < now() - (? || ' seconds')::interval
            RETURNING 1
        ");
        $stmt->execute([$arriverKey, $channelId, (string) $cooldownSeconds]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Atomic per-(viewer, target) cooldown for "viewed your profile" notifications.
     * Returns true at most once per $cooldownSeconds (default 10 min). Reuses the
     * race-free arrival_cooldown gate, so rapid/duplicate profile fetches can't
     * fan out a burst of bell rows + pushes - the prior SELECT-then-insert dedup
     * could be raced by deferred concurrent requests. Keys are namespaced
     * (pv:/u:) so they never collide with city-arrival keys.
     */
    public static function shouldNotifyProfileView(string $viewerId, string $targetId, int $cooldownSeconds = 600): bool
    {
        return self::tryMarkArrival('pv:' . $viewerId, 'u:' . $targetId, $cooldownSeconds);
    }

    /**
     * Fire-and-forget: push a message into a city room via the WS server so
     * clients already in the room render it live. Mirrors the API's
     * broadcastMessageToWs (routes/api.php), including the internal token -
     * $channelId MUST be the integer city id so the WS server keys the city room.
     */
    private static function broadcastMessageToWs(int|string $channelId, array $message): void
    {
        $wsUrl   = rtrim(getenv('WS_INTERNAL_URL') ?: 'http://localhost:8082', '/');
        $token   = getenv('WS_INTERNAL_TOKEN') ?: '';
        $payload = json_encode(['channelId' => $channelId, 'message' => $message]);

        $headers = "Content-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\n";
        if ($token !== '') {
            $headers .= "X-Internal-Token: {$token}\r\n";
        }

        $ctx = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => $headers,
            'content'       => $payload,
            'timeout'       => 2,
            'ignore_errors' => true,
        ]]);

        if (@file_get_contents($wsUrl . '/broadcast/message', false, $ctx) === false) {
            $err = error_get_last();
            error_log('[arrival] ws broadcast failed: ' . ($err['message'] ?? 'unknown'));
        }
    }

    public static function notifyCityOnlineUsers(
        string  $cityChannelId,
        ?string $excludeUserId,
        string  $type,
        string  $title,
        ?string $body,
        array   $data,
        array   $excludeUserIds = []
    ): void {
        // city_join targets city *members* (current_city_id), not just whoever is
        // online this minute - a user wants "someone arrived in my city" for the
        // city they belong to whether or not the app is open right now.
        //
        // challenge_international_target follows the same model: it's the
        // cross-city heads-up fired to everyone whose current_city_id matches
        // the target city when a creator in city A targets city B.
        $useCurrentCity = $type === 'new_event'
                       || $type === 'new_challenge'
                       || $type === 'city_join'
                       || $type === 'challenge_international_target'
                       // @here: tag every active member of the city, not just
                       // whoever is online this minute.
                       || $type === 'city_here';

        $cap = self::CITY_PUSH_FANOUT_CAP;
        if ($type === 'city_here') {
            // @here = EVERYONE in the city: active members (current_city_id) UNION
            // whoever is present in the channel right now. The union matters -
            // a traveller chatting here whose current_city_id points to their
            // home city is "here" too and must get tagged, but wouldn't match
            // the members-only query.
            // No location-confirmation TTL here (unlike the arrival fan-out):
            // @here is a deliberate, rate-limited, capped tag, so reach EVERY
            // member of the city - even one whose location wasn't re-confirmed
            // recently - plus whoever is present right now. Ordered by recency
            // so the cap keeps the most-active members.
            $stmt = Database::pdo()->prepare("
                SELECT m.id FROM (
                    SELECT u.id, u.current_city_last_confirmed_at AS srt
                    FROM users u
                    WHERE u.current_city_id = :cc
                      AND u.deleted_at IS NULL
                    UNION
                    SELECT u.id, now() AS srt
                    FROM presence p
                    JOIN users u ON (u.id = p.user_id OR u.guest_id = p.guest_id)
                    WHERE p.channel_id = :cc
                      AND p.last_seen_at > now() - interval '3 minutes'
                      AND u.deleted_at IS NULL
                ) m
                WHERE (CAST(:ex AS text) IS NULL OR m.id::text != CAST(:ex AS text))
                GROUP BY m.id
                ORDER BY MAX(m.srt) DESC NULLS LAST
                LIMIT {$cap}
            ");
            $stmt->execute([':cc' => $cityChannelId, ':ex' => $excludeUserId]);
            $userIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            if (!empty($excludeUserIds)) $userIds = array_values(array_diff($userIds, $excludeUserIds));
            error_log('[@here] city=' . $cityChannelId . ' sender=' . ($excludeUserId ?? 'null') . ' recipients=' . count($userIds));
            if (empty($userIds)) return;
            $enabled = self::batchIsEnabled($userIds, $type);
            $locales = self::batchLocale($userIds);
            foreach ($userIds as $uid) {
                if (!($enabled[$uid] ?? true)) continue;
                $rlKey = "notif:{$type}:{$uid}:{$cityChannelId}";
                if (!RateLimiter::allow($rlKey, 1, 600)) continue;
                self::createUnchecked($uid, $type, $title, $body, $data, $locales[$uid] ?? 'en');
            }
            return;
        }
        if ($useCurrentCity) {
            // current_city_last_confirmed_at TTL: 30 days. Users who haven't
            // had a positive location signal in that window are excluded so
            // we don't push to dormant accounts whose city is just remembered
            // from an old visit.
            $stmt = Database::pdo()->prepare("
                SELECT u.id FROM users u
                WHERE u.current_city_id = ?
                  AND u.current_city_last_confirmed_at > now() - interval '30 days'
                  AND u.deleted_at IS NULL
                  AND (CAST(? AS text) IS NULL OR u.id::text != CAST(? AS text))
                ORDER BY u.current_city_last_confirmed_at DESC NULLS LAST
                LIMIT {$cap}
            ");
        } else {
            // Resolve the registered user behind each live presence row. Two links,
            // because neither alone is reliable:
            //   • p.user_id   - stamped on the row at join/bootstrap (see
            //                   PresenceRepository::stampUser). The dependable link
            //                   for multi-device accounts.
            //   • p.guest_id  - fallback for rows not yet stamped. NOT reliable on
            //                   its own: users.guest_id holds a single (often stale)
            //                   value while a user's presence guest_id drifts across
            //                   devices, so a guest_id-only match misses them.
            // Matching presence.user_id directly used to return zero recipients
            // (the column was never written), silently disabling city_join /
            // channel_message pushes entirely.
            $stmt = Database::pdo()->prepare("
                SELECT DISTINCT u.id
                FROM presence p
                JOIN users u ON (u.id = p.user_id OR u.guest_id = p.guest_id)
                WHERE p.channel_id = ?
                  AND p.last_seen_at > now() - interval '3 minutes'
                  AND u.deleted_at IS NULL
                  AND (CAST(? AS text) IS NULL OR u.id::text != CAST(? AS text))
            ");
        }
        $stmt->execute([$cityChannelId, $excludeUserId, $excludeUserId]);
        $userIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if (!empty($excludeUserIds)) $userIds = array_values(array_diff($userIds, $excludeUserIds));
        if (empty($userIds)) return;

        // Batch-load preferences + locales - 1 query each regardless of recipient count
        $enabled = self::batchIsEnabled($userIds, $type);
        $locales = self::batchLocale($userIds);
        foreach ($userIds as $uid) {
            if (!($enabled[$uid] ?? true)) continue;

            // Rate limit per (recipient, city, type) - this is the DIFFERENT-arriver
            // floor. city_join arrivals fire near-real-time (1 per 5s) so distinct
            // people arriving seconds apart each surface a notification + push; the
            // heavier new_event stays at 10 min so event creators can't spam.
            // challenge_international_target rides the same 10-min window - a
            // creator with a fresh challenge shouldn't be able to ping the same
            // user twice in quick succession even by editing + re-creating.
            // MobilePushService applies the same per-type window to native push.
            if ($useCurrentCity) {
                $window = $type === 'city_join' ? 5 : 600;
                $rlKey  = "notif:{$type}:{$uid}:{$cityChannelId}";
                if (!RateLimiter::allow($rlKey, 1, $window)) continue;
            }

            self::createUnchecked($uid, $type, $title, $body, $data, $locales[$uid] ?? 'en');
        }
    }

    /**
     * A friend landed in a city (V6): their friends hear it wherever they are,
     * except members of that city (they get the city_join push, which takes
     * priority). Gated by friend_arrival_push (default on). One per friend,
     * city and day (dedupe key). Best-effort; never throws.
     */
    public static function notifyWorldArrival(
        ?string $arriverUserId,
        string  $arriverNickname,
        string  $cityName,
        ?string $arriverCityChannelId = null
    ): void {
        if ($arriverUserId === null) return;
        try {
            $cap  = self::CITY_PUSH_FANOUT_CAP;
            $stmt = Database::pdo()->prepare("
                SELECT u.id
                FROM user_friends f
                JOIN users u ON u.id = f.friend_id
                LEFT JOIN notification_preferences np ON np.user_id = u.id
                WHERE f.user_id = ?
                  AND u.deleted_at IS NULL
                  AND COALESCE(np.friend_arrival_push, true)
                  AND (CAST(? AS text) IS NULL OR u.current_city_id IS DISTINCT FROM CAST(? AS text))
                ORDER BY u.current_city_last_confirmed_at DESC NULLS LAST
                LIMIT {$cap}
            ");
            try {
                $stmt->execute([$arriverUserId, $arriverCityChannelId, $arriverCityChannelId]);
            } catch (\PDOException $e) {
                if ($e->getCode() !== '42703') throw $e;
                return;   // before the V6 migration (no friend_arrival_push): nobody, as V6 wants
            }
            $userIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            if (empty($userIds)) return;

            $city  = CityNames::short($cityName);
            $title = 'A friend landed';
            $body  = $arriverNickname . ' just landed in ' . $city;
            $data  = ['scope' => 'world', 'friend' => true, 'actorId' => $arriverUserId,
                      'nickname' => $arriverNickname, 'cityName' => $cityName, 'channelId' => $arriverCityChannelId];

            $locales = self::batchLocale($userIds);
            foreach ($userIds as $uid) {
                if (!RateLimiter::allow("notif:world_arrival:{$uid}", 1, 300)) continue;
                self::createUnchecked($uid, 'world_arrival', $title, $body, $data, $locales[$uid] ?? 'en');
            }
        } catch (\Throwable $e) {
            error_log('[world] notifyWorldArrival failed (non-fatal): ' . $e->getMessage());
        }
    }

    /**
     * Notify all registered subscribers of a topic, excluding one user (the sender).
     * Subscribers are added automatically when a user creates or messages in a topic.
     */
    public static function notifyTopicSubscribers(
        string  $topicId,
        ?string $excludeUserId,
        string  $type,
        string  $title,
        ?string $body,
        array   $data,
        array   $excludeUserIds = []
    ): void {
        $stmt = Database::pdo()->prepare("
            SELECT user_id FROM topic_subscriptions
            WHERE topic_id = ?
              AND (CAST(? AS text) IS NULL OR user_id::text != CAST(? AS text))
        ");
        $stmt->execute([$topicId, $excludeUserId, $excludeUserId]);
        $userIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if (!empty($excludeUserIds)) $userIds = array_values(array_diff($userIds, $excludeUserIds));
        if (empty($userIds)) return;

        // Batch-load preferences + locales - 1 query each regardless of subscriber count
        $enabled = self::batchIsEnabled($userIds, $type);
        $locales = self::batchLocale($userIds);
        foreach ($userIds as $uid) {
            if ($enabled[$uid] ?? true) {
                self::createUnchecked($uid, $type, $title, $body, $data, $locales[$uid] ?? 'en');
            }
        }
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private static function normalise(array $row): array
    {
        $row['id']      = (int) $row['id'];
        $row['is_read'] = (bool) $row['is_read'];
        $row['data']    = json_decode($row['data'] ?? '{}', true) ?? [];
        return $row;
    }
}
