<?php

declare(strict_types=1);

/**
 * MobilePushService - delivers push notifications to native (iOS/Android) devices
 * via the Expo Push Notifications API.
 *
 * Architecture:
 *   NotificationRepository::create()
 *     → MobilePushService::send()       ← this file
 *     → PushService::send()             ← existing web-push (VAPID)
 *
 * Anti-noise rules:
 *   event_join  - max 1 push per (user, event) per 5 minutes
 *   new_event   - max 1 push per (user, city channel) per 1 hour
 *   dm_message  - no cooldown (each message is relevant)
 *   event_message - no cooldown
 *
 * Token lifecycle:
 *   - Tokens stored in mobile_push_tokens table (one row per device)
 *   - DeviceNotRegistered response → token deleted automatically
 */
class MobilePushService
{
    private const EXPO_PUSH_URL = 'https://exp.host/--/api/v2/push/send';

    // Expo accepts up to 100 messages per HTTP request. We queue every message
    // built during a request and flush them in 100-message batches at shutdown,
    // so a fan-out to N recipients costs ~ceil(messages/100) HTTP calls instead
    // of N - critical on non-FPM where this runs in-request (see deploy notes).
    private const EXPO_BATCH_SIZE = 100;
    private const EXPO_RECEIPTS_URL = 'https://exp.host/--/api/v2/push/getReceipts';
    /** @var array<int, array{message: array, token: string}> */
    private static array $queue = [];
    private static bool $flushRegistered = false;

    /** Map notification type → notification_preferences column */
    private static function prefColumn(string $type): ?string
    {
        return match ($type) {
            'dm_message'      => 'dm_push',
            'event_message'   => 'event_message_push',
            'event_join'      => 'event_join_push',
            'new_event'       => 'new_event_push',
            'mention'         => 'mention_push',
            'channel_message' => 'channel_message_push',
            'city_here'       => 'mention_push',
            'city_join'       => 'city_join_push',
            'world_arrival'   => 'friend_arrival_push',
            'vibe_received'   => 'vibe_received_push',
            'profile_view'    => 'profile_view_push',
            'topic_message'   => 'topic_reply_push',
            'new_topic'       => 'new_topic_push',
            // Comments on Daily photos (PhotoCommentNotify).
            'photo_comment'   => 'comment_push',
            'photo_mention'   => 'mention_push',
            default           => null,
        };
    }

    /** Anti-noise cooldown in seconds (0 = no cooldown) */
    private static function cooldownSeconds(string $type): int
    {
        return match ($type) {
            'dm_message'      => 5,     // 5s - one push per conversation (same sender) per recipient
            'event_message'   => 5,     // 5s - one push per event (any sender) per recipient
            'channel_message' => 5,     // 5s - one push per city channel (any sender) per recipient
            'city_here'       => 600,   // 10 min - @here can't be spammed at recipients
            'event_join'      => 300,   // 5 min - avoid bursts when many people join
            'new_event'       => 3600,  // 1 hour - city events should not spam
            'city_join'       => 5,     // 5s - different-arriver floor; same-arriver 1h gate is upstream (NotificationRepository)
            'world_arrival'   => 300,   // 5 min - opt-in global arrivals, keep it calm
            'topic_message'   => 120,   // 2 min - prevents burst spam on active topics
            default           => 0,
        };
    }

    /** Extract the deduplication ref ID for cooldown checks */
    private static function refId(string $type, array $data): string
    {
        return match ($type) {
            'dm_message'                   => $data['conversationId'] ?? '',
            'event_message',
            'event_join'                   => $data['eventId'] ?? '',
            'new_event',
            'channel_message',
            'city_here',
            'city_join'                    => $data['channelId'] ?? '',
            // Friend-request types dedupe per pair so a sender can't burst
            // pushes by tapping Add → cancel → Add → cancel.
            'friend_request_received',
            'friend_added'                 => $data['senderUserId'] ?? '',
            'friend_request_accepted'      => $data['accepterUserId'] ?? '',
            'profile_view'                 => $data['viewerId'] ?? '',
            'topic_message',
            'new_topic'                    => $data['topicId'] ?? '',
            default                        => '',
        };
    }

    /**
     * Send a native push to all registered devices for $userId.
     *
     * Respects notification preferences and anti-noise cooldowns.
     * All errors are swallowed - in-app notification is already persisted.
     */
    /** Rare, one-off pushes that must show now (normal priority ones may be held by Android). */
    private const HIGH_PRIORITY_TYPES = ['hilads_poll', 'admin_announcement'];

    public static function send(
        string  $userId,
        string  $type,
        string  $title,
        ?string $body,
        array   $data = []
    ): void {
        try {
            error_log("[push-send] recipient=$userId type=$type title=" . json_encode($title));

            // 1. Check user preference for this notification type
            $prefCol = self::prefColumn($type);
            $prefs   = null;
            if ($prefCol !== null) {
                $prefs = NotificationPreferencesRepository::get($userId);
                $prefValue = $prefs[$prefCol] ?? null;
                error_log("[push-send] pref[$prefCol]=" . json_encode($prefValue) . " for user=$userId");
                if (!$prefValue) {
                    error_log("[push-send] skipping $type for user=$userId - preference disabled");
                    return;
                }
            }

            // 1b. Quiet hours (V6): the bell row is written, the phone stays quiet.
            $prefs ??= NotificationPreferencesRepository::get($userId);
            if (($prefs['quiet_start'] ?? null) !== null) {
                $local = new DateTimeImmutable('now', new DateTimeZone(DailyPushes::userTimezone($userId)));
                if (NotificationPreferencesRepository::inQuietHours($prefs, $local)) {
                    error_log("[push-send] skipping $type for user=$userId - quiet hours");
                    return;
                }
            }

            // 2. Anti-noise cooldown
            $cooldown = self::cooldownSeconds($type);
            if ($cooldown > 0) {
                $refId = self::refId($type, $data);
                if (self::isOnCooldown($userId, $type, $refId, $cooldown)) {
                    error_log("[push-send] skipping $type for user=$userId refId=$refId - on cooldown");
                    return;
                }
                self::recordDelivery($userId, $type, $refId);
            }

            // 3. Fetch registered device tokens for this user,
            //    then exclude any token that is ALSO registered under the sender's user_id.
            //    This prevents a push reaching the sender's physical device when a push
            //    token was re-assigned between accounts (e.g. two accounts on one device).
            $stmt = Database::pdo()->prepare(
                "SELECT token FROM mobile_push_tokens WHERE user_id = ?"
            );
            $stmt->execute([$userId]);
            $tokens = $stmt->fetchAll(\PDO::FETCH_COLUMN);

            $senderUserId = $data['senderUserId'] ?? null;
            if ($senderUserId !== null && $senderUserId !== $userId && !empty($tokens)) {
                $senderStmt = Database::pdo()->prepare(
                    "SELECT token FROM mobile_push_tokens WHERE user_id = ?"
                );
                $senderStmt->execute([$senderUserId]);
                $senderTokens = array_flip($senderStmt->fetchAll(\PDO::FETCH_COLUMN));
                if (!empty($senderTokens)) {
                    $before = count($tokens);
                    $tokens = array_values(array_filter($tokens, fn($t) => !isset($senderTokens[$t])));
                    if (count($tokens) < $before) {
                        error_log("[push-send] removed " . ($before - count($tokens)) . " token(s) shared with sender=$senderUserId for recipient=$userId");
                    }
                }
            }

            error_log("[push-send] found " . count($tokens) . " mobile token(s) for user=$userId"
                . (count($tokens) > 0 ? ": " . implode(", ", $tokens) : ""));

            if (empty($tokens)) {
                error_log("[push-send] no mobile tokens for user=$userId - skipping $type");
                return;
            }

            // Interactive notification category (Accept/Decline action buttons).
            // The matching category is registered client-side in push.ts. Only
            // actionable types carry one; everything else opens on tap.
            $category = match ($type) {
                'friend_request_received' => 'friend_request',
                'join_request'            => 'join_request',
                'new_event'               => 'new_event',
                'challenge_invitation'    => 'challenge_invitation',
                // A brand-new challenge you can take on straight from the push
                // ("Accept the challenge"). Cross-city target + your-city new.
                'challenge_international_target',
                'new_challenge'           => 'challenge_offer',
                // Wave 👋: "Wave back" right from the push (app push.ts registers the category).
                'wave', 'welcome'         => 'wave',
                default                   => null,
            };

            // PR35 - actionable pushes go out as heads-up (Android "high"
            // priority, iOS time-sensitive). Without this the notification
            // arrives collapsed in the system tray and the Accept / Ignore
            // buttons are hidden until the user manually expands the card -
            // the user complaint that triggered this change ("I don't see
            // the Accept CTA on the push"). High priority surfaces the
            // banner over the current screen with the action buttons
            // visible immediately.
            $isActionable = $category !== null;

            // Optional big-picture image (Android rich notification) - lets the
            // admin send a colorful, eye-catching "campaign" push. Rendered by
            // Expo/Android from the payload; no app change needed. iOS ignores it.
            $richImage = (isset($data['imageUrl']) && is_string($data['imageUrl']) && $data['imageUrl'] !== '')
                ? $data['imageUrl'] : null;

            // Daily Challenge pushes sent through here ("Local Twist picked") use the
            // Daily signature sound and Android channel on devices that can take them,
            // like the Daily push queue.
            $daily = str_starts_with($type, 'daily_') && $type !== 'daily_admin' && $type !== 'daily_moderation'
                     && class_exists('DailyPushes');
            $signature = $daily ? array_flip(self::splitForDailySound($tokens, DailyPushes::SIGNATURE_CHANNEL)[0]) : [];

            // 4. Build Expo push payload (one message per device)
            $payload = array_map(fn($token) => array_filter([
                'to'         => $token,
                'title'      => $title,
                'body'       => $body ?? '',
                'data'       => array_merge($data, ['type' => $type]),
                'sound'      => isset($signature[$token]) ? DailyPushes::SIGNATURE_SOUND : 'default',
                'channelId'  => isset($signature[$token]) ? DailyPushes::SIGNATURE_CHANNEL : 'default', // Android channels defined in push.ts
                'categoryId' => $category, // null → dropped by array_filter
                // Daily pushes are tied to a moment (the drop, the last hours): high
                // priority, or Android holds them while the phone sleeps (Doze) -
                // the 09:01 morning push of 2026-10-22 never showed, a test sent
                // to the awake phone did.
                'priority'   => $isActionable || $daily || in_array($type, self::HIGH_PRIORITY_TYPES, true) ? 'high' : null,
                // Android big-picture. On iOS, mutableContent lets the
                // Notification Service Extension download + attach the image.
                'richContent'    => $richImage !== null ? ['image' => $richImage] : null,
                'mutableContent' => $richImage !== null ? true : null,
                // iOS-only - make actionable pushes time-sensitive so the
                // system bypasses focus modes + shows the full banner.
                '_displayInForeground' => $isActionable ? true : null,
            ], fn($v) => $v !== null), $tokens);

            // 5. Queue the messages - they're POSTed to Expo in batches at
            //    shutdown (see flush()). $payload is index-aligned with $tokens.
            foreach ($tokens as $i => $token) {
                self::$queue[] = ['message' => $payload[$i], 'token' => $token];
            }
            if (!self::$flushRegistered) {
                self::$flushRegistered = true;
                register_shutdown_function([self::class, 'flush']);
            }
            error_log("[push-send] queued $type for user=$userId (" . count($tokens) . " device(s))");
        } catch (\Throwable $e) {
            error_log("[push-send] EXCEPTION for user=$userId type=$type: " . $e->getMessage() . "\n" . $e->getTraceAsString());
        }
    }

    /**
     * Split Expo tokens for a Daily push: those that can get the signature
     * sound and the Daily channel, and the others. iOS always can (a build
     * without the file plays the default sound). Android only once the app
     * declared it has that channel (mobile_push_tokens.daily_channel): Android
     * does not display a push sent to a channel the phone doesn't have.
     * Returns [signature[], plain[]].
     */
    public static function splitForDailySound(array $tokens, string $channel): array
    {
        if ($tokens === []) {
            return [[], []];
        }
        $stmt = Database::pdo()->prepare("
            SELECT token FROM mobile_push_tokens
            WHERE token = ANY (string_to_array(?, '|')) AND (platform = 'ios' OR daily_channel = ?)
        ");
        $stmt->execute([implode('|', $tokens), $channel]);
        $ok = array_flip($stmt->fetchAll(\PDO::FETCH_COLUMN));
        $signature = $plain = [];
        foreach ($tokens as $t) {
            if (isset($ok[$t])) { $signature[] = $t; } else { $plain[] = $t; }
        }
        return [$signature, $plain];
    }

    /**
     * Send directly to a list of raw Expo tokens, bypassing the per-user
     * pref/cooldown/bell machinery. Used for guest-device broadcasts (admin
     * announcements to "all app installs") where the recipient has no users
     * row, no notification_preferences, and no bell history - just a device.
     * Returns the number of tokens queued. $type lands in data.type (the app
     * routes taps on it); Daily Challenge pushes pass their own. $sound /
     * $channelId override the default sound and Android channel (the Daily
     * morning push's signature sound, V2-07).
     */
    public static function sendToTokens(
        array   $tokens,
        string  $title,
        ?string $body,
        array   $data = [],
        string  $type = 'admin_announcement',
        string  $sound = 'default',
        string  $channelId = 'default'
    ): int {
        $tokens = array_values(array_unique(array_filter(
            $tokens,
            static fn($t) => is_string($t) && str_starts_with($t, 'ExponentPushToken[')
        )));
        if (empty($tokens)) return 0;

        $richImage = (isset($data['imageUrl']) && is_string($data['imageUrl']) && $data['imageUrl'] !== '')
            ? $data['imageUrl'] : null;
        foreach ($tokens as $token) {
            $message = array_filter([
                'to'         => $token,
                'title'      => $title,
                'body'       => $body ?? '',
                'data'       => array_merge($data, ['type' => $type]),
                'sound'      => $sound,
                'channelId'  => $channelId,
                // Admin broadcasts are rare and meant to be seen now: high priority, or Android may hold them
                // (2026-12-21: the owner's test never showed at normal priority; Daily pushes, high, did).
                'priority'   => 'high',
                'richContent'    => $richImage !== null ? ['image' => $richImage] : null,
                'mutableContent' => $richImage !== null ? true : null, // iOS NSE trigger
            ], static fn($v) => $v !== null);
            self::$queue[] = ['message' => $message, 'token' => $token];
        }
        if (!self::$flushRegistered) {
            self::$flushRegistered = true;
            register_shutdown_function([self::class, 'flush']);
        }
        error_log("[push-send] queued {$type} for " . count($tokens) . ' device(s)');
        return count($tokens);
    }

    /**
     * Flush all queued Expo messages in batches of EXPO_BATCH_SIZE. Registered
     * once per request (incl. when send() is itself called from a shutdown
     * function - newly-registered shutdown fns still run). Expo returns receipts
     * in request order, so each batch maps response[i] → the i-th token for
     * DeviceNotRegistered cleanup.
     */
    public static function flush(): void
    {
        $queue = self::$queue;
        self::$queue = [];
        if (empty($queue)) return;

        try {
            foreach (array_chunk($queue, self::EXPO_BATCH_SIZE) as $chunk) {
                $messages = array_column($chunk, 'message');
                $response = self::postToExpo($messages);
                if ($response === null) {
                    error_log('[push-flush] Expo request failed for a batch of ' . count($messages));
                    continue;
                }
                $decoded = json_decode($response, true);
                // A whole-request error (HTTP 400): Expo sends no tickets. Tokens of several Expo projects
                // in one request (old or dev builds on the same account) are refused together: resend per
                // project (Expo lists the tokens of each). Any other error is logged, never dropped in silence.
                if (!is_array($decoded['data'] ?? null)) {
                    self::retryOrLog($chunk, $decoded, $response);
                    continue;
                }
                self::logTicketErrors($decoded['data']);
                self::recordTickets(array_column($chunk, 'token'), $decoded['data']);
                // Small sends (an admin test, one person's push): the ticket ids, to read Expo's delivery
                // receipts (getReceipts) when a push is accepted but never shows on the phone.
                if (count($chunk) <= 25) {
                    $ids = array_values(array_filter(array_map(static fn($t) => $t['id'] ?? null, $decoded['data'])));
                    $type = (string) ($chunk[0]['message']['data']['type'] ?? '');
                    if ($ids !== []) error_log("[push-flush] tickets $type: " . implode(',', $ids));
                }

                $invalid = [];
                foreach ($decoded['data'] as $i => $result) {
                    if (($result['status'] ?? '') === 'error'
                        && ($result['details']['error'] ?? '') === 'DeviceNotRegistered'
                        && isset($chunk[$i]['token'])) {
                        $invalid[] = $chunk[$i]['token'];
                    }
                }
                if (!empty($invalid)) {
                    $ph = implode(',', array_fill(0, count($invalid), '?'));
                    Database::pdo()
                        ->prepare("DELETE FROM mobile_push_tokens WHERE token IN ($ph)")
                        ->execute($invalid);
                }
            }
        } catch (\Throwable $e) {
            error_log('[push-flush] EXCEPTION: ' . $e->getMessage());
        }
    }

    // ── Cooldown helpers ──────────────────────────────────────────────────────

    private static function isOnCooldown(
        string $userId,
        string $type,
        string $refId,
        int    $cooldownSeconds // always a hardcoded constant - safe to interpolate
    ): bool {
        $stmt = Database::pdo()->prepare("
            SELECT 1 FROM push_delivery_log
            WHERE user_id = ? AND type = ? AND ref_id = ?
              AND sent_at > now() - interval '{$cooldownSeconds} seconds'
            LIMIT 1
        ");
        $stmt->execute([$userId, $type, $refId]);
        return (bool) $stmt->fetchColumn();
    }

    private static function recordDelivery(string $userId, string $type, string $refId): void
    {
        Database::pdo()->prepare(
            "INSERT INTO push_delivery_log (user_id, type, ref_id) VALUES (?, ?, ?)"
        )->execute([$userId, $type, $refId]);
    }

    // ── HTTP ──────────────────────────────────────────────────────────────────

    /**
     * Dead installs (2026-12-21): Google's "not registered" comes back in the delivery receipts, not in the
     * tickets, so tokens of uninstalled apps were never removed (19 of the owner's 20). Each accepted ticket is
     * kept with its token (push_receipts, migrate); checkReceipts() reads them later and deletes those tokens.
     * $tokens is index-aligned with $tickets. Never throws (before migrate: nothing kept).
     */
    private static function recordTickets(array $tokens, array $tickets): void
    {
        $rows = [];
        foreach ($tickets as $i => $t) {
            if (($t['status'] ?? '') === 'ok' && is_string($t['id'] ?? null) && is_string($tokens[$i] ?? null)) {
                $rows[] = $t['id']; $rows[] = $tokens[$i];
            }
        }
        if ($rows === []) return;
        try {
            $ph = implode(',', array_fill(0, intdiv(count($rows), 2), '(?, ?)'));
            Database::pdo()->prepare("INSERT INTO push_receipts (ticket_id, token) VALUES $ph ON CONFLICT DO NOTHING")->execute($rows);
        } catch (\Throwable $e) {
            error_log('[push-receipts] record: ' . $e->getMessage());
        }
    }

    /**
     * Called by the Daily tick (every 5 min): the receipts of tickets older than 15 minutes (Expo keeps them
     * 24 h), then deletes the tokens Google no longer knows (DeviceNotRegistered). Never throws.
     */
    public static function checkReceipts(int $limit = 3000): array
    {
        try {
            $pdo = Database::pdo();
            // Older than a day: the receipt is gone at Expo, nothing to learn.
            $pdo->exec("DELETE FROM push_receipts WHERE created_at < now() - interval '1 day'");
            $st = $pdo->prepare("SELECT ticket_id, token FROM push_receipts WHERE created_at < now() - interval '15 minutes' ORDER BY created_at LIMIT ?");
            $st->execute([$limit]);
            $byTicket = $st->fetchAll(\PDO::FETCH_KEY_PAIR);
        } catch (\Throwable $e) {
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
        if ($byTicket === []) return ['checked' => 0, 'removed' => 0];

        $dead = []; $done = [];
        foreach (array_chunk(array_keys($byTicket), 1000) as $ids) {
            $context = stream_context_create(['http' => [
                'method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content' => json_encode(['ids' => $ids]), 'timeout' => 10, 'ignore_errors' => true,
            ]]);
            $res = @file_get_contents(self::EXPO_RECEIPTS_URL, false, $context);
            $receipts = $res !== false ? (json_decode($res, true)['data'] ?? null) : null;
            if (!is_array($receipts)) {
                error_log('[push-receipts] Expo answered: ' . substr((string) $res, 0, 300));
                continue;   // kept for the next tick
            }
            foreach ($ids as $id) {
                $done[] = $id;   // a ticket without a receipt yet is retried until it is a day old
                $r = $receipts[$id] ?? null;
                if ($r === null) { array_pop($done); continue; }
                if (($r['status'] ?? '') === 'error' && ($r['details']['error'] ?? '') === 'DeviceNotRegistered') {
                    $dead[$byTicket[$id]] = true;
                }
            }
        }
        try {
            $pdo = Database::pdo();
            foreach (array_chunk(array_keys($dead), 500) as $tokens) {
                $pdo->prepare("DELETE FROM mobile_push_tokens WHERE token IN (" . implode(',', array_fill(0, count($tokens), '?')) . ")")->execute($tokens);
            }
            foreach (array_chunk($done, 1000) as $ids) {
                $pdo->prepare("DELETE FROM push_receipts WHERE ticket_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")")->execute($ids);
            }
        } catch (\Throwable $e) {
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
        if ($dead !== []) error_log('[push-receipts] removed ' . count($dead) . ' dead token(s)');
        return ['checked' => count($done), 'removed' => count($dead)];
    }

    /** A refused request: per project when Expo says the tokens are from several, else a log line. */
    private static function retryOrLog(array $chunk, mixed $decoded, string $raw): void
    {
        $errors = is_array($decoded['errors'] ?? null) ? $decoded['errors'] : [];
        foreach ($errors as $err) {
            if (($err['code'] ?? '') !== 'PUSH_TOO_MANY_EXPERIENCE_IDS' || !is_array($err['details'] ?? null)) continue;
            $byToken = [];
            foreach ($chunk as $item) $byToken[$item['token']][] = $item['message'];
            foreach ($err['details'] as $project => $tokens) {
                $messages = [];
                foreach ((array) $tokens as $t) foreach ($byToken[$t] ?? [] as $m) $messages[] = $m;
                if ($messages === []) continue;
                $res = self::postToExpo($messages);
                $dec = $res !== null ? json_decode($res, true) : null;
                if (is_array($dec['data'] ?? null)) {
                    self::logTicketErrors($dec['data']);
                    self::recordTickets(array_map(static fn($m) => $m['to'], $messages), $dec['data']);
                }
                else error_log('[push-flush] ' . $project . ': Expo refused ' . count($messages) . ' message(s): ' . substr((string) $res, 0, 300));
            }
            return;
        }
        error_log('[push-flush] Expo refused a batch of ' . count($chunk) . ': ' . substr($raw, 0, 500));
    }

    /** Tickets with status error (other than a token that is gone, cleaned up above). */
    private static function logTicketErrors(array $tickets): void
    {
        $byError = [];
        foreach ($tickets as $t) {
            if (($t['status'] ?? '') !== 'error') continue;
            $code = (string) ($t['details']['error'] ?? 'error');
            if ($code === 'DeviceNotRegistered') continue;
            $byError[$code] = ($byError[$code] ?? 0) + 1;
            $sample[$code] ??= substr((string) ($t['message'] ?? ''), 0, 200);
        }
        foreach ($byError as $code => $n) error_log("[push-flush] $n ticket(s) $code: " . ($sample[$code] ?? ''));
    }

    private static function postToExpo(array $payload): ?string
    {
        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content'       => json_encode($payload),
                'timeout'       => 2, // keep short: on non-FPM this runs in-request, per recipient
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents(self::EXPO_PUSH_URL, false, $context);
        return $result !== false ? $result : null;
    }
}
