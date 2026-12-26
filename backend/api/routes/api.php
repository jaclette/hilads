<?php

declare(strict_types=1);

// ── WS broadcast helper ───────────────────────────────────────────────────────
// Fire-and-forget: tells the WS server to push a newMessage event to room members.
// channelId: int for city channels, string (hex) for event channels.
function apiLog(string $scope, string $message, array $context = []): void
{
    $parts = [];
    foreach ($context as $key => $value) {
        if ($value === null) {
            continue;
        }
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            $parts[] = $key . '=' . $value;
        } else {
            $parts[] = $key . '=' . json_encode($value);
        }
    }

    error_log(sprintf('[%s] %s%s', $scope, $message, $parts ? ' | ' . implode(' ', $parts) : ''));
}

function apiElapsedMs(float $startedAt): int
{
    return (int) round((microtime(true) - $startedAt) * 1000);
}

function broadcastMessageToWs(int|string $channelId, array $message): void
{
    $wsUrl   = rtrim(getenv('WS_INTERNAL_URL') ?: 'http://localhost:8082', '/');
    $payload = json_encode(['channelId' => $channelId, 'message' => $message]);
    $token   = getenv('WS_INTERNAL_TOKEN') ?: '';
    $target  = $wsUrl . '/broadcast/message';

    $headers = "Content-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\n";
    if ($token !== '') {
        $headers .= "X-Internal-Token: {$token}\r\n";
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => $headers,
            'content'       => $payload,
            'timeout'       => 2,
            'ignore_errors' => true,
        ],
    ]);

    $result = @file_get_contents($target, false, $ctx);
    if ($result === false) {
        $err = error_get_last();
        error_log("[ws-broadcast] ✗ FAILED target={$target} channelId=" . json_encode($channelId) . " error=" . ($err['message'] ?? 'unknown'));
    }
}

// ── World system message emitter ──────────────────────────────────────────────
// Insert a cross-city World system message (type='system' + event subtype +
// structured payload) and broadcast it to the World room. Best-effort: a failure
// here NEVER breaks the caller (challenge accept / winner pick / arrival).
function emitWorldSystem(string $event, string $content, array $payload): void
{
    WorldRepository::emitSystem($event, $content, $payload);
}

// Resolve a 'city_<int>' channel id to its display name (null if unknown).
function worldCityName(?string $cityId): ?string
{
    if (!is_string($cityId) || !preg_match('/^city_(\d+)$/', $cityId, $m)) return null;
    $c = CityRepository::findById((int) $m[1]);
    return $c['name'] ?? null;
}

// Attach sender avatar thumbnail + identity badges INLINE to a list of messages
// (in place). Used by sub-channel message endpoints (event / topic / world) whose
// clients read these fields straight off the payload - without it, other authors
// show a letter avatar. cityChannelId=0 skips the city-specific Legend context
// (not meaningful in sub-channels); primaryBadge/mode/vibe/thumbAvatarUrl/country
// are all city-independent. One batched query regardless of message count.
function attachAuthorBadges(array &$messages): void
{
    $uids = [];
    foreach ($messages as $m) { if (!empty($m['userId'])) $uids[$m['userId']] = true; }
    $uids = array_keys($uids);
    if (!$uids) return;
    $badges = UserBadgeService::batchFull($uids, 0, '');
    foreach ($messages as &$m) {
        $uid = $m['userId'] ?? null;
        if ($uid && isset($badges[$uid])) {
            $b = $badges[$uid];
            $m['primaryBadge']   = $b['primaryBadge'];
            $m['contextBadge']   = $b['contextBadge'];
            $m['vibe']           = $b['vibe'] ?? 'chill';
            $m['mode']           = $b['mode'] ?? 'exploring';
            $m['thumbAvatarUrl'] = $b['thumbAvatarUrl'] ?? null;
            $m['country']        = $b['country'] ?? null;
        }
    }
    unset($m);
}

// ── Enrich broadcast message with sender identity ─────────────────────────────
// Attaches primaryBadge, contextBadge, mode, and vibe to a message array before
// it is broadcast over WS, so real-time recipients get the same context as
// messages loaded from history.
// contextBadge is always null here (ambassador check costs an extra query;
// the rare ambassador user still gets it on history reload).
function enrichBroadcastMessage(array $message, ?array $senderUser): array
{
    if ($senderUser !== null) {
        $message['primaryBadge'] = UserBadgeService::primaryForUser($senderUser);
        $message['mode']         = $senderUser['mode'] ?? 'exploring';
        $message['vibe']         = $senderUser['vibe'] ?? null;
    } else {
        $message['primaryBadge'] = ['key' => 'ghost', 'label' => 'Ghost'];
        $message['mode']         = null;
        $message['vibe']         = null;
    }
    $message['contextBadge'] = null;
    return $message;
}

// ── Reply snapshot helper ─────────────────────────────────────────────────────
// Looks up a message by ID and returns the snapshot fields needed to store with
// a reply. Returns null when the ID is missing or invalid (no 400 error - we
// just store a reply without a snapshot rather than blocking the send).
function resolveReplySnapshot(?string $replyToId, string $table = 'messages'): ?array
{
    if (empty($replyToId)) return null;
    $col = $table === 'conversation_messages' ? 'cm' : 'm';
    $sql = $table === 'conversation_messages'
        ? "SELECT cm.id,
                  COALESCE(u.display_name, 'Deleted user') AS nickname,
                  cm.content, cm.type
             FROM conversation_messages cm
             LEFT JOIN users u ON u.id = cm.sender_id
            WHERE cm.id = ?"
        : "SELECT m.id, m.nickname, m.content, m.type
             FROM messages m
            WHERE m.id = ?";
    $stmt = Database::pdo()->prepare($sql);
    $stmt->execute([$replyToId]);
    $row = $stmt->fetch();
    if (!$row) return null;
    return [
        'id'       => $row['id'],
        'nickname' => $row['nickname'] ?? '',
        'content'  => $row['type'] === 'image' ? '' : mb_substr((string)($row['content'] ?? ''), 0, 200),
        'type'     => $row['type'] ?? 'text',
    ];
}

// ── Broadcast helpers ─────────────────────────────────────────────────────────
// Fire-and-forget: post a payload to the WS server's internal broadcast endpoint.
// Shared by new-event and new-topic broadcasts.
function postToWs(string $path, array $payload): void
{
    $wsUrl   = rtrim(getenv('WS_INTERNAL_URL') ?: 'http://localhost:8082', '/');
    $json    = json_encode($payload);
    $token   = getenv('WS_INTERNAL_TOKEN') ?: '';
    $target  = $wsUrl . $path;

    $headers = "Content-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n";
    if ($token !== '') {
        $headers .= "X-Internal-Token: {$token}\r\n";
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => $headers,
            'content'       => $json,
            'timeout'       => 2,
            'ignore_errors' => true,
        ],
    ]);

    $result = @file_get_contents($target, false, $ctx);
    $status = isset($http_response_header) ? ($http_response_header[0] ?? 'no-header') : 'no-response';
    if ($result === false) {
        $err = error_get_last();
        error_log("[ws-broadcast] ✗ FAILED target={$target} error=" . ($err['message'] ?? 'unknown'));
    } else {
        error_log("[ws-broadcast] ✓ OK status=\"{$status}\" path={$path}");
    }
}

// channelId: integer city room key (matches WS server rooms Map).
// ── Reaction broadcast helper ─────────────────────────────────────────────────
// Fire-and-forget: pushes a reactionUpdate event to channel/conversation rooms.
function broadcastReactionToWs(int|string $channelId, string $messageId, array $reactions): void
{
    postToWs('/broadcast/reaction', [
        'channelId' => $channelId,
        'messageId' => $messageId,
        'reactions' => $reactions,
    ]);
}

function broadcastDmReactionToWs(string $conversationId, string $messageId, array $reactions): void
{
    postToWs('/broadcast/dm-reaction', [
        'conversationId' => $conversationId,
        'messageId'      => $messageId,
        'reactions'      => $reactions,
    ]);
}

// ── Edit / delete broadcast helpers ───────────────────────────────────────────
// Fire-and-forget: pushes messageEdited / messageDeleted events to channel or
// conversation rooms so all live viewers update the bubble (or render the
// "(edited)" tag / tombstone) without a refetch.

function broadcastMessageEditedToWs(int|string $channelId, string $messageId, string $content, int $editedAt): void
{
    postToWs('/broadcast/message-edited', [
        'channelId' => $channelId,
        'messageId' => $messageId,
        'content'   => $content,
        'editedAt'  => $editedAt,
    ]);
}

function broadcastMessageDeletedToWs(int|string $channelId, string $messageId, int $deletedAt): void
{
    postToWs('/broadcast/message-deleted', [
        'channelId' => $channelId,
        'messageId' => $messageId,
        'deletedAt' => $deletedAt,
    ]);
}

function broadcastDmMessageEditedToWs(string $conversationId, string $messageId, string $content, string $editedAt): void
{
    postToWs('/broadcast/dm-message-edited', [
        'conversationId' => $conversationId,
        'messageId'      => $messageId,
        'content'        => $content,
        'editedAt'       => $editedAt,
    ]);
}

function broadcastDmMessageDeletedToWs(string $conversationId, string $messageId, string $deletedAt): void
{
    postToWs('/broadcast/dm-message-deleted', [
        'conversationId' => $conversationId,
        'messageId'      => $messageId,
        'deletedAt'      => $deletedAt,
    ]);
}

// ── Hi questions shared in World (2026-12-20, HiShare) ─────────────────────────
// A just-posted answer (or a reply to a shared answer) in a city channel: marked, given its card data, sent live to
// the World chat too, and a reply tells the answer's author. Returns the message as both chats get it.
function hiShareAfterPost(array $message, array $target, ?array $sender, string $nickname, string $where, string $content): array
{
    try {
        HiShare::mark((string) $message['id'], $target, $where);
        // writtenIn: where it was typed; the app's live badge counts it on that tab only (2026-12-25).
        $rows = [$message + ['worldThread' => $target['thread'] ?? (string) $message['id'], 'writtenIn' => $where === 'world' ? 'world' : 'city']];
        HiShare::decorate($rows);
        $message = $rows[0];
        broadcastMessageToWs(WorldRepository::WORLD_ID, $message);
        if (!empty($target['thread'])) {
            HiShare::notify('reply', (string) $target['thread'], $sender['id'] ?? null, $nickname, $where, (string) $message['id'], $content);
        }
    } catch (\Throwable $e) {
        error_log('[hi-share] post: ' . $e->getMessage());
    }
    return $message;
}

// A like or a reaction on a shared answer: the other chat sees it live too; a new ❤️ tells the author.
function hiShareAfterReaction(string $messageId, string $emoji, bool $added, array $reactions, string $from, ?string $userId, ?string $guestId): void
{
    if (!HiShare::ready()) return;
    try {
        $st = Database::pdo()->prepare("SELECT channel_id, world_thread FROM messages WHERE id = ?");
        $st->execute([$messageId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || empty($r['world_thread'])) return;
        $other = $from === 'world' ? (string) $r['channel_id'] : WorldRepository::WORLD_ID;   // 'city_<n>', as the city endpoint sends it
        broadcastReactionToWs($other, $messageId, $reactions);
        if ($added && $emoji === '❤️' && $r['world_thread'] === $messageId && $userId !== null) {
            $u = UserRepository::findById($userId);
            HiShare::notify('like', $messageId, $userId, (string) (($u['username'] ?? null) ?: ($u['display_name'] ?? 'Someone')), $from);
        }
    } catch (\Throwable $e) {
        error_log('[hi-share] reaction: ' . $e->getMessage());
    }
}

// ── Reaction toggle helper ────────────────────────────────────────────────────
// Shared by channel and event reaction endpoints (both use `message_reactions` table).
// Returns ['reactions' => [...], 'added' => bool].
function toggleMessageReaction(string $messageId, string $emoji, ?string $guestId, ?string $userId): array
{
    $pdo = Database::pdo();

    if ($userId !== null) {
        // Registered user - keyed on user_id
        $stmt = $pdo->prepare("SELECT id FROM message_reactions WHERE message_id = ? AND user_id = ? AND emoji = ?");
        $stmt->execute([$messageId, $userId, $emoji]);
        $existing = $stmt->fetch();
        if ($existing) {
            $pdo->prepare("DELETE FROM message_reactions WHERE message_id = ? AND user_id = ? AND emoji = ?")->execute([$messageId, $userId, $emoji]);
            $added = false;
        } else {
            $pdo->prepare("INSERT INTO message_reactions (message_id, user_id, guest_id, emoji) VALUES (?, ?, ?, ?)")->execute([$messageId, $userId, $guestId, $emoji]);
            $added = true;
        }
    } elseif ($guestId !== null) {
        // Guest user - keyed on guest_id, no user_id row
        $stmt = $pdo->prepare("SELECT id FROM message_reactions WHERE message_id = ? AND guest_id = ? AND user_id IS NULL AND emoji = ?");
        $stmt->execute([$messageId, $guestId, $emoji]);
        $existing = $stmt->fetch();
        if ($existing) {
            $pdo->prepare("DELETE FROM message_reactions WHERE message_id = ? AND guest_id = ? AND user_id IS NULL AND emoji = ?")->execute([$messageId, $guestId, $emoji]);
            $added = false;
        } else {
            $pdo->prepare("INSERT INTO message_reactions (message_id, guest_id, emoji) VALUES (?, ?, ?)")->execute([$messageId, $guestId, $emoji]);
            $added = true;
        }
    } else {
        Response::json(['error' => 'Actor identity required (guestId or auth token)'], 400);
    }

    // Return updated reactions for this message with self flag for current actor.
    // Dynamic self-expression avoids ? IS NULL / ? IS NOT NULL - PostgreSQL native
    // prepared statements cannot infer the type of a NULL parameter with no context.
    $selfExpr   = 'FALSE';
    $selfParams = [];
    if ($userId !== null) {
        $selfExpr   = 'user_id = ?';
        $selfParams = [$userId];
    } elseif ($guestId !== null) {
        $selfExpr   = '(guest_id = ? AND user_id IS NULL)';
        $selfParams = [$guestId];
    }

    $stmt2 = $pdo->prepare("
        SELECT emoji,
               COUNT(*)               AS cnt,
               BOOL_OR({$selfExpr})   AS self_reacted
          FROM message_reactions
         WHERE message_id = ?
         GROUP BY emoji
         ORDER BY MIN(created_at) ASC
    ");
    $stmt2->execute(array_merge($selfParams, [$messageId]));

    $reactions = array_map(fn($r) => [
        'emoji' => $r['emoji'],
        'count' => (int) $r['cnt'],
        'self'  => (bool) $r['self_reacted'],
    ], $stmt2->fetchAll());

    return ['reactions' => $reactions, 'added' => $added];
}

function broadcastNewEventToWs(int $channelId, array $hiladsEvent): void
{
    error_log("[ws-broadcast] → new-event channelId={$channelId}");
    postToWs('/broadcast/new-event', ['channelId' => $channelId, 'hiladsEvent' => $hiladsEvent]);
}

function broadcastNewTopicToWs(int $channelId, array $topic): void
{
    error_log("[ws-broadcast] → new-topic channelId={$channelId} topicId=" . ($topic['id'] ?? 'null'));
    postToWs('/broadcast/new-topic', ['channelId' => $channelId, 'topic' => $topic]);
}

function broadcastNewChallengeToWs(int $channelId, array $challenge): void
{
    error_log("[ws-broadcast] → new-challenge channelId={$channelId} challengeId=" . ($challenge['id'] ?? 'null'));
    postToWs('/broadcast/new-challenge', ['channelId' => $channelId, 'challenge' => $challenge]);
}

function broadcastChallengeValidatedToWs(int $channelId, array $challenge): void
{
    error_log("[ws-broadcast] → challenge-validated channelId={$channelId} challengeId=" . ($challenge['id'] ?? 'null'));
    postToWs('/broadcast/challenge-validated', ['channelId' => $channelId, 'challenge' => $challenge]);
}

function broadcastChallengeUnvalidatedToWs(int $channelId, array $challenge): void
{
    error_log("[ws-broadcast] → challenge-unvalidated channelId={$channelId} challengeId=" . ($challenge['id'] ?? 'null'));
    postToWs('/broadcast/challenge-unvalidated', ['channelId' => $channelId, 'challenge' => $challenge]);
}

// Challenge edited (e.g. validation_method meet ⇄ photo_proof, title, type).
// Clients viewing the challenge swap the pipeline / refresh fields live.
function broadcastChallengeUpdatedToWs(int $channelId, array $challenge): void
{
    error_log("[ws-broadcast] → challenge-updated channelId={$channelId} challengeId=" . ($challenge['id'] ?? 'null'));
    postToWs('/broadcast/challenge-updated', ['channelId' => $channelId, 'challenge' => $challenge]);
}

/**
 * PR2 - challenge take-on lifecycle. Both events use the generic /broadcast/user-event
 * route on the WS server, which fans out to a single user's connected sessions.
 * No new WS routes needed for accept/cancel notifications.
 *
 * Chat messages inside the thread channel (type='challenge_thread') use the
 * existing /broadcast/message path; the WS server needs join/leave + a
 * challengeThreadRooms map to route them (PR2.B).
 */
function broadcastChallengeAcceptedToWs(string $creatorUserId, array $payload): void
{
    error_log("[ws-broadcast] → challenge-accepted target=user:{$creatorUserId} acceptanceId=" . ($payload['acceptance']['id'] ?? 'null'));
    postToWs('/broadcast/user-event', [
        'userId'  => $creatorUserId,
        'event'   => 'challenge_accepted',
        'payload' => $payload,
    ]);
}

/**
 * Per-user unread push for new event-chat messages.
 *
 * Background: the WS server enforces a single event room per socket
 * (see backend/ws/server.js handleJoinEvent's defensive auto-leave). Only
 * the user actively viewing an event channel is in its room - everyone
 * else gets nothing via the city/event broadcast lane. The mobile client
 * previously tried to join all subscribed events in a forEach loop, but
 * the server kept evicting the prior membership, so background unread
 * never worked AND each loop iteration triggered a participants_update
 * cascade to whatever room got evicted.
 *
 * Fix: stop the client loop entirely and instead push to each
 * participant's per-user channel directly from here. The user channel
 * supports multi-socket fan-out and doesn't conflict with single-room
 * event chat. Sender is excluded so they don't get a self-notify ping.
 */
function broadcastEventMessageToParticipants(string $eventId, array $message, ?string $excludeUserId): void
{
    try {
        $stmt = Database::pdo()->prepare("
            SELECT DISTINCT user_id FROM event_participants
            WHERE channel_id = ?
              AND user_id IS NOT NULL
              AND (CAST(? AS text) IS NULL OR user_id::text != CAST(? AS text))
        ");
        $stmt->execute([$eventId, $excludeUserId, $excludeUserId]);
        $userIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if (empty($userIds)) return;

        $payload = ['channelId' => $eventId, 'message' => $message];
        foreach ($userIds as $uid) {
            postToWs('/broadcast/user-event', [
                'userId'  => $uid,
                'event'   => 'newEventMessage',
                'payload' => $payload,
            ]);
        }
        error_log("[ws-broadcast] → newEventMessage event={$eventId} participants=" . count($userIds));
    } catch (\Throwable $e) {
        error_log('[ws-broadcast] newEventMessage push failed (non-fatal): ' . $e->getMessage());
    }
}

/**
 * Photo proof submitted. Emits the correctly-named `challenge_proof_submitted`
 * event (the old code reused broadcastChallengeAcceptedToWs, which hardcodes
 * 'challenge_accepted' - so the creator's pipeline updated under the wrong
 * name AND, post score-celebration wiring, that wrong name now false-triggers
 * the celebration gate). Clients subscribe to this to refresh the pipeline and
 * surface the "Review the proof" affordance live.
 */
function broadcastChallengeProofSubmittedToWs(string $targetUserId, array $payload): void
{
    error_log("[ws-broadcast] → challenge_proof_submitted target=user:{$targetUserId} acceptanceId=" . ($payload['acceptanceId'] ?? 'null'));
    postToWs('/broadcast/user-event', [
        'userId'  => $targetUserId,
        'event'   => 'challenge_proof_submitted',
        'payload' => $payload,
    ]);
}


// ── Now-feed DTO helpers ──────────────────────────────────────────────────────
// Normalize raw repository rows into a consistent FeedItem shape consumed by
// both the web app and the React Native app.
//
// Canonical fields on EVERY item:
//   kind             "event" | "topic"
//   id               string
//   title            string
//   description      string|null   (event location/venue -or- topic description)
//   created_at       int           unix timestamp
//   last_activity_at int|null      unix timestamp (null for events)
//   active_now       bool          true if live event or topic active in last 30 min
//
// Additional event-only fields:
//   event_type       string        canonical (same value as legacy "type")
//   source_type      string        canonical (same value as legacy "source")
//   type             string        kept for backward-compat web rendering
//   source           string        kept for backward-compat web rendering
//   starts_at, ends_at, expires_at, location, venue, participant_count,
//   participants_preview, is_participating, recurrence_label, guest_id, created_by, series_id
//
// Additional topic-only fields:
//   category, message_count, expires_at, city_id

function normalizeFeedEvent(array $e, int $now): array
{
    $isLive = ($e['starts_at'] ?? 0) <= $now && ($e['expires_at'] ?? 0) > $now;
    return array_merge($e, [
        'kind'             => 'event',
        // Canonical aliases - these are the field names native uses
        'event_type'       => $e['type']   ?? $e['event_type']   ?? 'other',
        'source_type'      => $e['source'] ?? $e['source_type']  ?? 'hilads',
        // Shared normalised fields
        'description'      => $e['location'] ?? $e['venue'] ?? null,
        'active_now'       => $isLive,
        'last_activity_at' => null,
        // Participation defaults so the field is always present
        'participant_count' => (int) ($e['participant_count'] ?? 0),
        'is_participating'  => (bool) ($e['is_participating']  ?? false),
    ]);
}

function normalizeFeedTopic(array $t, int $now): array
{
    $activeNow = isset($t['last_activity_at']) && $t['last_activity_at'] > ($now - 1800);
    return array_merge($t, [
        'kind'        => 'topic',
        'description' => $t['description'] ?? null,
        'active_now'  => $activeNow,
    ]);
}

// Past archive entry for a validated challenge - mirrors normalizeFeedEvent /
// normalizeFeedTopic so the /past endpoint can return a homogeneous FeedItem
// array regardless of source. Validated challenges are evergreen (no expiry),
// so active_now is always false in this archive context.
function normalizeFeedChallenge(array $c, int $now): array
{
    return array_merge($c, [
        'kind'       => 'challenge',
        'active_now' => false,
    ]);
}

// ── Conversation broadcast helper ─────────────────────────────────────────────
// Fire-and-forget: tells the WS server to push a newConversationMessage event.
function broadcastConversationMessageToWs(string $conversationId, array $message): void
{
    $wsUrl   = rtrim(getenv('WS_INTERNAL_URL') ?: 'http://localhost:8082', '/');
    $payload = json_encode(['conversationId' => $conversationId, 'message' => $message]);
    $token   = getenv('WS_INTERNAL_TOKEN') ?: '';
    $target  = $wsUrl . '/broadcast/conversation-message';

    error_log("[ws-broadcast] → target={$target} conversationId=" . substr($conversationId, 0, 8) . " token=" . ($token !== '' ? 'set' : 'none'));

    $headers = "Content-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\n";
    if ($token !== '') {
        $headers .= "X-Internal-Token: {$token}\r\n";
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => $headers,
            'content'       => $payload,
            'timeout'       => 2,
            'ignore_errors' => true,
        ],
    ]);

    $result = @file_get_contents($target, false, $ctx);
    $status = isset($http_response_header) ? ($http_response_header[0] ?? 'no-header') : 'no-response';
    if ($result === false) {
        $err = error_get_last();
        error_log("[ws-broadcast] ✗ FAILED target={$target} error=" . ($err['message'] ?? 'unknown'));
    } else {
        error_log("[ws-broadcast] ✓ OK status=\"{$status}\" body=" . substr((string)$result, 0, 100));
    }
}

// ── Per-user broadcast helper ─────────────────────────────────────────────────
// Pushes an event to every WS socket the given userId has open. Used by
// friend-request flows so the sender's profile flips state instantly when the
// receiver accepts/declines, and the receiver's inbox updates when the sender
// cancels. Fire-and-forget - failure to reach the WS server is logged but
// never fails the HTTP request.
function broadcastUserEventToWs(string $userId, string $event, array $payload = []): void
{
    postToWs('/broadcast/user-event', ['userId' => $userId, 'event' => $event, 'payload' => $payload]);
}

// Read a boolean feature flag from the environment. Truthy values: "1",
// "true", "on", "yes" (case-insensitive). Anything else (including unset)
// is falsy. Used for Phase C/D rollouts of the city-membership refactor.
function featureEnabled(string $name): bool
{
    $v = strtolower(trim((string) getenv($name)));
    return $v === '1' || $v === 'true' || $v === 'on' || $v === 'yes';
}

function enforceRateLimit(string $bucket, int $limit, int $windowSeconds, ?string $suffix = null): void
{
    $key = $bucket . '|' . Request::ip();
    if ($suffix !== null && $suffix !== '') {
        $key .= '|' . $suffix;
    }

    if (!RateLimiter::allow($key, $limit, $windowSeconds)) {
        Response::json(['error' => 'Too many requests'], 429);
    }
}

/** A push token as logs may show it (security audit M8): its first characters and length, never the whole token. */
function pushTokenForLog(string $token): string
{
    return $token === '' ? '-' : mb_substr($token, 0, 18) . '…(' . strlen($token) . ')';
}

function isValidGuestId(mixed $guestId): bool
{
    return is_string($guestId) && preg_match('/^[a-f0-9]{32}$/', $guestId) === 1;
}

function isValidSessionId(mixed $sessionId): bool
{
    return is_string($sessionId)
        && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $sessionId) === 1;
}

/**
 * Sanitize client-supplied @mentions against a context's mentionable user set.
 * $context: 'city' | 'event' | 'topic'. $dbChannelId: the messages.channel_id key
 * ('city_N', eventId, or topicId). Returns clean [{userId,offset,length}].
 */
function sanitizeMentions(mixed $raw, string $context, string $dbChannelId, string $content): array
{
    if (empty($raw) || !is_array($raw)) return [];
    $allowed = MentionService::mentionableUserIds($context, $dbChannelId);

    // Online guests are mentionable too - but only in a CITY channel and only
    // while currently present (live-only). Resolve the online-guest set lazily:
    // only when the client actually included a guest mention, so the common
    // members-only message path pays no extra presence query.
    $allowedGuests = [];
    if ($context === 'city' && preg_match('/^city_(\d+)$/', $dbChannelId, $mm)) {
        $hasGuestMention = false;
        foreach ($raw as $m) {
            if (is_array($m) && isset($m['guestId']) && is_string($m['guestId'])) { $hasGuestMention = true; break; }
        }
        if ($hasGuestMention) {
            foreach (PresenceRepository::getOnline((int) $mm[1]) as $row) {
                // Only true guests (no users row) are guest-mentionable; registered
                // users present here are mentioned via the member (userId) path.
                if (empty($row['userId']) && !empty($row['guestId'])) {
                    $allowedGuests[] = $row['guestId'];
                }
            }
        }
    }

    if (empty($allowed) && empty($allowedGuests)) return [];
    return MentionService::sanitize($raw, $allowed, strlen($content), $allowedGuests);
}

/**
 * Fire a 'mention' notification to each mentioned user - deduped by userId, author
 * excluded. NotificationRepository::create gates on the recipient's mention_push
 * pref. $data carries the deep-link context (eventId|topicId|channelId) + messageId.
 * Non-fatal: a notification failure never blocks the message response.
 */
function notifyMentions(array $mentions, ?string $senderUserId, string $title, ?string $body, array $data): void
{
    $seen = [];
    foreach ($mentions as $m) {
        $uid = $m['userId'] ?? null;
        if (!is_string($uid) || $uid === '' || $uid === $senderUserId || isset($seen[$uid])) continue;
        $seen[$uid] = true;
        try {
            NotificationRepository::create($uid, 'mention', $title, $body, array_merge($data, ['mentionedUserId' => $uid]));
        } catch (\Throwable $e) {
            error_log('[mention] notify failed for ' . $uid . ': ' . $e->getMessage());
        }
    }
}

/**
 * Distinct mentioned user IDs from a sanitized mentions array. Passed to the
 * channel-message fan-out as an exclude list so a mentioned participant gets
 * ONLY the higher-signal mention push, not also the generic channel push
 * (which carries the same body text → reads as a duplicate).
 */
function mentionUserIds(?array $mentions): array
{
    if (empty($mentions)) return [];
    $ids = [];
    foreach ($mentions as $m) {
        $uid = $m['userId'] ?? null;
        if (is_string($uid) && $uid !== '') $ids[$uid] = true;
    }
    return array_keys($ids);
}

/**
 * Block-filter helper: returns the bidirectional block ID set for a viewer,
 * formatted for fast lookup. Wraps BlockRepository::getBidirectional so route
 * handlers don't need to know about the repo.
 *
 * Returns ['user_ids' => [...], 'guest_ids' => [...]] - the IDs of every user
 * or guest the viewer has blocked OR been blocked by. Apple Guideline 1.2
 * requires mutual invisibility, so both directions are baked in.
 */
function viewerBlockSet(?string $viewerUserId, ?string $viewerGuestId): array
{
    if ($viewerUserId === null && $viewerGuestId === null) {
        return ['user_ids' => [], 'guest_ids' => []];
    }
    return BlockRepository::getBidirectional($viewerUserId, $viewerGuestId);
}

/**
 * Filter an in-memory list of items by a block set. Each item is checked
 * against $userIdKey and $guestIdKey; matches are removed.
 *
 * Filtering in PHP (rather than splicing NOT IN into every SQL query) keeps
 * the change localized and avoids parameterised-query gymnastics across
 * positional/named-param call sites. Page sizes here are O(50-100), so the
 * cost is invisible.
 */
function filterByBlocks(
    array $items,
    array $blocks,
    string $userIdKey  = 'userId',
    string $guestIdKey = 'guestId'
): array {
    $userBlocked  = array_flip($blocks['user_ids']  ?? []);
    $guestBlocked = array_flip($blocks['guest_ids'] ?? []);
    if (empty($userBlocked) && empty($guestBlocked)) {
        return $items;
    }
    return array_values(array_filter($items, static function ($item) use ($userBlocked, $guestBlocked, $userIdKey, $guestIdKey) {
        $uid = $item[$userIdKey]  ?? null;
        $gid = $item[$guestIdKey] ?? null;
        if ($uid !== null && isset($userBlocked[$uid]))  return false;
        if ($gid !== null && isset($guestBlocked[$gid])) return false;
        return true;
    }));
}

function normalizeUnixTimestamp(mixed $value): ?int
{
    if (!is_numeric($value)) {
        return null;
    }

    $timestamp = (int) $value;

    // Accept JavaScript millisecond timestamps from manual/API clients.
    if ($timestamp > 1000000000000) {
        $timestamp = (int) floor($timestamp / 1000);
    }

    return $timestamp > 0 ? $timestamp : null;
}

// ── Internal cron endpoint (Phase P3) ─────────────────────────────────────────
// Hit on a schedule by an external trigger (Render cron / uptime monitor):
//   GET /internal/run-cron?key=MIGRATION_KEY
// Idempotent + bounded. Today it auto-closes GROUP photo-proof contests 48h past
// their deadline (meet_at) that the challenger never resolved. Participation
// points were already credited at submission, so this only flips status →
// 'validated' (drops them out of the active feed); the challenger can still
// pick-winner later to release the +40 bonus. NOT for group MEET (those are
// closed by the challenger's presence validation).
$router->add('GET', '/internal/run-cron', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    if (!hash_equals($expectedKey, (string) ($_GET['key'] ?? ''))) {
        Response::json(['error' => 'Forbidden'], 403);
    }
    try {
        $stmt = Database::pdo()->prepare("
            UPDATE channel_challenges
            SET status = 'validated', validated_at = COALESCE(validated_at, now()), updated_at = now()
            WHERE challenge_format   = 'group'
              AND validation_method  = 'photo_proof'
              AND status             = 'open'
              AND meet_at IS NOT NULL
              AND meet_at < now() - interval '48 hours'
            RETURNING channel_id
        ");
        $stmt->execute();
        $closed = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        error_log('[cron] auto-closed ' . count($closed) . ' photo-proof contest(s)');

        // ── Launch Season: the one "season is live" push to its Notify-me taps ──
        try {
            if (class_exists('ContestNotify')) ContestNotify::dispatchLive();
        } catch (\Throwable $e) {
            error_log('[cron] contest live push failed: ' . $e->getMessage());
        }
        // ── Launch Season: the teaser's reveal, once, to the "I'm in" taps (2026-12-10) ──
        try {
            if (class_exists('ContestNotify')) ContestNotify::dispatchReveal();
        } catch (\Throwable $e) {
            error_log('[cron] contest reveal push failed: ' . $e->getMessage());
        }
        // ── Teaser alerts: the owner's daily digest, once a day from the chosen hour (2026-12-10) ──
        try {
            if (class_exists('TeaserAlerts')) TeaserAlerts::tick();
        } catch (\Throwable $e) {
            error_log('[cron] teaser digest failed: ' . $e->getMessage());
        }
        // ── The welcome message from @jaclette (Admin › Messages › Welcome, off by default) ──
        try {
            if (class_exists('Welcome')) Welcome::tick();
        } catch (\Throwable $e) {
            error_log('[cron] welcome failed: ' . $e->getMessage());
        }
        // ── Arrival alerts: the owner's daily digest when chosen (Admin › Arrivals, off by default) ──
        try {
            if (class_exists('ArrivalAlerts')) ArrivalAlerts::tick();
        } catch (\Throwable $e) {
            error_log('[cron] arrivals digest failed: ' . $e->getMessage());
        }
        // ── Launch Season: the winner announcement, once, to the participants (2026-12-09) ──
        try {
            if (class_exists('ContestNotify')) ContestNotify::dispatchResults();
        } catch (\Throwable $e) {
            error_log('[cron] contest results push failed: ' . $e->getMessage());
        }

        // ── Scheduled pushes: dispatch any that are now due ───────────────────
        // Atomically claim due rows (status → 'sending') so overlapping cron
        // ticks can't double-send, then dispatch each outside the claim. Isolated
        // in its own try/catch so a missing table (migration not run yet) or a
        // dispatch error never fails the whole cron.
        $pushDispatched = 0;
        try {
        $pdo = Database::pdo();
        $claim = $pdo->query("
            UPDATE scheduled_pushes
            SET status = 'sending'
            WHERE id IN (
                SELECT id FROM scheduled_pushes
                WHERE status = 'scheduled' AND send_at <= now()
                ORDER BY send_at ASC
                LIMIT 20
                FOR UPDATE SKIP LOCKED
            )
            RETURNING id, title, body, audience_type, audience_filter, deep_link, extra_data, include_guests
        ")->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($claim as $row) {
            try {
                $audienceType   = (string) $row['audience_type'];
                $audienceFilter = json_decode((string) ($row['audience_filter'] ?: '{}'), true) ?: [];
                $extra          = json_decode((string) ($row['extra_data'] ?: '{}'), true) ?: [];
                $deepLink       = ($row['deep_link'] ?? '') !== '' ? (string) $row['deep_link'] : null;
                $includeGuests  = PushBroadcastService::includesGuests($audienceType) || !empty($row['include_guests']);

                $userIds    = PushBroadcastService::resolveAudience($audienceType, $audienceFilter);
                $guestCount = $includeGuests ? count(PushBroadcastService::guestTokens($audienceType)) : 0;
                $total      = count($userIds) + $guestCount;

                if ($total > 0) {
                    $bid = PushBroadcastService::recordBroadcast(
                        'scheduler', null, (string) $row['title'], (string) $row['body'],
                        $audienceType, $audienceFilter, $deepLink, $total,
                    );
                    PushBroadcastService::dispatch($bid, $userIds, (string) $row['title'], (string) $row['body'], $deepLink, $extra);
                    if ($includeGuests) {
                        PushBroadcastService::dispatchGuestTokens($bid, (string) $row['title'], (string) $row['body'], $deepLink, $extra, $audienceType);
                    }
                } else {
                    $bid = null;
                }
                $pdo->prepare("UPDATE scheduled_pushes SET status='sent', sent_at=now(), broadcast_id=?, recipient_count=? WHERE id=?")
                    ->execute([$bid, $total, $row['id']]);
                $pushDispatched++;
            } catch (\Throwable $e) {
                $pdo->prepare("UPDATE scheduled_pushes SET status='failed', error=? WHERE id=?")
                    ->execute([substr($e->getMessage(), 0, 500), $row['id']]);
                error_log('[cron] scheduled push ' . $row['id'] . ' failed: ' . $e->getMessage());
            }
        }
        } catch (\Throwable $e) {
            // e.g. scheduled_pushes table doesn't exist yet - skip, don't 500 the cron.
            error_log('[cron] scheduled-push dispatch skipped: ' . $e->getMessage());
        }

        // ── Data retention (Retention): once a day from 03:00 UTC, after the pushes ──
        $retention = null;
        try {
            if (class_exists('Retention')) $retention = Retention::daily();
        } catch (\Throwable $e) {
            error_log('[cron] retention failed: ' . $e->getMessage());
        }

        Response::json(['ok' => true, 'photo_proof_auto_closed' => count($closed), 'scheduled_pushes_dispatched' => $pushDispatched,
                        'retention' => $retention]);
    } catch (\Throwable $e) {
        error_log('[cron] run-cron failed: ' . $e->getMessage());
        Response::json(['error' => 'cron failed'], 500);
    }
});

// GET /internal/backfill-thumbs?key=…&limit=25&offset=0
// One-time/idempotent backfill: existing uploads have a randomly-named thumb the
// client can't derive, so chat / showcase feeds load the full original. This
// generates a DETERMINISTIC thumb (thumb_<base>.jpg) for each existing image so
// the client's derived thumb URL resolves. Walk the list with offset; safe to
// re-run (skips images whose thumb already exists).
$router->add('GET', '/internal/backfill-thumbs', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) { Response::json(['error' => 'Not found'], 404); }
    if (!hash_equals($expectedKey, (string) ($_GET['key'] ?? ''))) { Response::json(['error' => 'Forbidden'], 403); }

    $limit  = max(1, min(100, (int) ($_GET['limit'] ?? 25)));
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/');
    if ($r2Base === '') { Response::json(['error' => 'R2 not configured'], 500); }

    // Distinct uploaded images across chat messages + challenge proofs.
    $stmt = Database::pdo()->prepare("
        SELECT url FROM (
            SELECT image_url AS url FROM messages         WHERE type = 'image' AND image_url IS NOT NULL
            UNION
            SELECT media_url AS url FROM challenge_proofs  WHERE media_url IS NOT NULL
        ) t
        WHERE url LIKE ? || '/%'
        ORDER BY url
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([$r2Base, $limit, $offset]);
    $urls = $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: [];

    $created = 0; $skipped = 0; $failed = 0;
    foreach ($urls as $url) {
        $file = basename(parse_url($url, PHP_URL_PATH) ?? '');
        if (!preg_match('/^([a-f0-9]{32})\.(jpe?g|png|webp)$/i', $file, $m)) { $skipped++; continue; }
        $thumbName = 'thumb_' . $m[1] . '.jpg';
        $thumbUrl  = $r2Base . '/' . $thumbName;
        // Already generated? HEAD the public URL.
        $h = @get_headers($thumbUrl, true);
        if ($h !== false && is_array($h) && strpos((string) ($h[0] ?? ''), '200') !== false) { $skipped++; continue; }
        try {
            $bytes = @file_get_contents($url);
            if ($bytes === false || $bytes === '') { $failed++; continue; }
            $srcTmp = tempnam(sys_get_temp_dir(), 'bf_src');
            file_put_contents($srcTmp, $bytes);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($srcTmp) ?: 'image/jpeg';
            $thumbTmp = ImageProcessor::generateAvatarThumbnail($srcTmp, $mime);
            @unlink($srcTmp);
            if ($thumbTmp === null) { $failed++; continue; }
            R2Uploader::put($thumbTmp, $thumbName, 'image/jpeg');
            @unlink($thumbTmp);
            $created++;
        } catch (\Throwable $e) {
            error_log('[backfill-thumbs] ' . $url . ': ' . $e->getMessage());
            $failed++;
        }
    }

    Response::json([
        'ok' => true, 'offset' => $offset, 'scanned' => count($urls),
        'created' => $created, 'skipped' => $skipped, 'failed' => $failed,
        'nextOffset' => $offset + count($urls),
        'done' => count($urls) < $limit,
    ]);
});

// ── One-shot: widen push_broadcasts.audience_type CHECK ───────────────────────
// URL-runnable mirror of the migrate.php migration so the "All app installs"
// audience ('all_installs') stops failing the CHECK constraint without needing a
// shell. Idempotent (safe to re-run). Protected by MIGRATION_KEY like the runner.
// Call: GET /internal/fix-push-audience?key=YOUR_KEY
$router->add('GET', '/internal/fix-push-audience', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) Response::json(['error' => 'Not found'], 404);
    if (!hash_equals($expectedKey, $_GET['key'] ?? '')) Response::json(['error' => 'Forbidden'], 403);

    $pdo = Database::pdo();
    $pdo->exec("ALTER TABLE push_broadcasts DROP CONSTRAINT IF EXISTS push_broadcasts_audience_type_check");
    $pdo->exec("ALTER TABLE push_broadcasts ADD CONSTRAINT push_broadcasts_audience_type_check CHECK (audience_type IN ('all','all_installs','city','user','test','old_app'))");
    Response::json(['ok' => true, 'message' => "push_broadcasts.audience_type now allows 'all_installs' and 'old_app' - retry the push."]);
});

// ── Internal migration endpoint ───────────────────────────────────────────────
// TEMPORARY - disable by removing MIGRATION_KEY from Render env vars.
// Protected: returns 404 if MIGRATION_KEY is not set.
// Call: GET /internal/run-migrations?key=YOUR_KEY

$router->add('GET', '/internal/run-migrations', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;

    // Endpoint does not exist unless MIGRATION_KEY is configured
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }

    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $pdo    = Database::pdo();
    $now    = time();
    $log    = [];
    $errors = [];

    // ── 1. Seed cities ────────────────────────────────────────────────────────

    $cities = require __DIR__ . '/../src/cities_data.php';

    $chanStmt = $pdo->prepare("
        INSERT INTO channels (id, type, name, created_at, updated_at)
        VALUES (:id, 'city', :name, now(), now())
        ON CONFLICT (id) DO NOTHING
    ");
    $cityStmt = $pdo->prepare("
        INSERT INTO cities (channel_id, country, lat, lng, timezone)
        VALUES (:channel_id, :country, :lat, :lng, :timezone)
        ON CONFLICT (channel_id) DO NOTHING
    ");

    $citiesInserted = 0;
    $citiesSkipped  = 0;

    foreach ($cities as $city) {
        $id = 'city_' . $city['id'];
        $chanStmt->execute(['id' => $id, 'name' => $city['name']]);
        $cityStmt->execute([
            'channel_id' => $id,
            'country'    => $city['country'],
            'lat'        => $city['lat'],
            'lng'        => $city['lng'],
            'timezone'   => $city['timezone'],
        ]);
        if ($chanStmt->rowCount() > 0) $citiesInserted++;
        else $citiesSkipped++;
    }

    $log[] = "cities: inserted=$citiesInserted skipped=$citiesSkipped total=" . count($cities);

    // ── 2. Migrate events from JSON files ─────────────────────────────────────

    $evChanStmt = $pdo->prepare("
        INSERT INTO channels (id, type, parent_id, name, status, created_at, updated_at)
        VALUES (:id, 'event', :parent_id, :name, :status, :created_at, :updated_at)
        ON CONFLICT (id) DO NOTHING
    ");
    $hiladsStmt = $pdo->prepare("
        INSERT INTO channel_events
            (channel_id, source_type, guest_id, title, event_type,
             venue, location, venue_lat, venue_lng,
             starts_at, expires_at, image_url, external_url)
        VALUES
            (:channel_id, 'hilads', :guest_id, :title, :event_type,
             :venue, :location, :venue_lat, :venue_lng,
             to_timestamp(:starts_at), to_timestamp(:expires_at),
             :image_url, :external_url)
        ON CONFLICT (channel_id) DO NOTHING
    ");
    $tmStmt = $pdo->prepare("
        INSERT INTO channel_events
            (channel_id, source_type, external_id, title, event_type,
             venue, location, venue_lat, venue_lng,
             starts_at, expires_at, image_url, external_url, synced_at)
        VALUES
            (:channel_id, 'ticketmaster', :external_id, :title, :event_type,
             :venue, :location, :venue_lat, :venue_lng,
             to_timestamp(:starts_at), to_timestamp(:expires_at),
             :image_url, :external_url, :synced_at)
        ON CONFLICT (source_type, external_id) DO UPDATE SET
            title        = EXCLUDED.title,
            venue        = EXCLUDED.venue,
            location     = EXCLUDED.location,
            venue_lat    = EXCLUDED.venue_lat,
            venue_lng    = EXCLUDED.venue_lng,
            starts_at    = EXCLUDED.starts_at,
            expires_at   = EXCLUDED.expires_at,
            image_url    = EXCLUDED.image_url,
            external_url = EXCLUDED.external_url,
            synced_at    = EXCLUDED.synced_at
    ");

    $evMigrated = 0;
    $evSkipped  = 0;

    foreach (glob(Storage::dir() . '/events_*.json') ?: [] as $file) {
        if (!preg_match('/events_(\d+)\.json$/', $file, $m)) continue;

        $parentId = 'city_' . $m[1];
        $check    = $pdo->prepare("SELECT 1 FROM channels WHERE id = ?");
        $check->execute([$parentId]);
        if (!$check->fetchColumn()) {
            $errors[] = "parent $parentId not found, skipping $file";
            continue;
        }

        $events = json_decode(file_get_contents($file), true) ?? [];
        foreach ($events as $ev) {
            if (empty($ev['id']) || empty($ev['title']) || empty($ev['starts_at'])) {
                $evSkipped++;
                continue;
            }

            $source    = $ev['source'] ?? 'hilads';
            $status    = ($ev['expires_at'] ?? 0) < $now ? 'expired' : 'active';
            $createdAt = date('c', $ev['created_at'] ?? $now);
            $updatedAt = date('c', $ev['updated_at'] ?? $ev['created_at'] ?? $now);

            try {
                $pdo->beginTransaction();

                $evChanStmt->execute([
                    'id'         => $ev['id'],
                    'parent_id'  => $parentId,
                    'name'       => mb_substr($ev['title'], 0, 100),
                    'status'     => $status,
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                ]);

                $common = [
                    'channel_id'  => $ev['id'],
                    'title'       => mb_substr($ev['title'], 0, 100),
                    'event_type'  => $ev['type'] ?? null,
                    'venue'       => $ev['venue'] ?? null,
                    'location'    => $ev['location'] ?? ($ev['location_hint'] ?? null),
                    'venue_lat'   => isset($ev['venue_lat']) ? (float) $ev['venue_lat'] : null,
                    'venue_lng'   => isset($ev['venue_lng']) ? (float) $ev['venue_lng'] : null,
                    'starts_at'   => (int) $ev['starts_at'],
                    'expires_at'  => (int) ($ev['expires_at'] ?? ($ev['starts_at'] + 10800)),
                    'image_url'   => $ev['image_url'] ?? null,
                    'external_url'=> $ev['external_url'] ?? null,
                ];

                if ($source === 'ticketmaster') {
                    $tmStmt->execute(array_merge($common, [
                        'external_id' => $ev['external_id'] ?? null,
                        'synced_at'   => $updatedAt,
                    ]));
                } else {
                    $hiladsStmt->execute(array_merge($common, [
                        'guest_id' => $ev['guest_id'] ?? null,
                    ]));
                }

                $pdo->commit();
                $evMigrated++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = "event {$ev['id']}: " . $e->getMessage();
                $evSkipped++;
            }
        }
    }

    $log[] = "events: migrated=$evMigrated skipped=$evSkipped";

    // ── 3. Migrate messages from JSON files ───────────────────────────────────

    $msgStmt = $pdo->prepare("
        INSERT INTO messages (id, channel_id, type, event, guest_id, nickname, content, image_url, created_at)
        VALUES (:id, :channel_id, :type, :event, :guest_id, :nickname, :content, :image_url, to_timestamp(:created_at))
        ON CONFLICT (id) DO NOTHING
    ");

    $msgMigrated = 0;
    $msgSkipped  = 0;

    foreach (glob(Storage::dir() . '/messages_*.json') ?: [] as $file) {
        if (!preg_match('/messages_(.+)\.json$/', $file, $m)) continue;

        $rawId     = $m[1];
        // Numeric = city channel, hex string = event channel
        $channelId = ctype_digit($rawId) ? 'city_' . $rawId : $rawId;

        // Verify channel exists in DB before inserting messages
        $chk = $pdo->prepare("SELECT 1 FROM channels WHERE id = ?");
        $chk->execute([$channelId]);
        if (!$chk->fetchColumn()) {
            $errors[] = "channel $channelId not found for $file - skipped";
            continue;
        }

        $msgs = json_decode(file_get_contents($file), true) ?? [];

        foreach ($msgs as $msg) {
            $type      = $msg['type'] ?? 'text';
            $createdAt = $msg['createdAt'] ?? $msg['created_at'] ?? time();

            try {
                $msgStmt->execute([
                    'id'         => $msg['id'] ?? bin2hex(random_bytes(8)),
                    'channel_id' => $channelId,
                    'type'       => $type,
                    'event'      => $type === 'system' ? ($msg['event'] ?? null) : null,
                    'guest_id'   => $msg['guestId'] ?? $msg['guest_id'] ?? null,
                    'nickname'   => $msg['nickname'] ?? '',
                    'content'    => $msg['content'] ?? null,
                    'image_url'  => $msg['imageUrl'] ?? $msg['image_url'] ?? null,
                    'created_at' => (int) $createdAt,
                ]);
                if ($msgStmt->rowCount() > 0) $msgMigrated++;
                else $msgSkipped++;
            } catch (Throwable $e) {
                $errors[] = "msg in $channelId: " . $e->getMessage();
                $msgSkipped++;
            }
        }
    }

    $log[] = "messages: migrated=$msgMigrated skipped=$msgSkipped";

    // ── 4. Add new performance indexes (idempotent) ───────────────────────────

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_presence_count        ON presence (channel_id, last_seen_at DESC, guest_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_channels_active_events ON channels (parent_id) WHERE type = 'event' AND status = 'active'");
    $log[] = "indexes: applied";

    // ── 5. Add notification_preferences columns added after initial schema ───────
    // All three were added post-launch and may be absent in production.
    // IF NOT EXISTS is PostgreSQL 9.6+ - safe to run repeatedly.
    // friend_added_push was renamed to friend_request_push when the friend
    // request flow shipped - see migrate.php for the rename.
    foreach ([
        ['friend_request_push',     'BOOLEAN NOT NULL DEFAULT TRUE'],
        ['vibe_received_push',      'BOOLEAN NOT NULL DEFAULT TRUE'],
        ['profile_view_push',       'BOOLEAN NOT NULL DEFAULT TRUE'],
        ['admin_announcement_push', 'BOOLEAN NOT NULL DEFAULT TRUE'],
        ['new_challenge_push',      'BOOLEAN NOT NULL DEFAULT TRUE'],
    ] as [$col, $def]) {
        try {
            $pdo->exec("ALTER TABLE notification_preferences ADD COLUMN IF NOT EXISTS $col $def");
            $log[] = "notification_preferences: $col column ensured";
        } catch (\Throwable $e) {
            $errors[] = "notification_preferences.$col migration: " . $e->getMessage();
        }
    }

    // ── 6. user_reports table (added post-launch) ─────────────────────────────

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_reports (
                id                BIGSERIAL   PRIMARY KEY,
                reporter_user_id  TEXT        REFERENCES users(id) ON DELETE SET NULL,
                reporter_guest_id TEXT,
                target_user_id    TEXT        REFERENCES users(id) ON DELETE SET NULL,
                target_guest_id   TEXT,
                target_nickname   TEXT,
                reason            TEXT        NOT NULL,
                status            TEXT        NOT NULL DEFAULT 'open',
                created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT chk_reporter_identity CHECK (reporter_user_id IS NOT NULL OR reporter_guest_id IS NOT NULL),
                CONSTRAINT chk_target_identity   CHECK (target_user_id   IS NOT NULL OR target_guest_id   IS NOT NULL),
                CONSTRAINT chk_no_self_report    CHECK (reporter_user_id IS NULL OR reporter_user_id != target_user_id),
                CONSTRAINT chk_status            CHECK (status IN ('open', 'reviewed', 'dismissed'))
            )
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_reports_target_user  ON user_reports (target_user_id)  WHERE target_user_id IS NOT NULL");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_reports_target_guest ON user_reports (target_guest_id) WHERE target_guest_id IS NOT NULL");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_reports_status_time  ON user_reports (status, created_at DESC)");
        $log[] = "user_reports: table and indexes ensured";
    } catch (\Throwable $e) {
        $errors[] = "user_reports: " . $e->getMessage();
    }

    // ── 7. blocks table (UGC moderation - Apple Guideline 1.2) ────────────────
    //
    // Mirrors the user_reports identity model: blocker and blocked can each be
    // either a registered user or a guest. Mutual invisibility is enforced
    // server-side by joining content queries against this table.

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS blocks (
                id                BIGSERIAL   PRIMARY KEY,
                blocker_user_id   TEXT        REFERENCES users(id) ON DELETE CASCADE,
                blocker_guest_id  TEXT,
                blocked_user_id   TEXT        REFERENCES users(id) ON DELETE CASCADE,
                blocked_guest_id  TEXT,
                target_nickname   TEXT,
                reason            TEXT,
                created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT chk_blocker_identity     CHECK (blocker_user_id IS NOT NULL OR blocker_guest_id IS NOT NULL),
                CONSTRAINT chk_blocked_identity     CHECK (blocked_user_id IS NOT NULL OR blocked_guest_id IS NOT NULL),
                CONSTRAINT chk_no_self_block_user   CHECK (blocker_user_id  IS NULL OR blocker_user_id  != blocked_user_id),
                CONSTRAINT chk_no_self_block_guest  CHECK (blocker_guest_id IS NULL OR blocker_guest_id != blocked_guest_id)
            )
        ");

        // Unique partial indexes - one block row per (blocker, blocked) pair, per identity-type combination.
        // Postgres treats NULLs as distinct in unique indexes, so we need 4 partial indexes (user/user,
        // user/guest, guest/user, guest/guest) to enforce idempotence across all identity combos.
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_blocks_uu_unique ON blocks (blocker_user_id,  blocked_user_id)  WHERE blocker_user_id  IS NOT NULL AND blocked_user_id  IS NOT NULL");
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_blocks_ug_unique ON blocks (blocker_user_id,  blocked_guest_id) WHERE blocker_user_id  IS NOT NULL AND blocked_guest_id IS NOT NULL");
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_blocks_gu_unique ON blocks (blocker_guest_id, blocked_user_id)  WHERE blocker_guest_id IS NOT NULL AND blocked_user_id  IS NOT NULL");
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_blocks_gg_unique ON blocks (blocker_guest_id, blocked_guest_id) WHERE blocker_guest_id IS NOT NULL AND blocked_guest_id IS NOT NULL");

        // Lookup indexes for content-filter queries (read-heavy: every list endpoint hits these).
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_blocks_blocker_user  ON blocks (blocker_user_id)  WHERE blocker_user_id  IS NOT NULL");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_blocks_blocker_guest ON blocks (blocker_guest_id) WHERE blocker_guest_id IS NOT NULL");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_blocks_blocked_user  ON blocks (blocked_user_id)  WHERE blocked_user_id  IS NOT NULL");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_blocks_blocked_guest ON blocks (blocked_guest_id) WHERE blocked_guest_id IS NOT NULL");

        $log[] = "blocks: table and indexes ensured";
    } catch (\Throwable $e) {
        $errors[] = "blocks: " . $e->getMessage();
    }

    // ── 8. users.eula_accepted_at (Apple G1.2 EULA acceptance tracking) ───────
    //
    // Tracks when the user accepted Hilads' Terms / EULA. NULL means not yet
    // accepted - used by the mobile client to decide whether to show the
    // mandatory EULA prompt (new signups always set this; existing users get
    // the modal once on next launch and POST /users/me/eula to clear it).

    try {
        $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS eula_accepted_at TIMESTAMPTZ");
        $log[] = "users.eula_accepted_at: column ensured";
    } catch (\Throwable $e) {
        $errors[] = "users.eula_accepted_at: " . $e->getMessage();
    }

    // ── 8b. Hilads admin + double-points campaign challenges ──────────────────
    try {
        $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS is_admin BOOLEAN NOT NULL DEFAULT false");
        $pdo->exec("ALTER TABLE channel_challenges ADD COLUMN IF NOT EXISTS is_campaign BOOLEAN NOT NULL DEFAULT false");
        $pdo->exec("
            INSERT INTO users (id, username, email, display_name, is_admin, is_fake, guest_id, profile_photo_url, vibe, locale, created_at, updated_at)
            VALUES (md5('hilads-admin'), 'hilads', 'admin@hilads.live', 'Hilads', true, true, md5('hilads-guest'),
                    'https://hilads.live/logo/icon.svg', 'chill', 'en',
                    EXTRACT(EPOCH FROM now())::INT, EXTRACT(EPOCH FROM now())::INT)
            ON CONFLICT (id) DO UPDATE SET is_admin = true, display_name = 'Hilads'
        ");
        $pdo->exec("
            CREATE OR REPLACE FUNCTION on_score_event_adjust() RETURNS TRIGGER AS \$\$
            BEGIN
                IF EXISTS (SELECT 1 FROM users WHERE id = NEW.user_id AND is_admin) THEN
                    RETURN NULL;
                END IF;
                IF NEW.challenge_id IS NOT NULL AND EXISTS (
                     SELECT 1 FROM channel_challenges WHERE channel_id = NEW.challenge_id AND is_campaign
                   ) THEN
                    NEW.points := NEW.points * 2;
                END IF;
                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql;
        ");
        $pdo->exec("DROP TRIGGER IF EXISTS trg_score_event_adjust ON score_events");
        $pdo->exec("CREATE TRIGGER trg_score_event_adjust BEFORE INSERT ON score_events FOR EACH ROW EXECUTE FUNCTION on_score_event_adjust()");
        $log[] = "admin+campaign: is_admin/is_campaign columns, @hilads seed, score_event adjust trigger ensured";
    } catch (\Throwable $e) {
        $errors[] = "admin+campaign: " . $e->getMessage();
    }

    // ── 8c. Scheduled push notifications ──────────────────────────────────────
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS scheduled_pushes (
                id              BIGSERIAL PRIMARY KEY,
                title           TEXT NOT NULL,
                body            TEXT NOT NULL,
                audience_type   TEXT NOT NULL,
                audience_filter JSONB NOT NULL DEFAULT '{}',
                deep_link       TEXT,
                extra_data      JSONB NOT NULL DEFAULT '{}',
                include_guests  BOOLEAN NOT NULL DEFAULT false,
                send_at         TIMESTAMPTZ NOT NULL,
                status          TEXT NOT NULL DEFAULT 'scheduled',
                created_by      TEXT,
                created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
                sent_at         TIMESTAMPTZ,
                broadcast_id    BIGINT,
                recipient_count INT,
                error           TEXT
            )
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_scheduled_pushes_due ON scheduled_pushes (send_at) WHERE status = 'scheduled'");
        $log[] = "scheduled_pushes table ensured";
    } catch (\Throwable $e) {
        $errors[] = "scheduled_pushes: " . $e->getMessage();
    }

    // ── 8e. Per-user hide of DM conversations ─────────────────────────────────
    try {
        $pdo->exec("ALTER TABLE conversation_participants ADD COLUMN IF NOT EXISTS hidden_at TIMESTAMPTZ");
        $log[] = "conversation_participants.hidden_at ensured";
    } catch (\Throwable $e) {
        $errors[] = "conversation hide: " . $e->getMessage();
    }

    // ── 9. Summary query ──────────────────────────────────────────────────────

    $cityCount  = (int) $pdo->query("SELECT COUNT(*) FROM channels WHERE type='city'")->fetchColumn();
    $eventCount = (int) $pdo->query("SELECT COUNT(*) FROM channel_events")->fetchColumn();
    $activeCount = (int) $pdo->query("SELECT COUNT(*) FROM channel_events WHERE expires_at > now()")->fetchColumn();

    $bySource = $pdo->query("SELECT source_type, COUNT(*) AS n FROM channel_events GROUP BY source_type")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);

    Response::json([
        'ok'      => empty($errors),
        'log'     => $log,
        'errors'  => $errors,
        'db' => [
            'cities_total'   => $cityCount,
            'events_total'   => $eventCount,
            'events_active'  => $activeCount,
            'events_by_source' => $bySource,
        ],
    ]);
});

// ── Auth ─────────────────────────────────────────────────────────────────────

$router->add('POST', '/api/v1/auth/signup', function () {
    enforceRateLimit('auth_signup', 10, 600);
    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid JSON body'], 400);

    // Apple G1.2 - EULA must be explicitly accepted at signup.
    // The mobile client gates its submit button on the in-app checkbox; the
    // server enforces the same rule so direct API callers (or older clients)
    // can't bypass it.
    if (empty($body['eula_accepted']) || $body['eula_accepted'] !== true) {
        Response::json(['error' => 'EULA acceptance required'], 422);
    }

    $user  = AuthService::signup(
        email:        $body['email']        ?? '',
        password:     $body['password']     ?? '',
        displayName:  $body['display_name'] ?? '',
        username:     isset($body['username']) && is_string($body['username']) ? $body['username'] : '',
        // The caller's own guest (the public id of the key it presented), never an id read from the body (audit C1).
        guestId:      GuestIdentity::current(),
        mode:         isset($body['mode'])    && is_string($body['mode'])    ? $body['mode']    : null,
        eulaAccepted: true,
    );
    // Scoring v2: who invited this account (the link's code, else a recent click from this network)
    // and the device it signed up on.
    Invites::recordDevice($user['id']);
    Invites::attribute($user['id'], isset($body['invite_code']) && is_string($body['invite_code']) ? $body['invite_code'] : null);
    // The guest session becomes this account's history (Back office › Arrivals, Users), and where it came from.
    $signupGuest = GuestIdentity::current();
    GuestLinks::link($user['id'], $signupGuest, 'signup');
    UserSignups::record($user, $body, $signupGuest);
    UserSignups::touch($user['id']);
    // The confirmation link (security audit H3: contest points need a confirmed email). Never fatal.
    // Not while the rule is off (Admin › Launch Season): the app then asks no one to confirm.
    try {
        if (AppConfig::contestEmailRequired()) EmailVerification::send($user);
    } catch (\Throwable $e) {
        error_log('[auth] verification email not sent: ' . $e->getMessage());
    }

    AnalyticsService::capture('user_registered', $user['id'], [
        'guest_id' => $signupGuest,
        'user_id'  => $user['id'],
        'is_guest' => false,
        // Admin › Teaser funnel (2026-12-17): which sign-up screen, confirmed at creation or not.
        'method' => 'email_password', 'signup_screen' => 'email_password', 'email_verified' => false,
    ] + UserSignups::analyticsSource($body));
    AnalyticsService::mergeGuest($user['id'], $signupGuest);

    // _token is included so mobile clients can persist it directly (set-cookie
    // headers are not reliably accessible from React Native fetch on Android).
    Response::json(['user' => AuthService::ownFields($user), 'token' => $user['_token']], 201);
});

// POST /api/v1/auth/email-signup {email, locale, eula_accepted, source?} - "Email me tomorrow's challenge" (web landing,
// 2026-12-05): an account with the email only, opted in to the daily challenge email. It gets ONE email (confirm the
// address); the daily email goes to confirmed addresses only (DailyEmail). Signed in at once, like a sign-up.
$router->add('POST', '/api/v1/auth/email-signup', function () {
    enforceRateLimit('auth_signup', 10, 600);
    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid JSON body'], 400);
    if (($body['eula_accepted'] ?? null) !== true) {
        Response::json(['error' => 'EULA acceptance required'], 422);
    }
    $guestId = GuestIdentity::current();
    // The guest's nickname (the client's, shown in the city already) names the account; never the email.
    $nickname = is_string($body['nickname'] ?? null) && mb_strlen(trim($body['nickname'])) <= 20 ? $body['nickname'] : null;
    $user = AuthService::emailOnlySignup((string) ($body['email'] ?? ''), $guestId, $nickname);
    $locale = is_string($body['locale'] ?? null) ? $body['locale'] : 'en';
    DailyEmail::optIn($user['id'], $locale);
    Invites::recordDevice($user['id']);
    GuestLinks::link($user['id'], $guestId, 'signup');
    UserSignups::record($user, $body + ['locale' => $locale], $guestId);
    UserSignups::touch($user['id']);
    try {
        DailyEmail::sendWelcome(UserRepository::findById($user['id']) ?? $user);
    } catch (\Throwable $e) {
        error_log('[daily-email] welcome not sent: ' . $e->getMessage());
    }
    AnalyticsService::capture('user_registered', $user['id'], [
        'guest_id' => $guestId, 'user_id' => $user['id'], 'is_guest' => false, 'method' => 'email_only',
    ] + UserSignups::analyticsSource($body));
    AnalyticsService::mergeGuest($user['id'], $guestId);
    Response::json(['user' => AuthService::ownFields($user), 'token' => $user['_token']], 201);
});

// POST /api/v1/auth/code/send {email, locale} - "Your account in 10 seconds" (2026-12-12, owner): a 6-digit code by
// email, to sign in or sign up (EmailCode). Same answer whether the email has an account or not.
$router->add('POST', '/api/v1/auth/code/send', function () {
    enforceRateLimit('auth_code_send', 10, 600);
    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid JSON body'], 400);
    $email = EmailCode::normalizeEmail((string) ($body['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
        Response::json(['error' => 'Invalid email address', 'code' => 'invalid_email'], 422);
    }
    if (!DbRateLimiter::allow('auth_code_email|' . $email, 6, 3600)) {
        Response::json(['error' => 'Too many codes for this email. Try again in an hour.', 'code' => 'rate_limited'], 429);
    }
    $issued = EmailCode::issue($email);
    if (isset($issued['error'])) {
        Response::json(['error' => 'Wait a few seconds before asking for a new code.', 'code' => 'too_soon', 'retryIn' => $issued['retryIn']], 429);
    }
    $locale = DailyI18n::normalize(is_string($body['locale'] ?? null) ? $body['locale'] : 'en');
    if (!EmailCode::send($email, $issued['code'], $locale)) {
        Response::json(['error' => "The email didn't go out. Try again.", 'code' => 'send_failed'], 502);
    }
    Response::json(['ok' => true, 'resendIn' => 30]);
});

// POST /api/v1/auth/code/verify {email, code, eula_accepted, nickname?, locale?, invite_code?, source…} - the code signs
// in the email's account, or creates one (no password, email confirmed, name from the guest's nickname, username
// generated and editable). The guest's history, guess and app "I'm in" go with it. {user, token, created}.
$router->add('POST', '/api/v1/auth/code/verify', function () {
    enforceRateLimit('auth_code_verify', 20, 600);
    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid JSON body'], 400);
    $email = EmailCode::normalizeEmail((string) ($body['email'] ?? ''));
    $code  = EmailCode::cleanCode((string) ($body['code'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) Response::json(['error' => 'Invalid email address', 'code' => 'invalid_email'], 422);
    if ($code === null) Response::json(['error' => 'The code has 6 digits.', 'code' => 'wrong_code'], 422);
    $ok = EmailCode::check($email, $code);
    if ($ok !== true) {
        $msg = ['expired' => 'This code has expired. Ask for a new one.', 'too_many' => 'Too many tries. Ask for a new code.', 'wrong' => "That code isn't right."][$ok];
        Response::json(['error' => $msg, 'code' => $ok === 'wrong' ? 'wrong_code' : ($ok === 'expired' ? 'code_expired' : 'too_many_tries')], 422);
    }
    $guestId = GuestIdentity::current();
    $user = UserRepository::findByEmail($email);
    if ($user !== null && !empty($user['deleted_at'])) {
        Response::json(['error' => 'This email belonged to a deleted account. Use another email.', 'code' => 'account_deleted'], 409);
    }
    // An account created on this address alone (2026-12-17, owner): the code confirms it for its own person (signed in
    // to it, or on its guest); anyone else proving the address is its real owner and gets a fresh account, never this
    // one, its guess or its bonus (EmailClaim).
    $wasPending = $user !== null && EmailClaim::isPending($user);
    if ($wasPending && !EmailClaim::samePerson($user, AuthService::currentUser(), $guestId)) {
        EmailClaim::release($user);
        $user = null;
        $wasPending = false;
    }
    $created = false;
    if ($user === null) {
        // Apple G1.2: the sheet says "By continuing you accept the Terms and the Privacy Policy".
        if (($body['eula_accepted'] ?? null) !== true) Response::json(['error' => 'EULA acceptance required'], 422);
        $nickname = is_string($body['nickname'] ?? null) && mb_strlen(trim($body['nickname'])) <= 20 ? $body['nickname'] : null;
        try {
            $user = AuthService::emailOnlySignup($email, $guestId, $nickname);
            $created = true;
        } catch (\Throwable $e) {
            // Created by a parallel request a moment ago: sign that account in.
            $user = UserRepository::findByEmail($email);
            if ($user === null) throw $e;
        }
    }
    if (!$created) $user['_token'] = AuthService::createDbSession($user['id']);
    // The code proves the address.
    Database::pdo()->prepare("UPDATE users SET email_verified_at = now() WHERE id = ? AND email_verified_at IS NULL")->execute([$user['id']]);
    EmailClaim::confirmed($user['id']);
    if ($wasPending) authEmailVerifiedEvent($user['id'], 'code');
    $user = (UserRepository::findById($user['id']) ?? $user) + ['_token' => $user['_token']];
    Invites::recordDevice($user['id']);
    GuestLinks::link($user['id'], $guestId, $created ? 'signup' : 'login');
    if ($created) {
        Invites::attribute($user['id'], isset($body['invite_code']) && is_string($body['invite_code']) ? $body['invite_code'] : null);
        UserSignups::record($user, $body, $guestId, 'email_code');
    }
    UserSignups::touch($user['id']);
    try { EmailCode::moveGuestInterest($user['id'], $guestId); } catch (\Throwable $e) { error_log('[auth-code] guest interest not moved: ' . $e->getMessage()); }
    AnalyticsService::capture($created ? 'user_registered' : 'user_authenticated', $user['id'], [
        'guest_id' => $guestId, 'user_id' => $user['id'], 'is_guest' => false, 'method' => 'email_code',
        'signup_screen' => 'sheet', 'email_verified' => true,
    ] + ($created ? UserSignups::analyticsSource($body) : []));
    if ($created) AnalyticsService::mergeGuest($user['id'], $guestId);
    Response::json(['user' => AuthService::ownFields($user), 'token' => $user['_token'], 'created' => $created], $created ? 201 : 200);
});

/** Admin › Teaser funnel's "Confirmed later" (2026-12-17): an account created unconfirmed confirmed its address. */
function authEmailVerifiedEvent(string $userId, string $how): void
{
    try {
        $st = Database::pdo()->prepare("SELECT extract(epoch FROM now() - created_at)::int FROM users WHERE id = ?");
        $st->execute([$userId]);
        AnalyticsService::capture('email_verified', $userId, ['user_id' => $userId, 'how' => $how, 'after_s' => (int) $st->fetchColumn()]);
    } catch (\Throwable $e) {
        error_log('[auth] email_verified event skipped: ' . $e->getMessage());
    }
}

// POST /api/v1/auth/email-start {email, eula_accepted, nickname?, locale?, invite_code?, source…} - the app's account
// sheet without the code (2026-12-17, owner). A NEW address: the account is created at once, unconfirmed (pending), the
// guest's guess, early guess bonus (one per device) and "I'm in" go with it, and a confirmation link is emailed after
// the answer (never waited for). An address that has an account: {next: 'code'} (the code signs in to it). 201 {user,
// token, created: true} | 200 {next: 'code'}.
$router->add('POST', '/api/v1/auth/email-start', function () {
    enforceRateLimit('auth_email_start', 10, 600);
    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid JSON body'], 400);
    $email = EmailCode::normalizeEmail((string) ($body['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
        Response::json(['error' => 'Invalid email address', 'code' => 'invalid_email'], 422);
    }
    $existing = UserRepository::findByEmail($email);
    if ($existing !== null) {
        if (!empty($existing['deleted_at'])) Response::json(['error' => 'This email belonged to a deleted account. Use another email.', 'code' => 'account_deleted'], 409);
        Response::json(['next' => 'code']);
    }
    if (($body['eula_accepted'] ?? null) !== true) Response::json(['error' => 'EULA acceptance required'], 422);
    // Accounts made without a proof cost nothing: 5 an hour per network.
    if (!DbRateLimiter::allow('auth_email_start|' . (Invites::ipHash() ?: Request::ip()), 5, 3600)) {
        Response::json(['error' => 'Too many accounts from here. Try again in an hour.', 'code' => 'rate_limited'], 429);
    }
    $guestId  = GuestIdentity::current();
    $nickname = is_string($body['nickname'] ?? null) && mb_strlen(trim($body['nickname'])) <= 20 ? $body['nickname'] : null;
    try {
        $user = AuthService::emailOnlySignup($email, $guestId, $nickname);
    } catch (\Throwable $e) {
        // Created by a parallel request a moment ago: that address now needs the code.
        if (UserRepository::findByEmail($email) !== null) Response::json(['next' => 'code']);
        throw $e;
    }
    Database::pdo()->prepare("UPDATE users SET email_pending_at = now() WHERE id = ? AND email_verified_at IS NULL")->execute([$user['id']]);
    $user = (UserRepository::findById($user['id']) ?? $user) + ['_token' => $user['_token']];
    Invites::recordDevice($user['id']);
    GuestLinks::link($user['id'], $guestId, 'signup');
    Invites::attribute($user['id'], isset($body['invite_code']) && is_string($body['invite_code']) ? $body['invite_code'] : null);
    UserSignups::record($user, $body, $guestId, 'email_sheet');
    UserSignups::touch($user['id']);
    try { EmailCode::moveGuestInterest($user['id'], $guestId); } catch (\Throwable $e) { error_log('[auth-start] guest interest not moved: ' . $e->getMessage()); }
    AnalyticsService::capture('user_registered', $user['id'], [
        'guest_id' => $guestId, 'user_id' => $user['id'], 'is_guest' => false, 'method' => 'email_sheet',
        'signup_screen' => 'sheet', 'email_verified' => false,
    ] + UserSignups::analyticsSource($body));
    AnalyticsService::mergeGuest($user['id'], $guestId);
    // The answer first; the confirmation link after it (Resend can take a few seconds).
    Response::jsonAndContinue(['user' => AuthService::ownFields($user), 'token' => $user['_token'], 'created' => true], 201);
    try { EmailVerification::send($user); } catch (\Throwable $e) { error_log('[auth-start] confirmation link not sent: ' . $e->getMessage()); }
    exit;
});

// POST /api/v1/auth/email/change {email} - an unconfirmed account corrects its address (2026-12-17: the confirmation
// email bounced, a typo, or its owner took it back). The new address must be free; a new link goes to it after the
// answer. {user}.
$router->add('POST', '/api/v1/auth/email/change', function () {
    $user = AuthService::requireAuth();
    if (EmailVerification::isVerified($user)) Response::json(['error' => 'Your email is confirmed.', 'code' => 'verified'], 409);
    if (!empty($user['password_hash'])) Response::json(['error' => 'Change it in your settings.', 'code' => 'not_allowed'], 409);
    if (!DbRateLimiter::allow('email_change|' . $user['id'], 5, 3600)) {
        Response::json(['error' => 'Too many changes. Try again in an hour.', 'code' => 'rate_limited'], 429);
    }
    $email = EmailCode::normalizeEmail((string) ((Request::json() ?? [])['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
        Response::json(['error' => 'Invalid email address', 'code' => 'invalid_email'], 422);
    }
    $other = UserRepository::findByEmail($email);
    if ($other !== null && $other['id'] !== $user['id']) {
        Response::json(['error' => 'This email already has an account. Use another one.', 'code' => 'email_taken'], 409);
    }
    try {
        Database::pdo()->prepare("UPDATE users SET email = ?, email_pending_at = coalesce(email_pending_at, now()), email_bounced_at = NULL,
                                  email_released_at = NULL WHERE id = ? AND email_verified_at IS NULL")->execute([$email, $user['id']]);
    } catch (\PDOException $e) {
        Response::json(['error' => 'This email already has an account. Use another one.', 'code' => 'email_taken'], 409);
    }
    $user = UserRepository::findById($user['id']) ?? $user;
    Response::jsonAndContinue(['user' => AuthService::ownFields($user)]);
    try { EmailVerification::send($user); } catch (\Throwable $e) { error_log('[auth] confirmation link not sent: ' . $e->getMessage()); }
    exit;
});

// POST /api/v1/webhooks/resend - Resend's delivery events (2026-12-17): a hard bounce marks the address (EmailClaim).
// Signed (Svix); the secret is RESEND_WEBHOOK_SECRET (Render). Without it: 503, nothing read.
$router->add('POST', '/api/v1/webhooks/resend', function () {
    $secret = (string) (getenv('RESEND_WEBHOOK_SECRET') ?: '');
    if ($secret === '') Response::json(['error' => 'Not configured'], 503);
    $raw = (string) file_get_contents('php://input');
    $ok = EmailClaim::validSignature($secret, (string) ($_SERVER['HTTP_SVIX_ID'] ?? ''), (string) ($_SERVER['HTTP_SVIX_TIMESTAMP'] ?? ''),
        $raw, (string) ($_SERVER['HTTP_SVIX_SIGNATURE'] ?? ''), time());
    if (!$ok) Response::json(['error' => 'Bad signature'], 401);
    $event = json_decode($raw, true);
    $n = is_array($event) ? EmailClaim::markBounced(EmailClaim::hardBounceAddresses($event)) : 0;
    Response::json(['ok' => true, 'marked' => $n]);
});

// GET|POST /api/v1/email/unsubscribe?t= - the daily challenge email's one-click unsubscribe (link and
// List-Unsubscribe-Post). Answers a small page; the token is the account's random daily_email_token.
$unsubscribeEmail = function () {
    $ok = DailyEmail::unsubscribe((string) ($_GET['t'] ?? ''));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        Response::json(['ok' => $ok]);
    }
    $s = DailyEmail::strings(UserSignups::language($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null) !== null
        ? DailyI18n::normalize(UserSignups::language($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null)) : 'en');
    http_response_code($ok ? 200 : 404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Hilads</title></head>'
       . '<body style="margin:0;padding:48px 20px;background:#FCF3EC;font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#2B1A12">'
       . '<div style="max-width:420px;margin:0 auto"><p style="font-weight:800;font-size:20px;color:#E86520">Hilads</p><p style="font-size:18px">'
       . htmlspecialchars($ok ? $s['unsubscribed'] : 'This link no longer works.') . '</p></div></body></html>';
    exit;
};
$router->add('GET', '/api/v1/email/unsubscribe', $unsubscribeEmail);
$router->add('POST', '/api/v1/email/unsubscribe', $unsubscribeEmail);

// GET|POST /api/v1/contest/unsubscribe?t= - the Launch Season start-day email's one-click unsubscribe (link and
// List-Unsubscribe-Post). The token is the "I'm in" row's random email_token. Answers a small page.
$unsubscribeContest = function () {
    $ok = ContestNotify::unsubscribe((string) ($_GET['t'] ?? ''));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        Response::json(['ok' => $ok]);
    }
    $lang = UserSignups::language($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null);
    $l    = $lang !== null ? DailyI18n::normalize($lang) : 'en';
    http_response_code($ok ? 200 : 404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Hilads</title></head>'
       . '<body style="margin:0;padding:48px 20px;background:#FCF3EC;font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#2B1A12">'
       . '<div style="max-width:420px;margin:0 auto"><p style="font-weight:800;font-size:20px;color:#E86520">Hilads</p><p style="font-size:18px">'
       . htmlspecialchars($ok ? (ContestNotify::UNSUBSCRIBED[$l] ?? ContestNotify::UNSUBSCRIBED['en']) : 'This link no longer works.') . '</p></div></body></html>';
    exit;
};
$router->add('GET', '/api/v1/contest/unsubscribe', $unsubscribeContest);
$router->add('POST', '/api/v1/contest/unsubscribe', $unsubscribeContest);

$router->add('POST', '/api/v1/auth/login', function () {
    $body = Request::json();
    // The store review account's sign-in is not rate limited: reviewers often share IPs.
    if (strtolower(trim((string) ($body['email'] ?? ''))) !== AuthService::REVIEW_EMAIL) {
        enforceRateLimit('auth_login', 12, 600);
    }
    if ($body === null) Response::json(['error' => 'Invalid JSON body'], 400);
    // Per account too (security audit H2): rotating IPs can't keep guessing one account's password. The review
    // account gets more room (reviewers share an account and IPs) but is no longer unlimited.
    $loginEmail = strtolower(trim((string) ($body['email'] ?? '')));
    if ($loginEmail !== '' && !DbRateLimiter::allow('login_email|' . $loginEmail, $loginEmail === AuthService::REVIEW_EMAIL ? 30 : 10, 3600)) {
        Response::json(['error' => 'Too many sign-in attempts for this account. Try again in an hour, or reset your password.', 'code' => 'rate_limited'], 429);
    }

    $user = AuthService::login(
        email:    $body['email']    ?? '',
        password: $body['password'] ?? '',
    );

    AnalyticsService::capture('user_authenticated', $user['id'], [
        'user_id'  => $user['id'],
        'is_guest' => false,
    ]);
    Invites::recordDevice($user['id']);
    UserSignups::touch($user['id']);

    // _token is included so mobile clients can persist it directly (set-cookie
    // headers are not reliably accessible from React Native fetch on Android).
    Response::json(['user' => AuthService::ownFields($user), 'token' => $user['_token']]);
});

// ── DELETE /api/v1/auth/me - soft-delete the current user's account ──────────
// Marks deleted_at, kills all sessions + push tokens.
// Historical data (messages, events, DMs) is preserved for data integrity.
$router->add('DELETE', '/api/v1/auth/me', function () {
    $user = AuthService::requireAuth();
    enforceRateLimit('delete_account', 3, 3600);
    // The store review account is signed out but kept, so the next review can still sign in.
    if (!UserRepository::isReview($user['id'])) {
        UserRepository::softDelete($user['id']);
    }
    // Destroy the current session cookie so the client is immediately signed out
    AuthService::destroyDbSession();
    Response::json(['ok' => true]);
});

$router->add('POST', '/api/v1/auth/logout', function () {
    $user = AuthService::currentUser(); // capture before session is destroyed
    AuthService::destroyDbSession();
    if ($user) {
        AnalyticsService::capture('auth_logout', $user['id'], [
            'user_id'  => $user['id'],
            'is_guest' => false,
        ]);
    }
    Response::json(['ok' => true]);
});

$router->add('GET', '/api/v1/auth/me', function () {
    $user = AuthService::requireAuth();
    Invites::recordDevice($user['id']);            // a new device at once, a known one at most once a day
    UserSignups::touch($user['id'], null, $user);  // no query when the session row says < 5 min
    $fields = AuthService::ownFields($user);

    // current_city: live source of truth for membership + notifications.
    // null when the user has never had location resolved and has no home_city
    // backfill match. channelId is returned as integer to match the rest of the
    // city API contract (see /location/resolve).
    $fields['current_city']        = null;
    $fields['current_city_set_at'] = null;
    if (!empty($user['current_city_id'])) {
        $stmt = Database::pdo()->prepare("
            SELECT ch.id, ch.name, ci.country, ci.timezone
              FROM channels ch
              JOIN cities ci ON ci.channel_id = ch.id
             WHERE ch.id = ?
        ");
        $stmt->execute([$user['current_city_id']]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row) {
            $fields['current_city'] = [
                'channelId' => (int) preg_replace('/^city_/', '', $row['id']),
                'name'      => $row['name'],
                'country'   => $row['country'],
                'timezone'  => $row['timezone'],
            ];
            $fields['current_city_set_at'] = $user['current_city_set_at'] ?? null;
        }
    }

    // Monthly ranks for the profile screen ("Me" tab). Bounded read - at
    // most 4 cheap LIMIT-101 lookups per call. Always returned (even when
    // null) so the client can render the "not ranked yet" state without
    // a second round-trip.
    $fields['monthly_rank'] = MonthlyRankService::ranksForUser($user['id']);

    Response::json(['user' => $fields]);
});

$router->add('POST', '/api/v1/auth/forgot-password', function () {
    enforceRateLimit('auth_forgot_password', 5, 600);
    $body  = Request::json();
    $email = trim((string) ($body['email'] ?? ''));
    // Always call forgotPassword - it handles missing users silently
    AuthService::forgotPassword($email);
    Response::json([
        'success' => true,
        'message' => "If an account exists for this email, we've sent a reset link.",
    ]);
});

$router->add('GET', '/api/v1/auth/reset-password/validate', function () {
    $token = trim($_GET['token'] ?? '');
    if ($token === '') {
        Response::json(['valid' => false]);
    }
    Response::json(['valid' => AuthService::validateResetToken($token)]);
});

$router->add('POST', '/api/v1/auth/reset-password', function () {
    enforceRateLimit('auth_reset_password', 10, 600);
    $body     = Request::json();
    $token    = trim((string) ($body['token']    ?? ''));
    $password = (string) ($body['password']      ?? '');
    $confirm  = (string) ($body['passwordConfirmation'] ?? '');

    if ($token === '') {
        Response::json(['error' => 'Token is required'], 400);
    }
    if ($password !== $confirm) {
        Response::json(['error' => 'Passwords do not match'], 422);
    }

    $user = AuthService::resetPassword($token, $password);
    Response::json(['user' => AuthService::ownFields($user), 'token' => $user['_token']]);
});

// ── Email verification (security audit H3) ────────────────────────────────────

// POST /api/v1/auth/verify-email {token}: the link from the email (opened on the web). Once per link.
$router->add('POST', '/api/v1/auth/verify-email', function () {
    if (!DbRateLimiter::allow('verify_email|' . Request::ip(), 30, 3600)) {
        Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
    }
    $userId = EmailVerification::verify((string) ((Request::json() ?? [])['token'] ?? ''), $already);
    if ($userId === null) {
        Response::json(['error' => 'This link is no longer valid. Ask for a new one in the app.', 'code' => 'invalid_token'], 410);
    }
    if (!$already) {
        authEmailVerifiedEvent($userId, 'link');
        // Their points count from now: the standings recompute at once (not at the cache's next refresh).
        foreach (Database::pdo()->query("SELECT id FROM contest_seasons WHERE status = 'running'")->fetchAll(PDO::FETCH_COLUMN) as $sid) Contest::forget((int) $sid);
    }
    Response::json(['ok' => true, 'already' => $already]);
});

// POST /api/v1/auth/verify-email/send: a new confirmation link for the signed-in account (3 an hour).
$router->add('POST', '/api/v1/auth/verify-email/send', function () {
    $user = AuthService::requireAuth();
    if (EmailVerification::isVerified($user)) {
        Response::json(['ok' => true, 'verified' => true]);
    }
    if (!DbRateLimiter::allow('verify_email_send|' . $user['id'], 3, 3600)) {
        Response::json(['error' => 'A link was sent a moment ago: check your inbox (and spam).', 'code' => 'rate_limited'], 429);
    }
    Response::json(['ok' => EmailVerification::send($user), 'verified' => false]);
});

// ── Profile ───────────────────────────────────────────────────────────────────

$router->add('PUT', '/api/v1/profile', function () {
    $user = AuthService::requireAuth();
    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid JSON body'], 400);

    $fields = AuthService::sanitiseProfileFields($body, $user);

    // Username change - validate format + case-insensitive uniqueness (excluding
    // the caller's own row so re-saving an unchanged username is a no-op). The DB
    // unique index is the race-safe backstop.
    if (array_key_exists('username', $body)) {
        $username = is_string($body['username']) ? UsernameService::normalize($body['username']) : '';
        $err = UsernameService::validate($username);
        if ($err !== null) Response::json(['error' => $err], 422);
        if (!UsernameService::isAvailable($username, $user['id'])) {
            Response::json(['error' => 'That username is taken'], 409);
        }
        $fields['username'] = $username;
    }

    try {
        $updated = UserRepository::update($user['id'], $fields);
        // A username of their own now: no longer the generated one (2026-12-21).
        if (isset($fields['username']) && strtolower($fields['username']) !== strtolower((string) ($user['username'] ?? '')) && !empty($user['username_generated'])) {
            NicknameGenerator::markGenerated($user['id'], false);
        }
    } catch (\RuntimeException $e) {
        if ($e->getMessage() === 'username_taken') Response::json(['error' => 'That username is taken'], 409);
        throw $e;
    }

    // Auto-derive current_city_id from home_city on first set. Under
    // MEMBERS_USE_CURRENT_CITY=on (prod), the City Crew / People Here
    // query reads ONLY current_city_id. A registered user who set
    // home_city='Manaus' without ever having GPS resolve was invisible
    // in Manaus's crew because current_city_id stayed NULL.
    //
    // Only triggers when (a) the caller actually sent home_city in this
    // PUT and the resulting value is non-null, AND (b) the user has NO
    // current_city_id yet. Never overwrites a live current_city: a Swede
    // travelling in Tokyo (current_city=Tokyo) updating home_city to
    // Berlin should NOT be moved to Berlin's crew - the two-signal rule
    // owns transitions once a current_city exists.
    if (array_key_exists('home_city', $fields)
        && is_string($updated['home_city'] ?? null)
        && $updated['home_city'] !== ''
        && empty($updated['current_city_id'])
    ) {
        $derivedCityId = CityRepository::findChannelIdByName($updated['home_city']);
        if ($derivedCityId !== null) {
            Database::pdo()->prepare("
                UPDATE users
                   SET current_city_id                = :city,
                       current_city_set_at            = COALESCE(current_city_set_at, now()),
                       current_city_last_confirmed_at = COALESCE(current_city_last_confirmed_at, now()),
                       updated_at                     = :now
                       " . citySourceSql('profile') . "
                 WHERE id = :id
            ")->execute([
                'city' => $derivedCityId,
                'now'  => time(),
                'id'   => $user['id'],
            ]);
            // City leaderboard recalc - the user now belongs in this city's
            // ranks. Non-fatal: failure here doesn't roll back the placement.
            try {
                MonthlyRankService::recalcAfterCityChange($user['id'], null, $derivedCityId);
            } catch (\Throwable $e) {
                error_log('[profile] derived city recalc failed user=' . $user['id'] . ': ' . $e->getMessage());
            }
            $updated = UserRepository::findById($user['id']) ?? $updated;
        }
    }

    Response::json(['user' => AuthService::ownFields($updated)]);
});

// Real-time availability + format check for the @-handle picker (signup + profile).
// Excludes the caller's own row when authenticated, so editing back to your
// current username reads as available.
$router->add('GET', '/api/v1/username/check', function () {
    enforceRateLimit('username_check', 120, 60);
    $raw = trim((string) ($_GET['username'] ?? ''));

    $err = UsernameService::validate($raw);
    if ($err !== null) {
        Response::json(['valid' => false, 'available' => false, 'reason' => $err]);
    }

    $viewer    = AuthService::currentUser(); // null for guests/signup
    $available = UsernameService::isAvailable($raw, $viewer['id'] ?? null);
    Response::json([
        'valid'     => true,
        'available' => $available,
        'reason'    => $available ? null : 'That username is taken',
    ]);
});

$router->add('GET', '/api/v1/users/{userId}', function (array $params) {
    $userId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $userId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }

    // Access rule: only registered users can view registered profiles.
    // Guests (no token OR guest accountType) are blocked with PROFILE_LOCKED.
    $viewer = AuthService::currentUser();
    if ($viewer === null) {
        Response::json([
            'error'   => 'PROFILE_LOCKED',
            'message' => 'Profile access requires registration',
        ], 403);
    }

    // Try primary userId lookup first; fall back to guest_id for city-channel
    // taps where the navigation ID may be a guestId rather than a registered userId.
    $user = UserRepository::findById($userId) ?? UserRepository::findByGuestId($userId);
    if ($user === null || !empty($user['deleted_at'])) {
        Response::json(['error' => 'User not found'], 404);
    }

    // Mutual invisibility: if the viewer has blocked this user OR been blocked
    // by them, the profile is unreachable from either side. Surface as 404 so
    // a blocker isn't told they were blocked.
    $blocks = viewerBlockSet($viewer['id'], null);
    if (in_array($user['id'], $blocks['user_ids'], true)
     || (!empty($user['guest_id']) && in_array($user['guest_id'], $blocks['guest_ids'], true))) {
        Response::json(['error' => 'User not found'], 404);
    }

    // isFriend: whether the current authenticated viewer has friended this user
    $isFriend = false;
    if ($viewer !== null && $viewer['id'] !== $user['id']) {
        $chk = Database::pdo()->prepare("SELECT 1 FROM user_friends WHERE user_id = ? AND friend_id = ?");
        $chk->execute([$viewer['id'], $user['id']]);
        $isFriend = (bool) $chk->fetchColumn();
    }

    // pendingFriendRequest: surface the open request (if any) between the
    // viewer and this user. Direction tells the client which button to show:
    //   "outgoing" → viewer sent the request, button = "Request sent" (cancel)
    //   "incoming" → viewer received the request, button = "Accept request"
    // Null when no pending row exists in either direction.
    $pendingFriendRequest = null;
    if (!$isFriend && $viewer !== null && $viewer['id'] !== $user['id']) {
        $req = FriendRequestRepository::findPendingBetween($viewer['id'], $user['id']);
        if ($req !== null) {
            $pendingFriendRequest = [
                'id'        => $req['id'],
                'direction' => $req['sender_id'] === $viewer['id'] ? 'outgoing' : 'incoming',
            ];
        }
    }

    $vibeScore = VibeRepository::scoreForUser($user['id']);

    // Base canonical DTO + public profile extensions
    $ambassadorPicks = null;
    $ambassadorPicksRaw = array_filter([
        'restaurant' => $user['ambassador_restaurant'] ?? null,
        'spot'       => $user['ambassador_spot']       ?? null,
        'tip'        => $user['ambassador_tip']        ?? null,
        'story'      => $user['ambassador_story']      ?? null,
    ], static fn($v) => $v !== null && $v !== '');
    if (!empty($ambassadorPicksRaw)) {
        $ambassadorPicks = $ambassadorPicksRaw;
    }

    // current_city for the rank row ("#N in Ho Chi Minh City" + flag).
    // Distinct from home_city / homeCity (above) which is the user-edited
    // home tag - current_city follows last-geolocation, which is the
    // axis monthly_rank.city is scoped against. One small JOIN; country
    // comes along so the client renders the flag without a second hop.
    $currentCityName    = null;
    $currentCityCountry = null;
    if (!empty($user['current_city_id'])) {
        $cstmt = Database::pdo()->prepare("
            SELECT ch.name, ci.country
              FROM channels ch
              JOIN cities  ci ON ci.channel_id = ch.id
             WHERE ch.id = ?
        ");
        $cstmt->execute([$user['current_city_id']]);
        $crow = $cstmt->fetch(\PDO::FETCH_ASSOC);
        if ($crow) {
            if (is_string($crow['name'] ?? null) && $crow['name'] !== '') $currentCityName    = $crow['name'];
            if (is_string($crow['country'] ?? null) && $crow['country'] !== '') $currentCityCountry = $crow['country'];
        }
    }

    $dto = array_merge(
        UserResource::fromUser($user, [], ['isFriend' => $isFriend]),
        [
            // No age: never shown to others (2026-11-23); the owner sees it in their own settings.
            'homeCity'             => $user['home_city'] ?? null,
            'currentCity'          => $currentCityName,
            'currentCityCountry'   => $currentCityCountry,
            'aboutMe'              => $user['about_me'] ?? null,
            'interests'            => json_decode($user['interests'] ?? '[]', true),
            'vibeScore'            => $vibeScore['score'],
            'vibeCount'            => $vibeScore['count'],
            'ambassadorPicks'      => $ambassadorPicks,
            'pendingFriendRequest' => $pendingFriendRequest,
            'monthlyRank'          => MonthlyRankService::ranksForUser($user['id']),
        ],
    );

    // Profile visitors (2026-12-20): the visit, unless my "Show when I check a profile" is off (then no notification either).
    ProfileViews::record($viewer, $user['id']);
    // Profile view notification - deferred so PushService HTTP calls don't block the response.
    if ($viewer['id'] !== $user['id'] && ProfileViews::shows($viewer)) {
        $targetId   = $user['id'];
        $viewerId   = $viewer['id'];
        $viewerName = $viewer['display_name'] ?? 'Someone';
        register_shutdown_function(static function () use ($targetId, $viewerId, $viewerName): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            // A notification side effect must never surface as a 500 on the
            // profile fetch - especially without FPM, where this shutdown runs
            // before the response is flushed (an uncaught error here becomes the
            // HTTP status). Catch everything and log.
            try {
                // Atomic 10-min per-(viewer, target) cooldown. Replaces a racy
                // SELECT-then-create dedup that, under deferred concurrent profile
                // fetches, let multiple notifications + pushes through at once.
                if (NotificationRepository::shouldNotifyProfileView($viewerId, $targetId, 600)) {
                    NotificationRepository::create(
                        $targetId,
                        'profile_view',
                        "{$viewerName} checked your profile",
                        null,
                        ['viewerId' => $viewerId, 'viewerName' => $viewerName, 'senderUserId' => $viewerId]
                    );
                }
            } catch (\Throwable $e) {
                error_log('[profile_view] notify failed: ' . $e->getMessage());
            }
        });
    }

    Response::json(['user' => $dto]);
});

// ── /me/events MUST be registered before /{userId}/events ────────────────────
// The dynamic {userId} pattern matches ANY path segment, including the literal
// string "me". If /{userId}/events is registered first, requests to /me/events
// are captured with userId="me", which fails the hex-id validation and returns
// "Invalid userId". The specific /me route must come first.
$router->add('GET', '/api/v1/users/me/events', function () {
    $authUser = AuthService::requireAuth(); // 401 for guests - event ownership is registered-only
    $guestId  = $_GET['guestId'] ?? null;

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    $events = EventRepository::getByUser($guestId, $authUser['id']);
    Response::json(['events' => $events]);
});

// Preflight for the "1 event per calendar day" rule. Cheap (single COUNT),
// idempotent, safe to call on every CTA tap. Guests allowed (rule applies
// to them too, keyed by guest_id).
//
//   GET /api/v1/users/me/can-create-event?channelId=N&guestId=...
//   →   { canCreate, isLegend, todayCount, limit }
$router->add('GET', '/api/v1/users/me/can-create-event', function () {
    $authUser = AuthService::currentUser();         // nullable - guests too
    $guestId  = $_GET['guestId']   ?? null;
    $channel  = (int) ($_GET['channelId'] ?? 0);
    // Optional ?date=YYYY-MM-DD lets the create form re-check after the user
    // picks a non-today date. Defaults to today in city tz, which is what the
    // FAB preflight on the Now tab still wants.
    $dateParam = $_GET['date'] ?? null;

    if (!isValidGuestId($guestId) && $authUser === null) {
        Response::json(['error' => 'Identity required'], 401);
    }

    $city = $channel > 0 ? CityRepository::findById($channel) : null;
    $tz   = $city['timezone'] ?? 'UTC';

    $dateYmd = (is_string($dateParam) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam))
        ? $dateParam
        : (new DateTime('today', new DateTimeZone($tz)))->format('Y-m-d');

    $isLegend = (bool) ($authUser['_is_ambassador'] ?? false);
    $count    = EventRepository::eventsHostedOnDateCount(
        Database::pdo(),
        $authUser['id'] ?? null,
        $guestId,
        $dateYmd,
        $tz,
    );

    Response::json([
        'canCreate'  => $isLegend || $count === 0,
        'isLegend'   => $isLegend,
        'todayCount' => $count,  // historical key name; reflects $dateYmd's count
        'date'       => $dateYmd,
        'limit'      => 1,
    ]);
});

$router->add('GET', '/api/v1/users/{userId}/events', function (array $params) {
    $userId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $userId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }

    // Resolve guestId → userId if necessary so events are keyed on the registered account.
    $user = UserRepository::findById($userId) ?? UserRepository::findByGuestId($userId);
    if ($user === null) {
        Response::json(['events' => []]);
        return;
    }

    $events = EventRepository::getPublicByUserId($user['id']);
    Response::json(['events' => $events]);
});

// GET /api/v1/users/{userId}/hangouts - active hangouts the user created or
// joined, for the profile "Hangouts" tab. Each item has `is_owner`.
$router->add('GET', '/api/v1/users/{userId}/hangouts', function (array $params) {
    $userId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $userId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }
    $user = UserRepository::findById($userId) ?? UserRepository::findByGuestId($userId);
    if ($user === null) {
        Response::json(['hangouts' => []]);
        return;
    }
    Response::json(['hangouts' => TopicRepository::getByUser($user['id'])]);
});

// ── Friends ───────────────────────────────────────────────────────────────────

// POST /api/v1/users/{userId}/friends - send a friend request to {userId}.
//
// Behaviour change (vs. the legacy auto-add): the receiver must explicitly
// accept before user_friends gets populated. Mutual-add short-circuits: if the
// receiver had already sent the sender a pending request, that reverse request
// is auto-accepted and both users become friends immediately.
$router->add('POST', '/api/v1/users/{userId}/friends', function (array $params) {
    $viewer   = AuthService::requireAuth();
    $targetId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $targetId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }
    if ($targetId === $viewer['id']) {
        Response::json(['error' => 'Cannot friend yourself'], 400);
    }

    enforceRateLimit('friend_request_send', 30, 3600, $viewer['id']);

    $target = UserRepository::findById($targetId);
    if ($target === null || !empty($target['deleted_at'])) {
        Response::json(['error' => 'User not found'], 404);
    }

    // Block check (Apple G1.2): no contact across a block in either direction.
    // Surface as 404 so neither side leaks block state.
    if (BlockRepository::isBlockedBetween($viewer['id'], null, $targetId, null)) {
        Response::json(['error' => 'User not found'], 404);
    }

    // Already friends → nothing to do, but report it as a 200 so the client can
    // reconcile its local state (UI may have flipped optimistically).
    if (FriendRequestRepository::areFriends($viewer['id'], $targetId)) {
        Response::json(['ok' => true, 'friend' => true]);
    }

    $pending = FriendRequestRepository::findPendingBetween($viewer['id'], $targetId);

    // Mutual-add: receiver had already sent us a pending request → auto-accept.
    if ($pending !== null && $pending['sender_id'] === $targetId) {
        FriendRequestRepository::setStatus($pending['id'], 'accepted');
        FriendRequestRepository::insertFriendship($viewer['id'], $targetId);

        // Notify the original sender that their request was accepted (as if the
        // receiver had tapped Accept manually). Plus a WS event to flip their
        // open profile screen instantly.
        $accepterName = $viewer['display_name'] ?? 'Someone';
        NotificationRepository::create(
            $targetId,
            'friend_request_accepted',
            "{$accepterName} accepted your friend request",
            null,
            [
                'accepterUserId' => $viewer['id'],
                'accepterName'   => $accepterName,
            ]
        );
        broadcastUserEventToWs($targetId, 'friendRequestAccepted', [
            'requestId'      => $pending['id'],
            'accepterUserId' => $viewer['id'],
        ]);

        AnalyticsService::capture('friend_request_accepted', $viewer['id'], [
            'request_id' => $pending['id'],
            'sender_id'  => $targetId,
            'mutual'     => true,
        ]);

        Response::json(['ok' => true, 'friend' => true, 'request' => array_merge($pending, ['status' => 'accepted'])]);
    }

    // Idempotent re-send of an already-pending outgoing request.
    if ($pending !== null && $pending['sender_id'] === $viewer['id']) {
        Response::json(['ok' => true, 'request' => $pending]);
    }

    // Fresh request.
    // The screen it was sent from (2026-12-22; older apps send none). Body is optional JSON.
    $body    = Request::json();
    $source  = FriendRequestRepository::cleanSource(is_array($body) ? ($body['source'] ?? null) : null);
    $request = FriendRequestRepository::create($viewer['id'], $targetId, $source);

    $senderName = $viewer['display_name'] ?? 'Someone';
    NotificationRepository::create(
        $targetId,
        'friend_request_received',
        "{$senderName} sent you a friend request",
        null,
        [
            'requestId'    => $request['id'],
            'senderUserId' => $viewer['id'],
            'senderName'   => $senderName,
        ]
    );
    broadcastUserEventToWs($targetId, 'friendRequestReceived', [
        'request' => array_merge($request, [
            'other_user_id'      => $viewer['id'],
            'other_display_name' => $senderName,
            'other_photo_url'    => $viewer['profile_photo_url'] ?? null,
            'other_vibe'         => $viewer['vibe'] ?? null,
        ]),
    ]);

    AnalyticsService::capture('friend_request_sent', $viewer['id'], ['target_id' => $targetId, 'source' => $source ?? 'unknown']);

    Response::json(['ok' => true, 'request' => $request], 201);
});

// GET /api/v1/friend-requests/incoming - pending requests where I am the receiver.
$router->add('GET', '/api/v1/friend-requests/incoming', function () {
    $viewer = AuthService::requireAuth();

    $limit  = max(1, min(50, (int) ($_GET['limit'] ?? 50)));
    $page   = max(1, (int) ($_GET['page']  ?? 1));
    $offset = ($page - 1) * $limit;

    $rows  = FriendRequestRepository::listIncomingPending($viewer['id'], $limit, $offset);
    $total = FriendRequestRepository::incomingPendingCount($viewer['id']);

    Response::json([
        'requests' => $rows,
        'total'    => $total,
        'page'     => $page,
        'hasMore'  => ($offset + count($rows)) < $total,
    ]);
});

// GET /api/v1/friend-requests/outgoing - pending requests where I am the sender.
$router->add('GET', '/api/v1/friend-requests/outgoing', function () {
    $viewer = AuthService::requireAuth();

    $limit  = max(1, min(50, (int) ($_GET['limit'] ?? 50)));
    $page   = max(1, (int) ($_GET['page']  ?? 1));
    $offset = ($page - 1) * $limit;

    $rows = FriendRequestRepository::listOutgoingPending($viewer['id'], $limit, $offset);

    Response::json([
        'requests' => $rows,
        'page'     => $page,
        'hasMore'  => count($rows) === $limit,
    ]);
});

// GET /api/v1/friend-requests/incoming-count - drives the Me-tab badge.
// Cheap COUNT(*) so the client can refresh on focus without paging the list.
$router->add('GET', '/api/v1/friend-requests/incoming-count', function () {
    $viewer = AuthService::requireAuth();
    Response::json(['count' => FriendRequestRepository::incomingPendingCount($viewer['id'])]);
});

// GET /api/v1/me/friends - the Friends screen in one call (2026-12-23): my friends (flag, city, last activity),
// the requests I received and the ones I sent, and their counts. Blocked, banned and deleted accounts left out.
$router->add('GET', '/api/v1/me/friends', function () {
    $viewer = AuthService::requireAuth();
    Response::json(FriendRequestRepository::mine($viewer['id']));
});

// GET /api/v1/me/friends/today - the friends bar on Today (2026-12-23, docs/mockups/friends-today.html): who posted,
// the streaks for two, a friend's photo once I posted too, three suggestions when I have no friend yet.
$router->add('GET', '/api/v1/me/friends/today', function () {
    $viewer = AuthService::requireAuth();
    Response::json(FriendStreaks::today($viewer));
});

// GET /api/v1/me/friends/countries - the Passport's Friends tab (2026-12-23): stamps, "Find one", the Plus box.
$router->add('GET', '/api/v1/me/friends/countries', function () {
    $viewer = AuthService::requireAuth();
    Response::json(FriendCountries::view($viewer));
});

// GET /api/v1/me/friends/countries/{cc}/suggestion - "Find a friend in [country]": one free suggestion a day.
$router->add('GET', '/api/v1/me/friends/countries/{cc}/suggestion', function (array $params) {
    $viewer = AuthService::requireAuth();
    $cc = (string) ($params['cc'] ?? '');
    if (!preg_match('/^[A-Za-z]{2}$/', $cc)) Response::json(['error' => 'Invalid country'], 400);
    Response::json(FriendCountries::suggestion($viewer, $cc));
});

// POST /api/v1/me/plus-interest {kind: shown|chip|button, country?} - the Plus interest test (no price, no payment).
$router->add('POST', '/api/v1/me/plus-interest', function () {
    $viewer = AuthService::requireAuth();
    enforceRateLimit('plus_interest', 60, 3600, $viewer['id']);
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    FriendCountries::recordPlus($viewer['id'], (string) ($body['kind'] ?? ''), isset($body['country']) ? (string) $body['country'] : null);
    Response::json(['ok' => true]);
});

// POST /api/v1/friends/{userId}/nudge - "[name] is waiting for your photo": one per friend per day.
$router->add('POST', '/api/v1/friends/{userId}/nudge', function (array $params) {
    $viewer = AuthService::requireAuth();
    $id = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) Response::json(['error' => 'Invalid userId'], 400);
    enforceRateLimit('friend_nudge', 60, 86400, $viewer['id']);
    [$ok, $code] = FriendStreaks::nudge($viewer, $id);
    if (!$ok) Response::json(['error' => 'Cannot nudge', 'code' => $code], $code === 'not_friends' ? 404 : 409);
    AnalyticsService::capture('friend_nudge_sent', $viewer['id'], ['friend_id' => $id]);
    Response::json(['ok' => true]);
});

// POST /api/v1/friend-requests/{id}/accept - receiver accepts a pending request.
$router->add('POST', '/api/v1/friend-requests/{id}/accept', function (array $params) {
    $viewer = AuthService::requireAuth();
    $id     = $params['id'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        Response::json(['error' => 'Invalid request id'], 400);
    }

    $req = FriendRequestRepository::findById($id);
    if ($req === null) {
        Response::json(['error' => 'Request not found'], 404);
    }
    if ($req['receiver_id'] !== $viewer['id']) {
        Response::json(['error' => 'Forbidden'], 403);
    }
    if ($req['status'] !== 'pending') {
        Response::json(['error' => 'Request is no longer pending'], 409);
    }

    FriendRequestRepository::setStatus($id, 'accepted');
    FriendRequestRepository::insertFriendship($req['sender_id'], $req['receiver_id']);

    $accepterName = $viewer['display_name'] ?? 'Someone';
    NotificationRepository::create(
        $req['sender_id'],
        'friend_request_accepted',
        "{$accepterName} accepted your friend request",
        null,
        [
            'accepterUserId' => $viewer['id'],
            'accepterName'   => $accepterName,
        ]
    );
    broadcastUserEventToWs($req['sender_id'], 'friendRequestAccepted', [
        'requestId'      => $id,
        'accepterUserId' => $viewer['id'],
    ]);

    AnalyticsService::capture('friend_request_accepted', $viewer['id'], [
        'request_id' => $id,
        'sender_id'  => $req['sender_id'],
    ]);

    Response::json(['ok' => true]);
});

// POST /api/v1/friend-requests/{id}/decline - receiver declines a pending request.
// Per spec: NO notification to sender (avoids awkwardness), and since 2026-12-23 no WS event either.
$router->add('POST', '/api/v1/friend-requests/{id}/decline', function (array $params) {
    $viewer = AuthService::requireAuth();
    $id     = $params['id'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        Response::json(['error' => 'Invalid request id'], 400);
    }

    $req = FriendRequestRepository::findById($id);
    if ($req === null) {
        Response::json(['error' => 'Request not found'], 404);
    }
    if ($req['receiver_id'] !== $viewer['id']) {
        Response::json(['error' => 'Forbidden'], 403);
    }
    if ($req['status'] !== 'pending') {
        Response::json(['error' => 'Request is no longer pending'], 409);
    }

    FriendRequestRepository::setStatus($id, 'declined');
    // No event to the sender (2026-12-23): a decline tells them nothing, their request still reads as sent.

    AnalyticsService::capture('friend_request_declined', $viewer['id'], [
        'request_id' => $id,
        'sender_id'  => $req['sender_id'],
    ]);

    Response::json(['ok' => true]);
});

// DELETE /api/v1/friend-requests/{id} - sender cancels their own pending request.
$router->add('DELETE', '/api/v1/friend-requests/{id}', function (array $params) {
    $viewer = AuthService::requireAuth();
    $id     = $params['id'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        Response::json(['error' => 'Invalid request id'], 400);
    }

    $req = FriendRequestRepository::findById($id);
    if ($req === null) {
        Response::json(['error' => 'Request not found'], 404);
    }
    if ($req['sender_id'] !== $viewer['id']) {
        Response::json(['error' => 'Forbidden'], 403);
    }
    if (!in_array($req['status'], ['pending', 'declined'], true)) {
        Response::json(['error' => 'Request is no longer pending'], 409);
    }

    FriendRequestRepository::setStatus($id, 'cancelled');
    broadcastUserEventToWs($req['receiver_id'], 'friendRequestCancelled', ['requestId' => $id]);

    AnalyticsService::capture('friend_request_cancelled', $viewer['id'], [
        'request_id'  => $id,
        'receiver_id' => $req['receiver_id'],
    ]);

    Response::json(['ok' => true]);
});

// DELETE /api/v1/users/{userId}/friends - remove {userId} from my friends (auth required).
$router->add('DELETE', '/api/v1/users/{userId}/friends', function (array $params) {
    $viewer   = AuthService::requireAuth();
    $targetId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $targetId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }

    // Remove both directions so the friendship ends for both users.
    $pdo = Database::pdo();
    $pdo->prepare("DELETE FROM user_friends WHERE user_id = ? AND friend_id = ?")
        ->execute([$viewer['id'], $targetId]);
    $pdo->prepare("DELETE FROM user_friends WHERE user_id = ? AND friend_id = ?")
        ->execute([$targetId, $viewer['id']]);

    AnalyticsService::capture('friend_removed', $viewer['id'], ['target_id' => $targetId]);

    Response::json(['ok' => true]);
});

// GET /api/v1/users/{userId}/friends - list a user's friends (public, paginated).
$router->add('GET', '/api/v1/users/{userId}/friends', function (array $params) {
    $userId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $userId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }

    $limit  = max(1, min(50, (int) ($_GET['limit'] ?? 20)));
    $page   = max(1, (int) ($_GET['page']  ?? 1));
    $offset = ($page - 1) * $limit;

    $pdo = Database::pdo();

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM user_friends WHERE user_id = ?");
    $countStmt->execute([$userId]);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT u.id, u.display_name, u.profile_photo_url, u.profile_thumb_photo_url,
               u.vibe, u.created_at
        FROM user_friends f
        JOIN users u ON u.id = f.friend_id AND u.deleted_at IS NULL
        WHERE f.user_id = :uid
        ORDER BY f.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':uid', $userId);
    $stmt->bindValue(':limit',  $limit,  \PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $friends = array_map(static function (array $u): array {
        return UserResource::fromUser($u);
    }, $rows);

    Response::json([
        'friends' => $friends,
        'total'   => $total,
        'page'    => $page,
        'hasMore' => ($offset + count($rows)) < $total,
    ]);
});

// ── Vibes ─────────────────────────────────────────────────────────────────────
// POST /api/v1/users/{userId}/vibes  - create or update a vibe (auth required)
// GET  /api/v1/users/{userId}/vibes  - list vibes for a user + score

$router->add('POST', '/api/v1/users/{userId}/vibes', function (array $params) {
    $viewer = AuthService::requireAuth();
    $targetId = $params['userId'];

    if ($viewer['id'] === $targetId) {
        Response::json(['error' => 'You cannot leave a vibe for yourself'], 400);
        return;
    }

    // Check target exists and is not deleted
    $targetStmt = Database::pdo()->prepare("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL");
    $targetStmt->execute([$targetId]);
    if (!$targetStmt->fetchColumn()) {
        Response::json(['error' => 'User not found'], 404);
        return;
    }

    // Block check (Apple G1.2): no contact across a block in either direction.
    if (BlockRepository::isBlockedBetween($viewer['id'], null, $targetId, null)) {
        Response::json(['error' => 'User not found'], 404);
        return;
    }

    $body    = Request::json() ?? [];
    $rating  = isset($body['rating']) ? (int) $body['rating'] : 0;
    $message = isset($body['message']) ? mb_substr(trim(strip_tags($body['message'])), 0, 300) : null;

    if ($rating < 1 || $rating > 5) {
        Response::json(['error' => 'rating must be between 1 and 5'], 400);
        return;
    }

    // Detect new vs update before upsert so we only notify on first-time vibes.
    $existsStmt = Database::pdo()->prepare("SELECT 1 FROM user_vibes WHERE author_id = ? AND target_id = ?");
    $existsStmt->execute([$viewer['id'], $targetId]);
    $isNewVibe = !$existsStmt->fetchColumn();

    $vibe = VibeRepository::upsert($viewer['id'], $targetId, $rating, $message ?: null);

    if ($isNewVibe) {
        $actorName = $viewer['display_name'] ?? 'Someone';
        NotificationRepository::create(
            $targetId,
            'vibe_received',
            "{$actorName} sent you a vibe",
            null,
            [
                'actorId'   => $viewer['id'],
                'actorName' => $actorName,
                'vibeId'    => $vibe['id'],
            ]
        );
    }

    Response::json(['vibe' => $vibe], 201);
});

$router->add('GET', '/api/v1/users/{userId}/vibes', function (array $params) {
    $targetId = $params['userId'];
    $limit    = max(1, min(50, (int) ($_GET['limit'] ?? 20)));
    $offset   = max(0, (int) ($_GET['offset'] ?? 0));

    $vibes = VibeRepository::listForUser($targetId, $limit, $offset);
    $score = VibeRepository::scoreForUser($targetId);

    // My vibe - only if authenticated
    $myVibe = null;
    $viewer = AuthService::currentUser();
    if ($viewer && $viewer['id'] !== $targetId) {
        $myVibe = VibeRepository::myVibeFor($viewer['id'], $targetId);
    }

    Response::json([
        'vibes'   => $vibes,
        'score'   => $score['score'],
        'count'   => $score['count'],
        'myVibe'  => $myVibe,
    ]);
});

// ── Guest sessions ────────────────────────────────────────────────────────────

$router->add('POST', '/api/v1/guest/session', function () {
    // Crawlers / link previewers occasionally still execute JS and hit this.
    // Defense in depth: return a stub so we don't burn rate-limit slots or
    // pollute analytics with bot "guest_created" events. The web SPA also
    // skips React hydration for these UAs upstream (apps/web/src/main.jsx).
    if (Request::isBot()) {
        Response::json(['guestId' => 'bot', 'nickname' => 'bot'], 201);
    }

    enforceRateLimit('guest_session', 15, 3600);

    // Security audit C1: the guest gets a KEY (its secret, kept by the client and sent in X-Guest-Key) and its
    // PUBLIC id (guestId: the only id stored and shown). legacyGuestId: an older install's own 32-hex id, exchanged
    // once: its rows move to the new identity and the old id is retired (GuestIdentity::rotate). The raw body is
    // read here: on entry, apply() only rewrites guestId / guest_id, never legacyGuestId.
    $body = Request::json();
    $legacy = $body['legacyGuestId'] ?? null;
    if (GuestIdentity::isLegacyKey($legacy) && !DbRateLimiter::allow('guest_rotate|' . Request::ip(), 30, 3600)) {
        Response::json(['error' => 'Too many requests'], 429);
    }
    [$key, $guestId, $rotated] = GuestIdentity::isLegacyKey($legacy) ? GuestIdentity::rotate($legacy) : array_merge(GuestIdentity::issue(), [false]);

    $custom = trim(strip_tags($body['nickname'] ?? ''));
    $nickname = ($custom !== '' && mb_strlen($custom) <= 20)
        ? $custom
        : NicknameGenerator::generate();

    if (!$rotated) {
        // The campaign that brought the visitor (web: utm_* of the landing URL), on the event and set once on the person.
        $utm = UserSignups::cleanUtm(is_array($body['source'] ?? null) ? ($body['source']['utm'] ?? null) : null) ?? [];
        $utm = array_intersect_key($utm, array_flip(['utm_source', 'utm_medium', 'utm_campaign']));
        AnalyticsService::defer('guest_created', $guestId, ['nickname' => $nickname] + $utm + ($utm ? ['$set_once' => $utm] : []));
    }

    Response::json(['guestId' => $guestId, 'guestKey' => $key, 'nickname' => $nickname, 'rotated' => $rotated], 201);
});

// POST /api/v1/ws/ticket {conversationId?} → {ticket}: who this client is for the WebSocket server (security audit H1),
// from its session and its guest key, never from what it says. With conversationId: only for one of its participants.
$router->add('POST', '/api/v1/ws/ticket', function () {
    $key = WsTicket::key();
    if ($key === null) {
        Response::json(['error' => 'Live updates unavailable'], 503);
    }
    $user = AuthService::currentUser();
    $userId = $user['id'] ?? null;
    $body = Request::json() ?? [];
    $conversationId = isset($body['conversationId']) && is_string($body['conversationId']) ? $body['conversationId'] : null;
    if ($conversationId !== null) {
        if ($userId === null || !preg_match('/^[a-f0-9]{32}$/', $conversationId) || !ConversationRepository::isParticipant($conversationId, $userId)) {
            Response::json(['error' => 'Not a participant'], 403);
        }
    }
    Response::json(['ticket' => WsTicket::issue(['u' => $userId, 'g' => GuestIdentity::current(), 'c' => $conversationId], $key)]);
});

$router->add('POST', '/api/v1/location/resolve', function () {
    $body = Request::json();

    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $lat = $body['lat'] ?? null;
    $lng = $body['lng'] ?? null;

    if (!is_numeric($lat) || !is_numeric($lng)) {
        Response::json(['error' => 'lat and lng are required and must be numeric'], 400);
    }

    $lat = (float) $lat;
    $lng = (float) $lng;

    if ($lat < -90 || $lat > 90) {
        Response::json(['error' => 'lat must be between -90 and 90'], 400);
    }

    if ($lng < -180 || $lng > 180) {
        Response::json(['error' => 'lng must be between -180 and 180'], 400);
    }

    // Optional ISO-2 country code from the client's reverse-geocode (mobile:
    // native, web: Nominatim). Used to constrain nearest-city to the same
    // country and avoid cross-border snaps. Garbage / missing → ignored,
    // falls back to global nearest (back-compat for old clients).
    $country = $body['country'] ?? null;
    if ($country !== null) {
        if (!is_string($country) || !preg_match('/^[A-Za-z]{2}$/', $country)) {
            $country = null;
        } else {
            $country = strtoupper($country);
        }
    }

    // V5-01: the GeoNames city this position plays in, created at the first
    // visit; nobody beyond 50 km (the app shows the city picker). Before the
    // seeds are mapped to GeoNames, the legacy nearest city.
    $city = WorldCities::fromPosition($lat, $lng, $country);
    if ($city === null) {
        Response::json(['error' => 'No city within 50 km', 'code' => 'no_city'], 404);
    }

    // propose: true (V5 apps) - GPS never moves a city confirmed by GPS or
    // chosen by the user: it replaces only a guess (IP, profile, none), and
    // otherwise reports the new city so the app asks "Switch?" (POST /me/city).
    $propose = !empty($body['propose']);
    $switchFrom = null;

    // Two-signal transition rule for users.current_city_id (older apps).
    // Only runs for authenticated users (guests don't have a row in users).
    // State machine, atomic single-UPDATE:
    //   current IS NULL                                 → commit (first city ever)
    //   current = geo                                   → bump last_confirmed_at, clear pending
    //   pending = geo AND first_seen ≥ 10 min ago       → commit (second signal)
    //   pending = geo AND first_seen < 10 min ago       → keep pending (too soon)
    //   else                                            → set pending = geo, first_seen = now
    //
    // last_confirmed_at only advances when a signal matches current_city_id,
    // so the 30-day inactive TTL in Phase D measures actual presence.
    $authUserForCity = AuthService::currentUser();
    if ($authUserForCity !== null) {
        $geoChannelId = 'city_' . $city['id'];
        // Snapshot the old city BEFORE the UPDATE - the CASE expression
        // may or may not flip current_city_id this call depending on the
        // two-signal gate. We compare old vs. new after the UPDATE to
        // decide whether a rank recalc is warranted (geolocation pings
        // are frequent; recalc only when the city actually moves).
        $stmtOld = Database::pdo()->prepare("SELECT current_city_id FROM users WHERE id = ?");
        $stmtOld->execute([$authUserForCity['id']]);
        $oldCityIdForRank = $stmtOld->fetchColumn() ?: null;
        // A city that was only guessed (an IP-placed first join, a profile's home
        // city, or set before current_city_source existed) gives way to GPS at
        // once; a GPS or manual city keeps the two-signal rule. Any GPS commit
        // or confirmation marks the city 'gps'.
        $hasSource = citySourceSql('gps') !== '';
        $guess = $hasSource ? "(current_city_id IS NULL OR COALESCE(current_city_source, '') NOT IN ('gps', 'manual'))" : "(current_city_id IS NULL)";
        $two   = $propose ? "false" : "(pending_city_id = :geo AND pending_city_first_seen_at < now() - interval '10 minutes')";
        $hit   = "(current_city_id = :geo OR {$guess} OR {$two})";
        Database::pdo()->prepare("
            UPDATE users SET
              current_city_id = CASE
                WHEN current_city_id = :geo THEN current_city_id
                WHEN {$guess} OR {$two} THEN :geo
                ELSE current_city_id
              END,
              current_city_set_at = CASE
                WHEN current_city_id = :geo THEN current_city_set_at
                WHEN {$guess} OR {$two} THEN now()
                ELSE current_city_set_at
              END,
              current_city_last_confirmed_at = CASE
                WHEN {$hit} THEN now()
                ELSE current_city_last_confirmed_at
              END,
              " . ($hasSource ? "current_city_source = CASE WHEN {$hit} THEN 'gps' ELSE current_city_source END," : '') . "
              pending_city_id = CASE
                WHEN {$hit} THEN NULL
                WHEN pending_city_id = :geo THEN pending_city_id
                ELSE :geo
              END,
              pending_city_first_seen_at = CASE
                WHEN {$hit} THEN NULL
                WHEN pending_city_id = :geo THEN pending_city_first_seen_at
                ELSE now()
              END
            WHERE id = :user_id
        ")->execute([
            'geo'     => $geoChannelId,
            'user_id' => $authUserForCity['id'],
        ]);

        // Re-fetch to see whether the CASE actually flipped the city.
        // The two-signal gate means most pings are no-ops; only recalc
        // when current_city_id actually changed.
        $stmtNew = Database::pdo()->prepare("SELECT current_city_id FROM users WHERE id = ?");
        $stmtNew->execute([$authUserForCity['id']]);
        $newCityIdForRank = $stmtNew->fetchColumn() ?: null;
        if ($newCityIdForRank !== $oldCityIdForRank) {
            MonthlyRankService::recalcAfterCityChange(
                $authUserForCity['id'],
                $oldCityIdForRank ?: null,
                $newCityIdForRank ?: null,
            );
        }
        if ($propose && $newCityIdForRank !== null && $newCityIdForRank !== $geoChannelId) {
            $from = CityRepository::findById((int) substr((string) $newCityIdForRank, 5));
            if ($from !== null) {
                $switchFrom = ['channelId' => $from['id'], 'city' => $from['name'], 'country' => $from['country']];
            }
        }
    }

    // name / shortName: in the app's language (body locale), V5 apps show them.
    Response::json(worldCityPayload($city, DailyI18n::normalize($body['locale'] ?? 'en')) + [
        // propose mode: the account's city GPS did not replace - the app offers the switch.
        'switchFrom' => $switchFrom,
    ]);
});

// POST /api/v1/me/city
// Explicit manual city switch: "Not in [city]? Change" (a city search) and the
// GPS "Switch?" sheet. Immediately commits the chosen city as current_city_id,
// source 'manual'. Open to everyone since V5-01 (Legends only before), a few
// changes a day. Body: { channelId: int | string } - 42 or "city_42" - or
// { geonameId: int } for a city picked in the search, created when needed
// (Brooklyn plays in New York City).
$router->add('POST', '/api/v1/me/city', function () {
    $user = AuthService::requireAuth();

    if (!($user['_is_ambassador'] ?? false) && !DbRateLimiter::allow('me_city|' . $user['id'], 10, 86400)) {
        Response::json(['error' => 'Too many city changes today', 'code' => 'city_change_limit'], 429);
    }

    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid JSON body'], 400);

    $geonameId = $body['geonameId'] ?? null;
    if ($geonameId !== null) {
        if (!is_int($geonameId) && !ctype_digit((string) $geonameId)) Response::json(['error' => 'Invalid geonameId'], 400);
        if (!DbRateLimiter::allow('city_pick|' . Request::ip(), 30, 3600)) {
            Response::json(['error' => 'Too many requests'], 429);
        }
        $picked = WorldCities::fromPick((int) $geonameId);
        if ($picked === null) Response::json(['error' => 'Unknown city'], 404);
        $body['channelId'] = $picked['id'];
    }

    $raw = $body['channelId'] ?? null;
    if ($raw === null || $raw === '') Response::json(['error' => 'channelId is required'], 400);

    // Accept "city_42" or 42 (number/string). Reject anything else.
    $channelId = is_int($raw) || ctype_digit((string) $raw)
        ? 'city_' . $raw
        : (is_string($raw) && preg_match('/^city_\d+$/', $raw) ? $raw : null);
    if ($channelId === null) Response::json(['error' => 'Invalid channelId'], 400);
    $mergedInto = CityRepository::mergedInto((int) substr($channelId, 5));
    if ($mergedInto !== null) $channelId = 'city_' . $mergedInto;

    // Validate the channel exists and is an active city.
    $stmt = Database::pdo()->prepare("
        SELECT 1 FROM channels WHERE id = ? AND type = 'city' AND status = 'active' LIMIT 1
    ");
    $stmt->execute([$channelId]);
    if (!$stmt->fetchColumn()) Response::json(['error' => 'Unknown city'], 404);

    // Snapshot the old city so we can recalc its monthly ranks after the
    // user moves out (their rank slot frees up; everyone else's positions
    // shift). Same pattern in /location/resolve and the admin path.
    $stmt = Database::pdo()->prepare("SELECT current_city_id FROM users WHERE id = ?");
    $stmt->execute([$user['id']]);
    $oldCityId = $stmt->fetchColumn() ?: null;

    Database::pdo()->prepare("
        UPDATE users SET
          current_city_id                = :city,
          current_city_set_at            = now(),
          current_city_last_confirmed_at = now(),
          pending_city_id                = NULL,
          pending_city_first_seen_at     = NULL
          " . citySourceSql('manual') . "
        WHERE id = :user_id
    ")->execute([
        'city'    => $channelId,
        'user_id' => $user['id'],
    ]);

    // Only recalc when the city actually changed (Legend tapping the
    // same city is a no-op; skip the SQL hit).
    if ($oldCityId !== $channelId) {
        MonthlyRankService::recalcAfterCityChange($user['id'], $oldCityId ?: null, $channelId);
    }

    // PR16 - also upsert the legacy user_city_memberships row so the manual
    // switch counts as membership under BOTH feature-flag modes:
    //   - MEMBERS_USE_CURRENT_CITY=on  → the UPDATE above already covers it
    //     (members list filters on current_city_id).
    //   - MEMBERS_USE_CURRENT_CITY=off (default) → members list unions on
    //     user_city_memberships rows; without this insert, switching cities
    //     wouldn't add the user to the new city's roster until they later
    //     hit POST /channels/:id/join (the explicit join path).
    // Same shape as the upsert in /channels/:id/join.
    try {
        Database::pdo()->prepare("
            INSERT INTO user_city_memberships (user_id, channel_id, first_seen_at, last_seen_at)
            VALUES (?, ?, now(), now())
            ON CONFLICT (user_id, channel_id) DO UPDATE SET last_seen_at = now()
        ")->execute([$user['id'], $channelId]);
    } catch (\Throwable $e) {
        // Non-fatal - the current_city_id update is the primary signal; the
        // membership row is a belt-and-braces backup for the legacy union.
        error_log('[me/city] membership upsert failed: ' . $e->getMessage());
    }

    $city = CityRepository::findById((int) substr($channelId, 5));
    Response::json(['ok' => true] + ($city !== null ? worldCityPayload($city, DailyI18n::normalize($body['locale'] ?? 'en')) : []) + ['channelId' => $channelId]);
});

// ── World cities (V5-01) ──────────────────────────────────────────────────────

/** A Hilads city for the apps, named in $locale when GeoNames has it. */
function worldCityPayload(array $city, string $locale): array
{
    $gid = $city['geoname_id'] ?? null;
    return [
        'channelId' => $city['id'],
        'city'      => $city['name'],
        'name'      => ($gid !== null && $locale !== 'en' ? WorldCities::localName((int) $gid, $locale) : null) ?? $city['name'],
        'shortName' => $city['short_name_i18n'][$locale] ?? (in_array($locale, ['ar', 'hi', 'ja', 'ko', 'ru', 'th', 'zh-hans', 'zh-hant'], true) ? null : ($city['short_name'] ?? null)),
        'country'   => $city['country'],
        'timezone'  => $city['timezone'],
        'geonameId' => $gid,
    ];
}

// GET /api/v1/cities/search?q=&locale=
// Every GeoNames city whose name (any of our locales) starts with q, most
// populous first: where a pick plays (playsIn) and its Hilads channelId when
// the city exists already. Picking one: POST /cities/pick or /me/city.
$router->add('GET', '/api/v1/cities/search', function () {
    enforceRateLimit('city_search', 60, 60);
    $q = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($q) > 60) Response::json(['error' => 'q is too long'], 400);
    Response::json(['cities' => WorldCities::search($q, DailyI18n::normalize($_GET['locale'] ?? 'en'))]);
});

// GET /api/v1/cities/active?locale=
// The cities with activity (members now, or photos in the last 90 days), most
// members first: the scope selector's list.
$router->add('GET', '/api/v1/cities/active', function () {
    $locale = DailyI18n::normalize($_GET['locale'] ?? 'en');
    $cities = WorldCities::active();
    if ($locale !== 'en') {
        $names = WorldCities::localNames(array_values(array_filter(array_column($cities, 'geonameId'))), $locale);
        foreach ($cities as &$c) {
            $c['name'] = $c['geonameId'] !== null ? ($names[$c['geonameId']] ?? $c['name']) : $c['name'];
        }
        unset($c);
    }
    Response::json(['cities' => $cities]);
});

// GET /api/v1/cities/by-id/{id}?locale= - one city by its channel id (42 or
// city_42): the app checks its saved city without loading the whole list.
$router->add('GET', '/api/v1/cities/by-id/{id}', function (array $params) {
    if (!preg_match('/^(?:city_)?(\d+)$/', (string) ($params['id'] ?? ''), $m)) {
        Response::json(['error' => 'Invalid id'], 400);
    }
    // A merged city answers with the city it lives in now (mergedFrom): the
    // app replaces the id it kept.
    $id   = (int) $m[1];
    $into = CityRepository::findById($id) === null ? CityRepository::mergedInto($id) : null;
    $city = CityRepository::findById($into ?? $id);
    if ($city === null) Response::json(['error' => 'Unknown city'], 404);
    Response::json(worldCityPayload($city, DailyI18n::normalize($_GET['locale'] ?? 'en')) + ['mergedFrom' => $into !== null ? $id : null]);
});

// POST /api/v1/cities/pick { geonameId } - the Hilads city a city picked in
// the search plays in, created at its first pick. Guests keep it on the
// device; an account sets it with /me/city.
$router->add('POST', '/api/v1/cities/pick', function () {
    $body = Request::json();
    $gid  = $body['geonameId'] ?? null;
    if (!is_int($gid) && !ctype_digit((string) $gid)) Response::json(['error' => 'geonameId is required'], 400);
    if (!DbRateLimiter::allow('city_pick|' . Request::ip(), 30, 3600)) {
        Response::json(['error' => 'Too many requests'], 429);
    }
    $city = WorldCities::fromPick((int) $gid);
    if ($city === null) Response::json(['error' => 'Unknown city'], 404);
    Response::json(worldCityPayload($city, DailyI18n::normalize($body['locale'] ?? 'en')));
});

// POST /api/v1/me/dismiss-public-optin
// Called once when the user dismisses the first-time public-default opt-in
// modal on the challenge create form. Flips users.has_seen_public_optin to
// TRUE so we never show the modal again to this user. Idempotent - calling
// again is a no-op.
//
// Body: none (or empty {}). Auth required (the modal only shows to logged-
// in users; guests can't create challenges anyway).
$router->add('POST', '/api/v1/me/dismiss-public-optin', function () {
    $user = AuthService::requireAuth();
    Database::pdo()
        ->prepare("UPDATE users SET has_seen_public_optin = TRUE WHERE id = ?")
        ->execute([$user['id']]);
    Response::json(['ok' => true, 'hasSeenPublicOptin' => true]);
});

// ── Deep link / share resolution ──────────────────────────────────────────────

// GET /api/v1/cities/by-slug/{slug}
// Resolves a URL slug to a city. Slug is derived from city name (lowercase, hyphens).
// Used when a shared /city/:slug link is opened cold.
$router->add('GET', '/api/v1/cities/by-slug/{slug}', function (array $params) {
    $slug = strtolower(trim($params['slug'] ?? ''));
    if ($slug === '') {
        Response::json(['error' => 'Missing slug'], 400);
    }

    $build = static function () use ($slug): ?array {
        foreach (CityRepository::all() as $city) {
            // The folded slug ("san-jose") or the older one ("san-jos"); the answer carries the folded one.
            if (!DailyRules::citySlugMatches((string) $city['name'], $slug)) continue;
            $citySlug = DailyRules::citySlug((string) $city['name']);
            // Chat volume drives SEO indexability (consumed by the prerender's
            // robots logic). City chat messages are keyed by the 'city_<id>'
            // channel; count every row (text/image + system) - a city with any
            // activity at all is worth indexing.
            $stmt = Database::pdo()->prepare("SELECT COUNT(*) FROM messages WHERE channel_id = ?");
            $stmt->execute(['city_' . $city['id']]);
            return [
                'channelId'    => $city['id'],
                'city'         => $city['name'],
                'country'      => $city['country'] ?? null,
                'timezone'     => $city['timezone'],
                'slug'         => $citySlug,
                'messageCount' => (int) $stmt->fetchColumn(),
            ];
        }
        return null;
    };

    // Crawler hits (prerender, ×19 locales) are cached to spare Postgres; the
    // live app computes fresh. City metadata is very stable → 30 min.
    $payload = isset($_SERVER['HTTP_X_HILADS_SSR'])
        ? Cache::remember("city_by_slug:$slug", 1800, $build)
        : $build();

    if ($payload === null) {
        // A merged city's old page: where it lives now (the prerender 301s to it).
        $to = mergedCityBySlug($slug);
        if ($to !== null) {
            Response::json(['error' => 'City merged', 'code' => 'city_merged', 'channelId' => $to['id'], 'city' => $to['name'],
                'slug' => DailyRules::citySlug((string) $to['name'])], 404);
        }
        Response::json(['error' => 'City not found'], 404);
    }
    Response::json($payload);
});

/** The city a merged city with this slug now lives in, or null. */
function mergedCityBySlug(string $slug): ?array
{
    try {
        $rows = Database::pdo()->query("
            SELECT ch.id, ch.name FROM channels ch WHERE ch.type = 'city' AND ch.status = 'merged'
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable) {
        return null;
    }
    foreach ($rows as $r) {
        if (!DailyRules::citySlugMatches((string) $r['name'], $slug)) continue;
        $into = CityRepository::mergedInto((int) substr($r['id'], 5));
        return $into !== null ? CityRepository::findById($into) : null;
    }
    return null;
}

// GET /api/v1/events/{eventId}/venue-redirect
// Resolve a (possibly expired) event-occurrence channel_id to its venue,
// regardless of expires_at. Used by the prerender to keep 301s working
// during the SEO transition window after we stop materializing venue
// occurrences - Google has /event/<hash> URLs cached that we need to
// keep redirecting to /venue/<series_id> for weeks.
$router->add('GET', '/api/v1/events/{eventId}/venue-redirect', function (array $params) {
    $eventId = $params['eventId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }

    $stmt = Database::pdo()->prepare("
        SELECT es.id AS series_id, es.title
          FROM channel_events ce
          JOIN event_series es ON es.id = ce.series_id
         WHERE ce.channel_id = ?
           AND es.source = 'import'
           AND (es.source_key LIKE 'places:v1:%' OR es.source_key LIKE 'static:v1:%')
         LIMIT 1
    ");
    $stmt->execute([$eventId]);
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$row) Response::json(['venue' => null], 404);

    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $row['title'])), '-');
    Response::json(['venue' => [
        'id'   => $row['series_id'],
        'slug' => $slug,
    ]]);
});

// GET /api/v1/events/{eventId}/redirect
// Maps a retired recurring-occurrence channel_id → its surviving canonical
// event channel_id (event_redirects table, populated by the collapse migration).
// The prerender's 404-fallback uses this to 301 old /event/<occurrence-hex> URLs
// Google cached to the canonical event. Returns the bare canonical hex; the
// prerender's own bare-hex→slug 301 produces the final slug URL.
$router->add('GET', '/api/v1/events/{eventId}/redirect', function (array $params) {
    $eventId = strtolower(trim($params['eventId'] ?? ''));
    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }
    $to = EventRedirectRepository::resolve($eventId);
    if ($to === null) {
        Response::json(['to' => null], 404);
    }
    Response::json(['to' => $to]);
});

// GET /api/v1/link-preview?url=<URL>
// Open Graph preview for a URL posted in chat. SSRF-guarded + 24h cached so
// the same URL across many messages costs one upstream fetch. Returns
// { preview: { url, title, description, image, site_name } } where any field
// may be null (missing OG / fetch failure - still cached so we don't retry hot).
$router->add('GET', '/api/v1/link-preview', function () {
    $url = trim((string) ($_GET['url'] ?? ''));
    if ($url === '') {
        Response::json(['error' => 'Missing url'], 400);
    }
    enforceRateLimit('link_preview', 120, 60); // 120/min/IP - plenty for chat browsing

    $preview = LinkPreviewService::get($url);
    if ($preview === null) {
        Response::json(['error' => 'Unsafe or invalid url'], 400);
    }

    // Browser caches 1h, Vercel CDN 24h with SWR - the URL is highly cacheable.
    header('Cache-Control: public, max-age=3600, s-maxage=86400, stale-while-revalidate=86400');
    Response::json(['preview' => $preview]);
});

// GET /api/v1/venues/{venueId}
// Returns a single venue (coffee shop / bar) by its event_series.id (16-hex).
// SEO target: venues get their own LocalBusiness page, distinct from events.
// Returns 404 for any event_series row that isn't a seeded venue.
$router->add('GET', '/api/v1/venues/{venueId}', function (array $params) {
    $venueId = $params['venueId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $venueId)) {
        Response::json(['error' => 'Invalid venueId'], 400);
    }

    $venue = EventSeriesRepository::findVenue($venueId);
    if ($venue === null) {
        Response::json(['error' => 'Venue not found'], 404);
    }

    Response::json(['venue' => $venue]);
});

// ── Category × city pages ────────────────────────────────────────────────────
// Category × city URL pattern: /city/<slug>/<category>. Targets long-tail
// queries like "coffee meetups paris" or "drinks london". Allowlist matches
// EVENT_TYPES used by the SPA so the SPA can pre-apply the filter when a
// category deep-link lands.

// Allowlist of indexable categories. Anything else returns 404 so we don't
// open arbitrary thin pages to crawlers. Order here defines the order in
// the city page's "Browse by category" section.
function categoryMeta(): array
{
    return [
        'coffee' => ['label' => 'coffee meetups',       'venue_event_type' => 'coffee'],
        'drinks' => ['label' => 'drinks & nightlife',   'venue_event_type' => 'drinks'],
        'music'  => ['label' => 'music events',         'venue_event_type' => null],
        'food'   => ['label' => 'food meetups',         'venue_event_type' => null],
        'meetup' => ['label' => 'meetups',              'venue_event_type' => null],
        'party'  => ['label' => 'parties',              'venue_event_type' => null],
    ];
}

function resolveCityBySlug(string $slug): ?array
{
    $slug = strtolower(trim($slug));
    if ($slug === '') return null;
    foreach (CityRepository::all() as $c) {
        if (DailyRules::citySlugMatches((string) $c['name'], $slug)) return $c;
    }
    return null;
}

// GET /api/v1/cities/{slug}/categories/{category}
// Returns events + venues in the category bucket. 404 when both are empty.
// Body is consumed by the prerender to build /city/<slug>/<category> body
// and JSON-LD.
$router->add('GET', '/api/v1/cities/{slug}/categories/{category}', function (array $params) {
    $slug      = $params['slug']     ?? '';
    $category  = strtolower($params['category'] ?? '');
    $catMeta   = categoryMeta();

    if (!isset($catMeta[$category])) {
        Response::json(['error' => 'Unknown category'], 404);
    }

    $city = resolveCityBySlug($slug);
    if ($city === null) {
        Response::json(['error' => 'City not found'], 404);
    }

    $cityChannel = 'city_' . $city['id'];
    $pdo         = Database::pdo();

    // Events with this event_type, excluding venue-derived occurrences.
    // Joins event_series so we can filter out the seeded-venue series via
    // the same source_key pattern used elsewhere. expires_at > now() keeps
    // it to active/upcoming rows.
    $stmt = $pdo->prepare("
        SELECT ce.channel_id AS id,
               ce.title,
               ce.event_type AS type,
               ce.location,
               EXTRACT(EPOCH FROM ce.starts_at)::INTEGER AS starts_at,
               ce.series_id,
               ce.host_nickname
          FROM channel_events ce
          LEFT JOIN event_series es ON es.id = ce.series_id
         WHERE ce.city_id      = ?
           AND ce.event_type   = ?
           AND ce.expires_at   > now()
           AND (es.id IS NULL
                OR es.source <> 'import'
                OR (es.source_key NOT LIKE 'places:v1:%'
                    AND es.source_key NOT LIKE 'static:v1:%'))
         ORDER BY ce.starts_at ASC
         LIMIT 50
    ");
    $stmt->execute([$cityChannel, $category]);
    $events = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    // Venues that match this category's venue_event_type (coffee → cafes,
    // drinks → bars). Categories without a venue mapping return empty here.
    $venues = [];
    if ($catMeta[$category]['venue_event_type'] !== null) {
        $vStmt = $pdo->prepare("
            SELECT es.id, es.title, es.location, es.event_type
              FROM event_series es
             WHERE es.city_id   = ?
               AND es.event_type = ?
               AND (es.ends_on IS NULL OR es.ends_on >= CURRENT_DATE)
               AND es.source = 'import'
               AND (es.source_key LIKE 'places:v1:%' OR es.source_key LIKE 'static:v1:%')
             ORDER BY es.title
             LIMIT 50
        ");
        $vStmt->execute([$cityChannel, $catMeta[$category]['venue_event_type']]);
        $venues = $vStmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    // Truly empty bucket → 404 so the prerender doesn't generate a thin page.
    if (empty($events) && empty($venues)) {
        Response::json(['error' => 'No content in this category'], 404);
    }

    Response::json([
        'category' => [
            'slug'   => $category,
            'label'  => $catMeta[$category]['label'],
        ],
        'city' => [
            'channelId' => (int) $city['id'],
            'name'      => $city['name'],
            'country'   => $city['country'] ?? null,
            'timezone'  => $city['timezone'] ?? 'UTC',
            'slug'      => $slug,
        ],
        'events' => array_map(static fn(array $e) => [
            'id'             => $e['id'],
            'title'          => $e['title'],
            'type'           => $e['type'],
            'location'       => $e['location'],
            'starts_at'      => (int) $e['starts_at'],
            'host_nickname'  => $e['host_nickname'] ?? null,
        ], $events),
        'venues' => array_map(static fn(array $v) => [
            'id'         => $v['id'],
            'name'       => $v['title'],
            'address'    => $v['location'],
            'category'   => $v['event_type'] === 'drinks' ? 'bar' : 'cafe',
        ], $venues),
        'total_events' => count($events),
        'total_venues' => count($venues),
    ]);
});

// GET /api/v1/sitemap/categories
// Returns all (city slug, category) pairs that pass the threshold for
// inclusion in the sitemap. Threshold: combined events + venues ≥ 3.
$router->add('GET', '/api/v1/sitemap/categories', function () {
    $cats    = categoryMeta();
    $pdo     = Database::pdo();
    $pairs   = [];

    // Single query: counts of (city, event_type) for active non-venue events.
    $eventStmt = $pdo->query("
        SELECT ce.city_id,
               ce.event_type,
               COUNT(*) AS n
          FROM channel_events ce
          LEFT JOIN event_series es ON es.id = ce.series_id
         WHERE ce.expires_at > now()
           AND (es.id IS NULL
                OR es.source <> 'import'
                OR (es.source_key NOT LIKE 'places:v1:%'
                    AND es.source_key NOT LIKE 'static:v1:%'))
         GROUP BY ce.city_id, ce.event_type
    ");
    $eventCounts = [];
    foreach ($eventStmt as $row) {
        $eventCounts[$row['city_id']][$row['event_type']] = (int) $row['n'];
    }

    // Venue counts by (city, event_type). Only coffee + drinks.
    $venueStmt = $pdo->query("
        SELECT es.city_id,
               es.event_type,
               COUNT(*) AS n
          FROM event_series es
         WHERE (es.ends_on IS NULL OR es.ends_on >= CURRENT_DATE)
           AND es.source = 'import'
           AND (es.source_key LIKE 'places:v1:%' OR es.source_key LIKE 'static:v1:%')
         GROUP BY es.city_id, es.event_type
    ");
    $venueCounts = [];
    foreach ($venueStmt as $row) {
        $venueCounts[$row['city_id']][$row['event_type']] = (int) $row['n'];
    }

    foreach (CityRepository::all() as $c) {
        $cityChannel = 'city_' . $c['id'];
        $citySlug    = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($c['name'])), '-');
        foreach ($cats as $key => $meta) {
            $evCount  = $eventCounts[$cityChannel][$key] ?? 0;
            $vKey     = $meta['venue_event_type'];
            $venCount = $vKey ? ($venueCounts[$cityChannel][$vKey] ?? 0) : 0;
            if (($evCount + $venCount) >= 3) {
                $pairs[] = [
                    'city_slug' => $citySlug,
                    'category'  => $key,
                    'events'    => $evCount,
                    'venues'    => $venCount,
                ];
            }
        }
    }

    Response::json(['pairs' => $pairs, 'total' => count($pairs)]);
});

// GET /api/v1/sitemap/venues
// Global venue list across every city. Single-call endpoint used by
// gen-sitemap.mjs. Returns minimum fields to compose /venue/<slug>-<id> URLs.
$router->add('GET', '/api/v1/sitemap/venues', function () {
    $stmt = Database::pdo()->query("
        SELECT es.id,
               es.title,
               c.name AS city_name,
               EXTRACT(EPOCH FROM es.created_at)::INTEGER AS created_at
          FROM event_series es
          JOIN channels c ON c.id = es.city_id
         WHERE es.source = 'import'
           AND (es.source_key LIKE 'places:v1:%' OR es.source_key LIKE 'static:v1:%')
           AND (es.ends_on IS NULL OR es.ends_on >= CURRENT_DATE)
         ORDER BY es.city_id, es.title
    ");
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    Response::json([
        'venues' => array_map(static fn(array $r) => [
            'id'         => $r['id'],
            'name'       => $r['title'],
            'city_name'  => $r['city_name'],
            'updated_at' => (int) $r['created_at'],
        ], $rows),
        'total'  => count($rows),
    ]);
});

// GET /api/v1/sitemap/events
// Global list of indexable event pages (/event/<slug>-<id>) across every city.
// Single-call endpoint used by the dynamic sitemap (apps/web/api/sitemap.mjs).
//
// Inclusion rules - must match what /event/<id> actually serves as indexable:
//   - expires_at > now() ⇒ excludes both expired AND soft-deleted events
//     (soft-deleted events get expires_at pushed into the past), so we never
//     list a 410/removed page.
//   - NOT a venue occurrence - venues have their own /venue/<slug>-<id> page;
//     this is the same non-venue filter used by /api/v1/sitemap/categories.
//   - ONE occurrence per recurring series - a recurring series (e.g. a daily
//     "happy hours") generates many near-identical dated occurrence pages.
//     Advertising them all made Google cluster them as duplicates ("Google
//     chose a different canonical"). We emit only the soonest non-expired
//     occurrence per series (via DISTINCT ON); one-off events (series_id NULL)
//     are all kept. Cuts crawl sprawl and the response payload.
// Hangouts/topics are a different entity entirely and never appear here.
// Index-backed by idx_channel_events_expires. LIMIT keeps us inside one
// 50k-URL sitemap file; realistic active-event counts are far below it.
$router->add('GET', '/api/v1/sitemap/events', function () {
    // updated_at is bumped on every Hilads-event edit (EventRepository::update)
    // so this is a real change-signal for Google. TM-imported events keep
    // updated_at = created_at because re-syncs are no-ops most of the time
    // and we don't want false re-crawl signals every cron tick.
    $stmt = Database::pdo()->query("
        SELECT id, title, updated_at FROM (
            SELECT DISTINCT ON (COALESCE(ce.series_id, ce.channel_id))
                   ce.channel_id                              AS id,
                   ce.title                                   AS title,
                   ce.starts_at                               AS starts_at,
                   EXTRACT(EPOCH FROM ce.updated_at)::INTEGER AS updated_at
              FROM channel_events ce
              LEFT JOIN event_series es ON es.id = ce.series_id
             WHERE ce.expires_at > now()
               AND (es.id IS NULL
                    OR es.source <> 'import'
                    OR (es.source_key NOT LIKE 'places:v1:%'
                        AND es.source_key NOT LIKE 'static:v1:%'))
             -- Prefer the canonical recurring row (occurrence_date IS NULL → sorts
             -- first) over any legacy materialized occurrence during the migration
             -- window, so DISTINCT ON never emits a soon-to-be-deleted occurrence.
             ORDER BY COALESCE(ce.series_id, ce.channel_id),
                      (ce.occurrence_date IS NOT NULL),
                      ce.starts_at
        ) dedup
        ORDER BY dedup.starts_at
        LIMIT 40000
    ");
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    Response::json([
        'events' => array_map(static fn(array $r) => [
            'id'         => $r['id'],
            'title'      => $r['title'],
            'updated_at' => (int) $r['updated_at'],
        ], $rows),
        'total'  => count($rows),
    ]);
});

// GET /api/v1/cities/{slug}/venues
// Lists active venues in a city. Used by the city page + sitemap generator.
// Resolves slug to a city channel before query.
$router->add('GET', '/api/v1/cities/{slug}/venues', function (array $params) {
    $slug = strtolower(trim($params['slug'] ?? ''));
    if ($slug === '') {
        Response::json(['error' => 'Missing slug'], 400);
    }

    $build = static function () use ($slug): ?array {
        $city = null;
        foreach (CityRepository::all() as $c) {
            if (DailyRules::citySlugMatches((string) $c['name'], $slug)) { $city = $c; break; }
        }
        if ($city === null) return null;

        $venues = EventSeriesRepository::listVenuesByCity((int) $city['id']);
        return [
            'venues'  => array_map(static fn(array $v) => [
                'id'         => $v['id'],
                'name'       => $v['title'],
                'address'    => $v['location'],
                'category'   => $v['event_type'] === 'drinks' ? 'bar' : 'cafe',
                'event_type' => $v['event_type'],
                'updated_at' => (int) $v['created_at'],
            ], $venues),
            'total'   => count($venues),
        ];
    };

    // Crawler hits cached (×19 locales collapse to one query); app computes fresh.
    // Venue lists change rarely → 30 min.
    $payload = isset($_SERVER['HTTP_X_HILADS_SSR'])
        ? Cache::remember("city_venues:$slug", 1800, $build)
        : $build();

    if ($payload === null) {
        Response::json(['error' => 'City not found'], 404);
    }
    Response::json($payload);
});

// GET /api/v1/events/inspiration?excludeChannelId={id}
// Read-only "idea book" for the zero-activity events/Hi-Local empty state:
// up to 3 active hangouts/events from the most-active OTHER city, shown
// purely as inspiration. NOT joinable - the client renders these in an inert
// card whose only action routes back to LOCAL creation. Guest-readable;
// returns only kind/title/host (no id), so nothing here can open or join the
// remote event. Bounded (LIMIT 3) + index-friendly. Empty -> renders nothing.
//
// MUST be registered before GET /events/{eventId} below - the router matches
// in registration order, so {eventId} would otherwise swallow "inspiration".
$router->add('GET', '/api/v1/events/inspiration', function () {
    $exclude = filter_var($_GET['excludeChannelId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $excludeCityId = $exclude === false ? '' : 'city_' . $exclude;
    try {
        Response::json(EventRepository::getInspiration($excludeCityId));
    } catch (\Throwable $e) {
        error_log('[events] GET inspiration failed: ' . $e->getMessage());
        Response::json(['city' => null, 'cityId' => null, 'examples' => []], 200);
    }
});

// GET /api/v1/events/{eventId}
// Returns a single event by hex channel ID. Used for deep-linked event URLs.
// Optional query params: guestId (32-char hex) - when provided, adds participant_count
// and is_participating to the event object so the CTA renders correctly on first load.
$router->add('GET', '/api/v1/events/{eventId}', function (array $params) {
    $eventId = $params['eventId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }

    // Use findByIdAnyState so PAST events keep returning 200 (the "Past event"
    // view) instead of 404ing out of Google's index. The state branches:
    //   null              → 404 (never existed)
    //   status 'deleted'  → 410 Gone (moderated/removed - deindex permanently)
    //   else              → 200 (past, current, or future; carries is_past)
    $event = EventRepository::findByIdAnyState($eventId);
    if ($event === null) {
        Response::json(['error' => 'Event not found'], 404);
    }
    if (($event['event_status'] ?? 'scheduled') === 'deleted') {
        Response::json(['error' => 'Event removed'], 410);
    }

    // Block check (Apple G1.2): hide the event if the viewer has blocked the
    // host or been blocked by them. Mirror "not found" so neither side leaks
    // block state.
    $viewerForBlocks = AuthService::currentUser();
    $viewerGuestForBlocks = isValidGuestId($_GET['guestId'] ?? null) ? $_GET['guestId'] : null;
    $blocks = viewerBlockSet($viewerForBlocks['id'] ?? null, $viewerGuestForBlocks);
    if ((!empty($event['user_id'])  && in_array($event['user_id'],  $blocks['user_ids'],  true))
     || (!empty($event['guest_id']) && in_array($event['guest_id'], $blocks['guest_ids'], true))) {
        Response::json(['error' => 'Event not found or expired'], 404);
    }

    // Embed participation state when caller passes their persistent guestId.
    // This eliminates a round-trip and avoids the race condition where the CTA
    // briefly shows "Join" before the secondary /participants fetch completes.
    // $viewerForBlocks is the logged-in user (or null) - already resolved above.
    // Pass their user_id so a registered user reads as participating even when
    // their current guestId/sessionId differs from the one stored at join time.
    $viewerUserId = $viewerForBlocks['id'] ?? null;
    $guestId   = trim($_GET['guestId']   ?? '');
    $sessionId = trim($_GET['sessionId'] ?? '');
    $event['participant_count'] = ParticipantRepository::getCount($eventId);
    if (isValidGuestId($guestId)) {
        $event['is_participating'] = ParticipantRepository::isIn($eventId, $guestId, $viewerUserId);
    } elseif (isValidSessionId($sessionId)) {
        $event['is_participating'] = ParticipantRepository::isIn($eventId, $sessionId, $viewerUserId);
    } elseif ($viewerUserId !== null) {
        // No valid session key, but a logged-in user may have joined elsewhere.
        $event['is_participating'] = ParticipantRepository::isIn($eventId, '', $viewerUserId);
    } else {
        $event['is_participating'] = false;
    }

    // Also resolve the city name so the frontend can hydrate city context
    $city = CityRepository::findById($event['channel_id']);
    Response::json([
        'event'    => $event,
        'cityName' => $city['name'] ?? null,
        'country'  => $city['country'] ?? null,
        'timezone' => $city['timezone'] ?? 'UTC',
    ]);
});

$router->add('GET', '/api/v1/channels', function () {
    // Batch queries - no per-city loops
    $eventCounts     = EventRepository::getCountsPerCity();
    $topicCounts     = TopicRepository::getCountsPerCity();
    $messageStats    = MessageRepository::getStatsBatch();
    $presenceCounts  = PresenceRepository::getCountBatch();
    $challengeCounts = ChallengeRepository::getCountsPerCity();

    // Member counts per city (current_city_id = source of truth). Keyed by the
    // numeric city id to match the other *Counts batches.
    $memberCounts = [];
    foreach (Database::pdo()->query(
        "SELECT current_city_id AS cid, COUNT(*) AS cnt
         FROM users
         WHERE deleted_at IS NULL AND current_city_id IS NOT NULL
         GROUP BY current_city_id"
    )->fetchAll() as $r) {
        $memberCounts[(int) str_replace('city_', '', (string) $r['cid'])] = (int) $r['cnt'];
    }

    $channels = [];

    foreach (CityRepository::all() as $city) {
        $id    = $city['id'];
        $stats = $messageStats[$id] ?? ['messageCount' => 0, 'recentMessageCount' => 0, 'lastActivityAt' => null];

        $channels[] = [
            'channelId'          => $id,
            'city'               => $city['name'],
            'country'            => $city['country'] ?? null,
            // lat/lng power the landing IP→city proximity match (edge /api/geo).
            // Already loaded by CityRepository::all() - no extra query.
            'lat'                => isset($city['lat']) ? (float) $city['lat'] : null,
            'lng'                => isset($city['lng']) ? (float) $city['lng'] : null,
            'timezone'           => $city['timezone'],
            'messageCount'       => $stats['messageCount'],
            'recentMessageCount' => $stats['recentMessageCount'] ?? 0,
            'activeUsers'        => $presenceCounts[$id] ?? 0,
            'lastActivityAt'     => $stats['lastActivityAt'],
            'eventCount'         => $eventCounts[$id] ?? 0,
            'topicCount'         => $topicCounts[$id]  ?? 0,
            'challengeCount'     => $challengeCounts[$id] ?? 0,
            'memberCount'        => $memberCounts[$id] ?? 0,
        ];
    }

    // Optional ranking filter - sort + return top 10 when ?sort= is provided
    $sort = $_GET['sort'] ?? null;
    if ($sort !== null) {
        usort($channels, function ($a, $b) use ($sort) {
            switch ($sort) {
                case 'events':
                    $d = ($b['eventCount'] ?? 0) <=> ($a['eventCount'] ?? 0);
                    return $d !== 0 ? $d : (($b['recentMessageCount'] ?? 0) <=> ($a['recentMessageCount'] ?? 0));
                case 'online':
                    $d = ($b['activeUsers'] ?? 0) <=> ($a['activeUsers'] ?? 0);
                    return $d !== 0 ? $d : (($b['recentMessageCount'] ?? 0) <=> ($a['recentMessageCount'] ?? 0));
                case 'challenges':
                    $d = ($b['challengeCount'] ?? 0) <=> ($a['challengeCount'] ?? 0);
                    return $d !== 0 ? $d : (($b['recentMessageCount'] ?? 0) <=> ($a['recentMessageCount'] ?? 0));
                default: // 'active' - most messages in last 24 h, tiebreak total messages
                    $d = ($b['recentMessageCount'] ?? 0) <=> ($a['recentMessageCount'] ?? 0);
                    return $d !== 0 ? $d : (($b['messageCount'] ?? 0) <=> ($a['messageCount'] ?? 0));
            }
        });
        $channels = array_slice($channels, 0, 10);
    }

    Response::json(['channels' => $channels]);
});

/** How the visitor's city was chosen (a join's optional `how`): ip | link | gps | picked | saved, else null. */
function cityHowParam(?array $body): ?string
{
    $how = $body['how'] ?? null;
    return is_string($how) && in_array($how, ['ip', 'link', 'gps', 'picked', 'saved'], true) ? $how : null;
}

/** The web's network verdict for this visitor (/api/geo: a data-centre / cloud / proxy network): 'dc', else null. */
function cityNetParam(?array $body): ?string
{
    return ($body['net'] ?? null) === 'dc' ? 'dc' : null;
}

$router->add('POST', '/api/v1/channels/{channelId}/join', function (array $params) {
    $startedAt = microtime(true);
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    try {
        $body = Request::json();

        if ($body === null) {
            Response::json(['error' => 'Invalid JSON body'], 400);
        }

        $sessionId = $body['sessionId'] ?? null;
        $guestId   = $body['guestId']  ?? null;
        $nickname  = $body['nickname'] ?? null;

        // ── Phase timing ──────────────────────────────────────────────────────
        // $startedAt is set at handler entry (before body parse).
        // $t0 is set here, after body parse.
        // 'pre_phase' in the log captures: router scan + Request::json().
        // Should be ~0ms. If >5ms, something unexpected is blocking body parse.
        $t0 = microtime(true);

        // ── DB connection acquisition (timed separately from query execution) ─
        //
        // SINGLE CONNECTION GUARANTEE: Database::pdo() is a per-request singleton.
        // All subsequent calls (joinWithAuth, membership upsert, MessageRepository)
        // return the same PDO instance - no multiple connections per request.
        //
        // With PDO::ATTR_PERSISTENT, PHP-FPM reuses the underlying TCP socket
        // across requests in the same worker process:
        //   <5 ms  → TCP reused (warm worker, persistent conn alive)
        //   >100 ms → new TCP+TLS handshake (cold worker or Supabase idle timeout)
        //
        // Database::lastConnMs() tells us which case we're in so we can distinguish
        // "slow query" from "slow connection" in the logs.
        Database::pdo();
        $tConn = microtime(true);

        enforceRateLimit('channel_join', 90, 300);

        $tRateLimit = microtime(true);

        // City validation intentionally removed from the synchronous path.
        // Previously: CityRepository::findById triggered a DB round-trip on cold
        // workers (the first call establishes the DB connection AND runs a
        // SELECT FROM channels JOIN cities - adding up to 400ms before joinWithAuth).
        // The client always provides a valid channelId (from the /channels list),
        // so a 404 guard here has no practical value. An invalid channelId would
        // fail at the presence upsert with a FK violation (→ 500), which is fine.
        // City data is still loaded (APCu-cached) in post-response analytics below.

        if (!isValidSessionId($sessionId)) {
            Response::json(['error' => 'sessionId is required'], 400);
        }

        if (!isValidGuestId($guestId)) {
            Response::json(['error' => 'guestId is required'], 400);
        }

        if (empty($nickname) || !is_string($nickname)) {
            Response::json(['error' => 'nickname is required'], 400);
        }

        $nickname = mb_substr(trim(strip_tags($nickname)), 0, 20);

        if ($nickname === '') {
            Response::json(['error' => 'nickname must not be empty'], 400);
        }

        $tValidation = microtime(true);

        // ── Single DB round-trip: presence upsert + auth user resolution ──────
        //
        // One CTE handles presence upsert, new-session check, and auth lookup.
        // The auth subquery is a simple PK lookup - ~0ms overhead over the upsert.
        // Guests (no cookie/token) skip the auth subquery entirely.
        $authToken = $_COOKIE['hilads_token'] ?? null;
        if ($authToken === null) {
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
            if (str_starts_with($authHeader, 'Bearer ')) {
                $authToken = substr($authHeader, 7);
            }
        }

        $joinResult   = PresenceRepository::joinWithAuth($channelId, $sessionId, $guestId, $nickname, $authToken);
        $isNewSession = $joinResult['isNew'];
        $joinUserId   = $joinResult['authUserId']; // null for guests

        $tPresenceAuth = microtime(true);

        // ── Build response message (no DB - pure PHP) ─────────────────────────
        // IDENTITY RULE: userId comes strictly from the authenticated session token -
        // never from a guest_id → users table lookup.
        $message = null;
        if ($isNewSession) {
            $message = [
                'type'      => 'system',
                'event'     => 'join',
                'guestId'   => $guestId,
                'userId'    => $joinUserId,
                'nickname'  => $nickname,
                'createdAt' => time(),
            ];
        }

        $tDone = microtime(true);
        apiLog('channel_join', 'success', [
            'channelId'   => $channelId,
            'isNew'       => $isNewSession,
            'isAuth'      => $joinUserId !== null,
            'elapsedMs'   => apiElapsedMs($startedAt),
            // ── Per-phase breakdown ───────────────────────────────────────────
            // conn_acquire: time to call Database::pdo() - <5ms = TCP reused,
            //               >100ms = new TCP+TLS handshake to Supabase pooler.
            // conn_new_tcp: true when new PDO() took >50ms (new TCP connection).
            // rate_limit:   APCu lookup - should always be ~0ms.
            // validation:   input parsing - should always be ~0ms.
            // presence_auth: the CTE query RTT (upsert + optional auth lookup).
            //                This is PURE query time, no connection setup included.
            // build:        JSON assembly - should always be ~0ms.
            // ─────────────────────────────────────────────────────────────────
            'phases_ms'   => [
                // pre_phase: time from handler entry to start of phase tracking.
                // Covers router scan (82 routes × regex) + Request::json() body parse.
                // Should be ~0–2ms. If higher, investigate Request::json() or OPcache.
                'pre_phase'     => round(($t0            - $startedAt)     * 1000, 1),
                // conn_acquire: new PDO() call. <5ms = TCP reused; >100ms = new TCP+TLS.
                'conn_acquire'  => round(($tConn         - $t0)            * 1000, 1),
                'conn_new_tcp'  => Database::lastConnMs() > 50,
                'rate_limit'    => round(($tRateLimit    - $tConn)         * 1000, 1),
                'validation'    => round(($tValidation   - $tRateLimit)    * 1000, 1),
                // presence_auth: pure query RTT (no connection setup - that's conn_acquire).
                // Expected: ~2× one-way network RTT to Supabase + query execution time.
                'presence_auth' => round(($tPresenceAuth - $tValidation)   * 1000, 1),
                'build'         => round(($tDone         - $tPresenceAuth) * 1000, 1),
            ],
        ]);

    } catch (\Throwable $e) {
        apiLog('channel_join', 'failure', [
            'channelId' => $channelId,
            'elapsedMs' => apiElapsedMs($startedAt),
            'error' => get_class($e) . ': ' . $e->getMessage(),
        ]);
        throw $e;
    }

    // ── Flush response to client ──────────────────────────────────────────────
    //
    // Explicitly drain ALL output buffer levels before fastcgi_finish_request().
    //
    // Why: index.php calls ob_start(), and PHP-FPM may also enable output_buffering
    // in php.ini (typically 4096 bytes). That creates two ob levels. If the inner
    // level is not flushed first, fastcgi_finish_request() may not deliver the
    // response to the client before post-response work begins - causing all deferred
    // DB queries + analytics curl to block the client.
    //
    // The explicit while-loop guarantees every ob level is flushed regardless of
    // environment (Render, Docker, nginx proxy, php.ini settings).
    http_response_code(201);
    echo json_encode(['message' => $message ?? null]);

    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request(); // close FPM ↔ nginx FastCGI pipe - client has response NOW
    }

    // ── Post-response: previous channel leave ─────────────────────────────────
    $previousChannelId = isset($body['previousChannelId'])
        ? filter_var($body['previousChannelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;

    if ($previousChannelId !== false && $previousChannelId !== $channelId) {
        try {
            PresenceRepository::leave($previousChannelId, $sessionId);
        } catch (\Throwable $e) {
            error_log('[channel_join] previous leave failed: ' . $e->getMessage());
        }
    }

    // ── Post-response: city membership upsert (auth users only) ──────────────
    // Only tracked for authenticated users - $joinUserId comes from the CTE
    // resolved in joinWithAuth(), no extra query needed.
    //
    // Guests without an auth token are intentionally excluded: looking up a
    // user by guest_id would add a full DB round trip (~220ms to Tokyo) for
    // near-zero value. If a guest later registers, the membership is written
    // on their first authenticated join.
    if ($joinUserId) {
        try {
            Database::pdo()->prepare("
                INSERT INTO user_city_memberships (user_id, channel_id, first_seen_at, last_seen_at)
                VALUES (?, ?, now(), now())
                ON CONFLICT (user_id, channel_id) DO UPDATE SET last_seen_at = now()
            ")->execute([$joinUserId, 'city_' . $channelId]);
        } catch (\Throwable $e) {
            error_log('[channel_join] membership upsert failed: ' . $e->getMessage());
        }
        // Stamp user_id onto the live presence row so city-wide pushes
        // (city_join / channel_message) can find this member online.
        try { PresenceRepository::stampUser($channelId, $sessionId, $joinUserId); }
        catch (\Throwable $e) { error_log('[channel_join] presence stamp failed: ' . $e->getMessage()); }

        // Seed current_city_id on first genuine arrival. A logged-in user who
        // joins a city chat without ever hitting GPS-resolve or the explicit
        // picker (e.g. landed via a /city link or a restored detected city)
        // would otherwise stay current_city_id=NULL - present + chatting yet
        // invisible to City Crew / leaderboard. Mirror /location/resolve's
        // "first city ever -> commit" rule: set ONLY when NULL so browsing
        // another city's chat never moves a user's already-committed city.
        try {
            $seedCityId = 'city_' . $channelId;
            $seedStmt = Database::pdo()->prepare("
                UPDATE users SET
                  current_city_id                = :city,
                  current_city_set_at            = now(),
                  current_city_last_confirmed_at = now()
                  " . citySourceSql('join') . "
                WHERE id = :uid AND current_city_id IS NULL
            ");
            $seedStmt->execute(['city' => $seedCityId, 'uid' => $joinUserId]);
            if ($seedStmt->rowCount() > 0) {
                // NULL -> city: the user becomes a ranked member of this city.
                MonthlyRankService::recalcAfterCityChange($joinUserId, null, $seedCityId);
            }
        } catch (\Throwable $e) {
            error_log('[channel_join] current_city seed failed: ' . $e->getMessage());
        }
    }

    // ── Post-response: analytics ──────────────────────────────────────────────
    if ($isNewSession) {
        $cityInfo = CityRepository::findById($channelId); // in-process cache - 0ms
        AnalyticsService::capture('joined_city', $joinUserId ?? $guestId, [
            'channel_id' => $channelId,
            'city'       => $cityInfo['name']    ?? null,
            'country'    => $cityInfo['country'] ?? null,
            'is_guest'   => $joinUserId === null,
            'user_id'    => $joinUserId ?? null,
            'guest_id'   => $joinUserId === null ? $guestId : null,
        ]);

        // Arrival: ONE genuine-arrival gate drives BOTH the feed "X just landed"
        // system message AND the city push. emitCityArrival self-excludes the
        // arriver (push) and enforces the per-(arriver, city) cooldown atomically,
        // so a foreground/reconnect/quick-return emits neither a feed msg nor a push.
        try {
            NotificationRepository::emitCityArrival(
                $channelId,
                $joinUserId,
                $guestId,
                $nickname,
                $cityInfo['name'] ?? null,
                cityHowParam($body ?? null),
                cityNetParam($body ?? null),
            );
        } catch (\Throwable $e) {
            error_log('[channel_join] arrival emit failed: ' . $e->getMessage());
        }
    }

    exit;
});

// ── Channel bootstrap ─────────────────────────────────────────────────────────
// Fast join endpoint: presence + messages + auth badges only.
// Events and topics are NOT included - clients fetch /now in background after render.
//
// DB queries: 4-6 synchronous.
// Deferred after response: presence-leave, membership upsert, weather inject, TM sync, analytics.
//
// Request body: { sessionId, guestId, nickname, previousChannelId? }
// Query params: before_id?, limit? (for messages pagination)
//
// Response:
//   joinMessage        - join feed entry, or null for re-joins
//   messages           - last N chat messages (badge-enriched)
//   hasMore            - pagination cursor flag
//   onlineUsers        - always [] (clients use WebSocket presenceSnapshot)
//   onlineCount        - integer (from presence UPSERT, no extra query)
//   hasUnreadDMs       - bool (auth users) or null (guests)
//   unreadNotifications - int (auth users) or null (guests)
//   currentUser        - public user fields (auth users) or null (guests)
$router->add('POST', '/api/v1/channels/{channelId}/bootstrap', function (array $params) {
    $startedAt = microtime(true);
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    try {
        $body = Request::json();
        if ($body === null) {
            Response::json(['error' => 'Invalid JSON body'], 400);
        }

        $sessionId = $body['sessionId'] ?? null;
        $guestId   = $body['guestId']  ?? null;
        $nickname  = $body['nickname'] ?? null;

        // ── startup timing: rate-limit + city lookup ──────────────────────────
        // These run before $t0. Rate-limit uses APCu (fast) or file-lock (slow).
        // City lookup runs a DB query only on the first call per worker; subsequent
        // calls hit the in-process cache. Both are invisible in the old phases_ms.
        $tRlA = microtime(true);
        enforceRateLimit('channel_join', 90, 300);
        $tRlB = microtime(true);

        // ── q1: city lookup (worker-level cached after first call) ────────────
        $tCityA = microtime(true);
        $city = CityRepository::findById($channelId);
        $tCityB = microtime(true);
        if ($city === null) {
            Response::json(['error' => 'Channel not found'], 404);
        }

        if (!isValidSessionId($sessionId)) {
            Response::json(['error' => 'sessionId is required'], 400);
        }
        if (!isValidGuestId($guestId)) {
            Response::json(['error' => 'guestId is required'], 400);
        }
        if (empty($nickname) || !is_string($nickname)) {
            Response::json(['error' => 'nickname is required'], 400);
        }

        $nickname = mb_substr(trim(strip_tags($nickname)), 0, 20);
        if ($nickname === '') {
            Response::json(['error' => 'nickname must not be empty'], 400);
        }

        // ?lean=1 - skip auth queries (q3/q7/q8) and badge enrichment (q6).
        // Web passes this flag; mobile omits it and gets the full response.
        // Saves 3–5 sequential DB queries on the critical path for web clients.
        $lean = isset($_GET['lean']) && $_GET['lean'] === '1';

        // ── Phase 1: join ────────────────────────────────────────────────────
        $t0 = microtime(true);

        $previousChannelId = isset($body['previousChannelId'])
            ? filter_var($body['previousChannelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        // Defer presence-leave - pure side-effect, never blocks response.
        if ($previousChannelId !== false && $previousChannelId !== $channelId) {
            $deferPrev = $previousChannelId;
            $deferSid  = $sessionId;
            register_shutdown_function(static function () use ($deferPrev, $deferSid): void {
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                try { PresenceRepository::leave($deferPrev, $deferSid); }
                catch (\Throwable $e) { error_log('[bootstrap] leave failed: ' . $e->getMessage()); }
            });
        }

        // ── q2: presence join + online count (single round-trip) ────────────────
        $tq2a         = microtime(true);
        $joinResult   = PresenceRepository::join($channelId, $sessionId, $guestId, $nickname, true);
        $isNewSession = $joinResult['isNew'];
        $onlineCount  = $joinResult['onlineCount'];
        $tq2b         = microtime(true);

        // ── q3: auth lookup (request-level cached) ────────────────────────────
        // Skipped in lean mode - web never reads currentUser/unread from bootstrap.
        $authUser        = $lean ? null : AuthService::currentUser();
        $tq3b            = microtime(true);
        $deferAuthUserId = $authUser ? $authUser['id'] : null;

        // Defer persistent city membership upsert.
        $deferGuestId = $guestId;
        $deferChannel = 'city_' . $channelId;
        register_shutdown_function(static function () use ($deferAuthUserId, $deferGuestId, $deferChannel, $channelId, $sessionId): void {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try {
                $pdo = Database::pdo();
                $uid = $deferAuthUserId;
                if (!$uid) {
                    $stmt = $pdo->prepare("SELECT id FROM users WHERE guest_id = ?");
                    $stmt->execute([$deferGuestId]);
                    $uid = $stmt->fetchColumn() ?: null;
                }
                if ($uid) {
                    $pdo->prepare("
                        INSERT INTO user_city_memberships (user_id, channel_id, first_seen_at, last_seen_at)
                        VALUES (?, ?, now(), now())
                        ON CONFLICT (user_id, channel_id) DO UPDATE SET last_seen_at = now()
                    ")->execute([$uid, $deferChannel]);
                    // Stamp user_id onto the live presence row so city-wide pushes
                    // (city_join / channel_message) can find this member online.
                    try { PresenceRepository::stampUser($channelId, $sessionId, $uid); }
                    catch (\Throwable $e) { error_log('[bootstrap] presence stamp failed: ' . $e->getMessage()); }

                    // Seed current_city_id on first genuine arrival (NULL only),
                    // mirroring the /channels/{id}/join handler - so a user who
                    // reaches a city via bootstrap (e.g. a /city link or restored
                    // detected city) without GPS-resolve / explicit pick still
                    // becomes a counted City Crew + leaderboard member.
                    try {
                        $seedStmt = $pdo->prepare("
                            UPDATE users SET
                              current_city_id                = :city,
                              current_city_set_at            = now(),
                              current_city_last_confirmed_at = now()
                              " . citySourceSql('join') . "
                            WHERE id = :uid AND current_city_id IS NULL
                        ");
                        $seedStmt->execute(['city' => $deferChannel, 'uid' => $uid]);
                        if ($seedStmt->rowCount() > 0) {
                            MonthlyRankService::recalcAfterCityChange($uid, null, $deferChannel);
                        }
                    } catch (\Throwable $e) {
                        error_log('[bootstrap] current_city seed failed: ' . $e->getMessage());
                    }
                }
            } catch (\Throwable $e) {
                error_log('[bootstrap] membership upsert failed: ' . $e->getMessage());
            }
        });

        // ── q4 (conditional): join feed event - deferred ─────────────────────
        // The joining user never consumes joinMessage from the bootstrap response
        // (it is parsed but unused on mobile). Deferring saves ~100ms on new sessions
        // while ensuring the event still appears for other users on their next poll.
        $joinMessage = null;
        if ($isNewSession) {
            $deferJoinChannelId = $channelId;
            $deferJoinGuestId   = $guestId;
            $deferJoinNickname  = $nickname;
            $deferJoinUserId    = $deferAuthUserId;
            $deferJoinHow       = cityHowParam($body ?? null);
            $deferJoinNet       = cityNetParam($body ?? null);
            register_shutdown_function(
                static function () use ($deferJoinChannelId, $deferJoinGuestId, $deferJoinNickname, $deferJoinUserId, $deferJoinHow, $deferJoinNet): void {
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    // Arrival: ONE genuine-arrival gate drives BOTH the feed "X just
                    // landed" system message AND the city push. emitCityArrival resolves
                    // the arriver's user id (lean bootstrap skips auth, so $deferJoinUserId
                    // is null here) to self-exclude them, and enforces the per-(arriver,
                    // city) cooldown atomically - so a foreground/reconnect/quick-return
                    // emits neither a feed message nor a push.
                    try {
                        $cityInfo = CityRepository::findById($deferJoinChannelId);
                        NotificationRepository::emitCityArrival(
                            $deferJoinChannelId,
                            $deferJoinUserId,
                            $deferJoinGuestId,
                            $deferJoinNickname,
                            $cityInfo['name'] ?? null,
                            $deferJoinHow,
                            $deferJoinNet,
                        );
                    } catch (\Throwable $e) {
                        error_log('[bootstrap] arrival emit failed: ' . $e->getMessage());
                    }
                }
            );
        }

        $t1 = microtime(true); // after join

        // ── Phase 2: messages + badge enrichment ────────────────────────────────
        // Online presence (full list) is intentionally NOT fetched here.
        // Clients receive presence via the WebSocket presenceSnapshot event immediately
        // after connecting, which always supersedes any bootstrap list. Skipping getOnline
        // removes 1 sequential DB query (DISTINCT ON + LEFT JOIN) from the critical path.
        $beforeId = isset($_GET['before_id']) && is_string($_GET['before_id'])
            ? trim($_GET['before_id']) : null;
        // 25 messages for initial bootstrap - faster query + smaller payload.
        // Client can fetch older pages via before_id pagination.
        $limit = min(100, max(10, (int) ($_GET['limit'] ?? 25)));

        // ── q5: chat messages ─────────────────────────────────────────────────
        // Exclude "X just landed" join rows from the chat read - in a low-chat
        // city they fill the window and bury real history. Recent arrivals are
        // merged back below (capped) so the arrivals bar still works.
        $tq5a        = microtime(true);
        // The rebuilt Hi screen (?chat=1): today's question posted first, chat rows only.
        $hiChat      = HiQuestions::chatMode();
        if ($hiChat && ($beforeId ?: null) === null) {
            HiQuestions::ensure((int) $channelId, CityNames::short(CityRepository::findById((int) $channelId)['name'] ?? null));
        }
        $msgResult   = MessageRepository::getByChannel($channelId, $beforeId ?: null, $limit, true, $hiChat);
        $messages    = $msgResult['messages'];
        if ($hiChat) { HiQuestions::decorate($messages); HiShare::decorate($messages); HiWorldPhotos::decorate($messages, AuthService::currentUser()['id'] ?? null); }
        $hasMore     = $msgResult['hasMore'];
        if ($beforeId === null && !$hiChat) {
            $recentJoins = MessageRepository::getRecentJoins($channelId, 15);
            if (!empty($recentJoins)) {
                $messages = array_merge($recentJoins, $messages);
                usort($messages, static fn($a, $b) => ($a['createdAt'] ?? $a['created_at'] ?? 0) <=> ($b['createdAt'] ?? $b['created_at'] ?? 0));
            }
        }
        $tq5b        = microtime(true);

        // ── Block filter (Apple G1.2) ─────────────────────────────────────────
        // Drop messages from anyone the viewer has blocked or been blocked by.
        // Filtered after the fetch so we don't have to splice IDs into every
        // call site of MessageRepository::getByChannel.
        $bootstrapBlocks = viewerBlockSet($deferAuthUserId, $guestId);
        $messages        = filterByBlocks($messages, $bootstrapBlocks);

        // Arrival avatars for the arrivals bar / sheet. Runs in lean mode too -
        // the badge query below is skipped there, and web is always lean.
        MessageRepository::attachJoinAvatars($messages);

        // ── q6: badge enrichment for message authors ──────────────────────────
        // Skipped in lean mode - web fetches badges via /message-badges after first render.
        // In all-guest rooms msgUserIds is empty → batchFull skips the query anyway.
        $msgUserIds = [];
        foreach ($messages as $msg) {
            $t = $msg['type'] ?? 'text';
            // Arrival ('join') rows are NOT collected here - their avatar comes
            // from MessageRepository::attachJoinAvatars, which also runs in lean
            // mode where this badge query is skipped entirely.
            if (($t === 'text' || $t === 'image') && !empty($msg['userId'])) {
                $msgUserIds[] = $msg['userId'];
            }
        }
        $msgUserIds = array_values(array_unique($msgUserIds));
        $tq6a = microtime(true);

        if (!$lean && !empty($msgUserIds)) {
            $badgeMap = UserBadgeService::batchFull($msgUserIds, $channelId, $city['name']);
        } else {
            $badgeMap = [];
        }
        $tq6b = microtime(true);

        foreach ($messages as &$msg) {
            $t = $msg['type'] ?? 'text';
            if ($t === 'text' || $t === 'image') {
                $uid = $msg['userId'] ?? null;
                if ($uid && isset($badgeMap[$uid])) {
                    $b = $badgeMap[$uid];
                    $msg['primaryBadge']   = $b['primaryBadge'];
                    $msg['contextBadge']   = $b['contextBadge'];
                    $msg['vibe']           = $b['vibe'] ?? 'chill';
                    $msg['mode']           = $b['mode'] ?? 'exploring';
                    // Small proxied avatar thumbnail so the native app can show
                    // the sender's photo (web fetches this via /message-badges).
                    $msg['thumbAvatarUrl'] = $b['thumbAvatarUrl'] ?? null;
                    $msg['localPass']      = $b['localPass'] ?? false;
                    $msg['localPassTier']  = $b['localPassTier'] ?? null;
                } else {
                    $msg['primaryBadge']   = ['key' => 'ghost', 'label' => 'Ghost'];
                    $msg['contextBadge']   = null;
                    $msg['vibe']           = null;
                    $msg['mode']           = null;
                    $msg['thumbAvatarUrl'] = null;
                }
            }
            // Arrival rows already carry thumbAvatarUrl (attachJoinAvatars above).
        }
        unset($msg);

        $t2 = microtime(true); // after messages + badges (lean: messages only)

        // ── reactions ────────────────────────────────────────────────────────
        // Attach emoji reactions to every message in the bootstrap payload.
        // The $guestId comes from the POST body. userId is derived from the
        // active session (same AuthService call used by the messages endpoint;
        // it's request-level cached so calling it here costs nothing in lean mode).
        $bootstrapViewerUserId = AuthService::currentUser()['id'] ?? null;
        MessageRepository::attachReactions($messages, $guestId ?: null, $bootstrapViewerUserId);

        // ── Phase 3: auth-conditional unread data ────────────────────────────
        // Skipped entirely in lean mode - web fetches these independently with a 2 s delay.
        // For full (mobile) mode: only run for authenticated users.
        $hasUnreadDMs        = null;
        $unreadNotifications = null;
        $currentUser         = null;

        $tq7a = microtime(true);
        if (!$lean && $authUser !== null) {
            // ── q7: DM + event-chat unread check ─────────────────────────────
            $hasUnreadDMs = ConversationRepository::hasAnyUnread($authUser['id']);
            $tq7b = microtime(true);

            // ── q8: notification unread count ─────────────────────────────────
            $unreadNotifications = NotificationRepository::unreadCount($authUser['id']);
            $tq8b = microtime(true);

            // currentUser - no extra query (data already in $authUser row)
            $currentUser = AuthService::publicFields($authUser);
        } else {
            $tq7b = $tq7a;
            $tq8b = $tq7a;
        }

        $t3 = microtime(true); // after auth data (lean: instant, no queries)

        // ── Deferred side-effects ────────────────────────────────────────────

        // Ticketmaster sync (replaces /city-events deferred sync)
        $tmCid  = $channelId;
        $tmName = $city['name'];
        register_shutdown_function(static function () use ($tmCid, $tmName): void {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try { TicketmasterImporter::syncIfNeeded($tmCid, null, null, $tmName); }
            catch (\Throwable $e) { error_log('[bootstrap] TM sync failed: ' . $e->getMessage()); }
        });

        // Analytics
        if ($isNewSession) {
            AnalyticsService::defer('joined_city', $deferAuthUserId ?? $guestId, [
                'channel_id' => $channelId,
                'city'       => $city['name']    ?? null,
                'country'    => $city['country'] ?? null,
                'is_guest'   => $deferAuthUserId === null,
                'user_id'    => $deferAuthUserId ?? null,
                'guest_id'   => $deferAuthUserId === null ? $guestId : null,
            ]);
        }

        // ── serialize: measure json_encode cost on the full response payload ────
        $responsePayload = [
            'joinMessage'         => $joinMessage,
            'messages'            => $messages,
            'hasMore'             => $hasMore,
            'onlineUsers'         => [],
            'onlineCount'         => $onlineCount,
            'hi' => !empty($hiChat) ? HiQuestions::header((int) $channelId) : null,
            'hasUnreadDMs'        => $hasUnreadDMs,
            'unreadNotifications' => $unreadNotifications,
            'currentUser'         => $currentUser,
        ];
        $tSerA = microtime(true);
        $responseJson = json_encode($responsePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $tSerB = microtime(true);

        // phases_ms accounts for every millisecond in elapsedMs:
        //   startup + join + messages + auth + serialize + overhead ≈ elapsedMs
        // "overhead" is the tiny gap between phase boundaries (array construction,
        // register_shutdown_function calls, this apiLog call itself).
        apiLog('channel_bootstrap', 'success', [
            'channelId'    => $channelId,
            'lean'         => $lean,
            'isNew'        => $isNewSession,
            'isAuth'       => $authUser !== null,
            'msgCount'     => count($messages),
            'badgeUsers'   => $lean ? 0 : count($msgUserIds),
            'onlineCount'  => $onlineCount,
            'hi' => $responsePayload['hi'],   // the payload's, not a second HiQuestions::header()
            'elapsedMs'    => apiElapsedMs($startedAt),
            'phases_ms'    => [
                'startup'   => round(($t0 - $startedAt) * 1000, 1),
                'join'      => round(($t1 - $t0) * 1000, 1),
                'messages'  => round(($t2 - $t1) * 1000, 1),
                'auth'      => round(($t3 - $t2) * 1000, 1),
                'serialize' => round(($tSerB - $tSerA) * 1000, 1),
            ],
            'queries_ms'   => [
                'rate_limit'  => round(($tRlB  - $tRlA)  * 1000, 1),
                'city_lookup' => round(($tCityB - $tCityA) * 1000, 1),
                'presence'    => round(($tq2b  - $tq2a)  * 1000, 1),
                'auth_user'   => $lean ? null : round(($tq3b  - $tq2b)  * 1000, 1),
                'messages'    => round(($tq5b  - $tq5a)  * 1000, 1),
                'badges'      => $lean ? null : round(($tq6b  - $tq6a)  * 1000, 1),
                'unread_dm'   => $lean ? null : round(($tq7b  - $tq7a)  * 1000, 1),
                'notif_cnt'   => $lean ? null : round(($tq8b  - $tq7b)  * 1000, 1),
            ],
        ]);

        Response::json($responsePayload, 201, $responseJson);
    } catch (\Throwable $e) {
        apiLog('channel_bootstrap', 'failure', [
            'channelId' => $channelId,
            'elapsedMs' => apiElapsedMs($startedAt),
            'error'     => get_class($e) . ': ' . $e->getMessage(),
        ]);
        throw $e;
    }
});

// ── Message badge enrichment (deferred - called by web after first render) ──────
// GET /api/v1/channels/{channelId}/message-badges?ids[]=uid1&ids[]=uid2
// Returns badge data for the given registered user IDs.
// Web uses lean bootstrap (no badges), then enriches the feed with this endpoint
// after the city channel is already usable - keeping bootstrap under 500 ms.
$router->add('GET', '/api/v1/channels/{channelId}/message-badges', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    $city = CityRepository::findById($channelId);
    if ($city === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    // Collect and validate user IDs from query string: ?ids[]=uid1&ids[]=uid2
    $rawIds = isset($_GET['ids']) && is_array($_GET['ids']) ? $_GET['ids'] : [];
    $ids    = array_values(array_unique(array_filter(
        array_map('strval', $rawIds),
        static fn($id) => preg_match('/^[0-9a-f\-]{8,64}$/i', $id) === 1
    )));

    if (empty($ids)) {
        Response::json(['badges' => (object) []]);
    }

    // Limit to 50 IDs - a page of 25 messages has at most ~25 unique authors
    $ids     = array_slice($ids, 0, 50);
    $badges  = UserBadgeService::batchFull($ids, $channelId, $city['name']);

    Response::json(['badges' => empty($badges) ? (object) [] : $badges]);
});

$router->add('POST', '/api/v1/channels/{channelId}/leave', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    if (CityRepository::findById($channelId) === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $body = Request::json();

    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $sessionId = $body['sessionId'] ?? null;

    if (!isValidSessionId($sessionId)) {
        Response::json(['error' => 'sessionId is required'], 400);
    }

    PresenceRepository::leave($channelId, $sessionId);

    Response::json(['ok' => true]);
});

$router->add('POST', '/api/v1/channels/{channelId}/heartbeat', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    if (CityRepository::findById($channelId) === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $body = Request::json();

    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $sessionId = $body['sessionId'] ?? null;
    $guestId   = $body['guestId']  ?? null;
    $nickname  = $body['nickname'] ?? null;

    enforceRateLimit('channel_heartbeat', 240, 300, (string) $channelId);

    if (!isValidSessionId($sessionId)) {
        Response::json(['error' => 'sessionId is required'], 400);
    }

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    if (empty($nickname) || !is_string($nickname)) {
        Response::json(['error' => 'nickname is required'], 400);
    }

    $nickname = mb_substr(trim(strip_tags($nickname)), 0, 20);

    PresenceRepository::heartbeat($channelId, $sessionId, $guestId, $nickname);

    Response::json(['ok' => true]);
});

// ═══════════════════════════════════════════════════════════════════════════
// WORLD CHANNEL — global companion channel (channels row id='world', type='world').
// Reuses the messages table + WS plumbing. Writes are bot-gated; aggregates cached.
// ═══════════════════════════════════════════════════════════════════════════

// Fetch World messages. Unlike city reads, system messages stay INLINE (they are
// the cross-city content). Public read, LIMIT-capped, cursor paginated.
$router->add('GET', '/api/v1/world/messages', function () {
    $beforeId = isset($_GET['before_id']) && is_string($_GET['before_id']) ? trim($_GET['before_id']) : null;
    $limit    = min(100, max(10, (int) ($_GET['limit'] ?? 50)));
    $hiChat = HiQuestions::chatMode();
    if ($hiChat && ($beforeId ?: null) === null) HiQuestions::ensure('world', null);
    $res = MessageRepository::getByChannel(WorldRepository::WORLD_ID, $beforeId ?: null, $limit, false, $hiChat);
    if ($hiChat) {
        HiQuestions::decorate($res['messages']);
        HiShare::decorate($res['messages']);
        HiWorldPhotos::decorate($res['messages'], AuthService::currentUser()['id'] ?? null);
        // My city's question of the day (?city=<n>, 2026-12-20): World shows it with its Answer; first page only.
        $myCity = filter_var($_GET['city'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($myCity !== false && $myCity !== null && ($beforeId ?: null) === null && ($q = HiQuestions::forWorld($myCity)) !== null) {
            $oldest = $res['messages'][0]['createdAt'] ?? 0;
            if (!$res['hasMore'] || $q['createdAt'] >= $oldest) {
                $res['messages'][] = $q;
                usort($res['messages'], static fn($a, $b) => ($a['createdAt'] ?? 0) <=> ($b['createdAt'] ?? 0));
            }
        }
    }

    // Enrich author badges + avatar thumbnail + home-country INLINE. The web
    // World client fetches these separately via /message-badges, but the native
    // app reads them straight off the message payload - without this, other
    // authors show a letter avatar and no flag. City context (Legend) is not
    // meaningful globally, so we pass cityChannelId=0 (no ambassador match).
    $messages = $res['messages'];
    $uids = [];
    foreach ($messages as $m) { if (!empty($m['userId'])) $uids[$m['userId']] = true; }
    $uids = array_keys($uids);
    if ($uids) {
        $badges = UserBadgeService::batchFull($uids, 0, '');
        foreach ($messages as &$m) {
            $uid = $m['userId'] ?? null;
            if ($uid && isset($badges[$uid])) {
                $b = $badges[$uid];
                $m['primaryBadge']   = $b['primaryBadge'];
                $m['contextBadge']   = $b['contextBadge'];
                $m['vibe']           = $b['vibe'] ?? 'chill';
                $m['mode']           = $b['mode'] ?? 'exploring';
                $m['thumbAvatarUrl'] = $b['thumbAvatarUrl'] ?? null;
                $m['country']        = $b['country'] ?? null;
            }
        }
        unset($m);
    }

    // Guest authors have no user row, so batchFull skips them. Resolve their
    // country from their most recent CITY ARRIVAL (join system message) - which
    // is PERSISTENT, unlike presence (TTL-expired), so it works for guests who
    // aren't currently online. One bounded query for all guest ids on the page.
    $guestIds = [];
    foreach ($messages as $m) { if (empty($m['userId']) && !empty($m['guestId'])) $guestIds[$m['guestId']] = true; }
    $guestIds = array_keys($guestIds);
    if ($guestIds) {
        $gin  = implode(',', array_fill(0, count($guestIds), '?'));
        $gStmt = Database::pdo()->prepare("
            SELECT DISTINCT ON (guest_id) guest_id, channel_id
            FROM messages
            WHERE guest_id IN ($gin) AND type = 'system' AND event = 'join' AND channel_id LIKE 'city_%'
            ORDER BY guest_id, created_at DESC
        ");
        $gStmt->execute($guestIds);
        $guestCountry = [];
        $cityCache    = [];
        foreach ($gStmt->fetchAll() as $r) {
            $cid = $r['channel_id'];
            if (!array_key_exists($cid, $cityCache)) {
                $n = preg_match('/^city_(\d+)$/', $cid, $mm) ? (int) $mm[1] : null;
                $c = $n !== null ? CityRepository::findById($n) : null;
                $cityCache[$cid] = $c['country'] ?? null;
            }
            $guestCountry[$r['guest_id']] = $cityCache[$cid];
        }
        foreach ($messages as &$m) {
            if (empty($m['userId']) && !empty($m['guestId']) && isset($guestCountry[$m['guestId']])) {
                $m['country'] = $guestCountry[$m['guestId']];
            }
        }
        unset($m);
    }

    // Emoji reactions - same as every other channel; without this, reactions
    // written via POST never come back on load and the World feed reads as inert.
    $reactViewerGuestId = $_SERVER['HTTP_X_GUEST_ID'] ?? ($_COOKIE['guestId'] ?? null);
    $reactViewerUserId  = AuthService::currentUser()['id'] ?? null;
    MessageRepository::attachReactions($messages, $reactViewerGuestId ?: null, $reactViewerUserId);

    // Block filter (Apple G1.2), same as city feeds - World had none, and Daily
    // Challenge proof cards land here.
    $messages = filterByBlocks(
        $messages,
        viewerBlockSet($reactViewerUserId, isValidGuestId($reactViewerGuestId) ? $reactViewerGuestId : null)
    );

    Response::json(['messages' => $messages, 'hasMore' => $res['hasMore']] + (!empty($hiChat) ? ['hi' => HiQuestions::header('world')] : []));
});

// Send a message to World. Bots rejected outright (defence-in-depth over the
// /guest/session UA gate). Requires a guest identity; rate-limited + ban + moderation.
$router->add('POST', '/api/v1/world/messages', function () {
    if (Request::isBot()) {
        Response::json(['error' => 'forbidden'], 403);
    }
    $body     = Request::json() ?? [];
    $guestId  = $body['guestId']  ?? '';
    $nickname = trim($body['nickname'] ?? '');
    $content  = $body['content']  ?? '';
    $clientIp = Request::ip();

    if (!isValidGuestId($guestId))                Response::json(['error' => 'invalid guestId'], 400);
    if ($nickname === '')                          Response::json(['error' => 'nickname must not be empty'], 400);
    if (!is_string($content) || $content === '')   Response::json(['error' => 'content is required'], 400);
    if (strlen($content) > 1000)                   Response::json(['error' => 'content must not exceed 1000 characters'], 400);

    if (!RateLimiter::allow('world_message:' . $guestId, 60, 300)) {
        Response::json(['error' => 'Too many messages - slow down.', 'code' => 'rate_limited'], 429);
    }
    if (BanRepository::isBanned($guestId, $clientIp)) {
        Response::json(['error' => 'banned'], 403);
    }
    if (ModerationService::check($content) !== null) {
        Response::json(['error' => 'Your message was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked'], 422);
    }

    $sender    = AuthService::currentUser();
    $replySnap = resolveReplySnapshot($body['replyToMessageId'] ?? null);

    // Hi questions shared in World (2026-12-20): an answer to my city's question, or a reply under a shared answer,
    // goes to that city's chat exactly as if written there (and shows in World through the thread).
    $hiShare = HiShare::target($replySnap['id'] ?? null);
    if ($hiShare !== null) {
        $cityNum = (int) substr($hiShare['channel'], 5);
        $nickname = mb_substr(trim(strip_tags($nickname)), 0, 20) ?: $nickname;
        $message = MessageRepository::add($cityNum, $guestId, $nickname, $content, $sender['id'] ?? null,
            $replySnap['id'] ?? null, $replySnap['nickname'] ?? null, $replySnap['content'] ?? null, $replySnap['type'] ?? 'text', []);
        if (!empty($message['id']) && $clientIp !== 'unknown') {
            try {
                Database::pdo()->prepare("UPDATE messages SET ip_address = ?, ip_hash = ?, geo_city = ?, country = ? WHERE id = ?")
                    ->execute([$clientIp, Invites::ipHash($clientIp), Request::city(), Request::country(), $message['id']]);
            } catch (\Throwable $e) {
                error_log('[bans] ip stamp skipped: ' . $e->getMessage());
            }
        }
        $message = enrichBroadcastMessage($message, $sender);
        $message = hiShareAfterPost($message, $hiShare, $sender, $nickname, 'world', (string) $content);
        broadcastMessageToWs($cityNum, $message);
        if ($hiShare['thread'] === null) {
            try {
                NotificationRepository::notifyCityOnlineUsers("city_{$cityNum}", $sender['id'] ?? null, 'channel_message', $nickname . ' in the city chat',
                    mb_substr((string) $content, 0, 100), ['channelId' => "city_{$cityNum}", 'senderName' => $nickname, 'senderUserId' => $sender['id'] ?? null], []);
            } catch (\Throwable $e) {
                error_log('[world-msg] hi answer notify failed (non-fatal): ' . $e->getMessage());
            }
        }
        AnalyticsService::defer('sent_message', $sender['id'] ?? $guestId, [
            'channel_id' => $cityNum, 'channel_type' => 'city', 'message_type' => 'text', 'from' => 'world',
            'is_guest' => empty($sender['id']), 'user_id' => $sender['id'] ?? null, 'guest_id' => empty($sender['id']) ? $guestId : null,
        ]);
        Response::json(['message' => $message], 201);
    }

    $mentions  = sanitizeMentions($body['mentions'] ?? null, 'world', 'world', $content);
    $message   = MessageRepository::add(
        WorldRepository::WORLD_ID, $guestId, $nickname, $content, $sender['id'] ?? null,
        $replySnap['id'] ?? null,
        $replySnap['nickname'] ?? null,
        $replySnap['content']  ?? null,
        $replySnap['type']     ?? 'text',
        $mentions
    );

    $message  = enrichBroadcastMessage($message, $sender);
    broadcastMessageToWs(WorldRepository::WORLD_ID, $message);

    // Mention push — the World channel previously sent none. scope=world drives
    // the "mentioned you in the World channel" wording (NotificationI18n).
    if (!empty($mentions)) {
        try {
            notifyMentions(
                $mentions,
                $sender['id'] ?? null,
                $nickname . ' mentioned you in the World channel',
                mb_substr((string) $content, 0, 100),
                ['channelId' => WorldRepository::WORLD_ID, 'messageId' => $message['id'], 'senderName' => $nickname, 'senderUserId' => $sender['id'] ?? null, 'scope' => 'world']
            );
        } catch (\Throwable $e) {
            error_log('[world-msg] mention notify failed (non-fatal): ' . $e->getMessage());
        }
    }

    // Hi (2026-11-30): World chat sends counted like the city's (sent_message).
    AnalyticsService::defer('sent_message', $sender['id'] ?? $guestId, [
        'channel_id' => 'world', 'channel_type' => 'world', 'message_type' => 'text',
        'is_guest' => empty($sender['id']), 'user_id' => $sender['id'] ?? null, 'guest_id' => empty($sender['id']) ? $guestId : null,
    ]);

    Response::json(['message' => $message], 201);
});

// POST /api/v1/world/messages/{messageId}/reactions - same shape as the city
// reactions endpoint, so the World channel reacts identically to every other one.
$router->add('POST', '/api/v1/world/messages/{messageId}/reactions', function (array $params) {
    $messageId = $params['messageId'] ?? '';
    if (empty($messageId)) {
        Response::json(['error' => 'Invalid messageId'], 400);
    }

    $body    = Request::json();
    $emoji   = trim((string) ($body['emoji'] ?? ''));
    $guestId = $body['guestId'] ?? null;

    $allowedEmojis = ['❤️', '👍', '😂', '😮', '🔥'];
    if (!in_array($emoji, $allowedEmojis, true)) {
        Response::json(['error' => 'Invalid emoji'], 400);
    }

    $userId = AuthService::currentUser()['id'] ?? null;
    if ($userId === null && !isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId or auth token required'], 400);
    }

    $result = toggleMessageReaction($messageId, $emoji, $guestId, $userId);
    broadcastReactionToWs(WorldRepository::WORLD_ID, $messageId, $result['reactions']);
    hiShareAfterReaction($messageId, $emoji, $result['added'], $result['reactions'], 'world', $userId, $guestId);

    Response::json(['reactions' => $result['reactions']]);
});

// Quiet-city fallback context: is the given city quiet (no user msg in 6h) AND is
// World lively enough (>= 5 msgs in 6h) to be worth routing to? Cached 30s.
$router->add('GET', '/api/v1/world/quiet-context', function () {
    $cid = $_GET['city'] ?? null;
    if ($cid === null || $cid === '' || !ctype_digit((string) $cid)) {
        Response::json(['cityQuiet' => false, 'worldActive' => false]);
    }
    $data = Cache::remember('world_quiet_' . (int) $cid, 30, function () use ($cid) {
        return [
            'cityQuiet'   => WorldRepository::cityIsQuiet((int) $cid, 6),
            'worldActive' => WorldRepository::recentMessageCount(6) >= 5,
        ];
    });
    Response::json($data ?? ['cityQuiet' => false, 'worldActive' => false]);
});

// Global "who just landed" across all cities (each tagged with city + flag).
$router->add('GET', '/api/v1/world/arrivals', function () {
    $data = Cache::remember('world_arrivals', 20, fn() => ['arrivals' => WorldRepository::recentArrivals(30)]);
    Response::json($data ?? ['arrivals' => []]);
});

// World header/pills aggregate — cached 45s to spare Postgres on high traffic.
$router->add('GET', '/api/v1/world/activity', function () {
    $data = Cache::remember('world_activity', 45, fn() => WorldRepository::activity());
    Response::json($data ?? ['online' => 0, 'cities' => 0, 'crossCity' => ['count' => 0, 'cities' => []]]);
});

// Recent international (cross-city) challenges — powers the World hero carousel.
$router->add('GET', '/api/v1/world/challenges', function () {
    $data = Cache::remember('world_challenges', 60, fn() => ['challenges' => ChallengeRepository::recentInternational(5)]);
    Response::json($data ?? ['challenges' => []]);
});

// ALL international challenges worldwide — the "See all" screen. Full card DTOs.
$router->add('GET', '/api/v1/world/challenges/all', function () {
    $limit = min(200, max(1, (int) ($_GET['limit'] ?? 60)));
    $data  = Cache::remember('world_challenges_all_' . $limit, 45, fn() => ['challenges' => ChallengeRepository::getInternationalWorldwide($limit)]);
    Response::json($data ?? ['challenges' => []]);
});

// Mark a channel (city integer id OR 'world') read up to now for the caller.
$router->add('POST', '/api/v1/read', function () {
    $body      = Request::json() ?? [];
    $channelId = $body['channelId'] ?? null;
    $guestId   = is_string($body['guestId'] ?? null) ? $body['guestId'] : null;
    if ($channelId === null || $channelId === '') Response::json(['error' => 'channelId required'], 400);
    $userId = AuthService::currentUser()['id'] ?? null;
    $ik     = WorldRepository::identityKey($userId, $guestId);
    if ($ik === null) Response::json(['error' => 'identity required'], 400);
    WorldRepository::markRead($ik, is_numeric($channelId) ? (int) $channelId : (string) $channelId);
    Response::json(['ok' => true]);
});

// Batch unread counts for the caller across [city channel id, 'world', ...].
$router->add('GET', '/api/v1/unread', function () {
    $channels = $_GET['channels'] ?? [];
    if (!is_array($channels)) $channels = $channels === '' ? [] : [$channels];
    $guestId  = isset($_GET['guestId']) && is_string($_GET['guestId']) ? $_GET['guestId'] : null;
    $userId   = AuthService::currentUser()['id'] ?? null;
    $ik       = WorldRepository::identityKey($userId, $guestId);
    if ($ik === null || empty($channels)) {
        Response::json(['unread' => []]);
    }
    $norm   = array_map(fn($c) => is_numeric($c) ? (int) $c : (string) $c, $channels);
    $unread = WorldRepository::unreadCounts($ik, $guestId, $userId, $norm);
    // first: the oldest unread message per chat, where the chat opens (2026-12-25; older apps ignore it).
    Response::json(['unread' => $unread, 'first' => (object) WorldRepository::$first]);
});

// ── Hi: one place for conversations and people (2026-11-30, src/Hi.php) ──────
// The caller: an account (Bearer) or a guest (guestId). cityId: the city channel number I'm in (optional).
function hiCaller(?array $body = null): array
{
    $userId  = AuthService::currentUser()['id'] ?? null;
    $raw     = $body['guestId'] ?? ($_GET['guestId'] ?? null);
    $guestId = $userId === null && is_string($raw) && preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $raw) ? $raw : null;
    $city    = $body['cityId'] ?? ($_GET['cityId'] ?? null);
    $city    = is_numeric($city) && (int) $city > 0 ? (int) $city : null;
    return [$userId, $guestId, $city];
}

// GET /api/v1/hi/counts?cityId=&guestId= → the header icon: {count, dot, dms, plans, city, world, muted}
$router->add('GET', '/api/v1/hi/counts', function () {
    [$userId, $guestId, $city] = hiCaller();
    if ($userId === null && $guestId === null) Response::json(['count' => 0, 'dot' => false]);
    Response::json(Hi::counts($userId, $guestId, $city));
});

// POST /api/v1/hi/people-seen {scope: 'city'|'world', cityId?} → the scope's Just landed row has been on screen (2026-12-20)
$router->add('POST', '/api/v1/hi/people-seen', function () {
    $viewer = AuthService::requireAuth();
    $body   = Request::json() ?? [];
    $scope  = ($body['scope'] ?? '') === 'world' ? 'world' : null;
    if ($scope === null) {
        $city = (int) ($body['cityId'] ?? 0);
        if (($body['scope'] ?? '') !== 'city' || $city <= 0) Response::json(['error' => 'Invalid scope'], 422);
        $scope = 'city_' . $city;
    }
    PeopleSeen::markSeen($viewer['id'], $scope);
    Hi::bumpCounts(WorldRepository::identityKey($viewer['id'], null));
    Response::json(['ok' => true]);
});

// ── The Hi question, new format (2026-12-24, HiAnswers) ───────────────────────────────────────────────────────
// GET /api/v1/hi/question?cityId=&guestId= → the question screen: {question, mine, countries, teaserFrom, react?, board?,
// sentence?}; {question: null} when the city's question of today is in the old format (Admin switch off).
$router->add('GET', '/api/v1/hi/question', function () {
    [$userId, $guestId, $city] = hiCaller();
    if ($city === null) Response::json(['error' => 'cityId required'], 422);
    if (!HiAnswers::ready() || !HiQuestions::newFormat()) Response::json(['question' => null]);
    try {
        if (CityRepository::findById($city) === null) Response::json(['error' => 'Channel not found'], 404);
        HiQuestions::ensure($city, CityNames::short(CityRepository::findById($city)['name'] ?? null));
        $r = HiAnswers::screen($city, $userId, $guestId);
    } catch (\Throwable $e) {
        error_log('[hi-answers] screen: ' . $e->getMessage());
        $r = null;
    }
    Response::json($r ?? ['question' => null]);
});

// POST /api/v1/hi/answer {cityId, questionId (the question message), choice?, words?, guestId, nickname, locale?}
// → the screen as GET returns it. One answer per player and day: a second one changes the first (the same chat
// message is edited, in the city and in World). Comparable: a quick answer is required, the words optional; a tip:
// the words. The chat text is the quick answer in the poster's language, then the words.
$router->add('POST', '/api/v1/hi/answer', function () {
    if (Request::isBot()) Response::json(['error' => 'forbidden'], 403);
    $body = Request::json() ?? [];
    $viewer  = AuthService::currentUser();
    $userId  = $viewer['id'] ?? null;
    $guestId = $body['guestId'] ?? null;
    if (!isValidGuestId($guestId)) Response::json(['error' => 'guestId is required'], 400);
    $nickname = mb_substr(trim(strip_tags((string) ($body['nickname'] ?? ''))), 0, 20);
    if ($nickname === '') Response::json(['error' => 'nickname is required'], 400);
    if (!HiAnswers::ready()) Response::json(['error' => 'unavailable'], 503);
    $q = HiAnswers::questionMessage(is_string($body['questionId'] ?? null) ? $body['questionId'] : '');
    if ($q === null || empty($q['payload']['kind'])) Response::json(['error' => 'This question is closed.', 'code' => 'closed'], 409);
    enforceRateLimit('hi_answer', 20, 300, $guestId);
    $clientIp = Request::ip();
    if (BanRepository::isBanned($guestId, $clientIp)) Response::json(['error' => 'You can no longer post in this city.', 'code' => 'banned'], 403);

    $kind  = (string) $q['payload']['kind'];
    $words = trim(mb_substr((string) ($body['words'] ?? ''), 0, 500));
    $choice = HiAnswers::choice($q['payload'], is_string($body['choice'] ?? null) ? $body['choice'] : null);
    if ($kind === 'comparable' && $choice === null) Response::json(['error' => 'Pick an answer.', 'code' => 'choice'], 422);
    if ($kind !== 'comparable' && $words === '') Response::json(['error' => 'content is required'], 422);
    if ($words !== '' && ($hit = ModerationService::check($words)) !== null) {
        error_log("[moderation] hi answer blocked reason={$hit['reason']}");
        Response::json(['error' => 'Your message was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked'], 422);
    }
    $locale  = is_string($body['locale'] ?? null) && preg_match('/^[a-z]{2}(-[a-z]{2,4})?$/', $body['locale']) ? $body['locale'] : 'en';
    $content = HiAnswers::content($choice, $words, $locale);
    $choiceKey = $choice['key'] ?? null;

    $mine = HiAnswers::mine($userId, $userId === null ? $guestId : null);
    if ($mine !== null) {
        // A change: the same message, edited where it shows (its city, World).
        $editedAt = MessageRepository::edit((string) $mine['message_id'], $content);
        HiAnswers::change((int) $mine['id'], $choiceKey);
        broadcastMessageEditedToWs((int) $mine['city_id'], (string) $mine['message_id'], $content, $editedAt);
        if (HiShare::shared((string) $mine['message_id'])) broadcastMessageEditedToWs(WorldRepository::WORLD_ID, (string) $mine['message_id'], $content, $editedAt);
        Response::json(HiAnswers::screen((int) $mine['city_id'], $userId, $guestId) ?? ['question' => null]);
    }

    $channelId = $q['city_id'];
    $replySnap = resolveReplySnapshot($q['id']);
    $hiShare   = HiShare::target($q['id']);
    $message = MessageRepository::add($channelId, $guestId, $nickname, $content, $userId,
        $replySnap['id'] ?? null, $replySnap['nickname'] ?? null, $replySnap['content'] ?? null, $replySnap['type'] ?? 'text', []);
    if (!empty($message['id']) && $clientIp !== 'unknown') {
        try {
            Database::pdo()->prepare("UPDATE messages SET ip_address = ?, ip_hash = ?, geo_city = ?, country = ? WHERE id = ?")
                ->execute([$clientIp, Invites::ipHash($clientIp), Request::city(), Request::country(), $message['id']]);
        } catch (\Throwable $e) {
            error_log('[bans] ip stamp skipped: ' . $e->getMessage());
        }
    }
    try {
        HiAnswers::record($q, (string) $message['id'], $userId, $guestId, $choiceKey);
    } catch (\Throwable $e) {
        error_log('[hi-answers] record: ' . $e->getMessage());
    }
    $message = enrichBroadcastMessage($message, $viewer);
    $message['localPass'] = !empty($userId) && DailyLocalPass::holdersIn([$userId], 'city_' . $channelId) !== [];
    $message['localPassTier'] = !empty($userId) ? (DailyStampLevels::tiersIn([$userId], 'city_' . $channelId)[$userId] ?? null) : null;
    if ($hiShare !== null && !empty($message['id'])) {
        $message = hiShareAfterPost($message, $hiShare, $viewer, $nickname, 'city', $content);
    }
    broadcastMessageToWs($channelId, $message);
    HiAnswers::notifyWorldAnswered();
    Response::json(HiAnswers::screen($channelId, $userId, $guestId) ?? ['question' => null]);
});

// POST /api/v1/hi/answers/{messageId}/react {kind: same|noway|want|null} → {reactions, myReaction}. Accounts only;
// one reaction per player and answer, changeable; never on my own answer.
$router->add('POST', '/api/v1/hi/answers/{messageId}/react', function (array $params) {
    $viewer = AuthService::requireAuth();
    $messageId = strtolower(trim((string) ($params['messageId'] ?? '')));
    if (!preg_match('/^[a-f0-9]{16}$/', $messageId)) Response::json(['error' => 'Invalid messageId'], 400);
    $body = Request::json() ?? [];
    $kind = $body['kind'] ?? null;
    if ($kind !== null && !in_array($kind, HiAnswers::KINDS, true)) Response::json(['error' => 'Invalid kind'], 422);
    enforceRateLimit('hi_react', 60, 300, (string) $viewer['id']);
    try {
        $name = (string) ($viewer['display_name'] ?? $viewer['username'] ?? 'Someone');
        Response::json(HiAnswers::react($messageId, (string) $viewer['id'], $kind, $name));
    } catch (RuntimeException $e) {
        Response::json(['error' => $e->getMessage()], $e->getMessage() === 'own' ? 422 : 404);
    }
});

// GET /api/v1/hi/answers?country=XX&guestId= → {answers}: today's real answers ("Read the answers", the country filter).
$router->add('GET', '/api/v1/hi/answers', function () {
    [$userId, $guestId] = hiCaller();
    if (!HiAnswers::ready()) Response::json(['answers' => []]);
    $c = $_GET['country'] ?? null;
    $c = is_string($c) && preg_match('/^[A-Za-z]{2}$/', $c) ? strtoupper($c) : null;
    Response::json(['answers' => HiAnswers::list($c, $userId, $guestId)]);
});

// POST /api/v1/hi/question/event {questionId, kind: seen|started, place: hi_bar|city_chat|world_chat, entry?, guestId?}
// → {first, day, cityId, city, country}: the question of the day on screen, or its reply box opened (2026-12-23,
// HiQuestionEvents). The first of the day per place (and entry) counts; the app sends its analytics event on first.
$router->add('POST', '/api/v1/hi/question/event', function () {
    $body = Request::json() ?? [];
    [$userId, $guestId] = hiCaller($body);
    $ik = WorldRepository::identityKey($userId, $guestId);
    if ($ik === null) Response::json(['error' => 'identity required'], 401);
    $qid = is_string($body['questionId'] ?? null) ? $body['questionId'] : '';
    try {
        $r = HiQuestionEvents::record($ik, $userId, (string) ($body['kind'] ?? ''), (string) ($body['place'] ?? ''), (string) ($body['entry'] ?? ''), $qid);
    } catch (\Throwable $e) {
        error_log('[hi] question event: ' . $e->getMessage());
        $r = null;
    }
    if ($r === null) Response::json(['first' => false]);
    Response::json($r);
});

// ── Player polls (2026-12-21, Polls.php): pinned in Hi World for signed-in players while one is on ─────────────
// GET /api/v1/polls/active?lang= → {poll: {id, question, options, myVote, followup, results}|null}; results only once
// I voted (totals, never who voted what). Guests get null.
$router->add('GET', '/api/v1/polls/active', function () {
    $user = AuthService::currentUser();
    $poll = $user ? Polls::active() : null;
    $lang = DailyI18n::normalize((string) ($_GET['lang'] ?? ($user['locale'] ?? 'en')));
    Response::json(['poll' => $poll ? Polls::view($poll, (string) $user['id'], $lang) : null]);
});

// POST /api/v1/polls/{id}/vote {option, lang?} → the poll as I now see it (with the totals). A second vote changes mine.
$router->add('POST', '/api/v1/polls/{id}/vote', function (array $params) {
    $user = AuthService::requireAuth();
    $body = Request::json() ?? [];
    $poll = Polls::active();
    if (!$poll || $poll['id'] !== (int) $params['id']) Response::json(['error' => 'This poll is closed', 'code' => 'poll_closed'], 409);
    try {
        Polls::vote($poll, (string) $user['id'], (string) ($body['option'] ?? ''));
    } catch (\InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
    $lang = DailyI18n::normalize((string) ($body['lang'] ?? ($user['locale'] ?? 'en')));
    Response::json(['poll' => Polls::view($poll, (string) $user['id'], $lang)]);
});

// POST /api/v1/polls/{id}/followup {option} → the optional second question (its results are never shown).
$router->add('POST', '/api/v1/polls/{id}/followup', function (array $params) {
    $user = AuthService::requireAuth();
    $body = Request::json() ?? [];
    $poll = Polls::active();
    if (!$poll || $poll['id'] !== (int) $params['id']) Response::json(['error' => 'This poll is closed', 'code' => 'poll_closed'], 409);
    try {
        Polls::followup($poll, (string) $user['id'], (string) ($body['option'] ?? ''));
    } catch (\InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
    Response::json(['ok' => true]);
});

// GET /api/v1/hi?cityId=&guestId= → the Chats view in one call
$router->add('GET', '/api/v1/hi', function () {
    [$userId, $guestId, $city] = hiCaller();
    Response::json(Hi::hub($userId, $guestId, $city));
});

// GET /api/v1/hi/mutes?guestId= → my muted chats with their names (notification settings)
$router->add('GET', '/api/v1/hi/mutes', function () {
    [$userId, $guestId] = hiCaller();
    Response::json(['mutes' => Hi::muteList(WorldRepository::identityKey($userId, $guestId), $userId)]);
});

// POST /api/v1/hi/mute {target, muted, guestId?} → mute or unmute one conversation
$router->add('POST', '/api/v1/hi/mute', function () {
    $body = Request::json() ?? [];
    [$userId, $guestId] = hiCaller($body);
    $ik     = WorldRepository::identityKey($userId, $guestId);
    $target = is_string($body['target'] ?? null) ? $body['target'] : '';
    if ($ik === null) Response::json(['error' => 'identity required'], 401);
    if (!preg_match(Hi::TARGET, $target)) Response::json(['error' => 'Invalid target'], 400);
    // A private chat can only be muted by one of its two people.
    if (str_starts_with($target, 'dm:') && ($userId === null || !ConversationRepository::isParticipant(substr($target, 3), $userId))) {
        Response::json(['error' => 'Forbidden'], 403);
    }
    Hi::setMute($ik, $target, (bool) ($body['muted'] ?? true));
    Response::json(['ok' => true, 'muted' => Hi::mutes($ik)]);
});

$router->add('GET', '/api/v1/channels/{channelId}/messages', function (array $params) {
    $startedAt = microtime(true);
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    try {
        $city = CityRepository::findById($channelId);
        if ($city === null) {
            Response::json(['error' => 'Channel not found'], 404);
        }

        // lean=1: skip presence + badge enrichment - web uses this for the parallel
        // fast-path fetch (fired concurrently with POST /join). Badges are enriched
        // deferred via GET /message-badges after first render.
        $lean = isset($_GET['lean']) && $_GET['lean'] === '1';

        $beforeId = isset($_GET['before_id']) && is_string($_GET['before_id'])
            ? trim($_GET['before_id'])
            : null;
        $limit    = min(100, max(10, (int) ($_GET['limit'] ?? 50)));

        $tMsg0       = microtime(true);
        // Exclude "X just landed" join rows from the chat read (they otherwise
        // fill the window and bury real history in low-chat cities); merge a
        // capped set of recent arrivals back on the initial page for the bar.
        // The rebuilt Hi screen (?chat=1): today's question posted first, chat rows only.
        $hiChat      = HiQuestions::chatMode();
        if ($hiChat && ($beforeId ?: null) === null) {
            HiQuestions::ensure((int) $channelId, CityNames::short(CityRepository::findById((int) $channelId)['name'] ?? null));
        }
        $msgResult   = MessageRepository::getByChannel($channelId, $beforeId ?: null, $limit, true, $hiChat);
        $messages    = $msgResult['messages'];
        if ($hiChat) { HiQuestions::decorate($messages); HiShare::decorate($messages); HiWorldPhotos::decorate($messages, AuthService::currentUser()['id'] ?? null); }
        $hasMore     = $msgResult['hasMore'];
        if ($beforeId === null && !$hiChat) {
            $recentJoins = MessageRepository::getRecentJoins($channelId, 15);
            if (!empty($recentJoins)) {
                $messages = array_merge($recentJoins, $messages);
                usort($messages, static fn($a, $b) => ($a['createdAt'] ?? $a['created_at'] ?? 0) <=> ($b['createdAt'] ?? $b['created_at'] ?? 0));
            }
        }
        $tMsg1       = microtime(true); // after message fetch

        // ── Block filter (Apple G1.2) ─────────────────────────────────────────
        $msgViewerGuestId = $_SERVER['HTTP_X_GUEST_ID'] ?? ($_COOKIE['guestId'] ?? null);
        $msgViewerUserId  = AuthService::currentUser()['id'] ?? null;
        $messages = filterByBlocks(
            $messages,
            viewerBlockSet($msgViewerUserId, isValidGuestId($msgViewerGuestId) ? $msgViewerGuestId : null)
        );

        // Arrival avatars for the arrivals bar / sheet - lean mode included (web
        // reloads the city feed through the lean path when toggling back from
        // World, and skipping this is what left the sheet on letter avatars).
        MessageRepository::attachJoinAvatars($messages);

        if ($lean) {
            // Ghost badges for all messages - client enriches deferred
            foreach ($messages as &$msg) {
                $t = $msg['type'] ?? 'text';
                if ($t === 'text' || $t === 'image') {
                    $msg['primaryBadge'] = ['key' => 'ghost', 'label' => 'Ghost'];
                    $msg['contextBadge'] = null;
                    $msg['vibe']         = null;
                    $msg['mode']         = null;
                }
            }
            unset($msg);

            // Reactions are not skipped in lean mode - they're small and must be
            // present on initial load so users see stored reactions immediately.
            $leanViewerGuestId = $_SERVER['HTTP_X_GUEST_ID'] ?? ($_COOKIE['guestId'] ?? null);
            $leanViewerUserId  = AuthService::currentUser()['id'] ?? null;
            MessageRepository::attachReactions($messages, $leanViewerGuestId ?: null, $leanViewerUserId);

            apiLog('channel_messages', 'success', [
                'channelId' => $channelId,
                'messages'  => count($messages),
                'lean'      => true,
                'elapsedMs' => apiElapsedMs($startedAt),
                'phases_ms' => ['msg_fetch' => round(($tMsg1 - $tMsg0) * 1000, 1)],
            ]);

            Response::json(['messages' => $messages, 'hasMore' => $hasMore]);
        }

        $onlineUsers = PresenceRepository::getOnline($channelId);
        $onlineCount = count($onlineUsers);
        $tMsg2       = microtime(true); // after presence fetch

        // ── Badge enrichment - 1 query covers both messages and presence ─────────
        // Collect unique registered user IDs from messages AND presence together,
        // then call batchFull() once (1 query) instead of the previous 3-query pattern
        // (batchForCity: 2 queries + ambassadorsForCity: 1 query).
        $msgUserIds = [];
        foreach ($messages as $msg) {
            $t = $msg['type'] ?? 'text';
            // Arrival ('join') rows are NOT collected here - their avatar comes
            // from MessageRepository::attachJoinAvatars, which also runs in lean
            // mode where this badge query is skipped entirely.
            if (($t === 'text' || $t === 'image') && !empty($msg['userId'])) {
                $msgUserIds[] = $msg['userId'];
            }
        }
        $presenceUserIds = array_values(array_unique(array_filter(
            array_column($onlineUsers, 'userId'),
            fn($id) => !empty($id)
        )));
        $allUserIds = array_values(array_unique(array_merge($msgUserIds, $presenceUserIds)));
        $badgeMap   = UserBadgeService::batchFull($allUserIds, $channelId, $city['name']);
        $tMsg3      = microtime(true); // after badge enrichment

        foreach ($messages as &$msg) {
            $t = $msg['type'] ?? 'text';
            if ($t === 'text' || $t === 'image') {
                if (!empty($msg['userId']) && isset($badgeMap[$msg['userId']])) {
                    $entry = $badgeMap[$msg['userId']];
                    $msg['primaryBadge']   = $entry['primaryBadge'];
                    $msg['contextBadge']   = $entry['contextBadge'];
                    $msg['vibe']           = $entry['vibe'] ?? 'chill';
                    $msg['mode']           = $entry['mode'] ?? 'exploring';
                    $msg['thumbAvatarUrl'] = $entry['thumbAvatarUrl'] ?? null;
                    $msg['localPass']      = $entry['localPass'] ?? false;
                    $msg['localPassTier']  = $entry['localPassTier'] ?? null;
                } else {
                    $msg['primaryBadge']   = ['key' => 'ghost', 'label' => 'Ghost'];
                    $msg['contextBadge']   = null;
                    $msg['vibe']           = null;
                    $msg['mode']           = null;
                    $msg['thumbAvatarUrl'] = null;
                }
            }
            // Arrival rows already carry thumbAvatarUrl (attachJoinAvatars above).
        }
        unset($msg);

        foreach ($onlineUsers as &$u) {
            $uid = $u['userId'] ?? null;
            if (empty($uid)) {
                $u['primaryBadge'] = ['key' => 'ghost', 'label' => 'Ghost'];
                $u['contextBadge'] = null;
            } elseif (isset($badgeMap[$uid])) {
                $entry = $badgeMap[$uid];
                $u['primaryBadge'] = $entry['primaryBadge'];
                $u['contextBadge'] = $entry['contextBadge'];
                $u['vibe']         = $entry['vibe'] ?? 'chill';
            } else {
                $u['primaryBadge'] = UserBadgeService::primaryForUser([
                    'created_at' => $u['userCreatedAt'],
                ]);
                $u['contextBadge'] = null;
                $u['vibe']         = $u['userVibe'] ?? 'chill';
            }
            unset($u['userCreatedAt'], $u['userHomeCity'], $u['userVibe']);
        }
        unset($u);
        // ─────────────────────────────────────────────────────────────────────

        // Attach emoji reactions - reads viewer identity from request context
        $viewerGuestId = $_SERVER['HTTP_X_GUEST_ID'] ?? ($_COOKIE['guestId'] ?? null);
        $viewerUserId  = AuthService::currentUser()['id'] ?? null;
        MessageRepository::attachReactions($messages, $viewerGuestId ?: null, $viewerUserId);

        $hi = !empty($hiChat) ? HiQuestions::header((int) $channelId) : null;   // once: the log and the response
        apiLog('channel_messages', 'success', [
            'channelId'   => $channelId,
            'messages'    => count($messages),
            'onlineCount' => $onlineCount,
            'hi' => $hi,
            'elapsedMs'   => apiElapsedMs($startedAt),
            'phases_ms'   => [
                'msg_fetch'    => round(($tMsg1 - $tMsg0) * 1000, 1),
                'presence'     => round(($tMsg2 - $tMsg1) * 1000, 1),
                'badge_enrich' => round(($tMsg3 - $tMsg2) * 1000, 1),
            ],
        ]);

        Response::json([
            'messages'    => $messages,
            'hasMore'     => $hasMore,
            'onlineUsers' => $onlineUsers,
            'onlineCount' => $onlineCount,
            'hi' => $hi,
        ]);
    } catch (\Throwable $e) {
        apiLog('channel_messages', 'failure', [
            'channelId' => $channelId,
            'elapsedMs' => apiElapsedMs($startedAt),
            'error' => get_class($e) . ': ' . $e->getMessage(),
        ]);
        throw $e;
    }
});

// GET /api/v1/media/download?url=<R2 url>&name=<filename>
// Same-origin download proxy. The R2 public dev host (pub-*.r2.dev) sends no
// CORS headers, so a browser `fetch()` of the image from hilads.live is blocked
// - which broke the lightbox "Download". This streams the object server-side
// (no browser CORS) with Content-Disposition: attachment so the browser saves
// it. SSRF-guarded: the url MUST start with our R2_PUBLIC_URL base.
$router->add('GET', '/api/v1/media/download', function () {
    $url  = $_GET['url']  ?? '';
    $name = $_GET['name'] ?? '';
    $base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/') . '/';
    if ($base === '/' || !is_string($url) || strncmp($url, $base, strlen($base)) !== 0) {
        Response::json(['error' => 'Invalid url'], 400);
    }
    // Sanitise the download filename; fall back to the URL's basename.
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $name);
    if ($name === '' || $name === null) {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename(parse_url($url, PHP_URL_PATH) ?: '')) ?: 'photo.jpg';
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_FAILONERROR    => true,
    ]);
    $data  = curl_exec($ch);
    $ctype = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'application/octet-stream';
    $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($data === false || $code >= 400) {
        Response::json(['error' => 'Could not fetch the file'], 502);
    }
    if (strlen($data) > 25 * 1024 * 1024) {
        Response::json(['error' => 'File too large'], 413);
    }

    header('Content-Type: ' . $ctype);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . strlen($data));
    header('Cache-Control: private, max-age=0');
    echo $data;
    exit;
});

// Avatar thumbnail generation lives in ImageProcessor - same code path
// used by /admin/thumbs/backfill so the upload and backfill flows can
// never drift apart.

$router->add('POST', '/api/v1/uploads', function () {
    // An identity (security audit M9): an account's session or a guest's key, never anonymous (free image hosting on our
    // domain). 403, never 401: the apps sign a member out on a 401.
    $uploader = AuthService::currentUser()['id'] ?? GuestIdentity::current();
    if ($uploader === null) {
        Response::json(['error' => 'Sign in or open the app to share a photo.', 'code' => 'identity_required'], 403);
    }
    // DB-backed: the APCu limiter fails open on Render (no APCu).
    if (!DbRateLimiter::allow('uploads|' . Request::ip(), 20, 600) || !DbRateLimiter::allow('uploads_by|' . $uploader, 60, 3600)) {
        Response::json(['error' => 'Too many uploads - slow down.', 'code' => 'rate_limited'], 429);
    }
    $file = $_FILES['file'] ?? null;

    if ($file === null || $file['error'] !== UPLOAD_ERR_OK) {
        $errMap = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds server upload limit',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds form upload limit',
            UPLOAD_ERR_NO_FILE    => 'No file uploaded',
        ];
        $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        Response::json(['error' => $errMap[$code] ?? 'Upload error'], 400);
    }

    // Size: 10 MB hard limit
    $maxBytes = 10 * 1024 * 1024;
    if ($file['size'] > $maxBytes) {
        Response::json(['error' => 'File size exceeds the 10 MB limit'], 400);
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        Response::json(['error' => 'Invalid upload'], 400);
    }

    // Validate MIME type by inspecting the file content - never trust the client header
    $finfo    = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    if (!array_key_exists($mimeType, $allowed)) {
        Response::json(['error' => 'Only JPEG, PNG, and WebP images are allowed'], 415);
    }

    $imageInfo = @getimagesize($file['tmp_name']);
    if ($imageInfo === false || empty($imageInfo[0]) || empty($imageInfo[1])) {
        Response::json(['error' => 'Invalid image file'], 415);
    }
    if ($imageInfo[0] > 6000 || $imageInfo[1] > 6000 || ($imageInfo[0] * $imageInfo[1]) > 40000000) {
        Response::json(['error' => 'Image dimensions are too large'], 400);
    }

    // Cryptographically random filename - client-supplied name is never used
    $ext      = $allowed[$mimeType];
    $filename = bin2hex(random_bytes(16)) . '.' . $ext;

    // Strip every byte of metadata (EXIF incl. GPS) by re-encoding. Fails
    // closed: an image we cannot strip is never stored, so a photo can never
    // leak where it was taken. The stripped file feeds the thumbnail too.
    $cleanPath = ImageProcessor::stripMetadata($file['tmp_name'], $mimeType);
    if ($cleanPath === null) {
        error_log('[uploads] strip failed: ' . ImageProcessor::$lastError);
        Response::json(['error' => 'Could not process this image', 'code' => 'image_processing_failed'], 422);
    }

    try {
        $url = R2Uploader::put($cleanPath, $filename, $mimeType);
    } catch (RuntimeException $e) {
        @unlink($cleanPath);
        Response::json(['error' => $e->getMessage()], 500);
    }
    // Its owner (security audit H4): only this account or guest may post it; with no identity (an older app's guest),
    // the first post that uses it. Never fatal: a missing row only means nobody can post the file.
    try {
        Uploads::record($filename, AuthService::currentUser()['id'] ?? null, GuestIdentity::current());
    } catch (\Throwable $e) {
        error_log('[uploads] owner not recorded: ' . $e->getMessage());
    }

    // ── Generate avatar thumbnail ──────────────────────────────────────────────
    // Max 400px longest side, JPEG 80%. If anything fails we return thumbUrl: null
    // and the client falls back to the full-size URL - no broken images.
    $thumbUrl = null;
    $thumbTmp = ImageProcessor::generateAvatarThumbnail($cleanPath, $mimeType);
    // The WebP sizes the apps load (cards, full screen), ready before the first view.
    R2Uploader::putVariants($cleanPath, $mimeType, $filename, ['thumb', 'medium']);
    // Its placeholder (thumbhash), picked up by the proof made with it.
    $hash = ImageProcessor::thumbhash($cleanPath, $mimeType);
    if ($hash !== null) {
        try {
            Database::pdo()->prepare("INSERT INTO image_hashes (name, hash) VALUES (?, ?) ON CONFLICT (name) DO NOTHING")->execute([$filename, $hash]);
        } catch (\Throwable $e) {
            error_log('[uploads] hash not saved: ' . $e->getMessage());
        }
    }
    @unlink($cleanPath);
    if ($thumbTmp !== null) {
        try {
            // Name the thumb DETERMINISTICALLY from the full file's base
            // (thumb_<32hex>.jpg) so any client can derive the thumb URL from the
            // image URL - no need to store it per message. Older thumbs used a
            // random name; clients fall back to the full image on a 404.
            $thumbFilename = 'thumb_' . pathinfo($filename, PATHINFO_FILENAME) . '.jpg';
            $thumbUrl      = R2Uploader::put($thumbTmp, $thumbFilename, 'image/jpeg');
        } catch (RuntimeException) {
            // Thumbnail upload failed - not fatal; caller uses full URL as fallback
        } finally {
            @unlink($thumbTmp);
        }
    }

    Response::json(['url' => $url, 'thumbUrl' => $thumbUrl], 201);
});

// GET /api/v1/img-thumb?f=<32hex>.<ext>[&c=600|800|1000][&w=1080][&fmt=webp]
// On-the-fly thumbnail proxy: returns a ≤400px JPEG for an uploaded image so
// feeds never load the full original. Works for EVERY image (existing + new) -
// no backfill, no deterministic-name dependency. Lazily generates the thumb the
// FIRST time and caches it on R2 (thumb_<base>.jpg); subsequent misses stream
// that. Immutable cache headers so browsers/expo cache it after one fetch.
// c=600|800|1000: a cover size (heroes): the SHORTER side ≤ c, cached as
// thumb_c<c>_<base>.jpg, for a photo cropped to fill a big frame.
// w=1080: the medium size (full-screen viewers), the longer side ≤ 1080,
// thumb_w1080_<base>.jpg. fmt=webp: the same sizes as WebP (.webp), a third
// lighter; any other value keeps JPEG (old clients, push notifications).
// f=<32hex> without its extension: a client whose CDN copy of a size is missing
// knows only the size's name; the original is then found by trying each type.
$router->add('GET', '/api/v1/img-thumb', function () {
    $f = (string) ($_GET['f'] ?? '');
    if (!preg_match('/^([a-f0-9]{32})(?:\.(jpe?g|png|webp))?$/i', $f, $m)) {
        Response::json(['error' => 'Invalid image'], 400);
    }
    $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/');
    if ($r2Base === '') { Response::json(['error' => 'R2 not configured'], 500); }

    $c         = (string) ($_GET['c'] ?? '');
    $key       = in_array($c, ['600', '800', '1000'], true) ? 'c' . $c : ((string) ($_GET['w'] ?? '') === '1080' ? 'medium' : 'thumb');
    $webp      = (string) ($_GET['fmt'] ?? '') === 'webp';
    $mimeOut   = $webp ? 'image/webp' : 'image/jpeg';
    $thumbName = ImageProcessor::variantName($key, $m[1], $webp);
    $thumbUrl  = $r2Base . '/' . $thumbName;
    $origUrl   = $r2Base . '/' . $f;
    $names     = isset($m[2]) ? [$f] : array_map(static fn($ext) => strtolower($m[1]) . '.' . $ext, ['jpg', 'png', 'webp', 'jpeg']);

    $emit = static function (string $bytes) use ($mimeOut): void {
        header('Content-Type: ' . $mimeOut);
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    };

    // Already cached on R2? Stream it (small).
    $cached = @file_get_contents($thumbUrl);
    if ($cached !== false && $cached !== '') { $emit($cached); }

    // First time: fetch original, resize, cache on R2, then stream.
    try {
        $orig = false;
        foreach ($names as $name) {
            $orig = @file_get_contents($r2Base . '/' . $name);
            if ($orig !== false && $orig !== '') {
                $origUrl = $r2Base . '/' . $name;
                break;
            }
        }
        if ($orig === false || $orig === '') {
            // Original gone - 302 to it so the client's onError fallback still shows something.
            header('Location: ' . $origUrl, true, 302); exit;
        }
        $srcTmp = tempnam(sys_get_temp_dir(), 'thmb');
        file_put_contents($srcTmp, $orig);
        $mime  = (new finfo(FILEINFO_MIME_TYPE))->file($srcTmp) ?: 'image/jpeg';
        $thumbTmp = ImageProcessor::variant($srcTmp, $mime, $key, $webp);
        @unlink($srcTmp);
        if ($thumbTmp === null) { header('Location: ' . $origUrl, true, 302); exit; }
        $bytes = file_get_contents($thumbTmp);
        try { R2Uploader::put($thumbTmp, $thumbName, $mimeOut); } catch (\Throwable $e) {}
        @unlink($thumbTmp);
        $emit($bytes);
    } catch (\Throwable $e) {
        error_log('[img-thumb] ' . $f . ': ' . $e->getMessage());
        header('Location: ' . $origUrl, true, 302); exit;
    }
});

// GET /api/v1/img-pin?f=<32hex>.<ext>[&s=216][&fmt=webp]
// The map's pin photo: a disc with a white ring (transparent PNG), made once
// from the cached thumbnail (else the original) and cached on R2. 72 px
// (pin_v1_<base>.png, the first builds: 24 pt), or 216 px with s=216
// (pin_v2_<base>.png: 72 pt). Same immutable caching as img-thumb.
$router->add('GET', '/api/v1/img-pin', function () {
    $f = (string) ($_GET['f'] ?? '');
    if (!preg_match('/^([a-f0-9]{32})\.(jpe?g|png|webp)$/i', $f, $m)) {
        Response::json(['error' => 'Invalid image'], 400);
    }
    $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/');
    if ($r2Base === '') { Response::json(['error' => 'R2 not configured'], 500); }

    $big     = (string) ($_GET['s'] ?? '') === '216';
    // fmt=webp (216 px only, 2026-12-19): the same pin as a WebP with its transparency, about 9 times lighter
    // (6 KB, not 56 KB): the map's pins arrive much sooner. pin_v3_<base>.webp. Older apps keep the PNG.
    $webp    = $big && (string) ($_GET['fmt'] ?? '') === 'webp';
    $pinName = ($webp ? 'pin_v3_' : ($big ? 'pin_v2_' : 'pin_v1_')) . strtolower($m[1]) . ($webp ? '.webp' : '.png');
    $mimeOut = $webp ? 'image/webp' : 'image/png';
    $emit = static function (string $bytes) use ($mimeOut): void {
        header('Content-Type: ' . $mimeOut);
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    };

    // A copy on this instance's disk (2026-12-19): reading the pin back from R2 cost ~0.4 s a pin, and the
    // map asks for up to 300 at once (a few at a time). Pins never change (their name holds the photo's hash).
    $localDir  = sys_get_temp_dir() . '/hilads_pins';
    $localPath = $localDir . '/' . $pinName;
    $keepLocal = static function (string $bytes) use ($localDir, $localPath): void {
        if (!is_dir($localDir)) { @mkdir($localDir, 0775, true); }
        $tmp = $localPath . '.' . getmypid();
        if (@file_put_contents($tmp, $bytes) !== false) { @rename($tmp, $localPath); }
    };
    $local = @file_get_contents($localPath);
    if ($local !== false && $local !== '') { $emit($local); }

    $cached = @file_get_contents($r2Base . '/' . $pinName);
    if ($cached !== false && $cached !== '') { $keepLocal($cached); $emit($cached); }

    try {
        $src = @file_get_contents($r2Base . '/thumb_' . strtolower($m[1]) . '.jpg');
        if ($src === false || $src === '') { $src = @file_get_contents($r2Base . '/' . $f); }
        if ($src === false || $src === '') { Response::json(['error' => 'Not found'], 404); }
        $srcTmp = tempnam(sys_get_temp_dir(), 'pins');
        file_put_contents($srcTmp, $src);
        $mime   = (new finfo(FILEINFO_MIME_TYPE))->file($srcTmp) ?: 'image/jpeg';
        $pinTmp = $big ? ImageProcessor::circlePin($srcTmp, $mime, 216, 12) : ImageProcessor::circlePin($srcTmp, $mime);
        @unlink($srcTmp);
        if ($pinTmp === null) { Response::json(['error' => 'Unreadable image'], 422); }
        if ($webp) {
            $png = @imagecreatefrompng($pinTmp);
            @unlink($pinTmp);
            if ($png === false) { Response::json(['error' => 'Unreadable image'], 422); }
            imagesavealpha($png, true);
            $pinTmp = tempnam(sys_get_temp_dir(), 'pinw');
            imagewebp($png, $pinTmp, 82);
            imagedestroy($png);
        }
        $bytes = file_get_contents($pinTmp);
        try { R2Uploader::put($pinTmp, $pinName, $mimeOut); } catch (\Throwable $e) {}
        @unlink($pinTmp);
        $keepLocal($bytes);
        $emit($bytes);
    } catch (\Throwable $e) {
        error_log('[img-pin] ' . $f . ': ' . $e->getMessage());
        Response::json(['error' => 'Pin failed'], 500);
    }
});

// ── Local legends - city ambassadors with their picks ────────────────────────
// GET /api/v1/channels/{channelId}/ambassadors
// Public endpoint. Returns up to 10 ambassadors for this city, most recently
// active first. Each DTO includes ambassadorPicks when the ambassador has set them.
$router->add('GET', '/api/v1/channels/{channelId}/ambassadors', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
        return;
    }

    $channelKey = 'city_' . $channelId;
    $pdo        = Database::pdo();

    $stmt = $pdo->prepare("
        SELECT u.*,
               COALESCE(EXTRACT(EPOCH FROM m.last_seen_at)::INTEGER, u.created_at) AS sort_at
        FROM user_city_roles r
        JOIN  users u ON u.id = r.user_id
        LEFT  JOIN user_city_memberships m
               ON m.user_id = u.id AND m.channel_id = :channel_key
        WHERE r.city_id = :channel_key2 AND r.role = 'ambassador' AND u.deleted_at IS NULL
        ORDER BY sort_at DESC
        LIMIT 10
    ");
    $stmt->execute([':channel_key' => $channelKey, ':channel_key2' => $channelKey]);
    $rows = $stmt->fetchAll();

    $ambassadors = array_map(static function (array $u): array {
        $primary = UserBadgeService::primaryForUser($u);
        $dto     = UserResource::fromUser($u, [$primary['key'], 'host']);

        $picks = array_filter([
            'restaurant' => $u['ambassador_restaurant'] ?? null,
            'spot'       => $u['ambassador_spot']       ?? null,
            'tip'        => $u['ambassador_tip']        ?? null,
            'story'      => $u['ambassador_story']      ?? null,
        ], static fn($v) => $v !== null && $v !== '');

        if (!empty($picks)) {
            $dto['ambassadorPicks'] = $picks;
        }

        return $dto;
    }, $rows);

    Response::json(['ambassadors' => $ambassadors]);
});

// ── City crew - registered users associated with this city ────────────────────
// GET /api/v1/channels/{channelId}/members
// Returns paginated registered users whose home_city matches this channel's city.
// Query params:
//   page  (int, default 1)
//   limit (int, default 10, max 50)
//   badge (fresh|regular|host - optional)
//   vibe  (party|coffee|etc - optional)
$router->add('GET', '/api/v1/channels/{channelId}/members', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
        return;
    }

    $city = CityRepository::findById($channelId);
    if ($city === null) {
        Response::json(['error' => 'Channel not found'], 404);
        return;
    }

    $limit      = max(1, min(50, (int) ($_GET['limit'] ?? 10)));
    $page       = max(1, (int) ($_GET['page']  ?? 1));
    $offset     = ($page - 1) * $limit;
    $vibeFilter = isset($_GET['vibe'])  && $_GET['vibe']  !== '' ? $_GET['vibe']  : null;
    $modeFilter = isset($_GET['mode'])  && $_GET['mode']  !== '' ? $_GET['mode']  : null;
    $badgeFilter= isset($_GET['badge']) && $_GET['badge'] !== '' ? $_GET['badge'] : null;

    $pdo        = Database::pdo();
    $channelKey = 'city_' . $channelId;
    $cityName   = $city['name'];

    // Phase C rollout: when MEMBERS_USE_CURRENT_CITY=on, membership is defined
    // as `users.current_city_id = X` - the single source of truth populated by
    // the two-signal transition rule in /location/resolve and by manual switch
    // via /me/city. This fixes the sticky-roster bug: users only appear in
    // exactly one city's "Here" list - the one they're currently in.
    //
    // Default (flag off): legacy union - explicit memberships row OR home_city
    // text match OR ever-sent-a-message. Sticky but backward-compatible.
    if (featureEnabled('MEMBERS_USE_CURRENT_CITY')) {
        $baseJoin   = '';
        $sortExpr   = "COALESCE(EXTRACT(EPOCH FROM u.current_city_set_at)::INTEGER, u.created_at)";
        $conditions = [
            "u.deleted_at IS NULL",
            "u.current_city_id = :channel_key",
        ];
        $binds = [':channel_key' => $channelKey];
    } else {
        // A user is a city crew member if any of these is true:
        //   1. explicit row in user_city_memberships (populated on channel join for registered users)
        //   2. home_city text matches this city's name (optional profile field)
        //   3. has sent at least one text message in this channel (historical participation -
        //      covers all users who were active before the memberships table existed)
        //
        // The msg_senders derived table is computed once against the indexed channel_id column,
        // then joined on guest_id - far cheaper than a correlated subquery per user.
        $baseJoin = "
            LEFT JOIN user_city_memberships m
                   ON m.user_id = u.id AND m.channel_id = :channel_key
            LEFT JOIN (
                SELECT DISTINCT guest_id
                FROM messages
                WHERE channel_id = :chan_msg AND type = 'text' AND guest_id IS NOT NULL
            ) msg_senders ON msg_senders.guest_id = u.guest_id AND u.guest_id IS NOT NULL";

        $sortExpr   = "COALESCE(EXTRACT(EPOCH FROM m.last_seen_at)::INTEGER, u.created_at)";
        $conditions = [
            "u.deleted_at IS NULL",
            "(m.channel_id IS NOT NULL
              OR LOWER(TRIM(u.home_city)) = LOWER(TRIM(:city_name))
              OR msg_senders.guest_id IS NOT NULL)",
        ];
        $binds = [':channel_key' => $channelKey, ':city_name' => $cityName, ':chan_msg' => $channelKey];
    }

    if ($vibeFilter !== null) {
        $conditions[] = 'u.vibe = :vibe';
        $binds[':vibe'] = $vibeFilter;
    }

    if ($modeFilter !== null) {
        $conditions[] = 'u.mode = :mode';
        $binds[':mode'] = $modeFilter;
    }

    if ($badgeFilter === 'fresh') {
        // created_at is stored as INTEGER (Unix epoch) - compare against epoch arithmetic
        $conditions[] = "u.created_at > EXTRACT(EPOCH FROM NOW() - INTERVAL '60 days')::INTEGER";
    } elseif ($badgeFilter === 'regular') {
        $conditions[] = "u.created_at <= EXTRACT(EPOCH FROM NOW() - INTERVAL '60 days')::INTEGER";
    } elseif ($badgeFilter === 'host') {
        $conditions[] = "EXISTS (
            SELECT 1 FROM user_city_roles r
            WHERE r.user_id = u.id AND r.city_id = :city_key AND r.role = 'ambassador'
        )";
        $binds[':city_key'] = $channelKey;
    }
    $where = implode(' AND ', $conditions);

    // Total count
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u $baseJoin WHERE $where");
    $countStmt->execute($binds);
    $total = (int) $countStmt->fetchColumn();

    // Paginated fetch - order by the most recent positive signal for this city
    // (membership last_seen_at in legacy mode, current_city_set_at in new mode)
    // so recent visitors appear first. Fall back to created_at for users with
    // no timestamp (home_city-backfilled rows when flag is on).
    // NOTE: both timestamp sources are TIMESTAMPTZ; u.created_at is INTEGER
    //       (Unix epoch). COALESCE requires matching types - cast to epoch.
    $sql = "SELECT u.id, u.display_name, u.profile_photo_url, u.profile_thumb_photo_url,
                   u.vibe, u.mode, u.created_at, u.home_city,
                   $sortExpr AS sort_at
            FROM users u
            $baseJoin
            WHERE $where
            ORDER BY sort_at DESC
            LIMIT :limit OFFSET :offset";
    $stmt = $pdo->prepare($sql);
    foreach ($binds as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit',  $limit,  \PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    // Resolve ambassador roles for badge computation
    $userIds     = array_column($rows, 'id');
    $ambassadors = UserBadgeService::ambassadorsForCity($userIds, $channelId);

    $members = array_map(static function (array $u) use ($ambassadors, $cityName): array {
        return UserResource::fromUserInCity($u, $ambassadors, $cityName);
    }, $rows);

    // Block filter (Apple G1.2). Guests don't appear in `users`, so only the
    // user_ids slice applies. Total/hasMore stay best-effort; the page may
    // shrink by 0-2 rows when blocked users are present, which is invisible
    // to anyone who isn't blocking 50+ users.
    $membersViewerUserId = AuthService::currentUser()['id'] ?? null;
    if ($membersViewerUserId !== null) {
        $members = filterByBlocks(
            $members,
            viewerBlockSet($membersViewerUserId, null),
            'id',
            'guest_id'
        );
    }

    Response::json([
        'members' => $members,
        'total'   => $total,
        'page'    => $page,
        'hasMore' => ($offset + count($rows)) < $total,
    ]);
});

$router->add('GET', '/api/v1/channels/{channelId}/city-events', function (array $params) {
    $startedAt = microtime(true);
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    try {
        $city = CityRepository::findById($channelId);
    } catch (\Throwable $e) {
        error_log("[city-events] DB error on city lookup ch={$channelId} - " . $e->getMessage());
        Response::json(['events' => []], 200);
    }

    if ($city === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $lat = $_GET['lat'] ?? null;
    $lng = $_GET['lng'] ?? null;

    if ($lat !== null && $lng !== null) {
        if (!is_numeric($lat) || !is_numeric($lng)) {
            Response::json(['error' => 'lat and lng must be numeric'], 400);
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
    } else {
        $lat = null;
        $lng = null;
    }

    // Defer Ticketmaster sync until AFTER the response is sent.
    // Previously this blocked the entire response by up to 5 s (TIMEOUT) whenever
    // the 7-day cooldown expired - a synchronous external API call on the hot path.
    // register_shutdown_function runs after fastcgi_finish_request flushes the response.
    $syncChannelId = $channelId;
    $syncLat       = $lat;
    $syncLng       = $lng;
    $syncCityName  = $city['name'];
    register_shutdown_function(static function () use ($syncChannelId, $syncLat, $syncLng, $syncCityName): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            TicketmasterImporter::syncIfNeeded($syncChannelId, $syncLat, $syncLng, $syncCityName);
        } catch (\Throwable $e) {
            error_log("[city-events] TM sync failed (deferred): " . $e->getMessage());
        }
    });

    try {
        $events = EventRepository::getPublicByChannel($channelId);
    } catch (\Throwable $e) {
        error_log("[city-events] DB error on events read ch={$channelId} - " . $e->getMessage());
        $events = [];
    }

    apiLog('city_events', 'success', [
        'channelId' => $channelId,
        'events' => count($events),
        'elapsedMs' => apiElapsedMs($startedAt),
    ]);
    Response::json(['events' => $events]);
});

// Past archive - finished one-off events + validated challenges for a city.
// Ephemeral hangouts (Sorties/topics) are excluded by design.
// ?type=both|hangouts|challenges, ?limit (≤20), ?before=<unix> cursor, and an
// optional ?from=YYYY-MM-DD&to=YYYY-MM-DD window clamped to ≤14 days. Default
// (no range, no cursor) = the 10 most recent past items. Public, no auth.
$router->add('GET', '/api/v1/channels/{channelId}/past', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) Response::json(['error' => 'Invalid channelId'], 400);

    // Hangouts (pulses/topics, the spontaneous "Hi now" Sorties) are ephemeral
    // and intentionally NOT archived - the past activity surface is for things
    // that actually happened (planned events + validated challenges). 'pulses'
    // is dropped from the whitelist so it falls back to 'both' (no topics).
    $type   = in_array($_GET['type'] ?? 'both', ['both', 'hangouts', 'challenges'], true) ? $_GET['type'] : 'both';
    $limit  = max(1, min(20, (int) ($_GET['limit'] ?? 10)));
    $before = isset($_GET['before']) && ctype_digit((string) $_GET['before']) ? (int) $_GET['before'] : null;

    // Date window (city-local YYYY-MM-DD). Clamp to ≤14 days - backend backstop
    // for the UI limit; can't be bypassed.
    $city   = CityRepository::findById($channelId);
    $tz     = new DateTimeZone(is_array($city) ? ($city['timezone'] ?? 'UTC') : 'UTC');
    $fromTs = $toTs = null;
    $from   = $_GET['from'] ?? null;
    $to     = $_GET['to']   ?? null;
    if (is_string($from) && is_string($to)
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        try {
            $fromTs = (new DateTime($from . ' 00:00:00', $tz))->getTimestamp();
            $toTs   = (new DateTime($to   . ' 00:00:00', $tz))->modify('+1 day')->getTimestamp(); // to-date inclusive
            if ($toTs <= $fromTs) {
                $fromTs = $toTs = null;
            } elseif ($toTs - $fromTs > 14 * 86400) {
                $fromTs = $toTs - 14 * 86400; // clamp window to 14 days
            }
        } catch (\Throwable) { $fromTs = $toTs = null; }
    }

    // Each fetch is gated so the three filter shortcuts ('hangouts', 'pulses',
    // 'challenges') skip the other two source queries. 'both' = all three.
    $now      = time();
    $hangouts = in_array($type, ['both', 'hangouts'],   true) ? EventRepository::getPastOneOff($channelId, $before, $limit, $fromTs, $toTs) : [];
    // Topics (Sorties) are ephemeral - never part of the past archive.
    $pulses   = [];
    $challenges = in_array($type, ['both', 'challenges'], true)
        ? ChallengeRepository::getValidatedByCity('city_' . $channelId, $limit, $before, $membersViewerUserId)
        : [];

    // Attach participant_count + avatar preview to hangouts (mirror the now feed).
    if (!empty($hangouts)) {
        $ids = array_column($hangouts, 'id');
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $cs  = Database::pdo()->prepare("SELECT channel_id, COUNT(*) AS cnt FROM event_participants WHERE channel_id IN ($ph) GROUP BY channel_id");
        $cs->execute($ids);
        $counts   = array_column($cs->fetchAll(\PDO::FETCH_ASSOC), 'cnt', 'channel_id');
        $previews = ParticipantRepository::getPreviewBatch($ids);
        foreach ($hangouts as &$h) {
            $h['participant_count']    = (int) ($counts[$h['id']] ?? 0);
            $h['participants_preview'] = $previews[$h['id']] ?? [];
        }
        unset($h);
    }

    // Normalize to the shared FeedItem shape (kind = event|topic|challenge)
    // the cards use, tag a recency sort key, merge, sort newest-first, slice
    // to the page size. Challenges use validated_at as their recency anchor
    // (mirrors the order returned by getValidatedByCity).
    $items = [];
    foreach ($hangouts   as $h) { $fi = normalizeFeedEvent($h, $now);     $fi['_sort'] = (int) ($h['ends_at']      ?? 0); $items[] = $fi; }
    foreach ($pulses     as $p) { $fi = normalizeFeedTopic($p, $now);     $fi['_sort'] = (int) ($p['expires_at']   ?? 0); $items[] = $fi; }
    foreach ($challenges as $c) { $fi = normalizeFeedChallenge($c, $now); $fi['_sort'] = (int) ($c['validated_at'] ?? $c['created_at'] ?? 0); $items[] = $fi; }
    usort($items, static fn($a, $b) => $b['_sort'] <=> $a['_sort']);
    $items = array_slice($items, 0, $limit);

    $nextCursor = (count($items) === $limit) ? (int) end($items)['_sort'] : null;
    foreach ($items as &$it) unset($it['_sort']);
    unset($it);

    Response::json(['items' => $items, 'nextCursor' => $nextCursor]);
});

$router->add('GET', '/api/v1/channels/{channelId}/events/upcoming', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    // Crawler hits (prerender, ×19 locales) cached to spare Postgres; the live
    // app computes fresh so attendee counts stay current. SSR-only, 10 min.
    $ssr = isset($_SERVER['HTTP_X_HILADS_SSR']);

    // Range mode: ?from=YYYY-MM-DD&to=YYYY-MM-DD - used by the calendar
    // strip on the upcoming-events screen. Both must be present and within
    // ~6 months of today. Falls back to ?days= when range is missing.
    $from = $_GET['from'] ?? null;
    $to   = $_GET['to']   ?? null;
    if ($from !== null && $to !== null) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $from) ||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $to)) {
            Response::json(['error' => 'from/to must be YYYY-MM-DD'], 400);
        }
        if ($from > $to) {
            Response::json(['error' => 'from must be <= to'], 422);
        }
        $build  = static fn(): array => ['events' => EventRepository::getUpcoming($channelId, 7, $from, $to)];
        $payload = $ssr ? Cache::remember("ev_up:$channelId:$from:$to", 600, $build) : $build();
        Response::json($payload);
    }

    $days = filter_var($_GET['days'] ?? 7, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]);
    if ($days === false) $days = 7;
    $build  = static fn(): array => ['events' => EventRepository::getUpcoming($channelId, $days)];
    $payload = $ssr ? Cache::remember("ev_up:$channelId:d$days", 600, $build) : $build();
    Response::json($payload);
});

// GET /api/v1/channels/{channelId}/events/calendar-summary?from=&to=
// Returns per-day event counts for the calendar strip's dot indicators.
$router->add('GET', '/api/v1/channels/{channelId}/events/calendar-summary', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }
    $from = $_GET['from'] ?? null;
    $to   = $_GET['to']   ?? null;
    if (!is_string($from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ||
        !is_string($to)   || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        Response::json(['error' => 'from and to are required (YYYY-MM-DD)'], 400);
    }
    if ($from > $to) {
        Response::json(['error' => 'from must be <= to'], 422);
    }
    // Cap range at ~6 months to bound query cost.
    $diffDays = (strtotime($to) - strtotime($from)) / 86400;
    if ($diffDays > 200) {
        Response::json(['error' => 'Range too large (max ~6 months)'], 422);
    }
    Response::json(['summary' => EventRepository::calendarSummary($channelId, $from, $to)]);
});

$router->add('GET', '/api/v1/channels/{channelId}/events', function (array $params) {
    $startedAt = microtime(true);
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    // Resolve participant key: prefer guestId (persistent) over sessionId (ephemeral).
    // Used to embed participant_count + is_participating in each event, eliminating N+1 fetches.
    $guestId   = trim($_GET['guestId']   ?? '');
    $sessionId = trim($_GET['sessionId'] ?? '');
    $participantKey = isValidGuestId($guestId)   ? $guestId
                    : (isValidSessionId($sessionId) ? $sessionId
                    : null);

    try {
        if (CityRepository::findById($channelId) === null) {
            Response::json(['error' => 'Channel not found'], 404);
        }

        $events = EventRepository::getByChannel($channelId, $participantKey);
        apiLog('hilads_events', 'success', [
            'channelId' => $channelId,
            'events' => count($events),
            'elapsedMs' => apiElapsedMs($startedAt),
        ]);
        Response::json(['events' => $events]);
    } catch (\Throwable $e) {
        apiLog('hilads_events', 'failure', [
            'channelId' => $channelId,
            'elapsedMs' => apiElapsedMs($startedAt),
            'error' => get_class($e) . ': ' . $e->getMessage(),
        ]);
        Response::json(['events' => []], 200);
    }
});

$router->add('POST', '/api/v1/channels/{channelId}/events', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    if (CityRepository::findById($channelId) === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $body = Request::json();

    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId      = $body['guestId']       ?? null;
    $nickname     = $body['nickname']      ?? null;
    $title        = $body['title']         ?? null;
    $locationHint = $body['location_hint'] ?? null;
    $startsAt     = $body['starts_at']     ?? null;
    $endsAt       = $body['ends_at']       ?? null;
    $type         = $body['type']          ?? null;

    enforceRateLimit('event_create', 8, 3600, (string) $channelId);

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    // Abuse gate: a banned guest/IP can't create events either. Fails open
    // pre-migration (see BanRepository::isBanned).
    if (BanRepository::isBanned($guestId, Request::ip())) {
        Response::json(['error' => 'You can no longer create events in this city.', 'code' => 'banned'], 403);
    }

    if (empty($nickname) || !is_string($nickname)) {
        Response::json(['error' => 'nickname is required'], 400);
    }

    $nickname = mb_substr(trim(strip_tags($nickname)), 0, 20);

    if ($nickname === '') {
        Response::json(['error' => 'nickname must not be empty'], 400);
    }

    if (empty($title) || !is_string($title)) {
        Response::json(['error' => 'title is required'], 400);
    }

    $title = mb_substr(trim(strip_tags($title)), 0, 100);

    if (mb_strlen($title) < 3) {
        Response::json(['error' => 'title must be at least 3 characters'], 400);
    }

    // [A] Moderate the event title - it gets announced into the city chat.
    $evtModHit = ModerationService::check($title);
    if ($evtModHit !== null) {
        error_log("[moderation] event title blocked channelId={$channelId} reason={$evtModHit['reason']} hit={$evtModHit['hit']}");
        Response::json(['error' => 'Your event title was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked'], 422);
    }

    if ($locationHint !== null) {
        if (!is_string($locationHint)) {
            Response::json(['error' => 'location_hint must be a string'], 400);
        }
        $locationHint = mb_substr(trim(strip_tags($locationHint)), 0, 100);
        if ($locationHint === '') {
            $locationHint = null;
        }
    }

    // Optional precise coordinates from the map picker. Stored on the event so
    // the detail screen can open the exact spot in Google Maps. Both must be
    // present and within valid ranges, else we drop them (text location stands).
    $venueLat = null;
    $venueLng = null;
    if (isset($body['lat'], $body['lng']) && is_numeric($body['lat']) && is_numeric($body['lng'])) {
        $latF = (float) $body['lat'];
        $lngF = (float) $body['lng'];
        if ($latF >= -90 && $latF <= 90 && $lngF >= -180 && $lngF <= 180 && !($latF === 0.0 && $lngF === 0.0)) {
            $venueLat = $latF;
            $venueLng = $lngF;
        }
    }

    // No precise pin from the map picker but a text location → best-effort
    // geocode (Nominatim) so the NOW feed can show distance. Non-fatal: on a
    // miss the text location stands and the card shows the address.
    if (($venueLat === null || $venueLng === null) && $locationHint !== null && $locationHint !== '') {
        $cityRow = CityRepository::findById($channelId);
        $coords  = Geocoder::forward($locationHint, $cityRow['name'] ?? null, $cityRow['country'] ?? null);
        if ($coords !== null) {
            $venueLat = $coords['lat'];
            $venueLng = $coords['lng'];
        }
    }

    $startsAt = normalizeUnixTimestamp($startsAt);
    if ($startsAt === null) {
        Response::json(['error' => 'starts_at is required and must be a unix timestamp'], 400);
    }

    $endsAt = normalizeUnixTimestamp($endsAt);
    if ($endsAt === null) {
        Response::json(['error' => 'ends_at is required and must be a unix timestamp'], 400);
    }

    if ($endsAt <= $startsAt) {
        Response::json(['error' => 'End time must be after start time'], 422);
    }

    if ($endsAt - $startsAt < 15 * 60) {
        Response::json(['error' => 'Event must last at least 15 minutes'], 422);
    }

    // Date bounds: events must start no earlier than ~now (1h clock-skew
    // buffer) and no later than 6 months out. Matches the create form's
    // date picker range. The 6-month cap also bounds Postgres query plans
    // for the upcoming-events / calendar-summary endpoints.
    $nowTs = time();
    if ($startsAt < $nowTs - 3600) {
        Response::json(['error' => 'Event start time cannot be in the past'], 422);
    }
    if ($startsAt > $nowTs + 180 * 86400) {
        Response::json(['error' => 'Event start time cannot be more than 6 months in the future'], 422);
    }

    $allowedTypes = ['drinks', 'party', 'music', 'food', 'coffee', 'sport', 'meetup', 'other'];

    if (empty($type) || !in_array($type, $allowedTypes, true)) {
        Response::json(['error' => 'type is required and must be one of: ' . implode(', ', $allowedTypes)], 400);
    }

    // Event creation requires a registered account - guests may browse and chat
    // but cannot host events.
    $authUser     = AuthService::requireAuth('plan');
    $userId       = $authUser['id'];
    $isAmbassador = (bool) ($authUser['_is_ambassador'] ?? false);

    error_log("[event-create] channelId={$channelId} guestId={$guestId} userId={$userId} ambassador=" . ($isAmbassador ? 'yes' : 'no') . " title=" . json_encode($title));

    try {
        $event = EventRepository::add($channelId, $guestId, $nickname, $title, $locationHint, $startsAt, $endsAt, $type, $userId, $isAmbassador, $venueLat, $venueLng);
    } catch (\Throwable $e) {
        error_log("[event-create] FAILED: " . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        throw $e; // re-throw so global handler returns 500 - but now it's in the logs
    }

    // The Hi chat's "🎉 maxime created a plan" line (read by the rebuilt Hi screen, ?chat=1).
    HiQuestions::planCreated((int) $channelId, $event, (string) $nickname, $userId);

    // Broadcast new_event to WS room so in-app banners appear for all connected users.
    try {
        broadcastNewEventToWs((int) $channelId, $event);
    } catch (\Throwable $e) {
        error_log("[event-create] ws broadcast failed (non-fatal): " . $e->getMessage());
    }

    // Notify registered users currently online in this city (non-fatal side effect).
    try {
        $cityChannelId = "city_{$channelId}";
        $cityNameStmt  = Database::pdo()->prepare("SELECT name FROM channels WHERE id = ?");
        $cityNameStmt->execute([$cityChannelId]);
        $cityName  = $cityNameStmt->fetchColumn() ?: 'your city';
        $notifBody = $title . ($locationHint ? ' · ' . $locationHint : '');
        NotificationRepository::notifyCityOnlineUsers(
            $cityChannelId,
            $authUser['id'] ?? null,
            'new_event',
            'New event in ' . ($cityName === 'your city' ? $cityName : CityNames::short($cityName)),   // the Hilads name (Saigon)
            $notifBody,
            ['eventId' => $event['id'], 'channelId' => $cityChannelId, 'cityName' => $cityName, 'channelSlug' => strtolower(preg_replace('/[^a-z0-9]+/i', '-', $cityName)), 'senderUserId' => $authUser['id'] ?? null]
        );
    } catch (\Throwable $e) {
        error_log("[event-create] notify failed (non-fatal): " . $e->getMessage());
    }

    $eventCityInfo = CityRepository::findById($channelId); // cached in memory
    // date_offset_days = how many days from "today (city-local)" the event is
    // scheduled for. 0 = today, 1 = tomorrow, etc. Lets us measure how often
    // the new date picker is exercised once it ships.
    $cityTz   = $eventCityInfo['timezone'] ?? 'UTC';
    $hostDay  = (new DateTime('@' . $startsAt))->setTimezone(new DateTimeZone($cityTz))->format('Y-m-d');
    $todayDay = (new DateTime('today',         new DateTimeZone($cityTz)))->format('Y-m-d');
    $dateOffsetDays = (int) ((new DateTime($hostDay))->diff(new DateTime($todayDay))->format('%r%a')) * -1;
    AnalyticsService::defer('event_created', $authUser['id'], [
        'channel_id'        => $channelId,
        'city'              => $eventCityInfo['name']    ?? null,
        'country'           => $eventCityInfo['country'] ?? null,
        'event_type'        => $type,
        'event_id'          => $event['id'],
        'is_guest'          => false,
        'user_id'           => $authUser['id'],
        'date_offset_days'  => $dateOffsetDays,
    ]);

    Response::json($event, 201);
});

// ── Event ownership: edit + delete ───────────────────────────────────────────
// NOTE: GET /me/events is registered earlier in this file, before /{userId}/events,
// to avoid the dynamic segment shadowing the literal "me" path.

$router->add('PUT', '/api/v1/events/{eventId}', function (array $params) {
    $eventId = $params['eventId'] ?? null;
    if (!$eventId || !preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }

    $body = Request::json();
    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId      = $body['guestId']       ?? null;
    $title        = $body['title']         ?? null;
    $locationHint = $body['location_hint'] ?? null;
    $startsAt     = $body['starts_at']     ?? null;
    $endsAt       = $body['ends_at']       ?? null;
    $type         = $body['type']          ?? null;

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    if (empty($title) || !is_string($title)) {
        Response::json(['error' => 'title is required'], 400);
    }
    $title = mb_substr(trim(strip_tags($title)), 0, 100);
    if (mb_strlen($title) < 3) {
        Response::json(['error' => 'title must be at least 3 characters'], 400);
    }

    if ($locationHint !== null) {
        $locationHint = mb_substr(trim(strip_tags((string) $locationHint)), 0, 100) ?: null;
    }

    $startsAt = normalizeUnixTimestamp($startsAt);
    $endsAt   = normalizeUnixTimestamp($endsAt);
    if ($startsAt === null || $endsAt === null) {
        Response::json(['error' => 'starts_at and ends_at are required unix timestamps'], 400);
    }
    if ($endsAt <= $startsAt) {
        Response::json(['error' => 'End time must be after start time'], 422);
    }
    if ($endsAt - $startsAt < 15 * 60) {
        Response::json(['error' => 'Event must last at least 15 minutes'], 422);
    }

    $allowedTypes = ['drinks', 'party', 'music', 'food', 'coffee', 'sport', 'meetup', 'other'];
    if (empty($type) || !in_array($type, $allowedTypes, true)) {
        Response::json(['error' => 'type must be one of: ' . implode(', ', $allowedTypes)], 400);
    }

    $authUser = AuthService::currentUser();
    $updated  = EventRepository::update($eventId, $guestId, $authUser['id'] ?? null, $title, $locationHint, $startsAt, $endsAt, $type);

    if ($updated === null) {
        Response::json(['error' => 'Event not found or you are not the creator'], 403);
    }

    Response::json($updated);
});

$router->add('DELETE', '/api/v1/events/{eventId}', function (array $params) {
    $eventId = $params['eventId'] ?? null;
    if (!$eventId || !preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }

    $body    = Request::json();
    $guestId = $body['guestId'] ?? null;
    $mode    = $body['mode']    ?? 'single'; // 'single' | 'series'

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    $authUser = AuthService::currentUser();
    $userId   = $authUser['id'] ?? null;
    $pdo      = Database::pdo();

    if ($mode === 'series') {
        // Resolve the series_id from this occurrence
        $stmt = $pdo->prepare("
            SELECT ce.series_id, ce.created_by, ce.guest_id
            FROM channel_events ce
            WHERE ce.channel_id   = ?
              AND ce.source_type  = 'hilads'
              AND ce.series_id IS NOT NULL
            LIMIT 1
        ");
        $stmt->execute([$eventId]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::json(['error' => 'Event is not part of a recurring series'], 400);
        }

        // Ownership: creator guest_id OR registered user
        $isOwner = ($row['guest_id'] === $guestId)
                || ($userId !== null && $row['created_by'] === $userId);
        if (!$isOwner) {
            Response::json(['error' => 'You are not the creator of this series'], 403);
        }

        EventSeriesRepository::deleteSeries($row['series_id']);
        Response::json(['ok' => true, 'deleted' => 'series']);
    } else {
        $deleted = EventRepository::delete($eventId, $guestId, $userId);
        if (!$deleted) {
            Response::json(['error' => 'Event not found or you are not the creator'], 403);
        }
        Response::json(['ok' => true, 'deleted' => 'occurrence']);
    }
});

// ── Recurring event series ────────────────────────────────────────────────────

$router->add('POST', '/api/v1/channels/{channelId}/event-series', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    $city = CityRepository::findById($channelId);
    if ($city === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    // Recurring events are for registered users only
    $authUser = AuthService::currentUser();
    if ($authUser === null) {
        Response::json(['error' => 'Login required to create recurring events', 'code' => 'signup_required', 'action' => 'plan'], 401);
    }

    $body = Request::json();
    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId        = $body['guestId']          ?? null;
    $title          = $body['title']            ?? null;
    $locationHint   = $body['location_hint']    ?? null;
    $startTime      = $body['start_time']       ?? null;
    $endTime        = $body['end_time']         ?? null;
    $type           = $body['type']             ?? null;
    $recurrenceType = $body['recurrence_type']  ?? null;
    $weekdays       = $body['weekdays']         ?? null;
    $intervalDays   = $body['interval_days']    ?? null;
    $startsOn       = $body['starts_on']        ?? null;
    $endsOn         = $body['ends_on']          ?? null;

    enforceRateLimit('event_series_create', 6, 3600, (string) $channelId);

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    if (empty($title) || !is_string($title)) {
        Response::json(['error' => 'title is required'], 400);
    }
    $title = mb_substr(trim(strip_tags($title)), 0, 100);
    if (mb_strlen($title) < 3) {
        Response::json(['error' => 'title must be at least 3 characters'], 400);
    }

    if ($locationHint !== null) {
        $locationHint = mb_substr(trim(strip_tags((string) $locationHint)), 0, 100);
        if ($locationHint === '') $locationHint = null;
    }

    if (!preg_match('/^\d{2}:\d{2}$/', (string) $startTime)) {
        Response::json(['error' => 'start_time must be HH:MM'], 400);
    }

    if (!preg_match('/^\d{2}:\d{2}$/', (string) $endTime)) {
        Response::json(['error' => 'end_time must be HH:MM'], 400);
    }

    $allowedTypes = ['drinks', 'party', 'music', 'food', 'coffee', 'sport', 'meetup', 'other'];
    if (empty($type) || !in_array($type, $allowedTypes, true)) {
        Response::json(['error' => 'type is required'], 400);
    }

    $allowedRecurrences = ['daily', 'weekly', 'every_n_days'];
    if (empty($recurrenceType) || !in_array($recurrenceType, $allowedRecurrences, true)) {
        Response::json(['error' => 'recurrence_type must be: daily, weekly, or every_n_days'], 400);
    }

    if ($recurrenceType === 'weekly') {
        if (!is_array($weekdays) || empty($weekdays)) {
            Response::json(['error' => 'weekdays is required for weekly recurrence'], 400);
        }
        $weekdays = array_values(array_filter(array_map('intval', $weekdays), fn($d) => $d >= 0 && $d <= 6));
        if (empty($weekdays)) {
            Response::json(['error' => 'weekdays must contain values 0–6'], 400);
        }
    } else {
        $weekdays = null;
    }

    if ($recurrenceType === 'every_n_days') {
        $intervalDays = filter_var($intervalDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 365]]);
        if ($intervalDays === false) {
            Response::json(['error' => 'interval_days must be between 2 and 365'], 400);
        }
    } else {
        $intervalDays = null;
    }

    if ($startsOn !== null) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $startsOn)) {
            Response::json(['error' => 'starts_on must be YYYY-MM-DD'], 400);
        }
        // Same bounds as the one-off create - series can't start in the past
        // or more than 6 months in the future.
        $startsOnDt = DateTime::createFromFormat('!Y-m-d', $startsOn, new DateTimeZone($city['timezone']));
        if ($startsOnDt === false) {
            Response::json(['error' => 'starts_on is not a valid date'], 400);
        }
        $startsOnTs = $startsOnDt->getTimestamp();
        $nowTs = time();
        $todayTs = (new DateTime('today', new DateTimeZone($city['timezone'])))->getTimestamp();
        if ($startsOnTs < $todayTs) {
            Response::json(['error' => 'starts_on cannot be before today'], 422);
        }
        if ($startsOnTs > $nowTs + 180 * 86400) {
            Response::json(['error' => 'starts_on cannot be more than 6 months in the future'], 422);
        }
    }

    if ($endsOn !== null) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $endsOn)) {
            Response::json(['error' => 'ends_on must be YYYY-MM-DD'], 400);
        }
    }

    $result = EventSeriesRepository::create(
        $channelId,
        $authUser['id'],
        $guestId,
        $title,
        $type,
        $locationHint,
        $startTime,
        $endTime,
        $city['timezone'],
        $recurrenceType,
        $weekdays,
        $intervalDays,
        $startsOn,
        $endsOn,
    );

    Response::json($result, 201);
});

// ── Internal: force-refresh Ticketmaster events for one city ─────────────────
// Protected by MIGRATION_KEY. Safe backfill path for refreshing stored location data.
// Call: POST /internal/city-events/resync?key=YOUR_KEY
// Body: { "channelId": 17 }

$router->add('POST', '/internal/city-events/resync', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }

    $providedKey = $_SERVER['HTTP_X_API_KEY']
        ?? $_SERVER['HTTP_X_API_Key']
        ?? ($_GET['key'] ?? '');

    if (!is_string($providedKey) || !hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $body = Request::json();
    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $channelId = filter_var($body['channelId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'channelId is required'], 400);
    }

    $city = CityRepository::findById($channelId);
    if ($city === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    apiLog('internal_resync_city_events', 'start', [
        'channelId' => $channelId,
        'city' => $city['name'],
        'ip' => Request::ip(),
    ]);

    TicketmasterImporter::forceSync($channelId, $city['lat'] ?? null, $city['lng'] ?? null, $city['name']);
    $events = EventRepository::getPublicByChannel($channelId);

    apiLog('internal_resync_city_events', 'success', [
        'channelId' => $channelId,
        'events' => count($events),
    ]);

    Response::json([
        'ok' => true,
        'channelId' => $channelId,
        'city' => $city['name'],
        'public_events' => count($events),
    ]);
});

// ── Internal: geocode-backfill - fill missing coords so NOW shows distance ───
// Protected by MIGRATION_KEY. Idempotent + resumable: only touches rows that
// still lack coordinates, so it's safe to re-run. Throttled to ~1 req/s for
// Nominatim, with a per-call `limit` budget to stay under the HTTP timeout -
// call repeatedly until `remaining` is 0.
// Call: POST /internal/geocode-backfill?key=YOUR_KEY
// Body (all optional): { "channelId": 20, "limit": 20, "dryRun": true }
$router->add('POST', '/internal/geocode-backfill', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    $providedKey = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['key'] ?? '');
    if (!is_string($providedKey) || !hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $body      = Request::json() ?? [];
    $channelId = filter_var($body['channelId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $limit     = filter_var($body['limit'] ?? 10, FILTER_VALIDATE_INT, ['options' => ['default' => 10, 'min_range' => 1, 'max_range' => 40]]);
    $dryRun    = !empty($body['dryRun']);
    $cityKey   = $channelId ? ('city_' . $channelId) : null;

    $pdo = Database::pdo();

    @set_time_limit(0);

    $cityWhere = $cityKey ? " AND es.city_id = " . $pdo->quote($cityKey) : "";
    $seriesRows = $pdo->query("
        SELECT es.id, es.location, ch.name AS city_name, ci.country
          FROM event_series es
          JOIN channels ch ON ch.id = es.city_id
          LEFT JOIN cities ci ON ci.channel_id = ch.id
         WHERE es.location IS NOT NULL AND btrim(es.location) <> ''
           AND (es.lat IS NULL OR es.lng IS NULL)
           $cityWhere
         ORDER BY es.id
         LIMIT $limit
    ")->fetchAll(\PDO::FETCH_ASSOC);

    $seriesUpd  = $pdo->prepare("UPDATE event_series SET lat = ?, lng = ? WHERE id = ?");
    $seriesHit  = 0; $seriesMiss = 0; $budget = $limit;
    foreach ($seriesRows as $r) {
        if ($budget <= 0) break;
        $coords = Geocoder::forward($r['location'], $r['city_name'] ?? null, $r['country'] ?? null);
        $budget--;
        if ($coords !== null) {
            if (!$dryRun) $seriesUpd->execute([$coords['lat'], $coords['lng'], $r['id']]);
            $seriesHit++;
        } else {
            $seriesMiss++;
        }
        // Geocoder self-throttles to ~1 req/s - no extra sleep needed here.
    }

    // Propagate freshly-stored series coords onto their materialized occurrences.
    $propagated = 0;
    if (!$dryRun) {
        $propagated = (int) $pdo->exec("
            UPDATE channel_events ce
               SET venue_lat = es.lat, venue_lng = es.lng
              FROM event_series es
             WHERE ce.series_id = es.id
               AND es.lat IS NOT NULL AND es.lng IS NOT NULL
               AND (ce.venue_lat IS NULL OR ce.venue_lng IS NULL)
        ");
    }

    // One-off events (no series) - only active ones, to avoid spending the
    // budget on past events that will never show in the feed again.
    $ceCityWhere = $cityKey ? " AND ce.city_id = " . $pdo->quote($cityKey) : "";
    $oneoffHit = 0; $oneoffMiss = 0;
    if ($budget > 0) {
        $oneoffRows = $pdo->query("
            SELECT ce.channel_id, ce.location, ch.name AS city_name, ci.country
              FROM channel_events ce
              JOIN channels ch ON ch.id = ce.city_id
              LEFT JOIN cities ci ON ci.channel_id = ch.id
             WHERE ce.series_id IS NULL
               AND ce.source_type = 'hilads'
               AND ce.location IS NOT NULL AND btrim(ce.location) <> ''
               AND (ce.venue_lat IS NULL OR ce.venue_lng IS NULL)
               AND ce.expires_at > now()
               $ceCityWhere
             ORDER BY ce.starts_at
             LIMIT $budget
        ")->fetchAll(\PDO::FETCH_ASSOC);

        $oneoffUpd = $pdo->prepare("UPDATE channel_events SET venue_lat = ?, venue_lng = ? WHERE channel_id = ?");
        foreach ($oneoffRows as $r) {
            if ($budget <= 0) break;
            $coords = Geocoder::forward($r['location'], $r['city_name'] ?? null, $r['country'] ?? null);
            $budget--;
            if ($coords !== null) {
                if (!$dryRun) $oneoffUpd->execute([$coords['lat'], $coords['lng'], $r['channel_id']]);
                $oneoffHit++;
            } else {
                $oneoffMiss++;
            }
        }
    }

    // How many rows still lack coords after this run (so the caller knows
    // whether to call again).
    $remSeries = (int) $pdo->query("
        SELECT COUNT(*) FROM event_series es
         WHERE es.location IS NOT NULL AND btrim(es.location) <> ''
           AND (es.lat IS NULL OR es.lng IS NULL)$cityWhere
    ")->fetchColumn();
    $remOneoff = (int) $pdo->query("
        SELECT COUNT(*) FROM channel_events ce
         WHERE ce.series_id IS NULL AND ce.source_type = 'hilads'
           AND ce.location IS NOT NULL AND btrim(ce.location) <> ''
           AND (ce.venue_lat IS NULL OR ce.venue_lng IS NULL)
           AND ce.expires_at > now()$ceCityWhere
    ")->fetchColumn();

    Response::json([
        'ok'                     => true,
        'dryRun'                 => $dryRun,
        'channelId'              => $channelId ?: null,
        'series_geocoded'        => $seriesHit,
        'series_missed'          => $seriesMiss,
        'occurrences_propagated' => $propagated,
        'oneoff_geocoded'        => $oneoffHit,
        'oneoff_missed'          => $oneoffMiss,
        'remaining'              => $remSeries + $remOneoff,
    ]);
});

// ── Internal: seed static curated venues ──────────────────────────────────────
// Reads venues_seed.php (static array) and upserts them as recurring event series.
// Idempotent - safe to run repeatedly. Protected by X-Api-Key or ?key= query param.
$router->add('POST', '/internal/seed-static-venues', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }

    $providedKey = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['key'] ?? '');
    if (!hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $body   = Request::json() ?? [];
    $dryRun = !empty($body['dryRun']);

    $venues = require __DIR__ . '/../src/venues_seed.php';

    $items = [];
    foreach ($venues as $v) {
        $isBar = $v['category'] === 'bar';
        $slug  = trim(strtolower(preg_replace('/[^a-z0-9]+/', '-', $v['title'])), '-');
        $items[] = [
            'city_id'         => (int) $v['city_id'],
            'title'           => $v['title'],
            'event_type'      => $isBar ? 'drinks' : 'coffee',
            'location'        => $v['location'],
            'start_time'      => $isBar ? '18:00' : '10:00',
            'end_time'        => $isBar ? '01:00' : '18:00',
            'recurrence_type' => 'daily',
            'source_key'      => "static:v1:city_{$v['city_id']}:{$slug}:{$v['category']}",
        ];
    }

    error_log('[seed-static-venues] items=' . count($items) . ' dryRun=' . ($dryRun ? 'true' : 'false'));

    try {
        $result = EventSeriesRepository::importBatch($items, $dryRun, true);
    } catch (RuntimeException $e) {
        error_log('[seed-static-venues] fatal: ' . $e->getMessage());
        Response::json(['error' => $e->getMessage()], 500);
    }

    Response::json([
        'ok'      => empty($result['errors']),
        'dry_run' => $dryRun,
        'created' => $result['created'],
        'updated' => $result['updated'] ?? 0,
        'skipped' => $result['skipped'],
        'errors'  => $result['errors'],
        'preview' => $result['preview'] ?? null,
    ]);
});

// Internal: batch-import recurring event series from an external source (e.g. seed script).
// Idempotent: items are deduplicated via source_key. Supports ?dry_run=1.
$router->add('POST', '/internal/event-series/import', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }

    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $dryRun = !empty($_GET['dry_run']) && $_GET['dry_run'] !== '0';

    $body = Request::json();
    if ($body === null || !isset($body['series']) || !is_array($body['series'])) {
        Response::json(['error' => 'Body must be { "series": [...] }'], 400);
    }

    if (count($body['series']) > 200) {
        Response::json(['error' => 'Max 200 items per batch'], 400);
    }

    $result = EventSeriesRepository::importBatch($body['series'], $dryRun);

    Response::json([
        'ok'      => empty($result['errors']),
        'dry_run' => $dryRun,
        ...$result,
    ]);
});

// ── Internal: message + channel retention cleanup ─────────────────────────────
// Run daily via cron. Deletes stale messages by channel type and expires old channels.
//
// Rules:
//   city     → messages older than today
//   event    → messages from channels expired >1h ago (then the channels themselves)
//   dm       → conversation_messages older than 7 days
//
// Call: POST /internal/cleanup?key=YOUR_KEY
$router->add('POST', '/internal/cleanup', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }

    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $pdo = Database::pdo();

    // 1. City channel messages - keep only today
    // Messages are stored with 'city_N' keys; channels.id is numeric - prefix to match.
    $stmt = $pdo->query("
        DELETE FROM messages
        WHERE channel_id IN (SELECT 'city_' || id FROM channels WHERE type = 'city')
          AND created_at < CURRENT_DATE
    ");
    $cityDeleted = $stmt->rowCount();

    // 2. Expired event channels - delete the channel (CASCADE removes messages +
    //    event_participants). The 1-hour buffer prevents cutting off active viewers.
    //    NEVER delete RECURRING events: they're stored as ONE canonical row
    //    (series_id set, occurrence_date NULL) whose expires_at sits in the past,
    //    so deleting it would wipe the entire ongoing series - its chat, RSVPs,
    //    and the ability to join/message between occurrences. Only one-off events
    //    (series_id IS NULL) are cleaned up.
    $stmt = $pdo->query("
        DELETE FROM channels
        WHERE type = 'event'
          AND id IN (
              SELECT channel_id FROM channel_events
              WHERE expires_at < now() - INTERVAL '1 hour'
                AND series_id IS NULL
          )
    ");
    $eventChannelsDeleted = $stmt->rowCount();

    // 3. Direct message history - keep 7 days
    $stmt = $pdo->query("
        DELETE FROM conversation_messages
        WHERE created_at < now() - INTERVAL '7 days'
    ");
    $dmDeleted = $stmt->rowCount();

    // 4. DB rate-limit buckets - every window is far shorter than a day
    $stmt = $pdo->query("
        DELETE FROM rate_limit_buckets
        WHERE window_start < now() - INTERVAL '1 day'
    ");
    $rateBucketsDeleted = $stmt->rowCount();

    // 4b. Full IPs are kept 30 days for abuse cases; then only the salted hash and approximate city stay.
    try {
        $pdo->query("UPDATE messages SET ip_hash = coalesce(ip_hash, encode(sha256(ip_address::bytea), 'hex')), ip_address = NULL
                     WHERE ip_address IS NOT NULL AND created_at < now() - INTERVAL '30 days' AND ip_hash IS NOT NULL");
    } catch (\Throwable $e) {
        error_log('[cleanup] ip retention: ' . $e->getMessage());
    }

    // 5. One-push-per-event guard (PushOnce) - an event older than a month never pushes again anyway
    try {
        $pdo->query("DELETE FROM push_once WHERE created_at < now() - INTERVAL '30 days'");
    } catch (\Throwable $e) {
        error_log('[cleanup] push_once: ' . $e->getMessage());
    }

    error_log("[cleanup] city_messages={$cityDeleted} event_channels={$eventChannelsDeleted} dm_messages={$dmDeleted} rate_buckets={$rateBucketsDeleted}");

    Response::json([
        'ok'                    => true,
        'city_messages_deleted' => $cityDeleted,
        'event_channels_deleted'=> $eventChannelsDeleted,
        'dm_messages_deleted'   => $dmDeleted,
        'rate_buckets_deleted'  => $rateBucketsDeleted,
    ]);
});


// Internal: ONE-TIME migration - collapse each recurring (hilads) series to a
// single canonical channel_events row. Idempotent + resumable (per-series
// transactions). For each series: create the canonical row, merge per-date
// participants into it, repoint chat messages, record redirects for the old
// occurrence URLs, then delete the legacy occurrence channels.
$router->add('POST', '/internal/event-series/collapse', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $pdo = Database::pdo();

    // Hilads recurring series only (user/admin-created). Venues are source
    // 'import' and were never materialized - left untouched.
    $series = $pdo->query("
        SELECT es.* FROM event_series es WHERE es.source IN ('user', 'admin')
    ")->fetchAll(\PDO::FETCH_ASSOC);

    $processed = 0; $canonicals = 0; $occDeleted = 0; $partsMerged = 0;
    $msgsMoved = 0; $redirects = 0; $errors = [];

    foreach ($series as $s) {
        $sid = $s['id'];
        try {
            $pdo->beginTransaction();

            $occStmt = $pdo->prepare(
                "SELECT channel_id FROM channel_events WHERE series_id = ? AND occurrence_date IS NOT NULL"
            );
            $occStmt->execute([$sid]);
            $ids = $occStmt->fetchAll(\PDO::FETCH_COLUMN);

            // 1. Canonical row (idempotent; auto-joins the creator).
            $canonicalId = EventSeriesRepository::createCanonical($s);
            $canonicals++;

            if (!empty($ids)) {
                $ph = implode(',', array_fill(0, count($ids), '?'));

                // 2. Merge participants → canonical (one row per guest_id).
                $stmt = $pdo->prepare("
                    INSERT INTO event_participants (channel_id, guest_id, user_id, nickname, joined_at, last_read_at)
                    SELECT ?, guest_id,
                           (array_agg(user_id) FILTER (WHERE user_id IS NOT NULL))[1],
                           (array_agg(nickname ORDER BY joined_at))[1],
                           MIN(joined_at),
                           MAX(last_read_at)
                      FROM event_participants
                     WHERE channel_id IN ($ph)
                     GROUP BY guest_id
                    ON CONFLICT (channel_id, guest_id) DO UPDATE
                       SET joined_at    = LEAST(event_participants.joined_at, EXCLUDED.joined_at),
                           user_id      = COALESCE(event_participants.user_id, EXCLUDED.user_id),
                           nickname     = CASE WHEN EXCLUDED.nickname <> '' THEN EXCLUDED.nickname
                                               ELSE event_participants.nickname END,
                           last_read_at = GREATEST(COALESCE(event_participants.last_read_at, to_timestamp(0)),
                                                   COALESCE(EXCLUDED.last_read_at,            to_timestamp(0)))
                ");
                $stmt->execute(array_merge([$canonicalId], $ids));
                $partsMerged += $stmt->rowCount();

                // 3. Repoint chat messages → canonical (consolidate threads).
                $stmt = $pdo->prepare("UPDATE messages SET channel_id = ? WHERE channel_id IN ($ph)");
                $stmt->execute(array_merge([$canonicalId], $ids));
                $msgsMoved += $stmt->rowCount();

                // 4. Redirects (old occurrence URL → canonical) for cached links.
                $stmt = $pdo->prepare("
                    INSERT INTO event_redirects (from_channel_id, to_channel_id)
                    SELECT channel_id, ? FROM channel_events
                     WHERE series_id = ? AND occurrence_date IS NOT NULL
                    ON CONFLICT (from_channel_id) DO NOTHING
                ");
                $stmt->execute([$canonicalId, $sid]);
                $redirects += $stmt->rowCount();

                // 5. Delete legacy occurrence channels (cascades channel_events,
                //    presence, leftover participants on those channels).
                $stmt = $pdo->prepare("DELETE FROM channels WHERE id IN ($ph)");
                $stmt->execute($ids);
                $occDeleted += $stmt->rowCount();
            }

            $pdo->commit();
            $processed++;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = $sid . ': ' . $e->getMessage();
            error_log('[collapse] series ' . $sid . ' failed: ' . $e->getMessage());
        }
    }

    Response::json([
        'ok'                  => empty($errors),
        'series_processed'    => $processed,
        'canonicals_created'  => $canonicals,
        'participants_merged' => $partsMerged,
        'messages_repointed'  => $msgsMoved,
        'redirects_inserted'  => $redirects,
        'occurrences_deleted' => $occDeleted,
        'errors'              => $errors,
    ]);
});

// Internal: ONE-TIME cleanup - dedupe duplicate registered-user participant
// rows to one per (channel_id, user_id). The recurring-event collapse merged
// per-occurrence joins (web uses an ephemeral sessionId as guest_id, so one
// user accrued many guest_id rows), surfacing as duplicate attendees. Keeps the
// earliest join; guest-only rows (user_id NULL) are left untouched. Idempotent.
$router->add('POST', '/internal/participants/dedupe', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $pdo = Database::pdo();

    // (1) Dedupe registered-user rows to one per (channel_id, user_id).
    $userDedupe = $pdo->query("
        DELETE FROM event_participants
        WHERE (channel_id, guest_id) IN (
            SELECT channel_id, guest_id FROM (
                SELECT channel_id, guest_id,
                       row_number() OVER (
                           PARTITION BY channel_id, user_id
                           ORDER BY joined_at ASC, guest_id ASC
                       ) AS rn
                FROM event_participants
                WHERE user_id IS NOT NULL
            ) t WHERE t.rn > 1
        )
    ")->rowCount();

    // (2) Delete nameless guests (user_id NULL + empty nickname) - they have no
    // visible identity in the UI (auto-join cruft / joins without a nickname).
    $namelessGuests = $pdo->query("
        DELETE FROM event_participants
        WHERE user_id IS NULL
          AND trim(nickname) = ''
    ")->rowCount();

    Response::json([
        'ok'                    => true,
        'user_duplicates_deleted' => $userDedupe,
        'nameless_guests_deleted' => $namelessGuests,
    ]);
});

// Internal: delete event_participants rows for specific bot-identified guest
// nicknames. Targets only user_id IS NULL rows so we never touch registered
// users who happen to share a display name. Idempotent. Defaults to the two
// known Googlebot-generated nicknames; pass {"nicknames": [...]} to override.
$router->add('POST', '/internal/participants/cleanup-bot-rows', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $body = Request::json();
    $nicknames = is_array($body['nicknames'] ?? null)
        ? array_values(array_filter(array_map('strval', $body['nicknames']), fn($s) => $s !== ''))
        : ['calm_regular_4138', 'sunny_nomad_5259'];

    if (empty($nicknames)) {
        Response::json(['ok' => true, 'rows_deleted' => 0, 'nicknames' => []]);
    }

    $placeholders = implode(',', array_fill(0, count($nicknames), '?'));
    $stmt = Database::pdo()->prepare("
        DELETE FROM event_participants
        WHERE user_id IS NULL
          AND nickname IN ($placeholders)
    ");
    $stmt->execute($nicknames);

    Response::json([
        'ok'           => true,
        'rows_deleted' => $stmt->rowCount(),
        'nicknames'    => $nicknames,
    ]);
});

$router->add('POST', '/internal/event-series/refresh-static-occurrences', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }

    $providedKey = $_SERVER['HTTP_X_API_KEY']
        ?? $_SERVER['HTTP_X_API_Key']
        ?? ($_GET['key'] ?? '');

    if (!is_string($providedKey) || !hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    $body = Request::json() ?? [];
    $channelId = null;
    if (array_key_exists('channelId', $body) && $body['channelId'] !== null) {
        $channelId = filter_var($body['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($channelId === false) {
            Response::json(['error' => 'Invalid channelId'], 400);
        }
        if (CityRepository::findById($channelId) === null) {
            Response::json(['error' => 'Channel not found'], 404);
        }
    }

    $result = EventSeriesRepository::refreshImportedOccurrences($channelId);
    Response::json([
        'ok' => true,
        'channelId' => $channelId,
        'result' => $result,
    ]);
});

$router->add('GET', '/api/v1/events/{eventId}/messages', function (array $params) {
    $eventId = $params['eventId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
        return;
    }

    try {
        // Read view: serve past events too (any-state) so the archive can show a
        // finished hangout's chat history. Writes (POST below) still use findById
        // so posting to an expired event stays blocked. Deleted → 410.
        $event = EventRepository::findByIdAnyState($eventId);
        if ($event === null) {
            Response::json(['error' => 'Event not found'], 404);
            return;
        }
        if (($event['event_status'] ?? 'scheduled') === 'deleted') {
            Response::json(['error' => 'Event removed'], 410);
            return;
        }

        // Cursor pagination (events are channels → reuse getByChannel). No
        // before_id = latest page; before_id = the 50 immediately older.
        $beforeId = isset($_GET['before_id']) && is_string($_GET['before_id']) ? trim($_GET['before_id']) : null;
        $limit    = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
        $res      = MessageRepository::getByChannel($eventId, $beforeId ?: null, $limit);
        $messages = $res['messages'];
        $hasMore  = $res['hasMore'];

        $viewerGuestId = $_SERVER['HTTP_X_GUEST_ID'] ?? ($_COOKIE['guestId'] ?? null);
        $viewerUserId  = AuthService::currentUser()['id'] ?? null;

        // Block filter (Apple G1.2)
        $messages = filterByBlocks(
            $messages,
            viewerBlockSet($viewerUserId, isValidGuestId($viewerGuestId) ? $viewerGuestId : null)
        );

        MessageRepository::attachReactions($messages, $viewerGuestId ?: null, $viewerUserId);
        attachAuthorBadges($messages);   // sender avatar thumb + badges (other authors)

        Response::json(['messages' => $messages, 'hasMore' => $hasMore]);
    } catch (\Throwable $e) {
        error_log('[event-messages] GET failed for event ' . $eventId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to load messages'], 500);
    }
});

$router->add('POST', '/api/v1/events/{eventId}/messages', function (array $params) {
    $eventId = $params['eventId'] ?? '';

    error_log("[event-msg] POST eventId={$eventId}");

    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }

    if (EventRepository::findById($eventId) === null) {
        Response::json(['error' => 'Event not found or expired'], 404);
    }

    $body = Request::json();

    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId  = $body['guestId']  ?? null;
    $nickname = $body['nickname'] ?? null;
    $content  = $body['content']  ?? null;
    $type     = $body['type']     ?? 'text';
    $imageUrl = $body['imageUrl'] ?? null;

    enforceRateLimit('event_message', 45, 300, $eventId);
    // Bans (security audit M7: these chats had no check; the account too, not only the guest id and network).
    if (BanRepository::isBanned(GuestIdentity::current(), Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    if (empty($nickname) || !is_string($nickname)) {
        Response::json(['error' => 'nickname is required'], 400);
    }

    $nickname = mb_substr(trim(strip_tags($nickname)), 0, 20);

    if ($nickname === '') {
        Response::json(['error' => 'nickname must not be empty'], 400);
    }

    if (!in_array($type, ['text', 'image'], true)) {
        Response::json(['error' => 'type must be text or image'], 400);
    }

    if ($type === 'image') {
        if (empty($imageUrl) || !is_string($imageUrl)) {
            Response::json(['error' => 'imageUrl is required for image messages'], 400);
        }

        $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/') . '/';
        if (!str_starts_with($imageUrl, $r2Base)) {
            Response::json(['error' => 'Invalid image URL'], 400);
        }

        $filename = basename(parse_url($imageUrl, PHP_URL_PATH) ?? '');
        if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $filename)) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }
        // Only an upload of the caller's own (security audit H4: never someone else's photo).
        if (!Uploads::useBy($filename, AuthService::currentUser()['id'] ?? null, GuestIdentity::current())) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }

        try {
            $senderUser   = AuthService::currentUser();
            $senderUserId = $senderUser['id'] ?? null;
            $message = MessageRepository::addImage($eventId, $guestId, $nickname, $imageUrl, $senderUserId);
        } catch (\Throwable $e) {
            error_log("[event-msg] DB error inserting image message eventId={$eventId}: " . $e->getMessage());
            Response::json(['error' => 'Failed to send message'], 500);
        }
    } else {
        if (empty($content) || !is_string($content)) {
            Response::json(['error' => 'content is required'], 400);
        }

        if (strlen($content) > 1000) {
            Response::json(['error' => 'content must not exceed 1000 characters'], 400);
        }

        try {
            $senderUser   = AuthService::currentUser();
            $senderUserId = $senderUser['id'] ?? null;
            $replySnap    = resolveReplySnapshot($body['replyToMessageId'] ?? null);
            $mentions     = sanitizeMentions($body['mentions'] ?? null, 'event', $eventId, $content);
            $message = MessageRepository::add(
                $eventId, $guestId, $nickname, $content, $senderUserId,
                $replySnap['id'] ?? null,
                $replySnap['nickname'] ?? null,
                $replySnap['content']  ?? null,
                $replySnap['type']     ?? 'text',
                $mentions
            );
        } catch (\Throwable $e) {
            error_log("[event-msg] DB error inserting message eventId={$eventId}: " . $e->getMessage());
            Response::json(['error' => 'Failed to send message'], 500);
        }
    }

    error_log("[event-msg] message saved id={$message['id']} eventId={$eventId}");

    $message = enrichBroadcastMessage($message, $senderUser ?? null);
    broadcastMessageToWs($eventId, $message);
    // Per-user push so background-event unread badges actually update.
    // The WS event-room is single-slot, so a participant who isn't on the
    // event screen right now would never get the message via the channel
    // broadcast above. See broadcastEventMessageToParticipants for the why.
    broadcastEventMessageToParticipants($eventId, $message, $senderUserId);

    // Notify registered event participants - non-fatal: a notification failure must never
    // prevent the message response from reaching the sender.
    try {
        $eventForNotif = EventRepository::findById($eventId);
        $eventTitle    = is_array($eventForNotif) ? ($eventForNotif['title'] ?? 'event') : 'event';
        $bodyPreview   = $type === 'image' ? 'Sent an image' : mb_substr((string)($content ?? ''), 0, 100);
        NotificationRepository::notifyEventParticipants(
            $eventId,
            $senderUserId,
            'event_message',
            $nickname . ' in ' . $eventTitle,
            $bodyPreview,
            ['eventId' => $eventId, 'eventTitle' => $eventTitle, 'senderName' => $nickname, 'senderUserId' => $senderUserId],
            mentionUserIds($mentions ?? [])
        );
        // @mention notifications - higher-signal than the participant ping above.
        if (!empty($mentions ?? [])) {
            notifyMentions(
                $mentions,
                $senderUserId,
                $nickname . ' mentioned you in ' . $eventTitle,
                $bodyPreview,
                ['eventId' => $eventId, 'eventTitle' => $eventTitle, 'messageId' => $message['id'], 'senderName' => $nickname, 'senderUserId' => $senderUserId]
            );
        }
    } catch (\Throwable $e) {
        error_log("[event-msg] notification error eventId={$eventId}: " . get_class($e) . ': ' . $e->getMessage());
        // Do not rethrow - the message was already saved and broadcast successfully.
    }

    // Hi (2026-11-30): plan chat sends counted like the city's (sent_message), to compare before / after.
    AnalyticsService::defer('sent_message', $senderUserId ?? $guestId, [
        'channel_id' => $eventId, 'channel_type' => 'plan', 'message_type' => $type,
        'is_guest' => $senderUserId === null, 'user_id' => $senderUserId, 'guest_id' => $senderUserId === null ? $guestId : null,
    ]);

    Response::json($message, 201);
});

// POST /api/v1/events/{eventId}/messages/{messageId}/reactions
$router->add('POST', '/api/v1/events/{eventId}/messages/{messageId}/reactions', function (array $params) {
    $eventId   = $params['eventId']   ?? '';
    $messageId = $params['messageId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }
    if (empty($messageId)) {
        Response::json(['error' => 'Invalid messageId'], 400);
    }

    $body    = Request::json();
    $emoji   = trim((string) ($body['emoji'] ?? ''));
    $guestId = $body['guestId'] ?? null;

    $allowedEmojis = ['❤️', '👍', '😂', '😮', '🔥'];
    if (!in_array($emoji, $allowedEmojis, true)) {
        Response::json(['error' => 'Invalid emoji'], 400);
    }

    $userId = AuthService::currentUser()['id'] ?? null;
    if ($userId === null && !isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId or auth token required'], 400);
    }

    $result = toggleMessageReaction($messageId, $emoji, $guestId, $userId);
    broadcastReactionToWs($eventId, $messageId, $result['reactions']);

    Response::json(['reactions' => $result['reactions']]);
});

$router->add('GET', '/api/v1/events/{eventId}/participants', function (array $params) {
    $eventId = $params['eventId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }

    // Read view: serve past events too (any-state) so the archive can show who
    // went to a finished hangout. RSVP toggle (POST below) still uses findById
    // so joining an expired event stays blocked. Deleted → 410.
    $event = EventRepository::findByIdAnyState($eventId);
    if ($event === null) {
        Response::json(['error' => 'Event not found'], 404);
    }
    if (($event['event_status'] ?? 'scheduled') === 'deleted') {
        Response::json(['error' => 'Event removed'], 410);
    }

    // Prefer guestId (persistent across sessions) over sessionId (ephemeral).
    // Native app sends guestId; web sends sessionId - both are valid participant keys.
    $guestId   = trim($_GET['guestId']   ?? '');
    $sessionId = trim($_GET['sessionId'] ?? '');

    if ($guestId !== '' && !isValidGuestId($guestId)) {
        Response::json(['error' => 'Invalid guestId'], 400);
    }
    if ($sessionId !== '' && !isValidSessionId($sessionId)) {
        Response::json(['error' => 'Invalid sessionId'], 400);
    }

    $participantKey = $guestId !== '' ? $guestId : ($sessionId !== '' ? $sessionId : '');

    // Logged-in user's id - lets isIn match their row by user_id even when the
    // session/guest key differs (web's sessionId is per-page; native guestId is
    // per-device), keeping the Join/Going button in sync with count + list.
    $viewerUserId = AuthService::currentUser()['id'] ?? null;

    // ?lite=1 - skip the full participant list (user JOIN + mapping).
    // Use this when only count + isIn are needed (event card / status check).
    $lite = ($_GET['lite'] ?? '') === '1';

    Response::json([
        'participants' => $lite ? [] : ParticipantRepository::getParticipants($eventId),
        'count'        => ParticipantRepository::getCount($eventId),
        'isIn'         => ($participantKey !== '' || $viewerUserId !== null)
            ? ParticipantRepository::isIn($eventId, $participantKey, $viewerUserId)
            : false,
    ]);
});

$router->add('POST', '/api/v1/events/{eventId}/participants/toggle', function (array $params) {
    $eventId = $params['eventId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }

    if (EventRepository::findById($eventId) === null) {
        Response::json(['error' => 'Event not found or expired'], 404);
    }

    $body = Request::json();

    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    // Prefer guestId (persistent across sessions) over sessionId (ephemeral).
    // Native app sends guestId; web sends sessionId - both are valid participant keys.
    $guestId   = $body['guestId']   ?? null;
    $sessionId = $body['sessionId'] ?? null;

    enforceRateLimit('event_participant_toggle', 60, 300, $eventId);

    if (isValidGuestId($guestId)) {
        $participantKey = $guestId;
    } elseif (isValidSessionId($sessionId)) {
        $participantKey = $sessionId;
    } else {
        Response::json(['error' => 'guestId or sessionId is required'], 400);
    }

    $nickname    = isset($body['nickname']) ? mb_substr(trim((string) $body['nickname']), 0, 64) : '';
    $currentUser = AuthService::currentUser(); // null for guests
    $isIn  = ParticipantRepository::toggle($eventId, $participantKey, $currentUser['id'] ?? null, $nickname);
    $count = ParticipantRepository::getCount($eventId);

    ParticipantRepository::broadcastToWs($eventId, $count);

    // Notify other registered participants when a registered user joins (not on leave)
    if ($isIn && $currentUser !== null) {
        $event = EventRepository::findById($eventId);
        if ($event !== null) {
            $joinerName = $currentUser['display_name'] ?? ($nickname ?: 'Someone');
            $eventTitle = $event['title'] ?? 'an event';
            NotificationRepository::notifyEventParticipants(
                $eventId,
                $currentUser['id'],
                'event_join',
                "{$joinerName} joined {$eventTitle}",
                null,
                ['eventId' => $eventId, 'senderUserId' => $currentUser['id'], 'senderName' => $joinerName, 'eventTitle' => $eventTitle]
            );
        }
    }

    if ($isIn) {
        $evtDistinctId = $currentUser['id'] ?? $participantKey;
        AnalyticsService::defer('joined_event', $evtDistinctId, [
            'event_id' => $eventId,
            'is_guest' => $currentUser === null,
            'user_id'  => $currentUser['id'] ?? null,
            'guest_id' => $currentUser === null ? $participantKey : null,
        ]);
    }

    Response::json(['count' => $count, 'isIn' => $isIn]);
});

$router->add('POST', '/api/v1/disconnect', function () {
    $body = Request::json();

    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $sessionId = $body['sessionId'] ?? null;

    if (!isValidSessionId($sessionId)) {
        Response::json(['error' => 'sessionId is required'], 400);
    }

    PresenceRepository::disconnect($sessionId);

    Response::json(['ok' => true]);
});

$router->add('POST', '/api/v1/channels/{channelId}/messages', function (array $params) {
    // Bot gate (defence-in-depth): crawlers never post. Combined with the
    // /guest/session 'bot' sentinel + presence bot-exclusion, this keeps
    // non-human traffic out of chat and the online counts entirely.
    if (Request::isBot()) {
        Response::json(['error' => 'forbidden'], 403);
    }
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    if (CityRepository::findById($channelId) === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $body = Request::json();

    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $sessionId = $body['sessionId'] ?? null;
    $guestId   = $body['guestId']  ?? null;
    $nickname  = $body['nickname'] ?? null;
    $content   = $body['content']  ?? null;
    $type      = $body['type']     ?? 'text';
    $imageUrl  = $body['imageUrl'] ?? null;

    enforceRateLimit('channel_message', 60, 300, (string) $channelId);

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    // Abuse gate: block a banned guest/IP from posting. Fails open if the bans
    // table isn't migrated yet (BanRepository::isBanned swallows that), so a
    // code-before-migration deploy can't break the chat.
    $clientIp = Request::ip();
    if (BanRepository::isBanned($guestId, $clientIp)) {
        Response::json(['error' => 'You can no longer post in this city.', 'code' => 'banned'], 403);
    }

    if (empty($nickname) || !is_string($nickname)) {
        Response::json(['error' => 'nickname is required'], 400);
    }

    $nickname = mb_substr(trim(strip_tags($nickname)), 0, 20);

    if ($nickname === '') {
        Response::json(['error' => 'nickname must not be empty'], 400);
    }

    if (!in_array($type, ['text', 'image'], true)) {
        Response::json(['error' => 'type must be text or image'], 400);
    }

    // Sending a message also refreshes presence (sessionId optional for backward compat)
    if (!empty($sessionId) && isValidSessionId($sessionId)) {
        PresenceRepository::heartbeat($channelId, $sessionId, $guestId, $nickname);
    }

    if ($type === 'image') {
        if (empty($imageUrl) || !is_string($imageUrl)) {
            Response::json(['error' => 'imageUrl is required for image messages'], 400);
        }

        // Verify the URL belongs to our R2 bucket - prevents injecting arbitrary image URLs.
        $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/') . '/';
        if (!str_starts_with($imageUrl, $r2Base)) {
            Response::json(['error' => 'Invalid image URL'], 400);
        }

        // Filename must match the pattern we generate - no traversal, no surprises.
        $filename = basename(parse_url($imageUrl, PHP_URL_PATH) ?? '');
        if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $filename)) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }
        // Only an upload of the caller's own (security audit H4: never someone else's photo).
        if (!Uploads::useBy($filename, AuthService::currentUser()['id'] ?? null, GuestIdentity::current())) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }

        $msgSender       = AuthService::currentUser();
        $msgSenderUserId = $msgSender['id'] ?? null;
        $message = MessageRepository::addImage($channelId, $guestId, $nickname, $imageUrl, $msgSenderUserId);
    } else {
        if (empty($content) || !is_string($content)) {
            Response::json(['error' => 'content is required'], 400);
        }

        if (strlen($content) > 1000) {
            Response::json(['error' => 'content must not exceed 1000 characters'], 400);
        }

        // [A] Content moderation - same gate already used on challenge messages.
        // Blocklist/regex come from CHALLENGE_MODERATION_* env (with a small
        // built-in default). Generic error so we don't hand spammers a hint.
        $modHit = ModerationService::check($content);
        if ($modHit !== null) {
            error_log("[moderation] city message blocked channelId={$channelId} reason={$modHit['reason']} hit={$modHit['hit']}");
            Response::json(['error' => 'Your message was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked'], 422);
        }

        // [A] Duplicate/flood dampening: reject the exact same text from the same
        // guest in the same city within a short window. Best-effort via APCu -
        // skipped entirely if the extension is unavailable (mirrors RateLimiter).
        if (function_exists('apcu_fetch')) {
            $dupKey = 'dupmsg|' . $channelId . '|' . $guestId . '|' . md5($content);
            if (apcu_fetch($dupKey)) {
                Response::json(['error' => 'Looks like a duplicate - try saying something new.', 'code' => 'duplicate'], 429);
            }
            apcu_store($dupKey, 1, 30); // 30s window
        }

        $msgSender       = AuthService::currentUser();
        $msgSenderUserId = $msgSender['id'] ?? null;
        $replySnap       = resolveReplySnapshot($body['replyToMessageId'] ?? null);
        $mentions        = sanitizeMentions($body['mentions'] ?? null, 'city', "city_{$channelId}", $content);
        // Hi questions shared in World: an answer to this city's question of the day, or a reply under a shared answer
        // of this city (a reply under another city's answer is posted from that city's thread, never here).
        $hiShare         = HiShare::target($replySnap['id'] ?? null);
        if ($hiShare !== null && $hiShare['channel'] !== "city_{$channelId}") $hiShare = null;
        $message = MessageRepository::add(
            $channelId, $guestId, $nickname, $content, $msgSenderUserId,
            $replySnap['id'] ?? null,
            $replySnap['nickname'] ?? null,
            $replySnap['content']  ?? null,
            $replySnap['type']     ?? 'text',
            $mentions
        );
    }

    // [B] Stamp the poster's IP for abuse forensics + guest-ban IP lookups.
    // Best-effort, separate write: a pre-migration deploy (column absent) must
    // never lose the message, so this is swallowed on error.
    if (!empty($message['id']) && $clientIp !== 'unknown') {
        try {
            // Also stamp the Cloudflare origin country (free header) so the BO
            // can show where a guest is connecting from.
            // + its salted hash and approximate city: the full IP is cleared after 30 days (/internal/cleanup).
            Database::pdo()->prepare("UPDATE messages SET ip_address = ?, ip_hash = ?, geo_city = ?, country = ? WHERE id = ?")
                ->execute([$clientIp, Invites::ipHash($clientIp), Request::city(), Request::country(), $message['id']]);
        } catch (\Throwable $e) {
            error_log('[bans] ip stamp skipped: ' . $e->getMessage());
        }
    }

    $message = enrichBroadcastMessage($message, $msgSender ?? null);
    // City channel: the author's Local Pass of this city (V2-03), like on history.
    $message['localPass'] = !empty($msgSender['id'])
        && DailyLocalPass::holdersIn([$msgSender['id']], 'city_' . $channelId) !== [];
    $message['localPassTier'] = !empty($msgSender['id']) ? (DailyStampLevels::tiersIn([$msgSender['id']], 'city_' . $channelId)[$msgSender['id']] ?? null) : null;
    if (!empty($hiShare) && !empty($message['id'])) {
        $message = hiShareAfterPost($message, $hiShare, $msgSender ?? null, $nickname, 'city', (string) $content);
    }
    // The Hi question, new format: an answer posted from the chat (an older app, a tip) is recorded too; the first counts.
    if (!empty($hiShare) && ($hiShare['thread'] ?? null) === null && !empty($message['id']) && HiAnswers::ready()) {
        try {
            $hiQ = HiAnswers::questionMessage((string) ($replySnap['id'] ?? ''));
            if ($hiQ !== null && !empty($hiQ['payload']['kind']) && HiAnswers::mine($msgSenderUserId, $msgSenderUserId === null ? $guestId : null) === null) {
                HiAnswers::record($hiQ, (string) $message['id'], $msgSenderUserId, $guestId, null);
                HiAnswers::notifyWorldAnswered();
            }
        } catch (\Throwable $e) {
            error_log('[hi-answers] chat answer: ' . $e->getMessage());
        }
    }
    broadcastMessageToWs($channelId, $message);

    // Notify registered users currently online in this city - non-fatal side effect.
    // Sender is excluded if they have a registered account; guests are excluded via null.
    // MobilePushService applies a 5-minute cooldown per recipient per channel.
    try {
        $msgCityChannelId = "city_{$channelId}";
        $msgPreview       = $type === 'image' ? 'Sent an image' : mb_substr((string) ($content ?? ''), 0, 100);
        // @here: a registered member tags the whole city. Fan out to every
        // active city MEMBER (not just whoever's online), instead of the normal
        // online-only ping. Guests can't @here (anti-spam); the city_here type
        // is capped + per-recipient cooldowned in the push services.
        $isHere = $msgSenderUserId !== null && preg_match('/(^|[^\w@])@here\b/i', (string) ($content ?? ''));
        if ($isHere) {
            NotificationRepository::notifyCityOnlineUsers(
                $msgCityChannelId,
                $msgSenderUserId,
                'city_here',
                $nickname . ' tagged everyone',
                $msgPreview,
                ['channelId' => $msgCityChannelId, 'senderName' => $nickname, 'senderUserId' => $msgSenderUserId],
                mentionUserIds($mentions ?? [])
            );
        } else {
            NotificationRepository::notifyCityOnlineUsers(
                $msgCityChannelId,
                $msgSenderUserId,
                'channel_message',
                $nickname . ' in the city chat',
                $msgPreview,
                ['channelId' => $msgCityChannelId, 'senderName' => $nickname, 'senderUserId' => $msgSenderUserId],
                mentionUserIds($mentions ?? [])
            );
        }
        if (!empty($mentions ?? [])) {
            $msgCity     = CityRepository::findById((int) $channelId); // in-process cached — 0ms
            $msgCityName = $msgCity['name'] ?? null;
            notifyMentions(
                $mentions,
                $msgSenderUserId,
                $nickname . ' mentioned you in ' . ($msgCityName ?: 'the city chat'),
                $msgPreview,
                ['channelId' => $msgCityChannelId, 'messageId' => $message['id'], 'senderName' => $nickname, 'senderUserId' => $msgSenderUserId, 'cityName' => $msgCityName, 'scope' => 'city']
            );
        }
    } catch (\Throwable $e) {
        error_log("[channel-msg] notify failed (non-fatal): " . $e->getMessage());
    }

    $msgCityInfo   = CityRepository::findById($channelId); // cached in memory
    $msgDistinctId = $msgSenderUserId ?? $guestId;
    AnalyticsService::defer('sent_message', $msgDistinctId, [
        'channel_id'   => $channelId,
        'channel_type' => 'city',
        'message_type' => $type,
        'city'         => $msgCityInfo['name']    ?? null,
        'country'      => $msgCityInfo['country'] ?? null,
        'is_guest'     => $msgSenderUserId === null,
        'user_id'      => $msgSenderUserId ?? null,
        'guest_id'     => $msgSenderUserId === null ? $guestId : null,
    ]);

    Response::json($message, 201);
});

// POST /api/v1/channels/{channelId}/messages/{messageId}/reactions
$router->add('POST', '/api/v1/channels/{channelId}/messages/{messageId}/reactions', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $messageId = $params['messageId'] ?? '';

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }
    if (empty($messageId)) {
        Response::json(['error' => 'Invalid messageId'], 400);
    }

    $body    = Request::json();
    $emoji   = trim((string) ($body['emoji'] ?? ''));
    $guestId = $body['guestId'] ?? null;

    $allowedEmojis = ['❤️', '👍', '😂', '😮', '🔥'];
    if (!in_array($emoji, $allowedEmojis, true)) {
        Response::json(['error' => 'Invalid emoji'], 400);
    }

    $userId = AuthService::currentUser()['id'] ?? null;
    if ($userId === null && !isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId or auth token required'], 400);
    }

    $result = toggleMessageReaction($messageId, $emoji, $guestId, $userId);
    broadcastReactionToWs("city_{$channelId}", $messageId, $result['reactions']);
    hiShareAfterReaction($messageId, $emoji, $result['added'], $result['reactions'], 'city', $userId, $guestId);

    Response::json(['reactions' => $result['reactions']]);
});

// ── Conversations ─────────────────────────────────────────────────────────────

// GET /api/v1/conversations
// Returns the current user's DMs + event channels they created/joined.
$router->add('GET', '/api/v1/conversations', function () {
    $user = AuthService::requireAuth();

    $dms    = ConversationRepository::listDmsForUser($user['id']);
    $events = ConversationRepository::listEventChannelsForUser($user['id']);

    // Block filter (Apple G1.2): hide DM threads with blocked users from the
    // inbox. The DM list query returns `other_user_id` per row.
    $dms = filterByBlocks(
        $dms,
        viewerBlockSet($user['id'], null),
        'other_user_id',
        'other_guest_id' // not present in DM list shape but harmless if missing
    );

    Response::json([
        'dms'    => $dms,
        'events' => $events,
    ]);
});

// GET /api/v1/conversations/unread
// Lightweight poll endpoint - returns only whether the user has any unread DM or event-channel message.
// Used for the Messages icon dot on city channel; avoids running the full conversations query on boot.
$router->add('GET', '/api/v1/conversations/unread', function () {
    $user = AuthService::requireAuth();
    Response::json(['has_unread' => ConversationRepository::hasAnyUnread($user['id'])]);
});

// POST /api/v1/conversations/direct
// Find or create a DM conversation with another registered user.
// Returns the conversation object so the frontend can navigate to it.
$router->add('POST', '/api/v1/conversations/direct', function () {
    $user = AuthService::requireAuth();
    $body = Request::json();

    $targetUserId = isset($body['targetUserId']) && is_string($body['targetUserId'])
        ? trim($body['targetUserId'])
        : null;

    if (!$targetUserId) {
        Response::json(['error' => 'targetUserId is required'], 400);
    }

    if ($targetUserId === $user['id']) {
        Response::json(['error' => 'Cannot message yourself'], 400);
    }

    $target = UserRepository::findById($targetUserId);
    if (!$target || !empty($target['deleted_at'])) {
        Response::json(['error' => 'User not found'], 404);
    }

    // Block check (Apple G1.2): refuse opening a DM across a block in either
    // direction. 404 so neither side leaks the block state.
    if (BlockRepository::isBlockedBetween($user['id'], null, $targetUserId, null)) {
        Response::json(['error' => 'User not found'], 404);
    }

    // Where the chat was started from (2026-12-23: 'hi_answer' from a Hi answer), kept on a new conversation only.
    $source = FriendRequestRepository::cleanSource($body['source'] ?? null);
    $conversation = ConversationRepository::findOrCreateDirect($user['id'], $targetUserId, $source);

    Response::json([
        'conversation' => $conversation,
        'otherUser'    => AuthService::publicFields($target),
    ]);
});

/**
 * The checks an edited chat text goes through (2026-12-11), the same as sending one: not empty, at most
 * 1000 characters (as every send path), not banned, a rate limit (edits have their own: 30 per 5 minutes
 * per network and author), and for public channels the moderation check that sending runs. Refuses with
 * the send paths' codes (moderation_blocked, banned, rate_limited); returns when the text may be saved.
 */
function chatEditGate(string $content, ?string $guestId, bool $moderate, string $where): void
{
    if ($content === '')              Response::json(['error' => 'Content required'], 422);
    // Measured as its send path does: channel sends count bytes (strlen), DM sends characters (mb_strlen).
    if (($moderate ? strlen($content) : mb_strlen($content)) > 1000) {
        Response::json(['error' => 'content must not exceed 1000 characters'], 422);
    }
    $author = AuthService::currentUser()['id'] ?? $guestId ?? '';
    if (!RateLimiter::allow('message_edit|' . Request::ip() . '|' . $author, 30, 300)) {
        Response::json(['error' => 'Too many edits - slow down.', 'code' => 'rate_limited'], 429);
    }
    if (BanRepository::isBanned($guestId, Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }
    if ($moderate && ($hit = ModerationService::check($content)) !== null) {
        error_log("[moderation] message edit blocked {$where} reason={$hit['reason']} hit={$hit['hit']}");
        Response::json(['error' => 'Your message was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked'], 422);
    }
}

// ── Edit + delete (channel messages - city/event/topic share `messages`) ─────

// PATCH /api/v1/messages/{messageId}  body: { content, guestId? }
// Owner-only. Caller is identified by Authorization cookie/header (user_id) and
// the optional guestId in the body (legacy guest sessions). Only text messages
// can be edited; deleted rows are 410.
$router->add('PATCH', '/api/v1/messages/{messageId}', function (array $params) {
    $messageId = strtolower(trim((string) ($params['messageId'] ?? '')));
    if (!preg_match('/^[a-f0-9]{16}$/', $messageId)) {
        Response::json(['error' => 'Invalid messageId'], 400);
    }
    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid body'], 400);
    $content = trim((string) ($body['content'] ?? ''));

    $viewer  = AuthService::currentUser();
    $userId  = $viewer['id'] ?? null;
    $guestId = isset($body['guestId']) && is_string($body['guestId']) ? $body['guestId'] : null;

    $row = MessageRepository::findOwned($messageId, $userId, $guestId);
    if (!$row)                                Response::json(['error' => 'Not found or not owned'], 404);
    if (($row['type'] ?? 'text') !== 'text')  Response::json(['error' => 'Only text messages can be edited'], 422);
    if (!empty($row['deleted_at']))           Response::json(['error' => 'Cannot edit a deleted message'], 410);
    // The new text passes what a new message must (2026-12-11): an edit never turns a clean message into one
    // that posting would refuse. Public channels, any of them (city, World, event, topic, challenge).
    chatEditGate($content, $guestId ?? GuestIdentity::current(), true, 'channel ' . $row['channel_id']);

    $editedAt = MessageRepository::edit($messageId, $content);

    // Channels share the messages table; channel_id is "city_<n>" for cities and
    // raw 16-hex for event/topic. WS broadcastNewMessage handler expects int for
    // cities, string otherwise - match that contract.
    $rawChan  = (string) $row['channel_id'];
    $wsChanId = str_starts_with($rawChan, 'city_') ? (int) substr($rawChan, 5) : $rawChan;
    broadcastMessageEditedToWs($wsChanId, $messageId, $content, $editedAt);
    // Shared in World (HiShare): the World chat sees the edit too.
    if (HiShare::shared($messageId)) broadcastMessageEditedToWs(WorldRepository::WORLD_ID, $messageId, $content, $editedAt);

    Response::json([
        'ok'        => true,
        'messageId' => $messageId,
        'content'   => $content,
        'editedAt'  => $editedAt,
    ]);
});

// DELETE /api/v1/messages/{messageId}  body: { guestId? } - soft-delete (tombstone).
$router->add('DELETE', '/api/v1/messages/{messageId}', function (array $params) {
    $messageId = strtolower(trim((string) ($params['messageId'] ?? '')));
    if (!preg_match('/^[a-f0-9]{16}$/', $messageId)) {
        Response::json(['error' => 'Invalid messageId'], 400);
    }
    $body    = Request::json() ?? [];
    $viewer  = AuthService::currentUser();
    $userId  = $viewer['id'] ?? null;
    $guestId = isset($body['guestId']) && is_string($body['guestId']) ? $body['guestId'] : null;

    $row = MessageRepository::findOwned($messageId, $userId, $guestId);
    if (!$row)                       Response::json(['error' => 'Not found or not owned'], 404);
    if (!empty($row['deleted_at'])) {
        // Idempotent - second delete is a no-op.
        Response::json(['ok' => true, 'messageId' => $messageId, 'alreadyDeleted' => true]);
    }

    $deletedAt = MessageRepository::softDelete($messageId);
    $rawChan   = (string) $row['channel_id'];
    $wsChanId  = str_starts_with($rawChan, 'city_') ? (int) substr($rawChan, 5) : $rawChan;
    broadcastMessageDeletedToWs($wsChanId, $messageId, $deletedAt);
    if (HiShare::shared($messageId)) broadcastMessageDeletedToWs(WorldRepository::WORLD_ID, $messageId, $deletedAt);

    Response::json([
        'ok'        => true,
        'messageId' => $messageId,
        'deletedAt' => $deletedAt,
    ]);
});

// ── Edit + delete (DM messages - registered users only) ─────────────────────

$router->add('PATCH', '/api/v1/dm-messages/{messageId}', function (array $params) {
    $user      = AuthService::requireAuth();
    $messageId = strtolower(trim((string) ($params['messageId'] ?? '')));
    if (!preg_match('/^[a-f0-9]{32}$/', $messageId)) {  // DM ids are 32 hex (ConversationRepository): {16} refused every DM edit/delete until 2026-12-11
        Response::json(['error' => 'Invalid messageId'], 400);
    }
    $body = Request::json();
    if ($body === null) Response::json(['error' => 'Invalid body'], 400);
    $content = trim((string) ($body['content'] ?? ''));

    $row = ConversationRepository::findOwnedMessage($messageId, $user['id']);
    if (!$row)                                Response::json(['error' => 'Not found or not owned'], 404);
    if (($row['type'] ?? 'text') !== 'text')  Response::json(['error' => 'Only text messages can be edited'], 422);
    if (!empty($row['deleted_at']))           Response::json(['error' => 'Cannot edit a deleted message'], 410);
    // What sending a DM checks (2026-12-11): 1000 characters, bans, a block in either direction. A DM is
    // not run through moderation when sent, so not when edited either.
    chatEditGate($content, GuestIdentity::current(), false, 'dm ' . $row['conversation_id']);
    $other = Database::pdo()->prepare("SELECT user_id FROM conversation_participants WHERE conversation_id = ? AND user_id != ? LIMIT 1");
    $other->execute([$row['conversation_id'], $user['id']]);
    $otherId = $other->fetchColumn() ?: null;
    if ($otherId !== null && BlockRepository::isBlockedBetween($user['id'], null, (string) $otherId, null)) {
        Response::json(['error' => 'This conversation is no longer available'], 403);
    }

    $editedAt = ConversationRepository::editMessage($messageId, $content);
    broadcastDmMessageEditedToWs($row['conversation_id'], $messageId, $content, $editedAt);

    Response::json([
        'ok'        => true,
        'messageId' => $messageId,
        'content'   => $content,
        'editedAt'  => $editedAt,
    ]);
});

$router->add('DELETE', '/api/v1/dm-messages/{messageId}', function (array $params) {
    $user      = AuthService::requireAuth();
    $messageId = strtolower(trim((string) ($params['messageId'] ?? '')));
    if (!preg_match('/^[a-f0-9]{32}$/', $messageId)) {  // DM ids are 32 hex (ConversationRepository): {16} refused every DM edit/delete until 2026-12-11
        Response::json(['error' => 'Invalid messageId'], 400);
    }

    $row = ConversationRepository::findOwnedMessage($messageId, $user['id']);
    if (!$row)                       Response::json(['error' => 'Not found or not owned'], 404);
    if (!empty($row['deleted_at'])) {
        Response::json(['ok' => true, 'messageId' => $messageId, 'alreadyDeleted' => true]);
    }

    $deletedAt = ConversationRepository::softDeleteMessage($messageId);
    broadcastDmMessageDeletedToWs($row['conversation_id'], $messageId, $deletedAt);

    Response::json([
        'ok'        => true,
        'messageId' => $messageId,
        'deletedAt' => $deletedAt,
    ]);
});

// DELETE /api/v1/conversations/{conversationId}
// Per-user hide: removes the conversation from the caller's DM list only (the
// other participant keeps theirs). Reappears if a newer message arrives.
$router->add('DELETE', '/api/v1/conversations/{conversationId}', function (array $params) {
    $user           = AuthService::requireAuth();
    $conversationId = $params['conversationId'] ?? '';
    if (!ConversationRepository::isParticipant($conversationId, $user['id'])) {
        Response::json(['error' => 'Not a participant'], 403);
    }
    ConversationRepository::hideForUser($conversationId, $user['id']);
    Response::json(['ok' => true]);
});

// GET /api/v1/conversations/{conversationId}/messages
$router->add('GET', '/api/v1/conversations/{conversationId}/messages', function (array $params) {
    $user           = AuthService::requireAuth();
    $conversationId = $params['conversationId'] ?? '';

    if (!ConversationRepository::isParticipant($conversationId, $user['id'])) {
        Response::json(['error' => 'Not a participant'], 403);
    }

    // Cursor pagination: no before_id = latest page; before_id = the 50 older.
    $beforeId = isset($_GET['before_id']) && is_string($_GET['before_id']) ? trim($_GET['before_id']) : null;
    $limit    = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
    $res      = ConversationRepository::listMessagesPaged($conversationId, $beforeId ?: null, $limit);
    $messages = $res['messages'];
    MessageRepository::attachReactions($messages, null, $user['id'], 'conversation_message_reactions');
    try { MessageButton::markDone($messages, $user['id']); } catch (\Throwable $e) { error_log('[button] ' . $e->getMessage()); }

    Response::json(['messages' => $messages, 'hasMore' => $res['hasMore']]);
});

// POST /api/v1/conversations/{conversationId}/messages
$router->add('POST', '/api/v1/conversations/{conversationId}/messages', function (array $params) {
    $user           = AuthService::requireAuth();
    $conversationId = $params['conversationId'] ?? '';
    $body           = Request::json();

    enforceRateLimit('conversation_message', 50, 300, $conversationId);
    // Bans (security audit M7: these chats had no check; the account too, not only the guest id and network).
    if (BanRepository::isBanned(GuestIdentity::current(), Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }

    if (!ConversationRepository::isParticipant($conversationId, $user['id'])) {
        Response::json(['error' => 'Not a participant'], 403);
    }

    // Block check (Apple G1.2): refuse sends if the other participant has a
    // block in either direction. The DM is a 2-person thread, so we look up
    // the other side once.
    $otherIdStmt = Database::pdo()->prepare("
        SELECT user_id FROM conversation_participants
        WHERE conversation_id = ? AND user_id != ?
        LIMIT 1
    ");
    $otherIdStmt->execute([$conversationId, $user['id']]);
    $otherParticipantId = $otherIdStmt->fetchColumn() ?: null;
    if ($otherParticipantId !== null
     && BlockRepository::isBlockedBetween($user['id'], null, $otherParticipantId, null)) {
        Response::json(['error' => 'This conversation is no longer available'], 403);
    }

    $content  = trim((string) ($body['content'] ?? ''));
    $type     = $body['type'] ?? 'text';
    $imageUrl = $body['imageUrl'] ?? null;

    if (!in_array($type, ['text', 'image'], true)) {
        Response::json(['error' => 'type must be text or image'], 400);
    }

    if ($type === 'image') {
        if (empty($imageUrl) || !is_string($imageUrl)) {
            Response::json(['error' => 'imageUrl is required for image messages'], 400);
        }

        $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/') . '/';
        if (!str_starts_with($imageUrl, $r2Base)) {
            Response::json(['error' => 'Invalid image URL'], 400);
        }

        $filename = basename(parse_url($imageUrl, PHP_URL_PATH) ?? '');
        if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $filename)) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }
        // Only an upload of the caller's own (security audit H4: never someone else's photo).
        if (!Uploads::useBy($filename, AuthService::currentUser()['id'] ?? null, GuestIdentity::current())) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }

        $message = ConversationRepository::addImageMessage($conversationId, $user['id'], $imageUrl);
    } else {
        if ($content === '') {
            Response::json(['error' => 'content is required'], 400);
        }

        if (mb_strlen($content) > 1000) {
            Response::json(['error' => 'content must not exceed 1000 characters'], 400);
        }

        $replySnap = resolveReplySnapshot($body['replyToMessageId'] ?? null, 'conversation_messages');
        $message = ConversationRepository::addMessage(
            $conversationId, $user['id'], $content,
            $replySnap['id'] ?? null,
            $replySnap['nickname'] ?? null,
            $replySnap['content']  ?? null,
            $replySnap['type']     ?? 'text'
        );
    }

    $message = enrichBroadcastMessage($message, $user);
    broadcastConversationMessageToWs($conversationId, $message);

    // Sending a message also implicitly reads the conversation for the sender
    ConversationRepository::markRead($conversationId, $user['id']);

    // Notify the other participant - explicitly exclude the sender by user_id.
    $otherStmt = Database::pdo()->prepare("
        SELECT user_id FROM conversation_participants
        WHERE conversation_id = ? AND user_id != ?
        LIMIT 1
    ");
    $otherStmt->execute([$conversationId, $user['id']]);
    $otherUserId = $otherStmt->fetchColumn();
    if ($otherUserId) {
        $preview = $type === 'image' ? 'Sent an image' : mb_substr($content, 0, 100);
        NotificationRepository::create(
            $otherUserId,
            'dm_message',
            ($user['display_name'] ?? 'Someone') . ' sent you a message',
            $preview,
            [
                'conversationId' => $conversationId,
                'senderName'     => $user['display_name'] ?? '',
                'senderUserId'   => $user['id'],   // lets client reject if push token was re-assigned
            ]
        );
    }
    // A reply to @jaclette's welcome message (Welcome): the first one counts.
    try { if (class_exists('Welcome')) Welcome::replied($conversationId, $user['id']); } catch (\Throwable) {}

    Response::json(['message' => $message], 201);
});

// POST /api/v1/conversations/{conversationId}/messages/{messageId}/reactions
$router->add('POST', '/api/v1/conversations/{conversationId}/messages/{messageId}/reactions', function (array $params) {
    $user           = AuthService::requireAuth();
    $conversationId = $params['conversationId'] ?? '';
    $messageId      = $params['messageId']      ?? '';

    if (!ConversationRepository::isParticipant($conversationId, $user['id'])) {
        Response::json(['error' => 'Not a participant'], 403);
    }
    if (empty($messageId)) {
        Response::json(['error' => 'Invalid messageId'], 400);
    }

    $body  = Request::json();
    $emoji = trim((string) ($body['emoji'] ?? ''));

    $allowedEmojis = ['❤️', '👍', '😂', '😮', '🔥'];
    if (!in_array($emoji, $allowedEmojis, true)) {
        Response::json(['error' => 'Invalid emoji'], 400);
    }

    $pdo = Database::pdo();
    $stmt = $pdo->prepare("SELECT id FROM conversation_message_reactions WHERE message_id = ? AND user_id = ? AND emoji = ?");
    $stmt->execute([$messageId, $user['id'], $emoji]);
    if ($stmt->fetch()) {
        $pdo->prepare("DELETE FROM conversation_message_reactions WHERE message_id = ? AND user_id = ? AND emoji = ?")->execute([$messageId, $user['id'], $emoji]);
    } else {
        $pdo->prepare("INSERT INTO conversation_message_reactions (message_id, user_id, emoji) VALUES (?, ?, ?)")->execute([$messageId, $user['id'], $emoji]);
    }

    // Return updated reactions with self flag
    $stmt2 = $pdo->prepare("
        SELECT emoji, COUNT(*) AS cnt,
               BOOL_OR(user_id = ?) AS self_reacted
          FROM conversation_message_reactions
         WHERE message_id = ?
         GROUP BY emoji
         ORDER BY MIN(created_at) ASC
    ");
    $stmt2->execute([$user['id'], $messageId]);
    $reactions = array_map(fn($r) => [
        'emoji' => $r['emoji'],
        'count' => (int) $r['cnt'],
        'self'  => (bool) $r['self_reacted'],
    ], $stmt2->fetchAll());

    broadcastDmReactionToWs($conversationId, $messageId, $reactions);

    Response::json(['reactions' => $reactions]);
});

// POST /api/v1/events/{eventId}/mark-read
// Sets last_read_at = now() on the event_participants row for the current user. Idempotent.
// No-op (200 OK) for users who are creators but have no participant row.
$router->add('POST', '/api/v1/events/{eventId}/mark-read', function (array $params) {
    // Members by account, guests by guestId (a guest can join a plan; Hi counts its unread, 2026-11-30).
    $user    = AuthService::currentUser();
    $body    = Request::json() ?? [];
    $guestId = is_string($body['guestId'] ?? null) && $body['guestId'] !== '' ? $body['guestId'] : null;
    $eventId = $params['eventId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) {
        Response::json(['error' => 'Invalid eventId'], 400);
    }
    if ($user === null && $guestId === null) {
        Response::json(['error' => 'Unauthorized'], 401);
    }

    if ($user !== null) {
        ConversationRepository::markEventRead($eventId, $user['id']);
    } else {
        Database::pdo()->prepare("UPDATE event_participants SET last_read_at = now() WHERE channel_id = ? AND guest_id = ? AND user_id IS NULL")
            ->execute([$eventId, $guestId]);
        Hi::bumpCounts('g:' . $guestId);   // the Hi icon clears at once
    }

    Response::json(['ok' => true]);
});

// POST /api/v1/conversations/{conversationId}/mark-read
// Sets last_read_at = now() for the current user. Idempotent.
$router->add('POST', '/api/v1/conversations/{conversationId}/mark-read', function (array $params) {
    $user           = AuthService::requireAuth();
    $conversationId = $params['conversationId'] ?? '';

    if (!ConversationRepository::isParticipant($conversationId, $user['id'])) {
        Response::json(['error' => 'Not a participant'], 403);
    }

    ConversationRepository::markRead($conversationId, $user['id']);
    // @hilads's winner message read (WinnerAnnounce, Admin › Proposals): the first time only.
    if (class_exists('WinnerAnnounce')) {
        WinnerAnnounce::conversationRead($conversationId, $user['id']);
    }
    // @jaclette's welcome message read (Welcome, Admin › Messages › Welcome): the first time only.
    try { if (class_exists('Welcome')) Welcome::conversationRead($conversationId, $user['id']); } catch (\Throwable) {}

    Response::json(['ok' => true]);
});

// ── Notifications ─────────────────────────────────────────────────────────────

// GET /api/v1/notifications[?limit=5&offset=0]
// Returns paginated notifications for the current user plus total unread count.
// Preview screen: limit=5  |  Full-history screen: limit=50&offset=N
// limit is capped at 100 server-side.
$router->add('GET', '/api/v1/notifications', function () {
    $user   = AuthService::requireAuth();
    $limit  = max(1, min(100, (int) ($_GET['limit']  ?? 50)));
    $offset = max(0, (int) ($_GET['offset'] ?? 0));

    $notifications = NotificationRepository::listForUser($user['id'], $limit, $offset);

    // Block filter (Apple G1.2): drop friend-request/vibe/profile-view notifs
    // whose actor is a user the viewer has blocked or been blocked by. We
    // inspect the well-known actor keys inside each notification's data blob.
    $notifBlocks = viewerBlockSet($user['id'], null);
    if (!empty($notifBlocks['user_ids'])) {
        $blockedSet = array_flip($notifBlocks['user_ids']);
        $notifications = array_values(array_filter($notifications, static function ($n) use ($blockedSet) {
            $data = $n['data'] ?? [];
            foreach (['senderUserId', 'accepterUserId', 'actorId', 'viewerUserId'] as $k) {
                if (!empty($data[$k]) && isset($blockedSet[$data[$k]])) return false;
            }
            return true;
        }));
    }

    Response::json([
        'notifications' => $notifications,
        'unread_count'  => NotificationRepository::unreadCount($user['id']),
    ]);
});

// GET /api/v1/notifications/unread-count
// Lightweight poll endpoint - returns only the unread count.
$router->add('GET', '/api/v1/notifications/unread-count', function () {
    $startedAt = microtime(true);
    $user = AuthService::requireAuth();
    try {
        $count = NotificationRepository::unreadCount($user['id']);
        apiLog('notifications_unread', 'success', [
            'userId' => substr($user['id'], 0, 8),
            'count' => $count,
            'elapsedMs' => apiElapsedMs($startedAt),
        ]);
        Response::json(['count' => $count]);
    } catch (\Throwable $e) {
        apiLog('notifications_unread', 'failure', [
            'userId' => substr($user['id'], 0, 8),
            'elapsedMs' => apiElapsedMs($startedAt),
            'error' => get_class($e) . ': ' . $e->getMessage(),
        ]);
        throw $e;
    }
});

// POST /api/v1/notifications/mark-read
// Body: { ids: [1,2,3] }  OR  { all: true }
$router->add('POST', '/api/v1/notifications/mark-read', function () {
    $user = AuthService::requireAuth();
    $body = Request::json();

    if (!empty($body['all'])) {
        NotificationRepository::markAllRead($user['id']);
    } elseif (!empty($body['ids']) && is_array($body['ids'])) {
        NotificationRepository::markRead($user['id'], $body['ids']);
    } elseif (!empty($body['types']) && is_array($body['types'])) {
        // V6: opening a tab clears its badge (Hi: mentions, Passport: Local Pass, Ranks: results).
        NotificationRepository::markReadTypes($user['id'], $body['types']);
    } elseif (!empty($body['categories']) && is_array($body['categories'])) {
        NotificationRepository::markReadCategories($user['id'], $body['categories']);
    } else {
        Response::json(['error' => 'Provide ids, types, categories or all:true'], 400);
    }

    Response::json(['ok' => true]);
});

// ── V6 inbox ─────────────────────────────────────────────────────────────────
// The v1 list above stays for older apps and the web.

/** A V6 route before migrate.php added the columns: 503 instead of a 500. */
function notifV6(callable $fn): void
{
    try {
        $fn();
    } catch (\PDOException $e) {
        if ($e->getCode() !== '42703') throw $e;
        Response::json(['error' => 'Not ready', 'code' => 'not_migrated'], 503);
    }
}

/** ?categories=social,game → the valid ones. */
function notifCategories(?string $raw): array
{
    return array_values(array_intersect(array_map('trim', explode(',', (string) $raw)), NotificationCategory::ALL));
}

// GET /api/v1/notifications/inbox?categories=social,game&cursor=&limit=30&unseen=1
// Grouped items: {id, ids[], category, type, title, body, data, actors[≤3]{id,name,photoUrl},
// count, object{kind:photo|plan|challenge,…}, deep_link, created_at, read, seen}.
$router->add('GET', '/api/v1/notifications/inbox', function () {
    $user = AuthService::requireAuth();
    notifV6(function () use ($user) {
        $blocks = viewerBlockSet($user['id'], null);
        $page   = NotificationRepository::inbox(
            $user['id'],
            notifCategories($_GET['categories'] ?? null),
            isset($_GET['cursor']) ? (string) $_GET['cursor'] : null,
            max(1, min(50, (int) ($_GET['limit'] ?? 30))),
            ($_GET['unseen'] ?? '') === '1',
            $blocks['user_ids'] ?? [],
            // ?types=a,b: only these types (the app's Friends filter, 2026-12-23).
            array_values(array_filter(explode(',', (string) ($_GET['types'] ?? '')), static fn($x) => preg_match('/^[a-z_]{1,40}$/', $x) === 1)),
        );
        Response::json($page);
    });
});

// GET /api/v1/notifications/counts → {total, unread{social,game,plans,city,hilads}, unseen{…}}
// One cheap call for the bell, the tab badges and the filter chips.
$router->add('GET', '/api/v1/notifications/counts', function () {
    $user = AuthService::requireAuth();
    notifV6(fn() => Response::json(NotificationRepository::counts($user['id'])));
});

// POST /api/v1/notifications/seen  Body: {ids:[…]} or {categories:['social','game']}
// Seen, not read: the "While you were away" card was dismissed.
$router->add('POST', '/api/v1/notifications/seen', function () {
    $user = AuthService::requireAuth();
    $body = Request::json() ?? [];
    notifV6(function () use ($user, $body) {
        NotificationRepository::markSeen($user['id'], is_array($body['ids'] ?? null) ? $body['ids'] : [],
            is_array($body['categories'] ?? null) ? $body['categories'] : []);
        Response::json(['ok' => true]);
    });
});

// POST /api/v1/notifications/mark-unread  Body: {ids:[…]}
$router->add('POST', '/api/v1/notifications/mark-unread', function () {
    $user = AuthService::requireAuth();
    $body = Request::json() ?? [];
    NotificationRepository::markUnread($user['id'], is_array($body['ids'] ?? null) ? $body['ids'] : []);
    Response::json(['ok' => true]);
});

// POST /api/v1/notifications/delete  Body: {ids:[…]}
$router->add('POST', '/api/v1/notifications/delete', function () {
    $user = AuthService::requireAuth();
    $body = Request::json() ?? [];
    NotificationRepository::deleteFor($user['id'], is_array($body['ids'] ?? null) ? $body['ids'] : []);
    Response::json(['ok' => true]);
});

// GET /api/v1/notification-preferences
$router->add('GET', '/api/v1/notification-preferences', function () {
    $user = AuthService::requireAuth();
    try {
        Response::json(['preferences' => NotificationPreferencesRepository::get($user['id'])]);
    } catch (\Throwable $e) {
        error_log('[notification-preferences] route GET failed: ' . $e->getMessage());
        Response::json(['preferences' => NotificationPreferencesRepository::defaults()]);
    }
});

// PUT /api/v1/notification-preferences
// Body: any subset of { dm_push, event_message_push, event_join_push, new_event_push, ... }
$router->add('PUT', '/api/v1/notification-preferences', function () {
    $user = AuthService::requireAuth();
    $body = Request::json() ?? [];
    error_log('[notification-preferences] PUT user=' . $user['id'] . ' body=' . json_encode($body));
    try {
        $prefs = NotificationPreferencesRepository::upsert($user['id'], $body);
        Response::json(['preferences' => $prefs]);
    } catch (\Throwable $e) {
        error_log('[notification-preferences] route PUT failed: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        Response::json(['error' => 'Failed to save preferences'], 500);
    }
});

// ── Web Push ──────────────────────────────────────────────────────────────────

// GET /api/v1/push/vapid-public-key
// Returns the VAPID public key so the frontend can subscribe.
// The public key is safe to expose - it is not secret.
$router->add('GET', '/api/v1/push/vapid-public-key', function () {
    $key = getenv('VAPID_PUBLIC_KEY') ?: null;
    if (!$key) {
        Response::json(['error' => 'Push not configured'], 503);
    }
    Response::json(['key' => $key]);
});

// POST /api/v1/push/subscribe
// Registers (or refreshes) a browser push subscription for the current user.
// Upserts on endpoint - safe to call on every login.
$router->add('POST', '/api/v1/push/subscribe', function () {
    $user = AuthService::requireAuth();
    $body = Request::json();

    $endpoint = trim((string) ($body['endpoint'] ?? ''));
    $p256dh   = trim((string) ($body['keys']['p256dh'] ?? ''));
    $auth     = trim((string) ($body['keys']['auth']   ?? ''));

    if (!$endpoint || !$p256dh || !$auth) {
        Response::json(['error' => 'endpoint, keys.p256dh and keys.auth are required'], 400);
    }

    // Remember the browser language so notifications (push + bell) are localized.
    $locale = trim((string) ($body['locale'] ?? '')) !== '' ? DailyI18n::normalize((string) $body['locale']) : null;
    if ($locale !== null) {
        try {
            Database::pdo()->prepare("UPDATE users SET locale = ? WHERE id = ?")
                ->execute([$locale, $user['id']]);
        } catch (\Throwable $e) {
            error_log("[push-subscribe-web] locale update failed: " . $e->getMessage());
        }
    }

    Database::pdo()->prepare("
        INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth_key)
        VALUES (?, ?, ?, ?)
        ON CONFLICT (endpoint) DO UPDATE
           SET user_id      = EXCLUDED.user_id,
               p256dh       = EXCLUDED.p256dh,
               auth_key     = EXCLUDED.auth_key,
               last_used_at = now()
    ")->execute([$user['id'], $endpoint, $p256dh, $auth]);

    Response::json(['ok' => true]);
});

// DELETE /api/v1/push/unsubscribe
// Removes a push subscription (called on logout or when browser unsubscribes).
$router->add('DELETE', '/api/v1/push/unsubscribe', function () {
    $user = AuthService::requireAuth();
    $body = Request::json();

    $endpoint = trim((string) ($body['endpoint'] ?? ''));
    if (!$endpoint) {
        Response::json(['error' => 'endpoint is required'], 400);
    }

    Database::pdo()->prepare(
        "DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint = ?"
    )->execute([$user['id'], $endpoint]);

    Response::json(['ok' => true]);
});

// ── Native (Expo) Push Tokens ─────────────────────────────────────────────────

// POST /api/v1/push/mobile-token
// Registers or refreshes an Expo push token for the current user's device.
// Safe to call on every login - upserts on token value.
// Body: { token: string, platform: 'android' | 'ios' }
$router->add('POST', '/api/v1/push/mobile-token', function () {
    // Log BEFORE requireAuth so we can detect 401 cases in logs.
    // If this line appears but "[push-subscribe] user=..." does not → auth failed.
    $rawCookie = $_COOKIE['hilads_token'] ?? '(none)';
    error_log("[push-subscribe] request received - cookie present: " . ($rawCookie !== '(none)' ? 'yes (' . strlen($rawCookie) . ' chars)' : 'NO'));

    // Optional auth: registered users authenticate via cookie/bearer; guests
    // send their guestId in the body. A device token belongs to whichever is
    // present (a logged-in user sends both → the row carries user_id + guest_id).
    $user  = AuthService::currentUser();
    $body  = Request::json();

    $token    = trim((string) ($body['token']    ?? ''));
    $platform = trim((string) ($body['platform'] ?? 'unknown'));
    // The app's language (19 locales; "pt-BR", "zh-Hant" … normalized), or null when absent.
    $locale   = trim((string) ($body['locale'] ?? '')) !== '' ? DailyI18n::normalize((string) $body['locale']) : null;
    $guestId  = trim((string) ($body['guestId']  ?? ''));
    $userId   = $user['id'] ?? null;
    // Device IANA timezone (Daily Challenge push timing); ignored when invalid.
    $timezone = is_string($body['timezone'] ?? null) && DailyRules::isValidTimezone(trim($body['timezone']))
        ? trim($body['timezone']) : null;

    // The store review account gets no push of any kind: its devices are not registered.
    if ($userId !== null && UserRepository::isReview($userId)) {
        Response::json(['ok' => true, 'skipped' => 'review_account']);
    }
    if ($userId === null && $guestId === '') {
        error_log("[push-subscribe] REJECTED - no user and no guestId");
        Response::json(['error' => 'Auth or guestId required'], 401);
    }

    // Never the push token itself (security audit M8: whoever reads the logs could push to the device): a short prefix.
    error_log("[push-subscribe] user=" . ($userId ?? 'guest') . " guest=" . ($guestId ?: '-') . " platform=$platform token=" . pushTokenForLog($token) . " locale=$locale");

    // Remember the device language so notifications (push + bell) are localized.
    // Guests have no users row: theirs is kept on the token row (below).
    if ($userId !== null && $locale !== null) {
        try {
            Database::pdo()->prepare("UPDATE users SET locale = ? WHERE id = ?")
                ->execute([$locale, $userId]);
        } catch (\Throwable $e) {
            error_log("[push-subscribe] locale update failed: " . $e->getMessage());
        }
    }

    if (!$token || !str_starts_with($token, 'ExponentPushToken[')) {
        error_log("[push-subscribe] REJECTED - invalid token format: '" . pushTokenForLog($token) . "'");
        Response::json(['error' => 'Invalid Expo push token'], 400);
    }

    $allowed = ['android', 'ios', 'unknown'];
    if (!in_array($platform, $allowed, true)) $platform = 'unknown';
    // Android channel the app created for Daily pushes (signature sound); absent = unchanged.
    $dailyChannel = is_string($body['dailyChannel'] ?? null) && preg_match('/^[a-z0-9_]{1,40}$/', trim($body['dailyChannel']))
        ? trim($body['dailyChannel']) : null;
    // The admin's Android channel for moderation alerts, once the app made it (PhotoWatch::alert).
    $isAdmin      = $userId !== null && $userId === trim((string) getenv('ADMIN_TEST_USER_ID'));
    $adminChannel = $isAdmin && ($body['adminChannel'] ?? null) === PhotoWatch::ADMIN_CHANNEL ? PhotoWatch::ADMIN_CHANNEL : null;

    try {
        $stmt = Database::pdo()->prepare("
            INSERT INTO mobile_push_tokens (user_id, guest_id, token, platform, timezone, locale, daily_channel)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (token) DO UPDATE
               SET user_id       = EXCLUDED.user_id,
                   guest_id      = EXCLUDED.guest_id,
                   platform      = EXCLUDED.platform,
                   timezone      = COALESCE(EXCLUDED.timezone, mobile_push_tokens.timezone),
                   locale        = COALESCE(EXCLUDED.locale, mobile_push_tokens.locale),
                   daily_channel = COALESCE(EXCLUDED.daily_channel, mobile_push_tokens.daily_channel),
                   last_used_at  = now()
            RETURNING id
        ");
        $stmt->execute([$userId, ($guestId !== '' ? $guestId : null), $token, $platform, $timezone, $locale, $dailyChannel]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        error_log("[push-subscribe] upsert success for " . ($userId ?? 'guest:' . $guestId) . " row_id=" . ($row['id'] ?? '?'));
    } catch (\Throwable $e) {
        error_log("[push-subscribe] DB ERROR for " . ($userId ?? 'guest:' . $guestId) . ": " . $e->getMessage());
        Response::json(['error' => 'Failed to store push token: ' . $e->getMessage()], 500);
    }
    if ($adminChannel !== null) {
        try {
            Database::pdo()->prepare("UPDATE mobile_push_tokens SET admin_channel = ? WHERE token = ?")->execute([$adminChannel, $token]);
        } catch (\Throwable $e) {
            error_log("[push-subscribe] admin channel: " . $e->getMessage());
        }
    }

    // The admin's app makes the moderation alerts' Android channel, then registers again with it.
    Response::json(['ok' => true] + ($isAdmin ? ['adminChannel' => PhotoWatch::ADMIN_CHANNEL] : []));
});

// DELETE /api/v1/push/mobile-token
// Removes the Expo push token for the current user's device (called on logout).
// Body: { token: string }
$router->add('DELETE', '/api/v1/push/mobile-token', function () {
    $user  = AuthService::requireAuth();
    $body  = Request::json();

    $token = trim((string) ($body['token'] ?? ''));
    if (!$token) {
        Response::json(['error' => 'token is required'], 400);
    }

    Database::pdo()->prepare(
        "DELETE FROM mobile_push_tokens WHERE user_id = ? AND token = ?"
    )->execute([$user['id'], $token]);

    Response::json(['ok' => true]);
});

// ══════════════════════════════════════════════════════════════════════════════
// TOPICS - city conversation subchannels
// ══════════════════════════════════════════════════════════════════════════════

// GET /api/v1/channels/{channelId}/topics
// Returns active topics for a city, sorted by most-recent activity.
$router->add('GET', '/api/v1/channels/{channelId}/topics', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    try {
        if (CityRepository::findById($channelId) === null) {
            Response::json(['error' => 'Channel not found'], 404);
        }

        $topics = TopicRepository::getByCity('city_' . $channelId);
        Response::json(['topics' => $topics]);
    } catch (\Throwable $e) {
        error_log('[topics] GET list failed ch=' . $channelId . ': ' . $e->getMessage());
        Response::json(['topics' => []], 200);
    }
});

// POST /api/v1/channels/{channelId}/topics
// Create a new topic. Auth optional - guests can create too.
$router->add('POST', '/api/v1/channels/{channelId}/topics', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    if (CityRepository::findById($channelId) === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $body = Request::json();
    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId     = $body['guestId']     ?? null;
    $title       = $body['title']       ?? null;
    $description = $body['description'] ?? null;
    $category    = $body['category']    ?? 'general';

    enforceRateLimit('topic_create', 3, 300, (string) $channelId);

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    if (empty($title) || !is_string($title)) {
        Response::json(['error' => 'title is required'], 400);
    }

    $title = mb_substr(trim(strip_tags($title)), 0, 80);
    if ($title === '') {
        Response::json(['error' => 'title must not be empty'], 400);
    }

    if (!in_array($category, TopicRepository::allowedCategories(), true)) {
        $category = 'general';
    }

    if ($description !== null) {
        $description = mb_substr(trim(strip_tags((string) $description)), 0, 200) ?: null;
    }

    $currentUser = AuthService::currentUser();
    $userId      = $currentUser['id'] ?? null;

    // One active hangout per user: you must have zero running hangouts to start
    // a new one (they auto-expire in 24h). Returns the existing one so the client
    // can route there. Guests can't create hangouts (gated client-side) so this
    // only applies to registered users. Legends (city ambassadors, "👑 Legend")
    // are exempt - they can run multiple hangouts at once.
    $isLegend = (bool) ($currentUser['_is_ambassador'] ?? false);
    if ($userId !== null && !$isLegend) {
        $existing = TopicRepository::findActiveByUser($userId);
        if ($existing !== null) {
            Response::json([
                'error'           => 'hangout_limit',
                'message'         => 'You already have an active hangout.',
                'existingTopicId' => $existing['id'],
                'existingTitle'   => $existing['title'],
            ], 409);
        }
    }

    // Hangouts have no address - capture the creator's coordinates (sent by the
    // client from the same location source that powers NOW distance) so the
    // hangout can show a distance. Optional: invalid/absent → no coords, no crash.
    $lat = null;
    $lng = null;
    if (isset($body['lat'], $body['lng']) && is_numeric($body['lat']) && is_numeric($body['lng'])) {
        $latF = (float) $body['lat'];
        $lngF = (float) $body['lng'];
        if ($latF >= -90 && $latF <= 90 && $lngF >= -180 && $lngF <= 180 && !($latF === 0.0 && $lngF === 0.0)) {
            $lat = $latF;
            $lng = $lngF;
        }
    }

    try {
        $topic = TopicRepository::create(
            'city_' . $channelId,
            $guestId,
            $title,
            $description,
            $category,
            $userId,
            8,         // "Hi now" TTL hours - spontaneous, survives late-night (11pm → ~7am)
            $lat,
            $lng,
        );

        // Broadcast new topic to city room so clients append it instantly (no poll needed).
        try {
            broadcastNewTopicToWs($channelId, $topic);
        } catch (\Throwable $e) {
            error_log('[topics] ws broadcast failed (non-fatal): ' . $e->getMessage());
        }

        Response::json($topic, 201);
    } catch (\Throwable $e) {
        error_log('[topics] POST create failed ch=' . $channelId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to create topic'], 500);
    }
});

// GET /api/v1/topics/{topicId}
// Single topic detail (includes message_count + last_activity_at).
$router->add('GET', '/api/v1/topics/{topicId}', function (array $params) {
    $topicId = $params['topicId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) {
        Response::json(['error' => 'Invalid topicId'], 400);
    }

    $topic = TopicRepository::findById($topicId);
    if ($topic === null) {
        Response::json(['error' => 'Topic not found or expired'], 404);
    }

    // Resolve city info so the frontend can hydrate city context on deep link.
    // city_id is stored as 'city_N' - extract the integer part for CityRepository.
    $cityIntId = (int) substr($topic['city_id'], 5);
    $city = CityRepository::findById($cityIntId);
    Response::json([
        'topic'      => $topic,
        'channelId'  => $cityIntId,
        'cityName'   => $city['name'] ?? null,
        'country'    => $city['country'] ?? null,
        'timezone'   => $city['timezone'] ?? 'UTC',
    ]);
});

// GET /api/v1/topics/{topicId}/messages
// Chat messages for a topic - same shape as event messages.
$router->add('GET', '/api/v1/topics/{topicId}/messages', function (array $params) {
    $topicId = $params['topicId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) {
        Response::json(['error' => 'Invalid topicId'], 400);
    }

    try {
        if (TopicRepository::findById($topicId) === null) {
            Response::json(['error' => 'Topic not found or expired'], 404);
        }

        // Members-only: hangouts are private. Only accepted participants (and the
        // creator, who is auto-joined) may read. A pending requester is NOT a
        // member → 403. Guests are never members. Do not leak message content.
        $viewer   = AuthService::currentUser();
        $viewerId = $viewer['id'] ?? null;
        if ($viewerId === null || !TopicRepository::isParticipant($topicId, $viewerId)) {
            // Tell the client whether this user already has a pending request, so
            // the gated screen shows "Requested" instead of "Request to join"
            // after they navigate away and back.
            Response::json([
                'error'               => 'not_a_member',
                'has_pending_request' => $viewerId !== null && TopicRepository::hasPendingRequest($topicId, $viewerId),
            ], 403);
        }

        // Cursor pagination (topics are channels → reuse getByChannel).
        $beforeId = isset($_GET['before_id']) && is_string($_GET['before_id']) ? trim($_GET['before_id']) : null;
        $limit    = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
        $res = MessageRepository::getByChannel($topicId, $beforeId ?: null, $limit);
        $messages = $res['messages'];
        attachAuthorBadges($messages);   // sender avatar thumb + badges (other authors)
        Response::json(['messages' => $messages, 'hasMore' => $res['hasMore']]);
    } catch (\Throwable $e) {
        error_log('[topic-messages] GET failed for topic ' . $topicId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to load messages'], 500);
    }
});

// POST /api/v1/topics/{topicId}/messages
// Send a message to a topic. Reuses event-message logic.
$router->add('POST', '/api/v1/topics/{topicId}/messages', function (array $params) {
    $topicId = $params['topicId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) {
        Response::json(['error' => 'Invalid topicId'], 400);
    }

    if (TopicRepository::findById($topicId) === null) {
        Response::json(['error' => 'Topic not found or expired'], 404);
    }

    // Members-only write gate: only accepted participants (and the auto-joined
    // creator) may post. A pending requester or non-member gets 403 - requesting
    // access does NOT grant it. Guests are never members.
    $senderUser   = AuthService::currentUser();
    $senderUserId = $senderUser['id'] ?? null;
    if ($senderUserId === null || !TopicRepository::isParticipant($topicId, $senderUserId)) {
        Response::json(['error' => 'not_a_member'], 403);
    }

    $body = Request::json();
    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId  = $body['guestId']  ?? null;
    $nickname = $body['nickname'] ?? null;
    $content  = $body['content']  ?? null;
    $type     = $body['type']     ?? 'text';
    $imageUrl = $body['imageUrl'] ?? null;

    enforceRateLimit('topic_message', 45, 300, $topicId);
    // Bans (security audit M7: these chats had no check; the account too, not only the guest id and network).
    if (BanRepository::isBanned(GuestIdentity::current(), Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    if (empty($nickname) || !is_string($nickname)) {
        Response::json(['error' => 'nickname is required'], 400);
    }

    $nickname = mb_substr(trim(strip_tags($nickname)), 0, 20);
    if ($nickname === '') {
        Response::json(['error' => 'nickname must not be empty'], 400);
    }

    if (!in_array($type, ['text', 'image'], true)) {
        Response::json(['error' => 'type must be text or image'], 400);
    }

    // $senderUser / $senderUserId already resolved above (membership gate).

    if ($type === 'image') {
        if (empty($imageUrl) || !is_string($imageUrl)) {
            Response::json(['error' => 'imageUrl is required for image messages'], 400);
        }

        $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/') . '/';
        if (!str_starts_with($imageUrl, $r2Base)) {
            Response::json(['error' => 'Invalid image URL'], 400);
        }

        $filename = basename(parse_url($imageUrl, PHP_URL_PATH) ?? '');
        if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $filename)) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }
        // Only an upload of the caller's own (security audit H4: never someone else's photo).
        if (!Uploads::useBy($filename, AuthService::currentUser()['id'] ?? null, GuestIdentity::current())) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }

        try {
            $message = MessageRepository::addImage($topicId, $guestId, $nickname, $imageUrl, $senderUserId);
        } catch (\Throwable $e) {
            error_log("[topic-msg] DB error inserting image message topicId={$topicId}: " . $e->getMessage());
            Response::json(['error' => 'Failed to send message'], 500);
        }
    } else {
        if (empty($content) || !is_string($content)) {
            Response::json(['error' => 'content is required'], 400);
        }

        if (strlen($content) > 1000) {
            Response::json(['error' => 'content must not exceed 1000 characters'], 400);
        }

        try {
            $replySnap = resolveReplySnapshot($body['replyToMessageId'] ?? null);
            $mentions  = sanitizeMentions($body['mentions'] ?? null, 'topic', $topicId, $content);
            $message = MessageRepository::add(
                $topicId, $guestId, $nickname, $content, $senderUserId,
                $replySnap['id'] ?? null,
                $replySnap['nickname'] ?? null,
                $replySnap['content']  ?? null,
                $replySnap['type']     ?? 'text',
                $mentions
            );
        } catch (\Throwable $e) {
            error_log("[topic-msg] DB error inserting message topicId={$topicId}: " . $e->getMessage());
            Response::json(['error' => 'Failed to send message'], 500);
        }
    }

    $message = enrichBroadcastMessage($message, $senderUser ?? null);
    broadcastMessageToWs($topicId, $message);

    // Auto-subscribe registered sender + notify other subscribers.
    // Non-fatal: a notification failure must never prevent the message response.
    try {
        if ($senderUserId !== null) {
            TopicRepository::subscribe($topicId, $senderUserId);
        }
        $topicForNotif = TopicRepository::findById($topicId);
        $topicTitle    = is_array($topicForNotif) ? ($topicForNotif['title'] ?? 'topic') : 'topic';
        $bodyPreview   = $type === 'image' ? 'Sent an image' : mb_substr((string) ($content ?? ''), 0, 100);
        NotificationRepository::notifyTopicSubscribers(
            $topicId,
            $senderUserId,
            'topic_message',
            $nickname . ' in ' . $topicTitle,
            $bodyPreview,
            [
                'topicId'      => $topicId,
                'topicTitle'   => $topicTitle,
                'senderName'   => $nickname,
                'senderUserId' => $senderUserId,
            ],
            mentionUserIds($mentions ?? [])
        );
        if (!empty($mentions ?? [])) {
            notifyMentions(
                $mentions,
                $senderUserId,
                $nickname . ' mentioned you in ' . $topicTitle,
                $bodyPreview,
                ['topicId' => $topicId, 'topicTitle' => $topicTitle, 'messageId' => $message['id'], 'senderName' => $nickname, 'senderUserId' => $senderUserId]
            );
        }
    } catch (\Throwable $e) {
        error_log("[topic-msg] notification error topicId={$topicId}: " . get_class($e) . ': ' . $e->getMessage());
    }

    Response::json($message, 201);
});

// POST /api/v1/topics/{topicId}/messages/{messageId}/reactions
// Toggle an emoji reaction on a Hi-now (topic) message. Mirrors the city-channel
// reaction; broadcasts to the topic's own WS room (the raw 16-hex topicId, which
// is what useMessages matches reactionUpdate on for topics).
$router->add('POST', '/api/v1/topics/{topicId}/messages/{messageId}/reactions', function (array $params) {
    $topicId   = $params['topicId'] ?? '';
    $messageId = $params['messageId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) {
        Response::json(['error' => 'Invalid topicId'], 400);
    }
    if (empty($messageId)) {
        Response::json(['error' => 'Invalid messageId'], 400);
    }

    $body    = Request::json();
    $emoji   = trim((string) ($body['emoji'] ?? ''));
    $guestId = $body['guestId'] ?? null;

    $allowedEmojis = ['❤️', '👍', '😂', '😮', '🔥'];
    if (!in_array($emoji, $allowedEmojis, true)) {
        Response::json(['error' => 'Invalid emoji'], 400);
    }

    $userId = AuthService::currentUser()['id'] ?? null;
    if ($userId === null && !isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId or auth token required'], 400);
    }

    $result = toggleMessageReaction($messageId, $emoji, $guestId, $userId);
    broadcastReactionToWs($topicId, $messageId, $result['reactions']);

    Response::json(['reactions' => $result['reactions']]);
});

// ── Hangout join-requests (request-to-join) ──────────────────────────────────
// Members only (guests are routed to signup client-side). A request notifies
// every participant + drops an Accept/Reject feed item; ANY participant can
// resolve it, and the FIRST write wins (resolveJoinRequest only matches a
// pending row, so concurrent taps can't double-resolve).
$router->add('POST', '/api/v1/topics/{topicId}/join-requests', function (array $params) {
    $topicId = $params['topicId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) Response::json(['error' => 'Invalid topicId'], 400);

    $user = AuthService::requireAuth();   // members only
    $uid  = $user['id'];
    $name = $user['display_name'] ?? 'Someone';

    $topic = TopicRepository::findById($topicId);
    if ($topic === null) Response::json(['error' => 'Hangout not found or expired'], 404);

    enforceRateLimit('join_request', 10, 3600, $uid);

    $res = TopicRepository::createJoinRequest($topicId, $uid, $name);
    if (isset($res['error'])) {
        // Graceful no-ops, not failures: already in, duplicate pending, or cooldown.
        Response::json(['status' => $res['error']], $res['error'] === 'already_participant' ? 200 : 409);
    }
    $requestId = $res['id'];

    // Feed item - a persisted join_request message; content carries the payload
    // the clients render with Accept/Reject. Its id == the request id so the
    // resolve handler can update it in place.
    $payload = json_encode([
        'kind' => 'join_request', 'requestId' => $requestId,
        'requesterId' => $uid, 'requesterName' => $name,
        'status' => 'pending', 'resolvedByName' => null,
    ]);
    Database::pdo()->prepare("
        INSERT INTO messages (id, channel_id, type, user_id, nickname, content)
        VALUES (?, ?, 'join_request', ?, ?, ?)
    ")->execute([$requestId, $topicId, $uid, $name, $payload]);

    $message = ['id' => $requestId, 'type' => 'join_request', 'guestId' => null,
                'userId' => $uid, 'nickname' => $name, 'content' => $payload, 'createdAt' => time()];
    broadcastMessageToWs($topicId, $message);

    // Push every participant except the requester.
    try {
        $title = $topic['title'] ?? 'your hangout';
        foreach (TopicRepository::participantUserIds($topicId) as $pid) {
            if ($pid === $uid) continue;
            NotificationRepository::create(
                $pid, 'join_request', $name . ' wants to join',
                $name . ' asked to join ' . $title,
                ['topicId' => $topicId, 'topicTitle' => $title, 'requestId' => $requestId, 'requesterName' => $name],
            );
        }
    } catch (\Throwable $e) {
        error_log('[join-request] participant notify failed: ' . $e->getMessage());
    }

    Response::json(['status' => 'pending', 'requestId' => $requestId, 'message' => $message], 201);
});

$router->add('POST', '/api/v1/topics/{topicId}/join-requests/{requestId}/resolve', function (array $params) {
    $topicId   = $params['topicId']   ?? '';
    $requestId = $params['requestId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $topicId) || !preg_match('/^[a-f0-9]{16}$/', $requestId)) {
        Response::json(['error' => 'Invalid id'], 400);
    }

    $user = AuthService::requireAuth();
    $uid  = $user['id'];
    $name = $user['display_name'] ?? 'Someone';

    if (!TopicRepository::isParticipant($topicId, $uid)) {
        Response::json(['error' => 'Only participants can decide'], 403);
    }

    $body   = Request::json() ?? [];
    $action = in_array($body['action'] ?? '', ['accept', 'reject'], true) ? $body['action'] : null;
    if ($action === null) Response::json(['error' => 'action must be accept or reject'], 400);

    $resolved = TopicRepository::resolveJoinRequest($requestId, $topicId, $action, $uid, $name);
    if ($resolved === null) {
        // Someone already resolved it - first-write-wins. 409 the client swallows.
        Response::json(['status' => 'already_resolved'], 409);
    }

    // Update + re-broadcast the feed item so the CTAs resolve for everyone.
    $payload = json_encode([
        'kind' => 'join_request', 'requestId' => $requestId,
        'requesterId' => $resolved['requester_id'], 'requesterName' => $resolved['requester_name'],
        'status' => $resolved['status'], 'resolvedByName' => $name,
    ]);
    Database::pdo()->prepare("UPDATE messages SET content = ? WHERE id = ?")->execute([$payload, $requestId]);
    broadcastMessageToWs($topicId, [
        'id' => $requestId, 'type' => 'join_request', 'guestId' => null,
        'userId' => $resolved['requester_id'], 'nickname' => $resolved['requester_name'],
        'content' => $payload, 'createdAt' => time(), 'updated' => true,
    ]);

    // Accept → tell the requester (push). Reject → silent (no shaming).
    if ($resolved['status'] === 'accepted') {
        try {
            $title = TopicRepository::findById($topicId)['title'] ?? 'the hangout';
            NotificationRepository::create(
                $resolved['requester_id'], 'join_request_accepted',
                "You're in!", $name . ' added you to ' . $title,
                ['topicId' => $topicId, 'topicTitle' => $title, 'name' => $name],
            );
        } catch (\Throwable $e) {
            error_log('[join-request] accept notify failed: ' . $e->getMessage());
        }
    }

    Response::json(['status' => $resolved['status'], 'requestId' => $requestId, 'resolvedByName' => $name]);
});

// ── @mention autocomplete suggestions ───────────────────────────────────────
// Registered, in-context users only (guests excluded), prefix-matched on
// username, caller excluded, capped. One endpoint per context.
$router->add('GET', '/api/v1/channels/{channelId}/mention-suggestions', function (array $params) {
    enforceRateLimit('mention_suggest', 120, 60);
    $channelId = $params['channelId'] ?? '';
    if (!ctype_digit((string) $channelId)) Response::json(['error' => 'Invalid channelId'], 400);
    $viewer = AuthService::currentUser();
    $suggestions = MentionService::suggest('city', 'city_' . $channelId, (string) ($_GET['q'] ?? ''), $viewer['id'] ?? null);
    // @here - tag everyone in the city. Registered members only (guests can't
    // mass-ping). Surfaces when the query is empty or a prefix of "here". The
    // client inserts plain "@here" text; the message route detects it and fans
    // out a push to every active city member.
    $q = strtolower(trim((string) ($_GET['q'] ?? '')));
    if (!empty($viewer['id']) && ($q === '' || str_starts_with('here', $q))) {
        array_unshift($suggestions, [
            'isHere'      => true,
            'username'    => 'here',
            'displayName' => 'Everyone in the city',
            'avatarUrl'   => null,
        ]);
    }
    Response::json(['suggestions' => $suggestions]);
});

$router->add('GET', '/api/v1/events/{eventId}/mention-suggestions', function (array $params) {
    enforceRateLimit('mention_suggest', 120, 60);
    $eventId = $params['eventId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $eventId)) Response::json(['error' => 'Invalid eventId'], 400);
    $viewer = AuthService::currentUser();
    Response::json(['suggestions' => MentionService::suggest('event', $eventId, (string) ($_GET['q'] ?? ''), $viewer['id'] ?? null)]);
});

$router->add('GET', '/api/v1/topics/{topicId}/mention-suggestions', function (array $params) {
    enforceRateLimit('mention_suggest', 120, 60);
    $topicId = $params['topicId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) Response::json(['error' => 'Invalid topicId'], 400);
    $viewer = AuthService::currentUser();
    Response::json(['suggestions' => MentionService::suggest('topic', $topicId, (string) ($_GET['q'] ?? ''), $viewer['id'] ?? null)]);
});

$router->add('GET', '/api/v1/challenges/{challengeId}/mention-suggestions', function (array $params) {
    enforceRateLimit('mention_suggest', 120, 60);
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) Response::json(['error' => 'Invalid challengeId'], 400);
    $viewer = AuthService::currentUser();
    Response::json(['suggestions' => MentionService::suggest('challenge', $challengeId, (string) ($_GET['q'] ?? ''), $viewer['id'] ?? null)]);
});

// World channel @mention autocomplete - suggests ANY registered user (small
// global user base). Send-time sanitize uses the matching mentionableUserIds('world').
$router->add('GET', '/api/v1/world/mention-suggestions', function () {
    enforceRateLimit('mention_suggest', 120, 60);
    $viewer = AuthService::currentUser();
    Response::json(['suggestions' => MentionService::suggest('world', 'world', (string) ($_GET['q'] ?? ''), $viewer['id'] ?? null)]);
});

// POST /api/v1/topics/{topicId}/mark-read
// Upserts an event_participants row (reuses same unread-tracking table) and sets last_read_at.
// Idempotent - safe to call on every topic open.
$router->add('POST', '/api/v1/topics/{topicId}/mark-read', function (array $params) {
    $user    = AuthService::requireAuth();
    $topicId = $params['topicId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) {
        Response::json(['error' => 'Invalid topicId'], 400);
    }

    // Upsert participation row (created lazily - topic viewers don't explicitly join).
    Database::pdo()->prepare("
        INSERT INTO event_participants (channel_id, guest_id, user_id, last_read_at)
        VALUES (?, ?, ?, now())
        ON CONFLICT (channel_id, guest_id) DO UPDATE SET last_read_at = now()
    ")->execute([$topicId, $user['id'], $user['id']]);
    Hi::bumpCounts('u:' . $user['id']);

    Response::json(['ok' => true]);
});

// DELETE /api/v1/topics/{topicId}
// Soft-deletes a topic. Only the creator can delete their own topic.
// GET /api/v1/topics/{topicId}/participants - members list for the avatar-row
// modal. Public (same names/avatars already shown in the card preview).
$router->add('GET', '/api/v1/topics/{topicId}/participants', function (array $params) {
    $topicId = $params['topicId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) {
        Response::json(['error' => 'Invalid topicId'], 400);
    }
    Response::json([
        'participants' => TopicRepository::getParticipants($topicId),
        'count'        => TopicRepository::participantCount($topicId),
    ]);
});

// PUT /api/v1/topics/{topicId} - owner edits the hangout title/details.
$router->add('PUT', '/api/v1/topics/{topicId}', function (array $params) {
    $topicId = $params['topicId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) {
        Response::json(['error' => 'Invalid topicId'], 400);
    }

    $body    = Request::json() ?? [];
    $guestId = $body['guestId'] ?? null;
    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    $title = isset($body['title']) ? mb_substr(trim(strip_tags((string) $body['title'])), 0, 80) : '';
    if ($title === '') {
        Response::json(['error' => 'title is required'], 400);
    }
    $description = null;
    if (isset($body['description']) && $body['description'] !== null) {
        $description = mb_substr(trim(strip_tags((string) $body['description'])), 0, 200) ?: null;
    }
    $category = is_string($body['category'] ?? null) ? $body['category'] : 'general';

    $currentUser = AuthService::currentUser();
    $userId      = $currentUser['id'] ?? null;

    $updated = TopicRepository::update($topicId, $guestId, $userId, $title, $description, $category);
    if ($updated === null) {
        Response::json(['error' => 'Topic not found or not owned by you'], 404);
    }
    Response::json($updated);
});

$router->add('DELETE', '/api/v1/topics/{topicId}', function (array $params) {
    $topicId = $params['topicId'] ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $topicId)) {
        Response::json(['error' => 'Invalid topicId'], 400);
    }

    $body    = Request::json() ?? [];
    $guestId = $body['guestId'] ?? null;

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    $currentUser = AuthService::currentUser();
    $userId      = $currentUser['id'] ?? null;

    $deleted = TopicRepository::delete($topicId, $guestId, $userId);

    if (!$deleted) {
        Response::json(['error' => 'Topic not found or not owned by you'], 404);
    }

    Response::json(['ok' => true]);
});

// ──────────────────────────────────────────────────────────────────────────────
// GET /api/v1/channels/{channelId}/now
// Mixed feed: Hilads events (today + next 2 days) + active topics, sorted for
// liveness. Events happening now → topics by latest activity → upcoming events.
// ──────────────────────────────────────────────────────────────────────────────
$router->add('GET', '/api/v1/channels/{channelId}/now', function (array $params) {
    $startedAt = microtime(true);
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }

    $guestId   = trim($_GET['guestId']   ?? '');
    $sessionId = trim($_GET['sessionId'] ?? '');
    $participantKey = isValidGuestId($guestId)    ? $guestId
                    : (isValidSessionId($sessionId) ? $sessionId
                    : null);

    try {
        $city = CityRepository::findById($channelId);
        if ($city === null) {
            Response::json(['error' => 'Channel not found'], 404);
        }

        $cityId   = 'city_' . $channelId;
        $timezone = $city['timezone'] ?? 'UTC';

        // One round-trip for both hilads + ticketmaster events (was two separate calls).
        // Recurring events are single canonical rows; getAllByChannel synthesizes
        // today's occurrence on-read. Uses SELECT_CITY + combined source_type IN (...).
        $t0       = microtime(true);
        $allEvs   = EventRepository::getAllByChannel($channelId, $participantKey, $city);
        $events   = $allEvs['hilads'];
        $publicEvents = $allEvs['ticketmaster'];
        $t1       = microtime(true);

        $topics   = TopicRepository::getByCity($cityId);
        $t2       = microtime(true);

        // Normalize each item into a consistent FeedItem DTO.
        $now   = time();
        $items = [];

        foreach ($events as $e) {
            $items[] = normalizeFeedEvent($e, $now);
        }
        foreach ($topics as $t) {
            $items[] = normalizeFeedTopic($t, $now);
        }

        // Sort: live events first, then all items by most-recent activity DESC.
        // "Live" = event happening right now (started, not yet expired).
        usort($items, function (array $a, array $b) use ($now): int {
            $aLive = $a['kind'] === 'event' && $a['active_now'];
            $bLive = $b['kind'] === 'event' && $b['active_now'];

            if ($aLive !== $bLive) return $aLive ? -1 : 1;

            // Both live events: chronological by start time
            if ($aLive && $bLive) return ($a['starts_at'] ?? 0) <=> ($b['starts_at'] ?? 0);

            // Everything else: most recently active first.
            // Events use created_at as proxy (no message activity).
            // Topics use last_activity_at (last reply timestamp).
            $aAct = $a['last_activity_at'] ?? $a['created_at'] ?? 0;
            $bAct = $b['last_activity_at'] ?? $b['created_at'] ?? 0;
            return $bAct <=> $aAct;
        });

        apiLog('now_feed', 'success', [
            'channelId'   => $channelId,
            'events'      => count($events),
            'publicEvents'=> count($publicEvents),
            'topics'      => count($topics),
            'elapsedMs'   => apiElapsedMs($startedAt),
            'phases_ms'   => [
                'events' => round(($t1 - $t0) * 1000, 1),
                'topics' => round(($t2 - $t1) * 1000, 1),
            ],
        ]);

        // Normalize public events and include in response so mobile avoids a second request.
        $publicEventItems = array_map(fn(array $e) => normalizeFeedEvent($e, $now), $publicEvents);

        Response::json(['items' => $items, 'publicEvents' => $publicEventItems]);
    } catch (\Throwable $e) {
        apiLog('now_feed', 'failure', [
            'channelId' => $channelId,
            'elapsedMs' => apiElapsedMs($startedAt),
            'error'     => get_class($e) . ': ' . $e->getMessage(),
        ]);
        Response::json(['items' => []], 200);
    }
});

// ── POST /api/v1/reports - submit a user report ──────────────────────────────
$router->add('POST', '/api/v1/reports', function () {
    $pdo     = Database::pdo();
    $body    = Request::json() ?? [];

    // Resolve reporter identity: registered user takes priority over guest.
    $viewer  = AuthService::currentUser();
    $reporterUserId  = $viewer['id'] ?? null;
    // Guests pass their guestId in the body (same pattern as messages/reactions).
    $reporterGuestId = ($reporterUserId === null)
        ? (isValidGuestId($body['guestId'] ?? null) ? $body['guestId'] : null)
        : null;

    if ($reporterUserId === null && $reporterGuestId === null) {
        Response::json(['error' => 'Identity required'], 401);
    }

    enforceRateLimit('user_report', 5, 3600);

    $reason         = trim($body['reason']          ?? '');
    $targetUserId   = $body['target_user_id']        ?? null;
    $targetGuestId  = $body['target_guest_id']       ?? null;
    $targetNickname = trim($body['target_nickname']  ?? '');

    if (strlen($reason) < 10) {
        Response::json(['error' => 'Reason must be at least 10 characters'], 422);
    }
    if (empty($targetUserId) && empty($targetGuestId)) {
        Response::json(['error' => 'Target identity required'], 422);
    }
    if (!empty($targetUserId) && $targetUserId === $reporterUserId) {
        Response::json(['error' => 'Cannot report yourself'], 422);
    }

    // Dup check: one report per (reporter, target) pair forever, across all statuses.
    $existing = findExistingUserReport(
        $pdo,
        $reporterUserId,
        $reporterGuestId,
        $targetUserId  ?: null,
        $targetGuestId ?: null
    );
    if ($existing) {
        Response::json([
            'error'           => 'already_reported',
            'message'         => 'You have already reported this user.',
            'existing_report' => $existing,
        ], 409);
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO user_reports
                (reporter_user_id, reporter_guest_id,
                 target_user_id, target_guest_id, target_nickname, reason)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $reporterUserId,
            $reporterGuestId,
            $targetUserId  ?: null,
            $targetGuestId ?: null,
            $targetNickname ?: null,
            $reason,
        ]);
    } catch (\PDOException $e) {
        // Race: another request for the same pair won the unique index first.
        if ((string) $e->getCode() === '23505') {
            $existing = findExistingUserReport(
                $pdo,
                $reporterUserId,
                $reporterGuestId,
                $targetUserId  ?: null,
                $targetGuestId ?: null
            );
            Response::json([
                'error'           => 'already_reported',
                'message'         => 'You have already reported this user.',
                'existing_report' => $existing,
            ], 409);
        }
        throw $e;
    }

    Response::json(['ok' => true], 201);
});

// ── GET /api/v1/reports/status - has the viewer already reported this target? ─
$router->add('GET', '/api/v1/reports/status', function () {
    $pdo = Database::pdo();

    $viewer          = AuthService::currentUser();
    $reporterUserId  = $viewer['id'] ?? null;
    $reporterGuestId = ($reporterUserId === null)
        ? (isValidGuestId($_GET['guestId'] ?? null) ? $_GET['guestId'] : null)
        : null;

    if ($reporterUserId === null && $reporterGuestId === null) {
        Response::json(['error' => 'Identity required'], 401);
    }

    $targetUserId  = $_GET['target_user_id']  ?? null;
    $targetGuestId = $_GET['target_guest_id'] ?? null;

    if (empty($targetUserId) && empty($targetGuestId)) {
        Response::json(['error' => 'Target identity required'], 422);
    }

    $existing = findExistingUserReport(
        $pdo,
        $reporterUserId,
        $reporterGuestId,
        $targetUserId  ?: null,
        $targetGuestId ?: null
    );

    Response::json($existing
        ? ['reported' => true, 'existing_report' => $existing]
        : ['reported' => false]
    );
});

/**
 * Look up an existing user_report for the given (reporter, target) pair.
 * Returns [id, created_at, status] or null. Queries all statuses - one per pair forever.
 */
function findExistingUserReport(
    PDO $pdo,
    ?string $reporterUserId,
    ?string $reporterGuestId,
    ?string $targetUserId,
    ?string $targetGuestId
): ?array {
    $stmt = $pdo->prepare("
        SELECT id, created_at, status
          FROM user_reports
         WHERE (
                 (:ruid::text IS NOT NULL AND reporter_user_id  = :ruid) OR
                 (:rgid::text IS NOT NULL AND reporter_guest_id = :rgid)
               )
           AND (
                 (:tuid::text IS NOT NULL AND target_user_id  = :tuid) OR
                 (:tgid::text IS NOT NULL AND target_guest_id = :tgid)
               )
         ORDER BY created_at ASC
         LIMIT 1
    ");
    $stmt->execute([
        ':ruid' => $reporterUserId,
        ':rgid' => $reporterGuestId,
        ':tuid' => $targetUserId,
        ':tgid' => $targetGuestId,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    return [
        'id'         => (int) $row['id'],
        'created_at' => $row['created_at'],
        'status'     => $row['status'],
    ];
}

// ── POST /api/v1/blocks - block a user or guest ──────────────────────────────
//
// Body: { target_user_id?, target_guest_id?, target_nickname?, reason?, guestId? }
// Either target_user_id or target_guest_id required. Viewer is the registered
// user (preferred) or a guest passing guestId in the body.
//
// Side effects when both sides are registered users:
//   - any pending friend_request between the pair is set to 'cancelled'
//   - any user_friends rows between the pair are deleted
//
// Idempotent: re-blocking returns the existing row with 200 instead of 201.
$router->add('POST', '/api/v1/blocks', function () {
    $pdo  = Database::pdo();
    $body = Request::json() ?? [];

    $viewer         = AuthService::currentUser();
    $blockerUserId  = $viewer['id'] ?? null;
    $blockerGuestId = ($blockerUserId === null)
        ? (isValidGuestId($body['guestId'] ?? null) ? $body['guestId'] : null)
        : null;

    if ($blockerUserId === null && $blockerGuestId === null) {
        Response::json(['error' => 'Identity required'], 401);
    }

    enforceRateLimit('user_block', 30, 3600);

    $targetUserId   = $body['target_user_id']        ?: null;
    $targetGuestId  = $body['target_guest_id']       ?: null;
    $targetNickname = trim($body['target_nickname']  ?? '') ?: null;
    $reason         = trim($body['reason']           ?? '') ?: null;

    if (empty($targetUserId) && empty($targetGuestId)) {
        Response::json(['error' => 'Target identity required'], 422);
    }
    if (!empty($targetUserId)  && $targetUserId  === $blockerUserId)  {
        Response::json(['error' => 'Cannot block yourself'], 422);
    }
    if (!empty($targetGuestId) && $targetGuestId === $blockerGuestId) {
        Response::json(['error' => 'Cannot block yourself'], 422);
    }

    // Idempotent: surface existing row instead of creating a duplicate.
    $existing       = BlockRepository::find($blockerUserId, $blockerGuestId, $targetUserId ?: null, $targetGuestId ?: null);
    $alreadyBlocked = $existing !== null;
    $row = $alreadyBlocked
        ? $existing
        : BlockRepository::create(
            $blockerUserId,
            $blockerGuestId,
            $targetUserId  ?: null,
            $targetGuestId ?: null,
            $targetNickname,
            $reason
        );

    // Side-effects only on FIRST block (skip on idempotent re-block).
    // Restricted to user×user blocks because friend_requests + user_friends
    // are registered-user-only relations.
    if (!$alreadyBlocked && $blockerUserId !== null && !empty($targetUserId)) {
        $pdo->prepare("
            UPDATE friend_requests
               SET status = 'cancelled', updated_at = now()
             WHERE status = 'pending'
               AND ((sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?))
        ")->execute([$blockerUserId, $targetUserId, $targetUserId, $blockerUserId]);

        $pdo->prepare("DELETE FROM user_friends WHERE user_id = ? AND friend_id = ?")
            ->execute([$blockerUserId, $targetUserId]);
        $pdo->prepare("DELETE FROM user_friends WHERE user_id = ? AND friend_id = ?")
            ->execute([$targetUserId, $blockerUserId]);

        // Tell the blocked user's other devices that the friendship is gone.
        // We do NOT signal the block itself - Apple's mutual-invisibility model
        // means the blocked party should just see the friendship vanish.
        broadcastUserEventToWs($targetUserId, 'friendRemoved', ['userId' => $blockerUserId]);
    }

    if ($blockerUserId !== null) {
        AnalyticsService::capture('user_blocked', $blockerUserId, [
            'target_user_id'  => $targetUserId,
            'target_guest_id' => $targetGuestId,
            'idempotent'      => $alreadyBlocked,
        ]);
    }

    Response::json(['block' => $row], $alreadyBlocked ? 200 : 201);
});

// ── DELETE /api/v1/blocks/{id} - unblock by row id ───────────────────────────
$router->add('DELETE', '/api/v1/blocks/{id}', function (array $params) {
    $body  = Request::json() ?? [];

    $viewer         = AuthService::currentUser();
    $blockerUserId  = $viewer['id'] ?? null;
    $blockerGuestId = ($blockerUserId === null)
        ? (isValidGuestId($body['guestId'] ?? $_GET['guestId'] ?? null)
            ? ($body['guestId'] ?? $_GET['guestId'])
            : null)
        : null;

    if ($blockerUserId === null && $blockerGuestId === null) {
        Response::json(['error' => 'Identity required'], 401);
    }

    $id = (int) ($params['id'] ?? 0);
    if ($id <= 0) {
        Response::json(['error' => 'Invalid block id'], 400);
    }

    $deleted = BlockRepository::deleteById($id, $blockerUserId, $blockerGuestId);
    if (!$deleted) {
        Response::json(['error' => 'Not found'], 404);
    }

    if ($blockerUserId !== null) {
        AnalyticsService::capture('user_unblocked', $blockerUserId, ['block_id' => $id]);
    }

    Response::json(['ok' => true]);
});

// ── DELETE /api/v1/blocks - unblock by target identity ───────────────────────
//
// Body OR query: { target_user_id?, target_guest_id?, guestId? }
// Used when the client has the target's identity but not the row id (e.g. the
// "re-block from the same screen" path or the unblock confirm modal).
$router->add('DELETE', '/api/v1/blocks', function () {
    $body = Request::json() ?? [];

    $viewer         = AuthService::currentUser();
    $blockerUserId  = $viewer['id'] ?? null;
    $blockerGuestId = ($blockerUserId === null)
        ? (isValidGuestId($body['guestId'] ?? $_GET['guestId'] ?? null)
            ? ($body['guestId'] ?? $_GET['guestId'])
            : null)
        : null;

    if ($blockerUserId === null && $blockerGuestId === null) {
        Response::json(['error' => 'Identity required'], 401);
    }

    $targetUserId  = $body['target_user_id']  ?? $_GET['target_user_id']  ?? null;
    $targetGuestId = $body['target_guest_id'] ?? $_GET['target_guest_id'] ?? null;

    if (empty($targetUserId) && empty($targetGuestId)) {
        Response::json(['error' => 'Target identity required'], 422);
    }

    $deleted = BlockRepository::deleteByTarget(
        $blockerUserId,
        $blockerGuestId,
        $targetUserId  ?: null,
        $targetGuestId ?: null
    );
    if (!$deleted) {
        Response::json(['error' => 'Not blocked'], 404);
    }

    if ($blockerUserId !== null) {
        AnalyticsService::capture('user_unblocked', $blockerUserId, [
            'target_user_id'  => $targetUserId,
            'target_guest_id' => $targetGuestId,
        ]);
    }

    Response::json(['ok' => true]);
});

// ── GET /api/v1/users/me/blocks - list of blocks I've made ───────────────────
//
// Auth required (registered users only). Powers the Settings → Blocked Users
// management screen. Returns each row joined with the blocked user's display
// name and avatar (or target_nickname for guest blocks).
$router->add('GET', '/api/v1/users/me/blocks', function () {
    $viewer = AuthService::requireAuth();
    $rows   = BlockRepository::listOutgoing($viewer['id'], null);
    Response::json(['blocks' => $rows]);
});

// ── POST /api/v1/users/me/eula - accept the EULA (Apple G1.2) ────────────────
//
// Used by the mobile re-prompt modal: existing registered users (created
// before the moderation update shipped) get a blocking modal on next launch
// when their /auth/me response shows eula_accepted_at == null. Idempotent -
// re-calling preserves the original acceptance moment.
$router->add('POST', '/api/v1/users/me/eula', function () {
    $viewer = AuthService::requireAuth();
    $user   = UserRepository::acceptEula($viewer['id']);
    AnalyticsService::capture('eula_accepted', $viewer['id'], [
        'first_time' => $viewer['eula_accepted_at'] === null,
    ]);
    Response::json(['user' => AuthService::ownFields($user)]);
});

// ── Challenges (Défis) ───────────────────────────────────────────────────────
// Third primary entity alongside events + hangouts. Created by a local or
// explorer in a city, accepted by others, and validated by the creator when
// done. See ChallengeRepository for the data model. URLs use the bare hex form
// server-side (slug-id is a client-only concern, like events).

// GET /api/v1/channels/{channelId}/challenges
// Active (status='open') challenges for a city, most-recent first.
// Optional ?limit query (capped at 200 in the repository).
$router->add('GET', '/api/v1/channels/{channelId}/challenges', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }
    if (CityRepository::findById($channelId) === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $limit    = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
    $viewerId = AuthService::currentUser()['id'] ?? null;
    try {
        $challenges = ChallengeRepository::getByCity('city_' . $channelId, $limit, $viewerId);
        Response::json(['challenges' => $challenges]);
    } catch (\Throwable $e) {
        error_log('[challenges] GET list failed ch=' . $channelId . ': ' . $e->getMessage());
        Response::json(['challenges' => []], 200);
    }
});

// GET /api/v1/channels/{channelId}/challenges/validated
// Past (status='validated') challenges for a city - feeds the "See past
// challenges" CTA. Most-recently-validated first.
$router->add('GET', '/api/v1/channels/{channelId}/challenges/validated', function (array $params) {
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }
    if (CityRepository::findById($channelId) === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $limit    = isset($_GET['limit'])  ? (int) $_GET['limit']  : 30;
    $beforeTs = isset($_GET['before']) ? (int) $_GET['before'] : null;
    $viewerId = AuthService::currentUser()['id'] ?? null;
    try {
        $challenges = ChallengeRepository::getValidatedByCity('city_' . $channelId, $limit, $beforeTs, $viewerId);
        Response::json(['challenges' => $challenges]);
    } catch (\Throwable $e) {
        error_log('[challenges] GET validated failed ch=' . $channelId . ': ' . $e->getMessage());
        Response::json(['challenges' => []], 200);
    }
});

// POST /api/v1/channels/{channelId}/challenges
// GET /api/v1/challenges/inspiration?excludeChannelId={id}
// "Idea book" for the zero-challenge empty state: up to 3 open public
// challenges from the most-active OTHER city. Each card opens the real
// challenge (id returned) and shows a from->to flag pair for international
// ones; the card's button instead routes to LOCAL creation. Guest-readable;
// returns id/title/type/mode/country/target_country/creator. Bounded
// (LIMIT 3) + fully indexed. Empty payload -> the client renders nothing.
$router->add('GET', '/api/v1/challenges/inspiration', function () {
    $exclude = filter_var($_GET['excludeChannelId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $excludeCityId = $exclude === false ? '' : 'city_' . $exclude;
    try {
        Response::json(ChallengeRepository::getInspiration($excludeCityId));
    } catch (\Throwable $e) {
        error_log('[challenges] GET inspiration failed: ' . $e->getMessage());
        Response::json(['city' => null, 'cityId' => null, 'examples' => []], 200);
    }
});

// GET /api/v1/challenges/showcase?cityId=&limit=&before=&minStars=3
// Public "Success challenges" showcase: a GLOBAL (or ?cityId=N) feed of
// completed, well-rated (avg stars >= minStars, both parties rated) PUBLIC
// challenges - the discovery surface for a new app. Guest-readable. Cursor
// paginated by completion time via `before` (epoch of the last item).
$router->add('GET', '/api/v1/challenges/showcase', function () {
    $cityIdRaw = filter_var($_GET['cityId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $cityId    = $cityIdRaw === false ? null : 'city_' . $cityIdRaw;
    $limit     = isset($_GET['limit'])    ? (int) $_GET['limit']      : 30;
    $before    = isset($_GET['before'])   ? (int) $_GET['before']     : null;
    $minStars  = isset($_GET['minStars']) ? (float) $_GET['minStars'] : 3.0;

    // ?challengeId=<hex16> - the showcase card for ONE challenge (the World
    // "X won the challenge Y" line opens it). Drops the star floor to the
    // minimum: the caller already knows this challenge was won, so a modest
    // rating must not make the card un-openable. City / cursor are ignored -
    // an id is absolute. Still public-only (enforced in the repo).
    $challengeId = trim((string) ($_GET['challengeId'] ?? ''));
    if ($challengeId !== '') {
        if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
            Response::json(['error' => 'Invalid challengeId'], 400);
        }
        $cityId   = null;
        $before   = null;
        $limit    = 1;
        $minStars = 1.0;
    }

    try {
        $items = ChallengeRepository::getShowcase($cityId, $limit, $before, $minStars, $challengeId ?: null);
        Response::json(['items' => $items, 'hasMore' => count($items) >= max(1, min(50, $limit))]);
    } catch (\Throwable $e) {
        error_log('[challenges] GET showcase failed: ' . $e->getMessage());
        Response::json(['items' => [], 'hasMore' => false], 200);
    }
});

// GET /api/v1/challenges/examples - 3 real resolved challenges with a who-earned-
// what point breakdown, for the "See 3 real examples" teaching surface. Public.
$router->add('GET', '/api/v1/challenges/examples', function () {
    try {
        Response::json(['examples' => ChallengeRepository::getExamples(3)]);
    } catch (\Throwable $e) {
        error_log('[challenges] GET examples failed: ' . $e->getMessage());
        Response::json(['examples' => []], 200);
    }
});

/**
 * User challenge creation is retired (SPEC 9.10). Behind CHALLENGE_CREATION_CLOSED,
 * switched on when 1.8.0 ships: creating, restarting or relaunching a challenge
 * is refused with a sentence older apps show as is. Open challenges stay completable.
 */
function challengeCreationGate(): void
{
    if (AppConfig::challengeCreationClosed()) {
        Response::json(['error' => AppConfig::CHALLENGE_CLOSED_MESSAGE, 'code' => 'challenge_creation_closed'], 403);
    }
}

// Create a new challenge. Requires a registered account - guests may browse,
// accept, and chat but cannot author challenges (same rule as events).
// Rate-limit: 5 challenges per hour per city (challenges are persistent, so
// stricter than topics' 3/5min but more lenient than events' 1/day).
$router->add('POST', '/api/v1/channels/{channelId}/challenges', function (array $params) {
    challengeCreationGate();
    $channelId = filter_var($params['channelId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($channelId === false) {
        Response::json(['error' => 'Invalid channelId'], 400);
    }
    if (CityRepository::findById($channelId) === null) {
        Response::json(['error' => 'Channel not found'], 404);
    }

    $body = Request::json();
    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId         = $body['guestId']         ?? null;
    $title           = $body['title']           ?? null;
    $challengeType   = $body['challengeType']   ?? $body['type']     ?? null;
    $audience        = $body['audience']        ?? null;
    $nickname        = $body['nickname']        ?? null;
    // `maxParticipants` may still arrive from older clients - accept it
    // silently but ignore (the model is 1:1 now; column stays at DB default).
    $returnClause    = $body['returnClause']    ?? null;
    // International mode (PR2 schema reads). Optional everywhere - older
    // clients omit them and we default mode to 'local'.
    $mode               = $body['mode']               ?? 'local';
    $targetChannelIdRaw = $body['targetCityChannelId'] ?? null;
    $proofRequirements  = $body['proofRequirements']   ?? null;
    // Validation method. International is always 'photo_proof' (forced
    // below regardless of client input); local creators pick. Older
    // clients that don't send the field get 'meet' (the historical
    // default + the column DEFAULT).
    $validationMethod   = $body['validationMethod']    ?? null;
    // Visibility - older clients omit it; default 'public'. Only 'public' /
    // 'friends' accepted at create-time; 'private' is reachable only via
    // the mutual privacy_requests flow (PR #4) post-acceptance.
    $visibility         = $body['visibility']          ?? 'public';
    // Group model: every challenge is 'group' (Phase 5 retired the legacy
    // 1-to-1 format). A MEET carries a meet date (+ optional place), a
    // PHOTO-PROOF contest a submission deadline. Parsed/validated below.
    $format             = $body['format']     ?? 'group';
    $meetAt             = $body['meetAt']      ?? null;   // unix seconds
    $meetEndsAt         = $body['meetEndsAt']  ?? null;   // unix seconds (optional)
    $venue              = $body['venue']       ?? null;
    $venueLat           = $body['venueLat']    ?? null;
    $venueLng           = $body['venueLng']    ?? null;

    enforceRateLimit('challenge_create', 5, 3600, (string) $channelId);

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }
    if (empty($title) || !is_string($title)) {
        Response::json(['error' => 'title is required'], 400);
    }
    $title = mb_substr(trim(strip_tags($title)), 0, 100);
    if ($title === '') {
        Response::json(['error' => 'title must not be empty'], 400);
    }
    if (!in_array($challengeType, ChallengeRepository::allowedTypes(), true)) {
        Response::json(['error' => 'challengeType must be one of: ' . implode(', ', ChallengeRepository::allowedTypes())], 400);
    }
    if (!in_array($audience, ChallengeRepository::allowedAudiences(), true)) {
        Response::json(['error' => 'audience must be one of: ' . implode(', ', ChallengeRepository::allowedAudiences())], 400);
    }
    if (!in_array($mode, ChallengeRepository::ALLOWED_MODES, true)) {
        Response::json(['error' => 'mode must be one of: ' . implode(', ', ChallengeRepository::ALLOWED_MODES)], 400);
    }
    // International is locked to photo_proof - no UI choice + server
    // overrides whatever the client sent. Local creators pick; default
    // 'meet' preserves the historical IRL flow when the client omits
    // the field (older builds).
    if ($mode === 'international') {
        $validationMethod = 'photo_proof';
    } elseif ($validationMethod === null) {
        $validationMethod = 'meet';
    }
    if (!in_array($validationMethod, ChallengeRepository::ALLOWED_VALIDATION_METHODS, true)) {
        Response::json([
            'error' => 'validationMethod must be one of: ' . implode(', ', ChallengeRepository::ALLOWED_VALIDATION_METHODS),
        ], 400);
    }
    if (!in_array($visibility, ChallengeRepository::allowedVisibilitiesAtInput(), true)) {
        // 'private' explicitly excluded - the route surfaces a tailored message
        // so a future client doesn't waste cycles wondering why the flip fails.
        Response::json([
            'error' => "visibility must be 'public' or 'friends' at create-time; 'private' is reachable only via the mutual privacy flow",
            'code'  => 'visibility_invalid',
        ], 400);
    }
    if ($nickname !== null) {
        $nickname = mb_substr(trim(strip_tags((string) $nickname)), 0, 32) ?: null;
    }
    if ($returnClause !== null) {
        $returnClause = mb_substr(trim(strip_tags((string) $returnClause)), 0, 200);
    }
    if ($proofRequirements !== null) {
        $proofRequirements = mb_substr(trim(strip_tags((string) $proofRequirements)), 0, 300);
    }

    // Group challenge validation: a local MEET or a photo-proof contest, and it
    // MUST carry a meet date / deadline. Built into $groupOpts for create().
    if ($format !== 'group') {
        Response::json([
            'error' => "Only group challenges can be created (format must be 'group')",
            'code'  => 'legacy_retired',
        ], 400);
    }
    // MEET group = local + meet (needs a meet date; venue optional). PHOTO-PROOF
    // group = photo_proof (local or international); meet_at is the submission
    // DEADLINE and there's no venue (it's at a distance).
    $isGroupMeet  = $mode === 'local' && $validationMethod === 'meet';
    $isGroupPhoto = $validationMethod === 'photo_proof';
    if (!$isGroupMeet && !$isGroupPhoto) {
        Response::json(['error' => 'Group challenges must be a local meet or a photo-proof contest', 'code' => 'group_invalid'], 400);
    }
    $meetAtInt = filter_var($meetAt, FILTER_VALIDATE_INT);
    if ($meetAtInt === false || $meetAtInt < 946684800) { // sanity: after year 2000
        Response::json([
            'error' => $isGroupPhoto ? 'A submission deadline is required' : 'meetAt (unix seconds) is required for a group challenge',
            'code'  => 'meet_at_required',
        ], 400);
    }
    $venueStr = null;
    if ($isGroupMeet) {
        // Venue is OPTIONAL for a group meet - the creator can set just a
        // date and leave the exact place loose (pinned later in chat).
        // Normalize empty → null rather than rejecting the create.
        $venueStr = is_string($venue) ? mb_substr(trim(strip_tags($venue)), 0, 160) : '';
        if ($venueStr === '') $venueStr = null;
    }
    $meetEndsInt = filter_var($meetEndsAt, FILTER_VALIDATE_INT);
    $groupOpts = [
        'format'       => 'group',
        'meet_at'      => $meetAtInt,
        'meet_ends_at' => $meetEndsInt !== false ? $meetEndsInt : null,
        'venue'        => $venueStr,
        'venue_lat'    => ($isGroupMeet && is_numeric($venueLat)) ? (float) $venueLat : null,
        'venue_lng'    => ($isGroupMeet && is_numeric($venueLng)) ? (float) $venueLng : null,
    ];

    // Moderation gate - title + return clause + proof requirements all run
    // through the blocklist/regex check. First hit wins and the create is
    // refused with 422; we never leak the offending word so spammers don't
    // get a sneaky test loop. Server-side log captures the hit + field for
    // ops review.
    $modHit = ModerationService::checkBundle([
        'title'              => $title,
        'returnClause'       => $returnClause,
        'proofRequirements'  => $proofRequirements,
    ]);
    if ($modHit !== null) {
        error_log("[moderation] challenge create blocked field={$modHit['field']} reason={$modHit['reason']} hit={$modHit['hit']}");
        Response::json([
            'error' => 'Your text was flagged by moderation - please rephrase.',
            'code'  => 'moderation_blocked',
            'field' => $modHit['field'],
        ], 422);
    }

    // Resolve + validate target city channel for International mode. Client
    // sends the numeric channel id (matching the rest of the API surface);
    // we translate to the 'city_<id>' channels-row id stored on the row.
    // For Local, the field is ignored regardless of what's sent.
    $targetCityId = null;
    if ($mode === 'international' && $targetChannelIdRaw !== null && $targetChannelIdRaw !== '') {
        $tc = filter_var($targetChannelIdRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($tc === false) {
            Response::json(['error' => 'targetCityChannelId must be a positive integer'], 400);
        }
        if (CityRepository::findById($tc) === null) {
            Response::json(['error' => 'targetCityChannelId references an unknown city'], 400);
        }
        $targetCityId = 'city_' . $tc;
    }

    // Registered account required - mirrors event creation. Guests get a
    // 401 here (the web SPA + mobile both gate this at the UI layer too,
    // so this is defense in depth).
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    try {
        $challenge = ChallengeRepository::create(
            'city_' . $channelId,
            $guestId,
            $userId,
            $nickname,
            $title,
            $challengeType,
            $audience,
            $returnClause,
            $mode,
            $targetCityId,
            $proofRequirements,
            $visibility,
            $validationMethod,
            $groupOpts,
        );

        try {
            // Enrich the WS payload with the creator's nickname - the
            // challenge row itself doesn't carry it (created_by / guest_id
            // only), but the city-feed pill on web + mobile needs it for
            // "{name} défie les locaux : {title}". Falls back to a generic
            // placeholder if the client didn't pass one (rare guest path).
            $wsPayload = array_merge($challenge, ['nickname' => $nickname ?? 'Someone']);
            broadcastNewChallengeToWs($channelId, $wsPayload);

            // International mirroring: when a target city is set, the SAME
            // challenge surfaces in the target city's chat feed + NOW feed.
            // Reuses the existing broadcast - clients in the target room
            // listen on the same event name and inject the feed pill.
            // "Anywhere" challenges (target_city_id IS NULL) intentionally
            // do NOT fan out: per spec, origin-only with a future Discover
            // surface picking them up later.
            if ($mode === 'international' && $targetCityId !== null) {
                $targetChannelInt = (int) str_replace('city_', '', $targetCityId);
                if ($targetChannelInt > 0) {
                    broadcastNewChallengeToWs($targetChannelInt, $wsPayload);
                }
            }
        } catch (\Throwable $e) {
            error_log('[challenges] ws broadcast failed (non-fatal): ' . $e->getMessage());
        }

        // ── Score-celebration nudge to the creator ─────────────────────────
        // The +10 "challenge_created" reward fires synchronously via the DB
        // trigger inside create(), so /me/score-celebration already has a fresh
        // delta. Ping the creator's own room so the ScoreCelebrationLaunchGate
        // re-fetches and pops the "+10 points!" modal right after creating -
        // same user-room mechanism as rating/date/proof. Self-gating: if the
        // daily cap was already hit (no reward), the fetch returns 0 and no
        // modal shows.
        if ($userId !== null) {
            try {
                postToWs('/broadcast/user-event', [
                    'userId'  => $userId,
                    'event'   => 'challenge_created_self',
                    'payload' => ['challengeId' => $challenge['id']],
                ]);
            } catch (\Throwable $e) {
                error_log('[challenges] score-celebration nudge failed (non-fatal): ' . $e->getMessage());
            }
        }

        // ── Cross-city push fan-out (International with target_city_id) ─────
        // Notify users whose current_city_id matches the target city. Uses
        // NotificationRepository::notifyCityOnlineUsers which:
        //   - drops dormant accounts (no positive city signal in 30 days)
        //   - caps fan-out at CITY_PUSH_FANOUT_CAP per call
        //   - rate-limits per (recipient, city, type) - 10 min window so a
        //     re-create within minutes won't double-ping
        //   - localizes the title+body per recipient (NotificationI18n
        //     templates shipped in step 5)
        // Excludes the creator from their own push, and skipped entirely for
        // "anywhere" intl challenges (no target = no city to fan out to).
        try {
            if ($mode === 'international' && $targetCityId !== null) {
                // Origin city name (used by the {originCity} placeholder
                // in the localized push body). Lookup is cached in
                // CityRepository so this is cheap.
                $originCity = CityRepository::findById($channelId);
                $targetInt  = (int) str_replace('city_', '', $targetCityId);
                $targetCity = CityRepository::findById($targetInt);

                NotificationRepository::notifyCityOnlineUsers(
                    $targetCityId,
                    $userId, // exclude the creator
                    'challenge_international_target',
                    "New cross-city challenge",
                    'Someone in ' . (isset($originCity['name']) ? CityNames::short($originCity['name']) : 'another city')
                        . ' wants a taker in ' . (isset($targetCity['name']) ? CityNames::short($targetCity['name']) : 'your city'),
                    [
                        'challengeId'     => $challenge['id'],
                        'challengeTitle' => $challenge['title'] ?? '',
                        'challengeType'  => $challengeType,
                        'mode'           => 'international',
                        // Both city placeholders for NotificationI18n templates.
                        'cityName'       => $targetCity['name']  ?? '',
                        'originCityName' => $originCity['name'] ?? '',
                    ],
                );
            }
        } catch (\Throwable $e) {
            error_log('[challenges] intl fan-out push failed (non-fatal): ' . $e->getMessage());
        }

        // ── New-challenge push to the ORIGIN city ──────────────────────────
        // "New challenge in your city" - fired to city members (current_city_id)
        // who haven't opted out (new_challenge_push, default on). Public only;
        // registered creators only. Same fan-out cap + per-(recipient,city,type)
        // rate limit as new_event. The international TARGET push above is a
        // separate signal to a different city, so the two never double up.
        try {
            if ($userId !== null && ($challenge['visibility'] ?? 'public') === 'public') {
                $cityRow = CityRepository::findById($channelId);
                NotificationRepository::notifyCityOnlineUsers(
                    'city_' . $channelId,
                    $userId, // exclude the creator
                    'new_challenge',
                    'New challenge in ' . (isset($cityRow['name']) ? CityNames::short($cityRow['name']) : 'your city'),
                    $challenge['title'] ?? null,
                    [
                        'challengeId'    => $challenge['id'],
                        'challengeTitle' => $challenge['title'] ?? '',
                        'challengeType'  => $challengeType,
                        'cityName'       => $cityRow['name'] ?? '',
                    ],
                );
            }
        } catch (\Throwable $e) {
            error_log('[challenges] new_challenge city fan-out failed (non-fatal): ' . $e->getMessage());
        }

        AnalyticsService::defer('created_challenge', $userId ?? $guestId, [
            'challenge_id'   => $challenge['id'],
            'challenge_type' => $challengeType,
            'audience'       => $audience,
            'mode'           => $mode,
            // Resolved visibility - `create()` may have overridden the input
            // ('public' forced on international), so analytics reflects the
            // post-write state, not the body.
            'visibility'     => $challenge['visibility'] ?? 'public',
            'target_city_id' => $targetCityId,
            'city_id'        => $channelId,
            'is_guest'       => $userId === null,
        ]);

        Response::json($challenge, 201);
    } catch (\Throwable $e) {
        error_log('[challenges] POST create failed ch=' . $channelId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to create challenge'], 500);
    }
});

// GET /api/v1/challenges/{challengeId}
// Single challenge detail + city context for deep links.
$router->add('GET', '/api/v1/challenges/{challengeId}', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }

    // Visibility-aware: returns null when the viewer isn't entitled to see
    // this challenge (anon viewing a friends/private row, non-friend
    // viewing a friends row, third party viewing a private row). 404 is
    // the right surface - "doesn't exist" from the caller's POV.
    $viewerId  = AuthService::currentUser()['id'] ?? null;
    $challenge = ChallengeRepository::findById($challengeId, $viewerId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }

    $cityIntId = (int) substr($challenge['city_id'], 5);
    $city      = CityRepository::findById($cityIntId);

    // For International challenges with a target_city_id, also return the
    // target city's display info - used by the SSR prerender for the
    // dual-city meta title ("Paris → Tokyo · …") and the JSON-LD
    // recipientLocation node.
    $targetCity = null;
    if (!empty($challenge['target_city_id'])) {
        $targetIntId = (int) substr($challenge['target_city_id'], 5);
        $targetCity  = CityRepository::findById($targetIntId);
    }

    Response::json([
        'challenge'      => $challenge,
        'channelId'      => $cityIntId,
        'cityName'       => $city['name']     ?? null,
        'country'        => $city['country']  ?? null,
        'timezone'       => $city['timezone'] ?? 'UTC',
        'targetCityName' => $targetCity['name']    ?? null,
        'targetCountry'  => $targetCity['country'] ?? null,
    ]);
});

// PUT /api/v1/challenges/{challengeId}
// Owner-gated edit of title / type / audience. Status is NOT editable here -
// use POST /validate to flip open → validated.
$router->add('PUT', '/api/v1/challenges/{challengeId}', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }

    $body = Request::json();
    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId         = $body['guestId']         ?? null;
    $title           = $body['title']           ?? null;
    $challengeType   = $body['challengeType']   ?? $body['type'] ?? null;
    $audience        = $body['audience']        ?? null;
    // `maxParticipants` silently accepted but ignored (1:1 model).
    $returnClause    = $body['returnClause']    ?? null;
    // International edit-time fields. The repo ignores them on local rows
    // (resolved from the DB row's mode). target_city_id can be re-targeted;
    // proof requirements can be revised. Mode itself is NOT editable here.
    $targetChannelIdRaw = $body['targetCityChannelId'] ?? null;
    $proofRequirements  = $body['proofRequirements']   ?? null;
    // Visibility - optional on edit. null = "don't change". Only 'public'
    // and 'friends' accepted; 'private' is reachable only via the mutual
    // privacy_requests flow. The repo also forces 'public' on International.
    $visibilityRaw      = $body['visibility']          ?? null;
    // Validation method - optional on edit (LOCAL rows: meet ⇄ photo_proof,
    // which swaps the pipeline). null = don't change; the repo forces
    // 'photo_proof' on International.
    $validationMethod   = $body['validationMethod']    ?? null;
    if ($validationMethod !== null && !in_array($validationMethod, ['meet', 'photo_proof'], true)) {
        Response::json(['error' => "validationMethod must be 'meet' or 'photo_proof'"], 400);
    }

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }
    if (empty($title) || !is_string($title)) {
        Response::json(['error' => 'title is required'], 400);
    }
    $title = mb_substr(trim(strip_tags($title)), 0, 100);
    if ($title === '') {
        Response::json(['error' => 'title must not be empty'], 400);
    }
    if (!in_array($challengeType, ChallengeRepository::allowedTypes(), true)) {
        Response::json(['error' => 'challengeType invalid'], 400);
    }
    if (!in_array($audience, ChallengeRepository::allowedAudiences(), true)) {
        Response::json(['error' => 'audience invalid'], 400);
    }
    if ($returnClause !== null) {
        $returnClause = mb_substr(trim(strip_tags((string) $returnClause)), 0, 200);
    }
    if ($proofRequirements !== null) {
        $proofRequirements = mb_substr(trim(strip_tags((string) $proofRequirements)), 0, 300);
    }
    if ($visibilityRaw !== null && !in_array($visibilityRaw, ChallengeRepository::allowedVisibilitiesAtInput(), true)) {
        // Mirror the POST error so an admin tool wiring up edit knows why
        // a 'private' attempt fails.
        Response::json([
            'error' => "visibility must be 'public' or 'friends' on edit; 'private' is reachable only via the mutual privacy flow",
            'code'  => 'visibility_invalid',
        ], 400);
    }

    // Moderation gate - same shape as the create path.
    $modHitEdit = ModerationService::checkBundle([
        'title'              => $title,
        'returnClause'       => $returnClause,
        'proofRequirements'  => $proofRequirements,
    ]);
    if ($modHitEdit !== null) {
        error_log("[moderation] challenge edit blocked challengeId={$challengeId} field={$modHitEdit['field']} reason={$modHitEdit['reason']} hit={$modHitEdit['hit']}");
        Response::json([
            'error' => 'Your text was flagged by moderation - please rephrase.',
            'code'  => 'moderation_blocked',
            'field' => $modHitEdit['field'],
        ], 422);
    }

    // Optional target-city change. Validated only if the row is actually
    // international (the repo will ignore the field for local rows). We
    // can't see the row's mode here without an extra read; validate the
    // format anyway so a bad client value 400s rather than silently
    // bypasses on local.
    $targetCityId = null;
    if ($targetChannelIdRaw !== null && $targetChannelIdRaw !== '') {
        $tc = filter_var($targetChannelIdRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($tc === false) {
            Response::json(['error' => 'targetCityChannelId must be a positive integer'], 400);
        }
        if (CityRepository::findById($tc) === null) {
            Response::json(['error' => 'targetCityChannelId references an unknown city'], 400);
        }
        $targetCityId = 'city_' . $tc;
    }

    $userId  = AuthService::currentUser()['id'] ?? null;
    $updated = ChallengeRepository::update(
        $challengeId, $guestId, $userId,
        $title, $challengeType, $audience,
        $returnClause,
        $targetCityId,
        $proofRequirements,
        $visibilityRaw,
        $validationMethod,
    );
    if ($updated === null) {
        Response::json(['error' => 'Challenge not found or you are not the creator'], 403);
    }

    // Live-update anyone viewing the challenge (the detail page swaps the
    // pipeline when validation_method changes meet ⇄ photo_proof) without a
    // refetch. Non-fatal. Broadcast to the origin city's room (same target as
    // the validate broadcast); the detail page listens on 'challenge_updated'.
    try {
        $cityIntId = (int) substr($updated['city_id'] ?? '', 5);
        if ($cityIntId > 0) {
            broadcastChallengeUpdatedToWs($cityIntId, $updated);
        }
    } catch (\Throwable $e) {
        error_log('[challenges] ws update broadcast failed (non-fatal): ' . $e->getMessage());
    }

    Response::json($updated);
});

// DELETE /api/v1/challenges/{challengeId}
// Owner-gated soft-delete (channels.status='deleted').
$router->add('DELETE', '/api/v1/challenges/{challengeId}', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }

    $body    = Request::json();
    $guestId = $body['guestId'] ?? null;
    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    $userId  = AuthService::currentUser()['id'] ?? null;
    $deleted = ChallengeRepository::delete($challengeId, $guestId, $userId);
    if (!$deleted) {
        Response::json(['error' => 'Challenge not found or you are not the creator'], 403);
    }

    Response::json(['ok' => true]);
});

// POST /api/v1/challenges/{challengeId}/validate
// Creator flips status: 'open' → 'validated'. Idempotent. Fans out a push
// notification to every other registered participant ("X validated the
// challenge"). Broadcasts a city-room WS event so live feeds drop the bubble
// from the active list without a refetch.
$router->add('POST', '/api/v1/challenges/{challengeId}/validate', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }

    $body    = Request::json();
    $guestId = $body['guestId'] ?? null;
    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    $currentUser = AuthService::currentUser();
    $userId      = $currentUser['id'] ?? null;
    $updated     = ChallengeRepository::validate($challengeId, $guestId, $userId);
    if ($updated === null) {
        Response::json(['error' => 'Challenge not found or you are not the creator'], 403);
    }

    // Fan-out notification to participants (creator excluded).
    try {
        $creatorName = $currentUser['display_name'] ?? 'Someone';
        NotificationRepository::notifyChallengeParticipants(
            $challengeId,
            $userId,                  // exclude the creator
            'challenge_validated',
            "Challenge validated",
            "{$creatorName} validated \"{$updated['title']}\"",
            [
                'challengeId' => $challengeId,
                'senderUserId' => $userId,
                'senderName'  => $creatorName,
                'title'       => $updated['title'],
            ],
        );
    } catch (\Throwable $e) {
        error_log('[challenges] validate notif fanout failed (non-fatal): ' . $e->getMessage());
    }

    // Live update so the feed flips the badge without a refetch + injects
    // a "Challenge done!" pill into the city chat. Enriched with the
    // creator's display name (same fallback as the create broadcast).
    try {
        $cityIntId = (int) substr($updated['city_id'], 5);
        broadcastChallengeValidatedToWs(
            $cityIntId,
            array_merge($updated, ['nickname' => $creatorName ?? 'Someone']),
        );
    } catch (\Throwable $e) {
        error_log('[challenges] ws validate broadcast failed (non-fatal): ' . $e->getMessage());
    }

    AnalyticsService::defer('validated_challenge', $userId ?? $guestId, [
        'challenge_id' => $challengeId,
    ]);

    Response::json($updated);
});

// POST /api/v1/challenges/{challengeId}/unvalidate
// Creator flips status back: 'validated' → 'open'. Used when they tapped the
// status CTA by mistake. No notifications (silent undo). Broadcasts the WS
// event so live feeds + open detail screens flip back without a refetch.
$router->add('POST', '/api/v1/challenges/{challengeId}/unvalidate', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }

    $body    = Request::json();
    $guestId = $body['guestId'] ?? null;
    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    $currentUser = AuthService::currentUser();
    $userId      = $currentUser['id'] ?? null;
    $updated     = ChallengeRepository::unvalidate($challengeId, $guestId, $userId);
    if ($updated === null) {
        Response::json(['error' => 'Challenge not found or you are not the creator'], 403);
    }

    try {
        $cityIntId = (int) substr($updated['city_id'], 5);
        broadcastChallengeUnvalidatedToWs(
            $cityIntId,
            array_merge($updated, ['nickname' => $currentUser['display_name'] ?? 'Someone']),
        );
    } catch (\Throwable $e) {
        error_log('[challenges] ws unvalidate broadcast failed (non-fatal): ' . $e->getMessage());
    }

    Response::json($updated);
});

// POST /api/v1/challenges/{challengeId}/join
// Explicit join - instant, registered-only, idempotent. Refused on kick,
// closed_to_new_joins, or visibility scope (the read gate catches the latter
// via findById). Returns the updated count + isIn=true so the client can
// flip to the participant view in one round-trip.
$router->add('POST', '/api/v1/challenges/{challengeId}/join', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    $challenge = ChallengeRepository::findById($challengeId, $userId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    if (ChallengeParticipantRepository::isKicked($challengeId, $userId)) {
        Response::json(['error' => "You can't join - you've been removed from this challenge.", 'code' => 'kicked'], 403);
    }
    if (!empty($challenge['closed_to_new_joins'])) {
        Response::json(['error' => 'This challenge is closed to new joins.', 'code' => 'closed_to_new_joins'], 403);
    }
    enforceRateLimit('challenge_join', 30, 300, $challengeId);

    ChallengeParticipantRepository::join($challengeId, $userId);
    $count = ChallengeParticipantRepository::countForChannel($challengeId);
    AnalyticsService::defer('joined_challenge', $userId, ['challenge_id' => $challengeId]);

    Response::json(['count' => $count, 'isIn' => true]);
});

// DELETE /api/v1/challenges/{challengeId}/participants/me
// Caller leaves the channel. No notifications, no penalty. The creator
// can't "leave" their own challenge - they delete it instead, which is a
// different endpoint.
$router->add('DELETE', '/api/v1/challenges/{challengeId}/participants/me', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    if (($challenge['created_by'] ?? null) === $userId) {
        Response::json([
            'error' => "You're the creator - delete the challenge instead of leaving.",
            'code'  => 'cant_leave_own_challenge',
        ], 422);
    }

    $removed = ChallengeParticipantRepository::leave($challengeId, $userId);
    $count   = ChallengeParticipantRepository::countForChannel($challengeId);
    Response::json(['ok' => true, 'isIn' => false, 'removed' => $removed, 'count' => $count]);
});

// POST /api/v1/challenges/{challengeId}/participants/{userId}/kick
// Remove a participant + ban re-join. Creator OR active acceptor only.
// Creator can never be kicked (the repo refuses). Optional { reason } in
// body - server-side log only, not surfaced to the kicked user beyond a
// generic "removed" notification.
$router->add('POST', '/api/v1/challenges/{challengeId}/participants/{userId}/kick', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    $targetId    = $params['userId']      ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    if (!preg_match('/^[a-f0-9]{32}$/', $targetId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }
    $authUser  = AuthService::requireAuth();
    $callerId  = $authUser['id'];

    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }

    // Authority: creator OR active (non-rejected) acceptor.
    $isCreator   = ($challenge['created_by'] ?? null) === $callerId;
    $acceptance  = ChallengeAcceptanceRepository::findExisting($challengeId, $callerId);
    $isActiveTaker = $acceptance !== null && ($acceptance['phase'] ?? null) !== 'rejected';
    if (!$isCreator && !$isActiveTaker) {
        Response::json(['error' => 'Creator or current taker only.', 'code' => 'not_authorized'], 403);
    }
    if ($targetId === $callerId) {
        Response::json(['error' => "You can't kick yourself - leave instead.", 'code' => 'cant_kick_self'], 422);
    }

    $body   = Request::json();
    $reason = is_array($body) && isset($body['reason']) && is_string($body['reason'])
        ? mb_substr(trim($body['reason']), 0, 200) : null;

    $ok = ChallengeParticipantRepository::kick($challengeId, $targetId, $callerId, $reason ?: null);
    if (!$ok) {
        Response::json(['error' => "Can't kick the creator.", 'code' => 'cant_kick_creator'], 422);
    }

    error_log("[challenges] kick challenge={$challengeId} target={$targetId} by={$callerId} reason=" . ($reason ?? '-'));
    Response::json(['ok' => true]);
});

// POST /api/v1/challenges/{challengeId}/visibility
// Creator-only flip between 'public', 'friends', and 'private'.
// International rows are forced 'public' regardless (the repo's
// setVisibility refuses to write a non-public value on
// mode='international').
//
// Flipping TO 'private' also closes the challenge to new joins in the
// same transaction - private logically means "no random spectators",
// and the existing visibilityWhereClause already hides the row from
// non-creator/non-acceptor viewers. Flipping AWAY from private leaves
// closed_to_new_joins alone; the creator can re-open joins explicitly
// from the close-to-new-joins endpoint.
$router->add('POST', '/api/v1/challenges/{challengeId}/visibility', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser  = AuthService::requireAuth();
    $userId    = $authUser['id'];
    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    if (($challenge['created_by'] ?? null) !== $userId) {
        Response::json(['error' => 'Creator-only', 'code' => 'not_creator'], 403);
    }
    if (($challenge['mode'] ?? 'local') === 'international') {
        Response::json(['error' => 'International challenges are always public', 'code' => 'intl_locked'], 422);
    }

    $body = Request::json();
    $viz  = is_array($body) ? ($body['visibility'] ?? null) : null;
    if (!in_array($viz, ['public', 'friends', 'private'], true)) {
        Response::json([
            'error' => "visibility must be 'public', 'friends', or 'private'",
            'code'  => 'invalid_visibility',
        ], 400);
    }
    ChallengeRepository::setVisibility($challengeId, $viz);

    // Going private → also close to new joins. Read gates already hide
    // the row from non-participants; closing joins blocks anyone who
    // happens to know the link from registering as a spectator.
    $closedNow = (bool) ($challenge['closed_to_new_joins'] ?? false);
    if ($viz === 'private' && !$closedNow) {
        Database::pdo()->prepare("
            UPDATE channel_challenges SET closed_to_new_joins = TRUE, updated_at = now()
            WHERE channel_id = ?
        ")->execute([$challengeId]);
        $closedNow = true;
    }

    Response::json(['ok' => true, 'visibility' => $viz, 'closed_to_new_joins' => $closedNow]);
});

// POST /api/v1/challenges/{challengeId}/close-to-new-joins
// Creator-only toggle. Body { closed: bool } - when true, /join refuses
// new participants. Existing participants stay.
$router->add('POST', '/api/v1/challenges/{challengeId}/close-to-new-joins', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser  = AuthService::requireAuth();
    $userId    = $authUser['id'];
    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    if (($challenge['created_by'] ?? null) !== $userId) {
        Response::json(['error' => 'Creator-only', 'code' => 'not_creator'], 403);
    }

    $body   = Request::json();
    $closed = is_array($body) ? (bool) ($body['closed'] ?? true) : true;

    Database::pdo()->prepare("
        UPDATE channel_challenges SET closed_to_new_joins = ?, updated_at = now()
        WHERE channel_id = ?
    ")->execute([$closed ? 1 : 0, $challengeId]);

    Response::json(['ok' => true, 'closed_to_new_joins' => $closed]);
});

// POST /api/v1/challenges/{challengeId}/notification-preference
// Per-participant preference: 'milestones' (default), 'all', or 'off'.
// Caller must be a participant (the row to update exists for them).
$router->add('POST', '/api/v1/challenges/{challengeId}/notification-preference', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    $body = Request::json();
    $pref = is_array($body) ? ($body['preference'] ?? null) : null;
    if (!in_array($pref, ChallengeParticipantRepository::ALLOWED_NOTIFICATION_PREFERENCES, true)) {
        Response::json([
            'error' => "preference must be one of: " . implode(', ', ChallengeParticipantRepository::ALLOWED_NOTIFICATION_PREFERENCES),
            'code'  => 'invalid_preference',
        ], 400);
    }
    // Gate on involvement: creator / active acceptor / explicit joiner, OR
    // anyone who has talked in this channel (public challenges let people chat
    // without a join row - they get the pushes, so they can mute them too).
    // The repo UPSERT below materializes a participant row for implicit
    // members, so without this guard any authed user could silently "join" by
    // toggling notifications.
    if (!ChallengeParticipantRepository::isParticipant($challengeId, $userId)
        && !ChallengeParticipantRepository::hasPostedInChannel($challengeId, $userId)) {
        Response::json(['error' => 'Not a participant - join the challenge first.', 'code' => 'not_participant'], 403);
    }
    $ok = ChallengeParticipantRepository::setNotificationPreference($challengeId, $userId, $pref);
    if (!$ok) {
        Response::json(['error' => 'Could not save preference', 'code' => 'save_failed'], 500);
    }
    Response::json(['ok' => true, 'preference' => $pref]);
});

// GET /api/v1/challenges/{challengeId}/participants/me
// Cheap "am I in?" probe used by the detail page to decide whether to render
// the public hero or the participant chat. Returns the caller's
// participant + notification state.
$router->add('GET', '/api/v1/challenges/{challengeId}/participants/me', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $userId = AuthService::currentUser()['id'] ?? null;
    if ($userId === null) {
        Response::json(['isIn' => false, 'reason' => 'anon']);
    }
    $isIn = ChallengeParticipantRepository::isParticipant($challengeId, $userId);
    // canSubscribe = who the challenge_message push fan-out reaches, i.e. the
    // people the notifications pill must be visible to. Wider than isIn: on a
    // public challenge you can chat without a join row, and talking here
    // subscribes you. isIn still drives channel access / the Join CTA.
    $canSubscribe = $isIn || ChallengeParticipantRepository::hasPostedInChannel($challengeId, $userId);
    Response::json([
        'isIn'                 => $isIn,
        'canSubscribe'         => $canSubscribe,
        'isKicked'             => ChallengeParticipantRepository::isKicked($challengeId, $userId),
        'notificationPreference' => $canSubscribe
            ? ChallengeParticipantRepository::getNotificationPreference($challengeId, $userId)
            : null,
    ]);
});

// POST /api/v1/challenges/{challengeId}/validate-presence  (Phase 3, GROUP only)
// The challenger validates who showed up at the group meet. Body:
//   { presentUserIds: [userId, ...] }
// Each joined taker → 'present' (in the list) or 'absent'. Present takers earn
// +40; the challenger earns +10 base + 5 per validated head (DB trigger fires on
// the phase→'present' transition). The challenge is then marked validated and
// leaves the active feed. One-shot (refused once already validated).
$router->add('POST', '/api/v1/challenges/{challengeId}/validate-presence', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    if (($challenge['created_by'] ?? null) !== $userId) {
        Response::json(['error' => 'Only the challenger can validate presence', 'code' => 'not_creator'], 403);
    }
    if (($challenge['challenge_format'] ?? 'legacy') !== 'group') {
        Response::json(['error' => 'Not a group challenge', 'code' => 'not_group'], 422);
    }
    if (($challenge['status'] ?? 'open') !== 'open') {
        Response::json(['error' => 'This challenge has already been validated', 'code' => 'already_validated'], 409);
    }
    // The challenger can only validate (and rate) AFTER the meet's start time -
    // before that the meet hasn't happened, so there's nothing to validate.
    $meetAt = isset($challenge['meet_at']) ? (int) $challenge['meet_at'] : 0;
    if ($meetAt > 0 && time() < $meetAt) {
        Response::json([
            'error' => 'You can validate once the meet has started.',
            'code'  => 'meet_not_started',
            'meetAt' => $meetAt,
        ], 422);
    }

    $body       = Request::json();
    $presentIds = is_array($body) ? ($body['presentUserIds'] ?? []) : [];
    if (!is_array($presentIds)) {
        Response::json(['error' => 'presentUserIds must be an array'], 400);
    }
    // Optional 1-5 star rating of the meet (new clients require it; the live
    // old build sends none → null, so this stays backward-compatible).
    $rating = filter_var(
        is_array($body) ? ($body['rating'] ?? null) : null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 5]],
    );
    $hostRating = $rating === false ? null : $rating;

    try {
        $presentNow = ChallengeAcceptanceRepository::validatePresence($challengeId, $presentIds);
    } catch (\Throwable $e) {
        error_log('[challenges] validate-presence failed ch=' . $challengeId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to validate presence'], 500);
    }

    // Mark the challenge done → leaves the active feed into the past archive.
    try {
        Database::pdo()->prepare("
            UPDATE channel_challenges
            SET status = 'validated', validated_at = COALESCE(validated_at, now()),
                host_rating = COALESCE(?, host_rating), updated_at = now()
            WHERE channel_id = ?
        ")->execute([$hostRating, $challengeId]);
    } catch (\Throwable $e) {
        error_log('[challenges] validate-presence mark-validated failed (non-fatal): ' . $e->getMessage());
    }

    // Rewards fired inline (trigger). Recalc ranks for the challenger + every
    // validated taker, and ping each one's score-celebration gate (it already
    // refetches on challenge_accepted → the +40 / +host popin lands live).
    foreach (array_merge([$userId], $presentNow) as $uid) {
        if (empty($uid)) continue;
        try { MonthlyRankService::recalcAfterScoreChange($uid); } catch (\Throwable $e) {}
        try {
            broadcastChallengeAcceptedToWs($uid, ['challengeId' => $challengeId, 'challenge' => ['id' => $challengeId]]);
        } catch (\Throwable $e) {}
    }

    // ── Reveal fan-out: a notification (push + bell + modal data) to present +
    // absent takers + the host. Present/host were WS-pinged above; absentees get
    // their ping here so their reveal gate refetches live. ──
    try {
        $pdoR         = Database::pdo();
        $basePts      = (int) ($pdoR->query("SELECT points FROM score_rules WHERE kind='present_host_base' AND role='challenger'")->fetchColumn() ?: 10);
        $perHead      = (int) ($pdoR->query("SELECT points FROM score_rules WHERE kind='present_host' AND role='challenger'")->fetchColumn() ?: 5);
        $presentPts   = (int) ($pdoR->query("SELECT points FROM score_rules WHERE kind='present' AND role='taker'")->fetchColumn() ?: 40);
        $presentCount = count($presentNow);
        $hostPoints   = $basePts + $perHead * $presentCount;
        $challengerName = $authUser['display_name'] ?? 'The challenger';

        $allStmt = $pdoR->prepare("
            SELECT DISTINCT acceptor_user_id AS user_id FROM challenge_acceptances
            WHERE challenge_id = ? AND acceptor_user_id IS NOT NULL AND phase <> 'rejected'
        ");
        $allStmt->execute([$challengeId]);
        $allTakers  = $allStmt->fetchAll(\PDO::FETCH_COLUMN);
        $presentSet = array_flip($presentNow);

        foreach ($allTakers as $tid) {
            $isPresent = isset($presentSet[$tid]);
            try {
                NotificationRepository::notifyGroupResult($tid, $challengeId, 'meet', $challengerName, [
                    'format'           => 'meet',
                    'myRole'           => $isPresent ? 'present' : 'absent',
                    'myPoints'         => $isPresent ? $presentPts : 0,
                    'winnerUserId'     => null,
                    'winnerName'       => null,
                    'winnerPhotoUrl'   => null,
                    'participantCount' => $presentCount,
                    'challengeTitle'   => $challenge['title'] ?? '',
                ]);
            } catch (\Throwable $e) {}
            if (!$isPresent) {
                try { broadcastChallengeAcceptedToWs($tid, ['challengeId' => $challengeId, 'challenge' => ['id' => $challengeId]]); } catch (\Throwable $e) {}
            }
        }
        try {
            NotificationRepository::notifyGroupResult($userId, $challengeId, 'meet', $challengerName, [
                'format'           => 'meet',
                'myRole'           => 'host',
                'myPoints'         => $hostPoints,
                'winnerUserId'     => null, 'winnerName' => null, 'winnerPhotoUrl' => null,
                'participantCount' => $presentCount,
                'challengeTitle'   => $challenge['title'] ?? '',
                'hostBreakdown'    => ['base' => $basePts, 'perHead' => $perHead, 'heads' => $presentCount],
            ], false); // host = actor → modal directly, no push
            // Re-ping the host AFTER their reveal row exists so the gate's
            // refetch finds it and pops the modal immediately (the first-loop
            // ping above raced ahead of this insert).
            try { broadcastChallengeAcceptedToWs($userId, ['challengeId' => $challengeId, 'challenge' => ['id' => $challengeId]]); } catch (\Throwable $e) {}
        } catch (\Throwable $e) {}
    } catch (\Throwable $e) {
        error_log('[challenges] validate-presence reveal fan-out failed (non-fatal): ' . $e->getMessage());
    }

    // Feed/state: tell the city the challenge is validated (drops to archive).
    try {
        $cityChannelId = (int) substr((string) ($challenge['city_id'] ?? 'city_0'), 5);
        broadcastChallengeValidatedToWs($cityChannelId, $challenge);
    } catch (\Throwable $e) {
        error_log('[challenges] validate-presence validated broadcast failed (non-fatal): ' . $e->getMessage());
    }

    Response::json([
        'ok'            => true,
        'present_count' => count($presentNow),
        'present_ids'   => $presentNow,
    ]);
});

// POST /api/v1/challenges/{challengeId}/host-rating  (GROUP, challenger-only)
// The challenger rates how the challenge went (1-5 stars + optional note). For
// MEET this is captured in the validate sheet; for PHOTO-PROOF there's no sheet,
// so the reveal modal posts here after the winner is picked. Idempotent - a
// re-post just updates. Drives the showcase star + comment.
$router->add('POST', '/api/v1/challenges/{challengeId}/host-rating', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    if (($challenge['created_by'] ?? null) !== $userId) {
        Response::json(['error' => 'Only the challenger can rate', 'code' => 'not_creator'], 403);
    }
    if (($challenge['challenge_format'] ?? 'legacy') !== 'group') {
        Response::json(['error' => 'Not a group challenge', 'code' => 'not_group'], 422);
    }

    $body  = Request::json();
    $stars = filter_var(
        is_array($body) ? ($body['stars'] ?? null) : null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 5]],
    );
    if ($stars === false) {
        Response::json(['error' => 'stars must be an integer between 1 and 5'], 400);
    }
    $comment = is_array($body) && isset($body['comment']) && is_string($body['comment'])
        ? mb_substr(trim(strip_tags($body['comment'])), 0, 500) : null;
    if ($comment === '') $comment = null;
    if ($comment !== null) {
        $modHit = ModerationService::checkBundle(['comment' => $comment]);
        if ($modHit !== null) {
            error_log("[moderation] host-rating blocked ch={$challengeId} reason={$modHit['reason']}");
            Response::json(['error' => 'Your note was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked', 'field' => 'comment'], 422);
        }
    }

    try {
        Database::pdo()->prepare("
            UPDATE channel_challenges
            SET host_rating = ?, host_comment = COALESCE(?, host_comment), updated_at = now()
            WHERE channel_id = ?
        ")->execute([$stars, $comment, $challengeId]);
    } catch (\Throwable $e) {
        error_log('[challenges] host-rating failed ch=' . $challengeId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to save rating'], 500);
    }

    Response::json(['ok' => true]);
});

// POST /api/v1/challenges/{challengeId}/taker-rating  (taker-only)
// Mirror of host-rating from the TAKER's side: the taker rates the challenge
// (1-5 stars + optional note) from the celebration/reveal modal. Stored on the
// caller's own acceptance row so each taker rates their own take. Idempotent.
$router->add('POST', '/api/v1/challenges/{challengeId}/taker-rating', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    // Caller's most recent non-rejected acceptance for this challenge.
    $accStmt = Database::pdo()->prepare("
        SELECT id FROM challenge_acceptances
        WHERE challenge_id = ? AND acceptor_user_id = ? AND phase <> 'rejected'
        ORDER BY created_at DESC LIMIT 1
    ");
    $accStmt->execute([$challengeId, $userId]);
    $acceptanceId = $accStmt->fetchColumn();
    if (!$acceptanceId) {
        Response::json(['error' => 'You are not a taker of this challenge', 'code' => 'not_taker'], 403);
    }

    $body  = Request::json();
    $stars = filter_var(
        is_array($body) ? ($body['stars'] ?? null) : null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 5]],
    );
    if ($stars === false) {
        Response::json(['error' => 'stars must be an integer between 1 and 5'], 400);
    }
    $comment = is_array($body) && isset($body['comment']) && is_string($body['comment'])
        ? mb_substr(trim(strip_tags($body['comment'])), 0, 500) : null;
    if ($comment === '') $comment = null;
    if ($comment !== null) {
        $modHit = ModerationService::checkBundle(['comment' => $comment]);
        if ($modHit !== null) {
            error_log("[moderation] taker-rating blocked ch={$challengeId} reason={$modHit['reason']}");
            Response::json(['error' => 'Your note was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked', 'field' => 'comment'], 422);
        }
    }

    try {
        Database::pdo()->prepare("
            UPDATE challenge_acceptances
            SET taker_rating = ?, taker_comment = COALESCE(?, taker_comment), updated_at = now()
            WHERE id = ?
        ")->execute([$stars, $comment, $acceptanceId]);
    } catch (\Throwable $e) {
        error_log('[challenges] taker-rating failed ch=' . $challengeId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to save rating'], 500);
    }

    Response::json(['ok' => true]);
});

// GET /api/v1/challenges/{challengeId}/submissions  (GROUP photo-proof)
// Every submitter's latest photo + who they are, plus the winner (if picked).
// Readable by anyone who can see the challenge - this is the in-channel gallery
// (everyone sees the photos) AND the challenger's winner picker.
$router->add('GET', '/api/v1/challenges/{challengeId}/submissions', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser  = AuthService::requireAuth();
    // Visibility-checked: friends/private rows the viewer can't see → 404.
    $challenge = ChallengeRepository::findById($challengeId, $authUser['id']);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    $isPhoto = ($challenge['validation_method'] ?? 'meet') === 'photo_proof' || ($challenge['mode'] ?? 'local') === 'international';
    if (($challenge['challenge_format'] ?? 'legacy') !== 'group' || !$isPhoto) {
        Response::json(['submissions' => [], 'winnerUserId' => null]);
        return;
    }
    $pdo = Database::pdo();
    $w   = $pdo->prepare("SELECT user_id FROM score_events WHERE challenge_id = ? AND kind = 'winner' LIMIT 1");
    $w->execute([$challengeId]);
    $winnerUserId = $w->fetchColumn() ?: null;
    Response::json([
        'submissions'  => ChallengeProofRepository::listGroupSubmissions($challengeId),
        'winnerUserId' => $winnerUserId,
    ]);
});

// POST /api/v1/challenges/{challengeId}/pick-winner  (Phase P3, GROUP photo-proof)
// The challenger designates the best photo. Body: { winnerUserId }. The winner
// earns +40; the challenge is marked validated. One winner per challenge. Works
// even after the auto-close cron (the challenger can release the bonus late).
$router->add('POST', '/api/v1/challenges/{challengeId}/pick-winner', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    if (($challenge['created_by'] ?? null) !== $userId) {
        Response::json(['error' => 'Only the challenger can pick the winner', 'code' => 'not_creator'], 403);
    }
    if (($challenge['challenge_format'] ?? 'legacy') !== 'group') {
        Response::json(['error' => 'Not a group challenge', 'code' => 'not_group'], 422);
    }
    $isPhoto = ($challenge['validation_method'] ?? 'meet') === 'photo_proof' || ($challenge['mode'] ?? 'local') === 'international';
    if (!$isPhoto) {
        Response::json(['error' => 'Not a photo-proof challenge', 'code' => 'not_photo'], 422);
    }

    $body         = Request::json();
    $winnerUserId = is_array($body) ? ($body['winnerUserId'] ?? '') : '';
    if (!preg_match('/^[a-f0-9]{32}$/', $winnerUserId)) {
        Response::json(['error' => 'Invalid winnerUserId'], 400);
    }

    $pdo = Database::pdo();
    // One winner per challenge.
    $already = $pdo->prepare("SELECT 1 FROM score_events WHERE challenge_id = ? AND kind = 'winner' LIMIT 1");
    $already->execute([$challengeId]);
    if ($already->fetchColumn()) {
        // Self-heal: an older pick that didn't flip status left the challenge
        // stuck at 'open' (winner crowned but card still reads "Available").
        // Re-assert validated here so a repeat tap fixes it.
        try {
            $pdo->prepare("UPDATE channel_challenges SET status='validated', validated_at=COALESCE(validated_at,now()), updated_at=now() WHERE channel_id = ? AND status = 'open'")->execute([$challengeId]);
        } catch (\Throwable $e) {}
        Response::json(['error' => 'A winner has already been picked', 'code' => 'winner_exists'], 409);
    }
    // Winner must have submitted a real photo.
    $accStmt = $pdo->prepare("
        SELECT ca.id FROM challenge_acceptances ca
        WHERE ca.challenge_id = ? AND ca.acceptor_user_id = ?
          AND EXISTS (SELECT 1 FROM challenge_proofs p WHERE p.acceptance_id = ca.id)
        ORDER BY ca.created_at DESC LIMIT 1");
    $accStmt->execute([$challengeId, $winnerUserId]);
    $winnerAcc = $accStmt->fetchColumn();
    if (!$winnerAcc) {
        Response::json(['error' => 'That participant has no submission', 'code' => 'no_submission'], 400);
    }

    // Award the +40 winner bonus (international → winner's own city board).
    $pts = (int) ($pdo->query("SELECT points FROM score_rules WHERE kind='winner' AND role='taker'")->fetchColumn() ?: 0);
    if ($pts > 0) {
        $city = $challenge['city_id'] ?? null;
        if (($challenge['mode'] ?? 'local') === 'international') {
            $cs = $pdo->prepare("SELECT current_city_id FROM users WHERE id = ?");
            $cs->execute([$winnerUserId]);
            $city = $cs->fetchColumn() ?: ($challenge['city_id'] ?? null);
        }
        $pdo->prepare("
            INSERT INTO score_events (id, user_id, challenge_id, role, kind, points, city_id, month_ref, acceptance_id)
            VALUES (encode(gen_random_bytes(8),'hex'), ?, ?, 'taker', 'winner', ?, ?, ?, ?)
            ON CONFLICT DO NOTHING
        ")->execute([$winnerUserId, $challengeId, $pts, $city, gmdate('Y-m'), $winnerAcc]);
    }
    $pdo->prepare("UPDATE channel_challenges SET status='validated', validated_at=COALESCE(validated_at,now()), updated_at=now() WHERE channel_id = ?")
        ->execute([$challengeId]);

    // ── World: cross-city challenge WON ──────────────────────────────────────
    // If the winner's home city differs from the challenge's origin city, surface
    // the win in World ("🏆 {winner} de {city} a gagné le défi {challenge}").
    try {
        $winnerUser = UserRepository::findById($winnerUserId);
        $winnerCity = $winnerUser['home_city'] ?? null;
        $originName = worldCityName($challenge['city_id'] ?? null);
        if ($originName && $winnerCity && $originName !== $winnerCity) {
            $nick = $winnerUser['display_name'] ?? 'Someone';
            emitWorldSystem('challenge_won',
                "{$nick}: {$challenge['title']}",
                ['challenge_id' => $challengeId, 'nickname' => $nick, 'city' => $winnerCity, 'challenge' => $challenge['title'] ?? '']);
        }
    } catch (\Throwable $e) {
        error_log('[world] challenge_won hook failed (non-fatal): ' . $e->getMessage());
    }

    // Mark the winner's latest photo as the challenger-approved proof. This is
    // the same invariant the success showcase reads (status='approved'), so the
    // winning photo is the one that surfaces. The proof-verdict trigger early-
    // returns for group, so this fires no legacy scoring.
    $pdo->prepare("
        UPDATE challenge_proofs SET status = 'approved', reviewed_at = now()
        WHERE id = (
            SELECT id FROM challenge_proofs
            WHERE acceptance_id = ? ORDER BY submitted_at DESC LIMIT 1
        )
    ")->execute([$winnerAcc]);

    // ── Challenger (host) reward: +10 base once + +5 per submitter ──────────────
    // Mirrors the meet host. base reuses present_host_base (deduped per challenge);
    // photo_host is keyed on each submitter's acceptance_id (one per entrant).
    $basePts = (int) ($pdo->query("SELECT points FROM score_rules WHERE kind='present_host_base' AND role='challenger'")->fetchColumn() ?: 10);
    $perHead = (int) ($pdo->query("SELECT points FROM score_rules WHERE kind='photo_host' AND role='challenger'")->fetchColumn() ?: 5);
    $subStmt = $pdo->prepare("
        SELECT a.id AS acceptance_id, a.acceptor_user_id AS user_id
        FROM challenge_acceptances a
        WHERE a.challenge_id = ?
          AND EXISTS (SELECT 1 FROM challenge_proofs p WHERE p.acceptance_id = a.id)
    ");
    $subStmt->execute([$challengeId]);
    $submitters     = $subStmt->fetchAll(\PDO::FETCH_ASSOC);
    $submitterCount = count($submitters);
    $hostCity       = $challenge['city_id'] ?? null;
    $pdo->prepare("
        INSERT INTO score_events (id, user_id, challenge_id, role, kind, points, city_id, month_ref, acceptance_id)
        VALUES (encode(gen_random_bytes(8),'hex'), ?, ?, 'challenger', 'present_host_base', ?, ?, ?, NULL)
        ON CONFLICT DO NOTHING
    ")->execute([$userId, $challengeId, $basePts, $hostCity, gmdate('Y-m')]);
    $phStmt = $pdo->prepare("
        INSERT INTO score_events (id, user_id, challenge_id, role, kind, points, city_id, month_ref, acceptance_id)
        VALUES (encode(gen_random_bytes(8),'hex'), ?, ?, 'challenger', 'photo_host', ?, ?, ?, ?)
        ON CONFLICT (user_id, challenge_id, role, kind, acceptance_id) DO NOTHING
    ");
    foreach ($submitters as $s) {
        $phStmt->execute([$userId, $challengeId, $perHead, $hostCity, gmdate('Y-m'), $s['acceptance_id']]);
    }
    $hostPoints = $basePts + $perHead * $submitterCount;

    // ── Reveal fan-out: a notification (push + bell + modal data) to every
    // submitter (winner + losers) and the host. Winner-concealing title/body;
    // role-specific data. Plus a per-user WS ping so each gate refetches live. ──
    $subsFull   = ChallengeProofRepository::listGroupSubmissions($challengeId);
    $winnerName = null; $winnerPhoto = null;
    foreach ($subsFull as $row) {
        if (($row['user_id'] ?? null) === $winnerUserId) { $winnerName = $row['display_name'] ?? null; $winnerPhoto = $row['media_url'] ?? null; break; }
    }
    $challengerName = $authUser['display_name'] ?? 'The challenger';
    foreach ($submitters as $s) {
        $isWin = $s['user_id'] === $winnerUserId;
        try {
            NotificationRepository::notifyGroupResult($s['user_id'], $challengeId, 'photo', $challengerName, [
                'format'           => 'photo',
                'myRole'           => $isWin ? 'winner' : 'loser',
                'myPoints'         => $isWin ? $pts : 5,   // loser keeps their submission +5
                'winnerUserId'     => $winnerUserId,
                'winnerName'       => $winnerName,
                'winnerPhotoUrl'   => $winnerPhoto,
                'participantCount' => $submitterCount,
                'challengeTitle'   => $challenge['title'] ?? '',
            ]);
        } catch (\Throwable $e) { error_log('[challenges] pick-winner reveal notify failed (non-fatal): ' . $e->getMessage()); }
        try { broadcastChallengeAcceptedToWs($s['user_id'], ['challengeId' => $challengeId, 'challenge' => ['id' => $challengeId]]); } catch (\Throwable $e) {}
    }
    try {
        NotificationRepository::notifyGroupResult($userId, $challengeId, 'photo', $challengerName, [
            'format'           => 'photo',
            'myRole'           => 'host',
            'myPoints'         => $hostPoints,
            'winnerUserId'     => $winnerUserId,
            'winnerName'       => $winnerName,
            'winnerPhotoUrl'   => $winnerPhoto,
            'participantCount' => $submitterCount,
            'challengeTitle'   => $challenge['title'] ?? '',
            'hostBreakdown'    => ['base' => $basePts, 'perHead' => $perHead, 'heads' => $submitterCount],
        ], false); // host = actor → modal directly, no push
        // Re-ping the host AFTER their reveal row exists so the gate's refetch
        // pops the modal immediately (no push fallback for the actor).
        try { broadcastChallengeAcceptedToWs($userId, ['challengeId' => $challengeId, 'challenge' => ['id' => $challengeId]]); } catch (\Throwable $e) {}
    } catch (\Throwable $e) { error_log('[challenges] pick-winner host reveal failed (non-fatal): ' . $e->getMessage()); }

    try { MonthlyRankService::recalcAfterScoreChange($winnerUserId); } catch (\Throwable $e) {}
    try { MonthlyRankService::recalcAfterScoreChange($userId); } catch (\Throwable $e) {}
    try { broadcastChallengeAcceptedToWs($userId, ['challengeId' => $challengeId, 'challenge' => ['id' => $challengeId]]); } catch (\Throwable $e) {}
    try {
        broadcastChallengeValidatedToWs((int) substr((string) ($challenge['city_id'] ?? 'city_0'), 5), $challenge);
    } catch (\Throwable $e) {
        error_log('[challenges] pick-winner validated broadcast failed (non-fatal): ' . $e->getMessage());
    }

    Response::json(['ok' => true, 'winnerUserId' => $winnerUserId]);
});

// POST /api/v1/challenges/{challengeId}/accept
// Joins a GROUP challenge (no approval, multiple takers, +2 join spark). The
// legacy 1-to-1 take-on was retired in Phase 5: legacy rows answer 409
// code=legacy_retired.
$router->add('POST', '/api/v1/challenges/{challengeId}/accept', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }

    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    // Visibility-aware: out-of-scope viewers get a 404 (matches read path).
    // Invitees on private/friends challenges go through the invitation
    // /respond endpoint instead, which uses findByIdUnchecked.
    $challenge = ChallengeRepository::findById($challengeId, $userId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }

    // Gate: not the creator.
    if ($challenge['created_by'] === $userId) {
        Response::json(['error' => "You created this challenge - you can't accept it", 'code' => 'not_creator'], 403);
    }

    // ── GROUP CHALLENGE JOIN (Phase 2) ────────────────────────────────────────
    // Group challenges have NO request-to-join, NO approval, and NO 1:1 lock:
    // anyone who can see it (visibility already enforced by findById above) just
    // joins and becomes a taker. Multiple takers coexist. The +2 join spark is
    // credited by the on_challenge_join_award DB trigger - immediate, once per
    // (user, challenge), never re-credited on rejoin.
    if (($challenge['challenge_format'] ?? 'legacy') === 'group') {
        if (!empty($challenge['closed_to_new_joins'])) {
            Response::json(['error' => 'This challenge is closed to new joins.', 'code' => 'closed_to_new_joins'], 403);
        }
        enforceRateLimit('challenge_join', 30, 3600, $userId);

        try {
            $acceptance = ChallengeAcceptanceRepository::joinGroup($challengeId, $userId);
        } catch (\Throwable $e) {
            error_log('[challenges] group join failed ch=' . $challengeId . ' uid=' . $userId . ': ' . $e->getMessage());
            Response::json(['error' => 'Failed to join challenge'], 500);
        }

        // Live update both sides via WS: the creator's participant list grows,
        // and the joiner's screen + the +2 score-celebration gate refresh
        // without a reload (both clients listen to challenge_accepted).
        try {
            $payload = [
                'acceptance' => $acceptance,
                'challenge'  => [
                    'id'             => $challenge['id'],
                    'title'          => $challenge['title'],
                    'challenge_type' => $challenge['challenge_type'],
                    'mode'           => $challenge['mode'] ?? 'local',
                ],
                'acceptor' => [
                    'id'             => $userId,
                    'displayName'    => $authUser['display_name'] ?? null,
                    'thumbAvatarUrl' => R2Uploader::thumbProxy($authUser['profile_thumb_photo_url'] ?? null),
                ],
            ];
            if (!empty($challenge['created_by'])) {
                broadcastChallengeAcceptedToWs($challenge['created_by'], $payload);
            }
            broadcastChallengeAcceptedToWs($userId, $payload);
        } catch (\Throwable $e) {
            error_log('[challenges] group join ws broadcast failed (non-fatal): ' . $e->getMessage());
        }

        // ── World cross-city surfacing (emergent) ────────────────────────────
        // If the joiner's home city differs from the challenge's origin city, this
        // acceptance makes the challenge span >=2 cities → record a one-time
        // "challenge_created" World system message ("{joiner} · {cityA} -> {cityB}").
        // Best-effort + deduped per challenge; never blocks the join.
        try {
            $originName   = worldCityName($challenge['city_id'] ?? null);
            $acceptorCity = $authUser['home_city'] ?? null;
            // World only surfaces INTERNATIONAL challenges. A local challenge whose
            // acceptor stored a differently-spelled home city ("Saïgon" vs "Ho Chi
            // Minh City") must NOT leak onto World - gate on the challenge mode.
            if ($originName && $acceptorCity && $originName !== $acceptorCity
                && ($challenge['mode'] ?? 'local') === 'international'
                && !WorldRepository::hasChallengeCreated($challengeId)) {
                $nick = $authUser['display_name'] ?? 'Someone';
                emitWorldSystem('challenge_created',
                    "{$nick}: {$originName} -> {$acceptorCity}",
                    ['challenge_id' => $challengeId, 'nickname' => $nick, 'city_a' => $originName, 'city_b' => $acceptorCity]);
            }
        } catch (\Throwable $e) {
            error_log('[world] cross-city accept hook failed (non-fatal): ' . $e->getMessage());
        }

        // Notify the creator someone joined (bell row + push). Dedicated
        // challenge_group_join type → localized for every supported locale via
        // NotificationI18n; EN uses the verbatim copy below. Skipped if the
        // joiner IS the creator.
        try {
            if (!empty($challenge['created_by']) && $challenge['created_by'] !== $userId) {
                $acceptorName = $authUser['display_name'] ?? 'Someone';
                NotificationRepository::create(
                    $challenge['created_by'],
                    'challenge_group_join',
                    'New joiner',
                    "{$acceptorName} joined your challenge \"{$challenge['title']}\"",
                    [
                        'challengeId'    => $challengeId,
                        'acceptanceId'   => $acceptance['id'] ?? null,
                        'acceptorName'   => $acceptorName,
                        'challengeTitle' => $challenge['title'] ?? '',
                        'mode'           => $challenge['mode'] ?? 'local',
                    ],
                );
            }
        } catch (\Throwable $e) {
            error_log('[challenges] group join push failed (non-fatal): ' . $e->getMessage());
        }

        // The +2 join trigger fired inline → recalc the joiner's rank.
        try {
            MonthlyRankService::recalcAfterScoreChange($userId);
        } catch (\Throwable $e) {
            error_log('[challenges] group join rank recalc failed (non-fatal): ' . $e->getMessage());
        }

        Response::json(['acceptance' => $acceptance, 'challengeId' => $challengeId, 'joined' => true], 201);
    }

    // Legacy 1-to-1 take-on (accept -> approve -> date -> rate) was retired in
    // Phase 5: only group challenges can be joined. Old legacy rows stay
    // readable (archive + chat) but can no longer be taken on.
    Response::json(['error' => 'This challenge can no longer be taken on', 'code' => 'legacy_retired'], 409);
});

// POST /api/v1/challenges/{challengeId}/relaunch
// The CREATOR relaunches an ENDED challenge: it reopens with the SAME countdown
// originally set (new deadline = now + original duration). "Ended" is derived
// purely from meet_at < now, so this makes it live again. Creator-only.
$router->add('POST', '/api/v1/challenges/{challengeId}/relaunch', function (array $params) {
    challengeCreationGate();
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $body    = Request::json() ?? [];
    $guestId = $body['guestId'] ?? null;
    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }

    $userId    = AuthService::currentUser()['id'] ?? null;
    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }

    $updated = ChallengeRepository::relaunch($challengeId, $guestId, $userId);
    if ($updated === null) {
        Response::json(['error' => 'Only the creator can relaunch this challenge', 'code' => 'not_creator'], 403);
    }
    Response::json(['ok' => true, 'challenge' => $updated]);
});

// ── Challenge photo proofs ───────────────────────────────────────────────────
// A joined taker of a GROUP photo-proof challenge submits a photo; the
// challenger then picks the winner (/pick-winner). Capped at 3 attempts per
// acceptance. Geotag is verified server-side against the target city (if set)
// using per-city tolerance with an env fallback. (The legacy 1-to-1 creator
// verdict, /proofs/:id/approve|reject, was retired in Phase 5.)
//
//   POST /api/v1/acceptances/:id/submit-proof - acceptor only

/**
 * Shared gate for proof submission. Returns [$acceptance, $challenge, $authUser]
 * or short-circuits with a JSON error. Caller is the acceptor; challenge is a
 * group photo-proof one; phase is not terminal-rejected/-approved.
 */
function gateProofSubmit(string $acceptanceId): array
{
    if (!preg_match('/^[a-f0-9]{16}$/', $acceptanceId)) {
        Response::json(['error' => 'Invalid acceptanceId'], 400);
    }
    $authUser   = AuthService::requireAuth();
    $acceptance = ChallengeAcceptanceRepository::findById($acceptanceId);
    if ($acceptance === null) {
        Response::json(['error' => 'Acceptance not found'], 404);
    }
    if ($acceptance['acceptor_user_id'] !== $authUser['id']) {
        Response::json(['error' => 'Not your acceptance'], 403);
    }
    $challenge = ChallengeRepository::findByIdUnchecked($acceptance['challenge_id']);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    // Proof submission applies to every PHOTO-PROOF challenge, not just
    // international ones: a local challenge created with validation_method=
    // 'photo_proof' uses the same accept → proof → verdict flow. Mirrors the
    // client's `usesPhotoProof` gate. (A local 'meet' challenge has no proof
    // step, so it's still rejected here.)
    $usesPhotoProof = ($challenge['mode'] ?? 'local') === 'international'
        || ($challenge['validation_method'] ?? 'meet') === 'photo_proof';
    if (!$usesPhotoProof) {
        Response::json(['error' => 'This challenge does not use photo proof', 'code' => 'wrong_mode'], 403);
    }
    if (($challenge['challenge_format'] ?? 'legacy') !== 'group') {
        Response::json(['error' => 'This challenge can no longer take proofs', 'code' => 'legacy_retired'], 409);
    }
    if (in_array($acceptance['phase'] ?? '', ['approved', 'rejected'], true)) {
        Response::json(['error' => 'This take-on is closed', 'code' => 'terminal'], 403);
    }
    return [$acceptance, $challenge, $authUser];
}

// POST /api/v1/acceptances/{acceptanceId}/submit-proof
// body: { mediaUrl, mediaType: 'image'|'video', lat, lng }
$router->add('POST', '/api/v1/acceptances/{acceptanceId}/submit-proof', function (array $params) {
    [$acceptance, $challenge, $authUser] = gateProofSubmit($params['acceptanceId'] ?? '');
    $acceptanceId = $acceptance['id'];

    $body = Request::json();
    if (!is_array($body)) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }
    $mediaUrl  = $body['mediaUrl']  ?? null;
    $mediaType = $body['mediaType'] ?? null;
    $latRaw    = $body['lat']       ?? null;
    $lngRaw    = $body['lng']       ?? null;

    if (!is_string($mediaUrl) || $mediaUrl === '') {
        Response::json(['error' => 'mediaUrl is required'], 400);
    }
    if (!in_array($mediaType, ['image', 'video'], true)) {
        Response::json(['error' => "mediaType must be 'image' or 'video'"], 400);
    }
    // PR59 - geolocation is no longer required for proof submission.
    // The camera-only capture flow (PR55) is enough: an instant rear-cam
    // photo without GPS-prompt friction. Clients that still send lat/lng
    // (older builds, mid-deploy) keep working; new clients omit them and
    // we stub 0/0 to satisfy the NOT NULL columns without a migration.
    $hasCoords = is_numeric($latRaw) && is_numeric($lngRaw);
    if ($hasCoords) {
        $lat = (float) $latRaw;
        $lng = (float) $lngRaw;
        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            Response::json(['error' => 'lat/lng out of range'], 400);
        }
    } else {
        $lat = 0.0;
        $lng = 0.0;
    }

    // 3-attempt cap. We enforce in the route (not the DB) so we can flex
    // later without a migration. Bounded at the create-row level - no
    // way for a client to bypass via concurrency unless they pre-stuff
    // the table directly.
    $attempts = ChallengeProofRepository::attemptCountByAcceptance($acceptanceId);
    if ($attempts >= ChallengeProofRepository::MAX_ATTEMPTS) {
        Response::json([
            'error' => 'Maximum proof attempts reached',
            'code'  => 'max_attempts',
            'attempts' => $attempts,
            'maxAttempts' => ChallengeProofRepository::MAX_ATTEMPTS,
        ], 403);
    }

    // Geotag verification (only when target_city_id is set + the client
    // actually sent coords). PR59 - without GPS the row is "verified" by
    // virtue of the camera-only capture; clients that opted out of the
    // location prompt aren't penalised on the creator's review panel.
    $geotagOk = $hasCoords
        ? ChallengeProofGeotag::verify($challenge['target_city_id'] ?? null, $lat, $lng)
        : true;

    enforceRateLimit('challenge_proof_submit', 10, 3600, $authUser['id']);

    try {
        $proof = ChallengeProofRepository::create($acceptanceId, $mediaUrl, $mediaType, $lat, $lng, $geotagOk);
    } catch (\Throwable $e) {
        error_log('[proof] insert failed acc=' . $acceptanceId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to submit proof'], 500);
    }
    if ($proof === null) {
        Response::json(['error' => 'Failed to submit proof'], 500);
    }

    // Flip acceptance phase → 'proof_submitted' so the UI lifts the
    // submission CTA and shows "waiting for verdict". We don't expose a
    // dedicated repo method (one-line update); keep it inline for now.
    Database::pdo()->prepare("
        UPDATE challenge_acceptances SET phase = 'proof_submitted', updated_at = now()
        WHERE id = ?
    ")->execute([$acceptanceId]);

    // PR43 - drop the proof photo into the challenge chat too, so it
    // shows up inline for everyone in the channel (creator, taker,
    // spectators). The proof submission used to be invisible to the
    // chat surface; users reported "I sent a proof and nothing
    // happened" because the chat didn't update. Mirrors the
    // /events/:id/messages addImage call shape.
    if ($mediaType === 'image') {
        try {
            $senderName = $authUser['display_name'] ?? 'Someone';
            $proofMessage = MessageRepository::addImage(
                $challenge['id'],            // challenge channel id
                $authUser['id'],             // guest_id slot = user id (registered-only flow)
                $senderName,
                $mediaUrl,
                $authUser['id'],
            );
            broadcastMessageToWs($challenge['id'], $proofMessage);
        } catch (\Throwable $e) {
            error_log('[proof] chat insert failed (non-fatal): ' . $e->getMessage());
        }
    }

    // PR43 - broadcast the phase change so the detail page can refresh
    // myAcceptance + the submissions gallery without a manual reload.
    try {
        $proofPayload = [
            'challengeId'  => $challenge['id'],
            'acceptanceId' => $acceptanceId,
        ];
        if (!empty($challenge['created_by'])) {
            broadcastChallengeProofSubmittedToWs($challenge['created_by'], $proofPayload);
        }
        if (!empty($acceptance['acceptor_user_id'])) {
            broadcastChallengeProofSubmittedToWs($acceptance['acceptor_user_id'], $proofPayload);
        }
    } catch (\Throwable $e) {
        error_log('[proof] ws broadcast failed (non-fatal): ' . $e->getMessage());
    }

    // Push to the creator - they have a proof to review. English placeholder
    // body; step 5 wires NotificationI18n for the 18 non-EN locales.
    try {
        if (!empty($challenge['created_by'])) {
            $acceptorName = $authUser['display_name'] ?? 'Someone';
            NotificationRepository::create(
                $challenge['created_by'],
                'challenge_proof_submitted',
                "New proof to review",
                "{$acceptorName} sent proof for \"{$challenge['title']}\"",
                [
                    'challengeId'    => $challenge['id'],
                    'acceptanceId'   => $acceptanceId,
                    'proofId'        => $proof['id'],
                    'acceptorName'   => $acceptorName,
                    'challengeTitle' => $challenge['title'] ?? '',
                ],
            );
        }
    } catch (\Throwable $e) {
        error_log('[proof] submit push failed (non-fatal): ' . $e->getMessage());
    }

    AnalyticsService::defer('challenge_proof_submitted', $authUser['id'], [
        'challenge_id'  => $challenge['id'],
        'acceptance_id' => $acceptanceId,
        'attempt'       => $attempts + 1,
        'geotag_ok'     => $geotagOk,
    ]);

    Response::json([
        'proof'       => $proof,
        'attempt'     => $attempts + 1,
        'maxAttempts' => ChallengeProofRepository::MAX_ATTEMPTS,
    ], 201);
});

// GET /api/v1/acceptances/{acceptanceId}/proofs
// Both acceptor and creator can list - acceptor sees their attempts history;
// creator sees the queue. Returns at most MAX_ATTEMPTS rows (bounded by FK).
$router->add('GET', '/api/v1/acceptances/{acceptanceId}/proofs', function (array $params) {
    $acceptanceId = $params['acceptanceId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $acceptanceId)) {
        Response::json(['error' => 'Invalid acceptanceId'], 400);
    }
    $authUser   = AuthService::requireAuth();
    $acceptance = ChallengeAcceptanceRepository::findById($acceptanceId);
    if ($acceptance === null) {
        Response::json(['error' => 'Acceptance not found'], 404);
    }
    $challenge = ChallengeRepository::findByIdUnchecked($acceptance['challenge_id']);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    $isAcceptor = $acceptance['acceptor_user_id'] === $authUser['id'];
    $isCreator  = ($challenge['created_by'] ?? null) === $authUser['id'];
    if (!$isAcceptor && !$isCreator) {
        Response::json(['error' => 'Not allowed'], 403);
    }
    Response::json([
        'proofs'      => ChallengeProofRepository::listByAcceptance($acceptanceId),
        'attempts'    => ChallengeProofRepository::attemptCountByAcceptance($acceptanceId),
        'maxAttempts' => ChallengeProofRepository::MAX_ATTEMPTS,
    ]);
});

// GET /api/v1/me/acceptances
// "My threads" - every acceptance where I'm either the acceptor OR the creator.
// One enriched row per thread: challenge metadata + counter-party + last-message
// preview. Sorted by last activity. Capped at 100 (bounded read for low egress).
$router->add('GET', '/api/v1/me/acceptances', function () {
    $authUser = AuthService::requireAuth();
    Response::json([
        'threads' => ChallengeAcceptanceRepository::getMineWithMeta($authUser['id']),
    ]);
});

// GET /api/v1/me/scores
// Caller's cached scores (alltime + this month) and bounded ranks in their
// current city + globally - both alltime and this-month.
//
// "Bounded" means each rank query is capped at scanning at most TOP_N+1 = 101
// candidate rows. We use the strictly-greater COUNT trick wrapped in a LIMIT:
//
//   SELECT COUNT(*) FROM (
//     SELECT 1 FROM users
//     WHERE score_alltime > :caller_score AND deleted_at IS NULL
//     LIMIT 101
//   ) bounded
//
// The inner LIMIT caps work at 101 ROWS RETURNED - for callers in the top 100
// the scan stops near-immediately. For callers below the top 100 the scan may
// continue further (up to a full table scan without an index - see indexing
// note below) but the result is still capped at "out of top 100" and the
// inner LIMIT ensures we never emit more than 101 rows over the network.
//
// Rank semantics: standard competition ranking. N users with strictly higher
// scores → caller rank = N+1, so a tie at the top is rank 1 for everyone tied.
// Beyond TOP_N → rank=null, the response carries top_n so the client can
// render "100+" or "-".
//
// Indexes: idx_users_current_city already exists for the city slice;
// users_score_alltime_desc + users_score_month_desc are added in migrate.php
// in the same patch as this route. They make the global queries truly
// bounded regardless of caller rank.
//
// Stale score_month: the trigger only refreshes users.score_month on the
// next earning event, so a user who earned in May and not since carries May's
// score on the row through June. We compare users.score_month_ref to the
// current calendar month (UTC, same expression the trigger uses) and treat
// any mismatch as 0 - both for the caller and for the global comparand.
$router->add('GET', '/api/v1/me/scores', function () {
    $authUser = AuthService::requireAuth();
    $callerId = $authUser['id'];

    $pdo = Database::pdo();

    $stmt = $pdo->prepare("
        SELECT score_alltime, score_month, score_month_ref, current_city_id
        FROM users
        WHERE id = ?
    ");
    $stmt->execute([$callerId]);
    $me = $stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$me) {
        Response::json(['error' => 'User not found'], 404);
    }

    $alltime      = (int) $me['score_alltime'];
    $cachedMonth  = (int) $me['score_month'];
    $monthRef     = $me['score_month_ref'];   // 'YYYY-MM' or null
    $cityId       = $me['current_city_id'];   // 'city_<int>' or null

    $currentMonth   = gmdate('Y-m');
    $effectiveMonth = ($monthRef === $currentMonth) ? $cachedMonth : 0;

    $TOP_N = 100;

    $boundedRank = function (string $whereExtra, array $bind) use ($pdo, $TOP_N): array {
        $sql = "
            SELECT COUNT(*) FROM (
                SELECT 1 FROM users
                WHERE {$whereExtra} AND deleted_at IS NULL
                LIMIT " . ($TOP_N + 1) . "
            ) bounded
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bind);
        $cnt    = (int) $stmt->fetchColumn();
        $inTopN = $cnt < $TOP_N;
        return [$inTopN ? $cnt + 1 : null, $inTopN];
    };

    // Alltime - global.
    [$alltimeGlobalRank] = $boundedRank(
        'score_alltime > :s',
        ['s' => $alltime],
    );

    // Alltime - city (skipped when caller has no current_city_id).
    $alltimeCityRank = null;
    if ($cityId !== null) {
        [$alltimeCityRank] = $boundedRank(
            'score_alltime > :s AND current_city_id = :c',
            ['s' => $alltime, 'c' => $cityId],
        );
    }

    // Monthly - global. Comparand restricted to users whose cached month_ref
    // matches the current month, so a stale row from a prior month never
    // outranks an active player whose effective month score is 0.
    [$monthGlobalRank] = $boundedRank(
        'score_month > :s AND score_month_ref = :m',
        ['s' => $effectiveMonth, 'm' => $currentMonth],
    );

    // Monthly - city.
    $monthCityRank = null;
    if ($cityId !== null) {
        [$monthCityRank] = $boundedRank(
            'score_month > :s AND score_month_ref = :m AND current_city_id = :c',
            ['s' => $effectiveMonth, 'm' => $currentMonth, 'c' => $cityId],
        );
    }

    Response::json([
        'score_alltime' => $alltime,
        'score_month'   => $effectiveMonth,
        'month_ref'     => $currentMonth,
        'top_n'         => $TOP_N,
        'rank_alltime' => [
            'city'   => $alltimeCityRank,
            'global' => $alltimeGlobalRank,
        ],
        'rank_month' => [
            'city'   => $monthCityRank,
            'global' => $monthGlobalRank,
        ],
    ]);
});

// PR17 ── Score celebration popin ─────────────────────────────────────────
//
// GET  /api/v1/me/score-celebration
//   Returns the pending "+X points!" celebration: sum of score_events.points
//   the caller has earned strictly AFTER users.score_celebrated_at, plus the
//   current city + global ranks (alltime + this month, same shape as
//   /me/scores). The client opens a popin when `points > 0`, displays the
//   delta + ranks, then acks via POST below. Idempotent - calling twice
//   without acking returns the same payload.
//
// POST /api/v1/me/score-celebration/seen { seen_until }
//   Marks the caller's watermark up to `seen_until` (ISO timestamp returned
//   by the GET). Server clamps so the watermark never decreases - multiple
//   acks with stale timestamps are no-ops.
//
// Frequency: one popin per app open at most, gated client-side. The
// watermark guarantees the same delta is never celebrated twice across
// devices either: device A acks → device B's next GET returns 0.
// GET /api/v1/me/next-step (2026-12-24): the three steps of "Your next step" (NextSteps::state).
// ── Rate Hilads (2026-12-24, StoreReview) ──────────────────────────────────────────────────────────────────────
// GET /api/v1/me/likes-card → {card: {batch, proofId, count, countries, faces, thumb, review} | null}: likes on my
// photos since the card last showed. POST /api/v1/me/likes-card/seen {batch}: it was on screen.
// The welcome screen after sign-up (2026-12-25, WelcomeShowcase): three real photos of the day and the counts.
$router->add('GET', '/api/v1/daily/welcome-showcase', function () {
    $viewer = AuthService::currentUser();
    try {
        Response::json(['showcase' => WelcomeShowcase::forViewer($viewer['id'] ?? null)]);
    } catch (\Throwable $e) {
        error_log('[welcome] showcase: ' . $e->getMessage());
        Response::json(['showcase' => null]);
    }
});
$router->add('GET', '/api/v1/me/likes-card', function () {
    $user = AuthService::requireAuth();
    try {
        Response::json(['card' => StoreReview::likesCard((string) $user['id'])]);
    } catch (\Throwable $e) {
        error_log('[store-review] likes card: ' . $e->getMessage());
        Response::json(['card' => null]);
    }
});
$router->add('POST', '/api/v1/me/likes-card/seen', function () {
    $user = AuthService::requireAuth();
    $batch = (int) ((Request::json() ?? [])['batch'] ?? 0);
    if ($batch > 0) StoreReview::markSeen((string) $user['id'], $batch);
    Response::json(['ok' => true]);
});
// POST /api/v1/me/review-request {moment: likes_card|won_day|friend_streak, platform, proofId?} → {ok}: may the app
// call the store's review window now; counted when ok (the stores never say what happened next).
// From the 26 Dec update the app also calls it when it won't open the window, with skip = why (no_window, blocked_…,
// push_opened, screen_busy…): recorded only (Admin › Growth › Reviews), never counted as a request.
$router->add('POST', '/api/v1/me/review-request', function () {
    $user = AuthService::requireAuth();
    $b = Request::json() ?? [];
    $skip = is_string($b['skip'] ?? null) && $b['skip'] !== '' ? $b['skip'] : null;
    enforceRateLimit($skip === null ? 'review_request' : 'review_skip', $skip === null ? 5 : 30, 3600);
    try {
        $ok = StoreReview::request((string) $user['id'], (string) ($b['moment'] ?? ''), (string) ($b['platform'] ?? ''),
            is_string($b['proofId'] ?? null) ? $b['proofId'] : null, $skip);
    } catch (\Throwable $e) {
        error_log('[store-review] request: ' . $e->getMessage());
        $ok = false;
    }
    Response::json(['ok' => $ok]);
});
// POST /api/v1/me/review-event {kind: 'settings'}: Settings › Rate Hilads was tapped (it opens the store page). Guests too.
$router->add('POST', '/api/v1/me/review-event', function () {
    enforceRateLimit('review_event', 20, 3600);
    $kind = (string) ((Request::json() ?? [])['kind'] ?? '');
    $u = AuthService::currentUser();
    if ($kind === 'settings') StoreReview::logEvent(isset($u['id']) ? (string) $u['id'] : null, 'settings', 'settings', null, null);
    Response::json(['ok' => true]);
});
// POST /api/v1/me/feedback {text}: Settings › Send feedback (guests too). Separate from rating: it never decides who
// is asked to rate. Read in Admin › Growth › Reviews.
$router->add('POST', '/api/v1/me/feedback', function () {
    enforceRateLimit('app_feedback', 5, 3600);
    $text = (string) ((Request::json() ?? [])['text'] ?? '');
    if (trim($text) === '' || mb_strlen($text) > 2000) Response::json(['error' => 'Write between 1 and 2000 characters.'], 422);
    $u = AuthService::currentUser();
    try {
        $ok = StoreReview::feedback(isset($u['id']) ? (string) $u['id'] : null, $text);
    } catch (\Throwable $e) {
        error_log('[feedback] ' . $e->getMessage());
        $ok = false;
    }
    if (!$ok) Response::json(['error' => 'Could not send. Try again.'], 503);
    Response::json(['ok' => true]);
});

$router->add('GET', '/api/v1/me/next-step', function () {
    $user = AuthService::requireAuth();
    Response::json(NextSteps::state($user['id']));
});

// POST /api/v1/me/next-step {step: 1|2|3, fromCard: bool}: a step finished (kept once); returns the steps.
$router->add('POST', '/api/v1/me/next-step', function () {
    $user = AuthService::requireAuth();
    enforceRateLimit('next_step', 30, 600);
    $body = Request::json() ?? [];
    $step = (int) ($body['step'] ?? 0);
    if ($step < 1 || $step > 3) Response::json(['error' => 'step must be 1, 2 or 3'], 422);
    NextSteps::complete($user['id'], $step, ($body['fromCard'] ?? false) === true);
    Response::json(NextSteps::state($user['id']));
});

// GET /api/v1/guest-welcome (2026-12-24): the returning guest's full screen (GuestWelcome::payload): Admin's switch, five
// faces of today's players, the countries that posted today, the trip's count. Guests only; an account gets {enabled:false}.
$router->add('GET', '/api/v1/guest-welcome', function () {
    enforceRateLimit('guest_welcome', 30, 600);
    if (AuthService::currentUser() !== null) Response::json(['enabled' => false, 'faces' => [], 'countries' => 0, 'trip' => null]);
    Response::json(GuestWelcome::payload(GuestIdentity::current()));
});

// POST /api/v1/guest-welcome/event {kind, launch?, guessed?}: shown / tapped / closed / stopped from a guest,
// created from the account it just became (signed in). For Admin › Dashboard.
$router->add('POST', '/api/v1/guest-welcome/event', function () {
    enforceRateLimit('guest_welcome_event', 30, 600);
    $body = Request::json() ?? [];
    $kind = (string) ($body['kind'] ?? '');
    if (!in_array($kind, GuestWelcome::KINDS, true)) Response::json(['error' => 'unknown kind'], 422);
    $user = AuthService::currentUser();
    if (($kind === 'created') !== ($user !== null)) Response::json(['error' => $kind === 'created' ? 'sign in first' : 'guests only'], 422);
    GuestWelcome::record($kind, GuestIdentity::current(), $user['id'] ?? null, $body);
    Response::json(['ok' => true]);
});

// GET /api/v1/me/first-like (2026-12-24): the first like anyone gave one of my photos, for the app's
// "[name] liked your photo. Get told next time?" card. {firstLike: {name, at} | null}.
$router->add('GET', '/api/v1/me/first-like', function () {
    $user = AuthService::requireAuth();
    enforceRateLimit('first_like', 60, 600);
    $blocks = viewerBlockSet($user['id'], null);
    Response::json(['firstLike' => PushReach::firstLike($user['id'], $blocks['user_ids'] ?? [])]);
});

$router->add('GET', '/api/v1/me/score-celebration', function () {
    $authUser = AuthService::requireAuth();
    $callerId = $authUser['id'];
    $pdo      = Database::pdo();

    // Pull the watermark + cached scores in one shot (reused for the rank
    // queries below - no need to re-read).
    $stmt = $pdo->prepare("
        SELECT score_alltime, score_month, score_month_ref,
               current_city_id, score_celebrated_at
        FROM users
        WHERE id = ?
    ");
    $stmt->execute([$callerId]);
    $me = $stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$me) {
        Response::json(['error' => 'User not found'], 404);
    }

    // Aggregate the unacknowledged events. `'-infinity'::timestamptz` is the
    // canonical Postgres sentinel for "any timestamp is greater" - handles
    // the very-first-launch case where the column might still be NULL
    // despite the backfill (defensive; shouldn't happen post-migration).
    // We also pull the top kind (largest single contribution) so the client
    // can render a contextual subtitle per challenge step.
    $watermark = $me['score_celebrated_at']; // may be NULL on a never-migrated row
    $aggStmt   = $pdo->prepare("
        SELECT
            COALESCE(SUM(points), 0)                                  AS total_points,
            COUNT(*)                                                  AS event_count,
            COALESCE(MAX(created_at), NULL)                           AS max_created_at
        FROM score_events
        WHERE user_id = :uid
          AND created_at > COALESCE(:wm::timestamptz, '-infinity'::timestamptz)
          -- GROUP-result kinds are celebrated by the ChallengeResultModal (the
          -- winning-photo reveal), NOT this generic +points popin - excluding
          -- them here avoids a double modal. The +2 'join' spark is NOT excluded.
          AND kind NOT IN ('winner','present','present_host','present_host_base','photo_host','submission')
    ");
    $aggStmt->execute(['uid' => $callerId, 'wm' => $watermark]);
    $agg          = $aggStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    $totalPoints  = (int) ($agg['total_points'] ?? 0);
    $eventCount   = (int) ($agg['event_count']  ?? 0);
    $maxCreatedAt = $agg['max_created_at'] ?? null;

    // Short-circuit when there's nothing to celebrate - keeps the wire
    // payload tiny and the client's "has popin to show" check trivial.
    if ($totalPoints <= 0) {
        Response::json(['points' => 0]);
    }

    // Top-kind lookup - the kind that contributed the most. Ties broken by
    // most recent first (so a +30 debrief outranks a stale +5 acceptance).
    // The detailed per-event list at line ~10435 below already carries the
    // kind + points per row, so the client groups client-side when it
    // needs to highlight "+50 Meet bonus" alongside the base debrief.
    $topStmt = $pdo->prepare("
        SELECT kind, SUM(points) AS pts
        FROM score_events
        WHERE user_id = :uid
          AND created_at > COALESCE(:wm::timestamptz, '-infinity'::timestamptz)
          AND kind NOT IN ('winner','present','present_host','present_host_base','photo_host','submission')
        GROUP BY kind
        ORDER BY pts DESC, MAX(created_at) DESC
        LIMIT 1
    ");
    $topStmt->execute(['uid' => $callerId, 'wm' => $watermark]);
    $topRow  = $topStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    $topKind = $topRow['kind'] ?? null;

    // Ranks - same bounded-LIMIT-101 trick as /me/scores. The caller's
    // cached score columns are already up to date (sync_user_scores trigger
    // fired on each score_events INSERT), so we can rank against them
    // directly without re-aggregating the ledger.
    $alltime      = (int) $me['score_alltime'];
    $cachedMonth  = (int) $me['score_month'];
    $monthRef     = $me['score_month_ref'];
    $cityId       = $me['current_city_id'];
    $currentMonth = gmdate('Y-m');
    $effectiveMonth = ($monthRef === $currentMonth) ? $cachedMonth : 0;
    $TOP_N        = 100;

    $boundedRank = function (string $whereExtra, array $bind) use ($pdo, $TOP_N): ?int {
        $sql = "
            SELECT COUNT(*) FROM (
                SELECT 1 FROM users
                WHERE {$whereExtra} AND deleted_at IS NULL
                LIMIT " . ($TOP_N + 1) . "
            ) bounded
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bind);
        $cnt = (int) $stmt->fetchColumn();
        return $cnt < $TOP_N ? $cnt + 1 : null;
    };

    $alltimeGlobalRank = $boundedRank(
        'score_alltime > :s',
        ['s' => $alltime],
    );
    $alltimeCityRank = $cityId === null ? null : $boundedRank(
        'score_alltime > :s AND current_city_id = :c',
        ['s' => $alltime, 'c' => $cityId],
    );
    $monthGlobalRank = $boundedRank(
        'score_month > :s AND score_month_ref = :m',
        ['s' => $effectiveMonth, 'm' => $currentMonth],
    );
    $monthCityRank = $cityId === null ? null : $boundedRank(
        'score_month > :s AND score_month_ref = :m AND current_city_id = :c',
        ['s' => $effectiveMonth, 'm' => $currentMonth, 'c' => $cityId],
    );

    // Cities-among-cities ranks - where the user's CITY sits in the Cities
    // tab leaderboard (sum of all members' points per city). Distinct from
    // rank_*.city above which is the user's rank AMONG OTHER USERS in their
    // city. Uses the same CTE shape as /leaderboard?scope=cities so the two
    // surfaces always agree. Null when the user has no current_city_id.
    $cityRankInCitiesAlltime = null;
    $cityRankInCitiesMonth   = null;
    if ($cityId !== null) {
        $rkAlltime = $pdo->prepare("
            WITH city_totals AS (
                SELECT current_city_id, SUM(score_alltime) AS pts
                FROM users
                WHERE deleted_at      IS NULL
                  AND current_city_id IS NOT NULL
                  AND score_alltime   > 0
                GROUP BY current_city_id
                HAVING SUM(score_alltime) > 0
            ),
            mine AS (SELECT pts FROM city_totals WHERE current_city_id = :c)
            SELECT CASE WHEN (SELECT pts FROM mine) IS NULL THEN NULL
                        ELSE (SELECT COUNT(*) + 1 FROM city_totals WHERE pts > (SELECT pts FROM mine))
                   END
        ");
        $rkAlltime->execute(['c' => $cityId]);
        $val = $rkAlltime->fetchColumn();
        $cityRankInCitiesAlltime = $val === null || $val === false ? null : (int) $val;

        $rkMonth = $pdo->prepare("
            WITH city_totals AS (
                SELECT current_city_id, SUM(score_month) AS pts
                FROM users
                WHERE deleted_at      IS NULL
                  AND current_city_id IS NOT NULL
                  AND score_month_ref = :m
                  AND score_month     > 0
                GROUP BY current_city_id
                HAVING SUM(score_month) > 0
            ),
            mine AS (SELECT pts FROM city_totals WHERE current_city_id = :c)
            SELECT CASE WHEN (SELECT pts FROM mine) IS NULL THEN NULL
                        ELSE (SELECT COUNT(*) + 1 FROM city_totals WHERE pts > (SELECT pts FROM mine))
                   END
        ");
        $rkMonth->execute(['c' => $cityId, 'm' => $currentMonth]);
        $val = $rkMonth->fetchColumn();
        $cityRankInCitiesMonth = $val === null || $val === false ? null : (int) $val;
    }

    // City name for the popin's "in {{city}}" copy. The city catalog lookup
    // is in-memory (CityRepository::load() caches per request) so this is
    // free.
    $cityName    = null;
    $cityCountry = null;
    if ($cityId !== null && preg_match('/^city_(\d+)$/', $cityId, $cm)) {
        $cityRow = CityRepository::findById((int) $cm[1]);
        if ($cityRow !== null) {
            // Hilads' short name ("Saigon", not "Ho Chi Minh City"), in the viewer's language.
            $cityName    = CityNames::short($cityRow['name'] ?? null, DailyI18n::current()) ?: null;
            $cityCountry = $cityRow['country'] ?? null;
        }
    }

    // The victory screen (ScoreWin): every unacknowledged event with its challenge date.
    $winStmt = $pdo->prepare("
        SELECT se.kind, se.points, se.daily_challenge_id, se.city_id, dc.challenge_date::text AS challenge_date
        FROM score_events se
        LEFT JOIN daily_challenges dc ON dc.id = se.daily_challenge_id
        WHERE se.user_id = :uid
          AND se.created_at > COALESCE(:wm::timestamptz, '-infinity'::timestamptz)
          AND se.kind NOT IN ('winner','present','present_host','present_host_base','photo_host','submission')
        ORDER BY se.created_at DESC
        LIMIT 200
    ");
    $winStmt->execute(['uid' => $callerId, 'wm' => $watermark]);
    $win = ScoreWin::build($winStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [], ['id' => $callerId, 'current_city_id' => $cityId]);

    // Per-event breakdown - the popin's "what did I just earn?" surface.
    // Title comes from channel_challenges; LEFT JOIN handles the rare case
    // of a deleted challenge (we keep the event row but render a fallback
    // label client-side). Capped at EVENT_LIMIT to keep the wire small and
    // the modal scannable - the headline +X covers totals beyond the cap.
    $EVENT_LIMIT  = 6;
    $eventStmt    = $pdo->prepare("
        SELECT
            se.id,
            se.challenge_id,
            se.kind,
            se.role,
            se.points,
            se.created_at,
            COALESCE(cc.title, dc.text_i18n->>'en') AS challenge_title
        FROM score_events se
        LEFT JOIN channel_challenges cc ON cc.channel_id = se.challenge_id
        LEFT JOIN daily_challenges dc   ON dc.id = se.daily_challenge_id
        WHERE se.user_id = :uid
          AND se.created_at > COALESCE(:wm::timestamptz, '-infinity'::timestamptz)
          AND se.kind NOT IN ('winner','present','present_host','present_host_base','photo_host','submission')
        ORDER BY se.created_at DESC
        LIMIT :lim
    ");
    $eventStmt->bindValue(':uid', $callerId);
    $eventStmt->bindValue(':wm',  $watermark);
    $eventStmt->bindValue(':lim', $EVENT_LIMIT, \PDO::PARAM_INT);
    $eventStmt->execute();
    $events = array_map(static function (array $row): array {
        return [
            'id'              => $row['id'],
            'challenge_id'    => $row['challenge_id'],
            'challenge_title' => $row['challenge_title'], // may be null if deleted
            'kind'            => $row['kind'],
            'role'            => $row['role'],
            'points'          => (int) $row['points'],
            'created_at'      => $row['created_at'],
        ];
    }, $eventStmt->fetchAll(\PDO::FETCH_ASSOC) ?: []);

    // Scoring v2: one points total everywhere. "Month" is this season and both totals and
    // ranks come from the ledger by challenge date (as World › Players). My own totals are
    // summed live (the rankings are cached 45 s and may not hold the reward yet).
    try {
        $todayV2  = DailyClock::currentDate();
        $kindsV2  = Scoring::config()['season_kinds'];
        $sumStmt  = Database::pdo()->prepare("
            SELECT coalesce(sum(se.points), 0) AS alltime,
                   coalesce(sum(se.points) FILTER (WHERE se.kind IN (" . implode(',', array_fill(0, count($kindsV2), '?')) . ")
                        AND dc.challenge_date BETWEEN ?::date AND ?::date), 0) AS season
            FROM score_events se LEFT JOIN daily_challenges dc ON dc.id = se.daily_challenge_id
            WHERE se.user_id = ?
        ");
        $sumStmt->execute([...$kindsV2, substr($todayV2, 0, 7) . '-01', $todayV2, $callerId]);
        $sums = $sumStmt->fetch(\PDO::FETCH_ASSOC);
        $alltime        = (int) $sums['alltime'];
        $effectiveMonth = (int) $sums['season'];
        // $mine null: my points in that ranking's rows (a city counts the points earned there).
        $rankV2 = static function (string $period, ?string $city, ?int $mine) use ($todayV2, $callerId, $TOP_N): ?int {
            $rows = Ranks::playerRows($period, $city, $todayV2);
            if ($mine === null) {
                foreach ($rows as $r) if ($r['id'] === $callerId) $mine = (int) $r['points'];
            }
            if ((int) $mine <= 0) return null;
            $rank = 1;
            foreach ($rows as $r) {
                if ($r['id'] !== $callerId && (int) $r['points'] > $mine) $rank++;
            }
            return $rank <= $TOP_N ? $rank : null;
        };
        $alltimeGlobalRank = $rankV2('alltime', null, $alltime);
        $monthGlobalRank   = $rankV2('season', null, $effectiveMonth);
        $alltimeCityRank   = $cityId !== null ? $rankV2('alltime', (string) $cityId, null) : null;
        $monthCityRank     = $cityId !== null ? $rankV2('season', (string) $cityId, null) : null;
    } catch (\Throwable $e) {
        error_log('[score-celebration] v2 totals: ' . $e->getMessage());
    }

    Response::json([
        'points'       => $totalPoints,
        'event_count'  => $eventCount,
        'top_kind'     => $topKind,
        'events'       => $events,                                // PR17.1
        'events_truncated' => $eventCount > $EVENT_LIMIT,         // PR17.1
        'seen_until'   => $maxCreatedAt,
        'city_id'      => $cityId,
        'city_name'    => $cityName,
        'city_country' => $cityCountry,
        'top_n'        => $TOP_N,
        // Cached personal totals - the user's current grand totals AFTER the
        // gain has landed (sync_user_scores trigger keeps these up to date).
        // `points` above is the delta; these are "you now have N points".
        'total_alltime' => $alltime,
        'total_month'   => $effectiveMonth,
        'rank_alltime' => [
            'city'   => $alltimeCityRank,
            'global' => $alltimeGlobalRank,
        ],
        'rank_month' => [
            'city'   => $monthCityRank,
            'global' => $monthGlobalRank,
        ],
        // The user's CITY's rank among all cities (sum of all members'
        // points per city). Distinct from rank_*.city above which ranks
        // the USER among other users in the same city.
        'city_rank_alltime' => $cityRankInCitiesAlltime,
        'city_rank_month'   => $cityRankInCitiesMonth,
        // The redesigned victory screen (2026-11-07); older apps ignore it.
        'win'               => $win,
    ]);
});

$router->add('POST', '/api/v1/me/score-celebration/seen', function () {
    $authUser = AuthService::requireAuth();
    $callerId = $authUser['id'];

    $body      = Request::json() ?: [];
    $seenUntil = trim((string) ($body['seen_until'] ?? ''));
    if ($seenUntil === '') {
        Response::json(['error' => 'seen_until required'], 400);
    }

    // GREATEST clamps so a stale ack from a slow client can't roll the
    // watermark back. Postgres' GREATEST(null, x) yields null, hence the
    // explicit COALESCE - without it, a row whose score_celebrated_at is
    // still NULL would stay NULL after this ack.
    $stmt = Database::pdo()->prepare("
        UPDATE users
           SET score_celebrated_at = GREATEST(
               COALESCE(score_celebrated_at, '-infinity'::timestamptz),
               :su::timestamptz
           )
         WHERE id = :uid
    ");
    $stmt->execute(['su' => $seenUntil, 'uid' => $callerId]);

    Response::json(['ok' => true]);
});

// GET /api/v1/me/challenge-reveals
// Pending GROUP challenge result reveals for the caller - the UNREAD
// challenge_group_result_* notifications, returning each row's id + data. The
// client surfaces a role-specific reveal modal (winning photo / present /
// absent + the caller's points) and acks via POST /notifications/mark-read.
$router->add('GET', '/api/v1/me/challenge-reveals', function () {
    $authUser = AuthService::requireAuth();
    $callerId = $authUser['id'];

    $stmt = Database::pdo()->prepare("
        SELECT id, data::text AS data
        FROM notifications
        WHERE user_id = ?
          AND type IN ('challenge_group_result_photo', 'challenge_group_result_meet')
          AND is_read = FALSE
        ORDER BY created_at DESC
        LIMIT 20
    ");
    $stmt->execute([$callerId]);
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    // The caller's CURRENT total (fresh - the score trigger already cached it),
    // so the reveal modal can climb the running total like the +points popin.
    // Prefer the in-month total when present, else alltime.
    $meStmt = Database::pdo()->prepare("SELECT score_month, score_month_ref, score_alltime, current_city_id FROM users WHERE id = ?");
    $meStmt->execute([$callerId]);
    $me = $meStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    $monthRef = gmdate('Y-m');
    $myTotal  = (($me['score_month_ref'] ?? null) === $monthRef && (int) ($me['score_month'] ?? 0) > 0)
        ? (int) $me['score_month']
        : (int) ($me['score_alltime'] ?? 0);

    // Caller's CURRENT city + world rank (same compact shape the score popin
    // uses) so the reveal modal can show the rank rows too. Computed live.
    $ranks    = MonthlyRankService::ranksForUser($callerId);
    $cityName = null;
    $cityId   = $me['current_city_id'] ?? null;
    if ($cityId !== null && preg_match('/^city_(\d+)$/', (string) $cityId, $cm)) {
        $cityRow  = CityRepository::findById((int) $cm[1]);
        $cityName = $cityRow['name'] ?? null;
    }

    // Challenge titles, batched - the reveal modal names which challenge it was.
    $titles = [];
    $ids = [];
    foreach ($rows as $row) {
        $d = json_decode($row['data'] ?: '{}', true) ?: [];
        if (!empty($d['challengeId'])) $ids[] = $d['challengeId'];
    }
    $ids = array_values(array_unique($ids));
    if (!empty($ids)) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $tStmt = Database::pdo()->prepare("SELECT channel_id, title FROM channel_challenges WHERE channel_id IN ($in)");
        $tStmt->execute($ids);
        foreach ($tStmt->fetchAll(\PDO::FETCH_ASSOC) as $tr) {
            $titles[$tr['channel_id']] = $tr['title'] ?? null;
        }
    }

    $reveals = array_map(static function (array $row) use ($myTotal, $ranks, $cityName, $titles): array {
        $data = json_decode($row['data'] ?: '{}', true) ?: [];
        $data['id']             = $row['id'];   // notification id - used by the client to mark-read
        $data['myTotal']        = $myTotal;     // caller's current total (for the climbing animation)
        $data['challengeTitle'] = $titles[$data['challengeId'] ?? ''] ?? null;
        $data['rankCity']       = $ranks['city']   ?? null;
        $data['rankGlobal']     = $ranks['global'] ?? null;
        $data['rankTopN']       = $ranks['top_n']  ?? null;
        $data['cityName']       = $cityName;
        return $data;
    }, $rows);

    Response::json(['reveals' => $reveals]);
});

// GET /api/v1/leaderboard
// Powers the MY CITY pill ("You're #N in {city}") AND the dedicated
// Leaderboard screen. Single bounded read; same shape for both surfaces.
//
// Query params:
//   - scope  : 'city' (default) | 'world'
//   - period : 'month' (default) | 'alltime'
//   - limit  : 1..100, default 50
//   - offset : 0..10000, default 0
//   - city_id: optional override for scope='city'; format 'city_<int>'.
//              Falls back to caller's current_city_id when omitted.
//
// All queries are bounded:
//   - World: ORDER BY users.score_alltime / score_month DESC LIMIT/OFFSET on
//     users_score_alltime_desc / users_score_month_desc (idx in migrate.php).
//   - City : aggregates score_events via idx_score_events_city_month. Bounded
//     by city activity (rated challenges × 5 events each), NOT user count.
//
// Caller's own row (me.rank/points) computed with a strictly-greater COUNT
// against the same indexed scan, so a caller outside the page still gets
// their real rank. me.rank=null when the caller has no points in this
// scope/period - UI shows the "play to get on the board" prompt instead.
//
// List ranks are offset+i+1 (no tie-dedup - paginated leaderboard standard).
// me.rank uses true competition ranking, so ties at the top all show
// me.rank=1 if the caller is one of them.
$router->add('GET', '/api/v1/leaderboard', function () {
    // Public read - guests can browse city/world rankings (discovery surface).
    // $callerId is null for guests; it only personalizes the `me` block below,
    // and every "me" query degrades to no-row/null rank when id is null.
    $authUser = AuthService::currentUser();
    $callerId = $authUser['id'] ?? null;

    $scope  = in_array($_GET['scope']  ?? '', ['city', 'world', 'cities'], true) ? $_GET['scope']  : 'city';
    $period = in_array($_GET['period'] ?? '', ['month', 'alltime'], true) ? $_GET['period'] : 'month';

    $limit  = (int) ($_GET['limit']  ?? 50);
    if ($limit < 1)   $limit = 1;
    if ($limit > 100) $limit = 100;

    $offset = (int) ($_GET['offset'] ?? 0);
    if ($offset < 0)     $offset = 0;
    if ($offset > 10000) $offset = 10000;

    $currentMonth = gmdate('Y-m');

    // ── Resolve city for scope='city' ─────────────────────────────────────
    $cityId = null;
    if ($scope === 'city') {
        $cityIdRaw = $_GET['city_id'] ?? null;
        if ($cityIdRaw !== null && $cityIdRaw !== '') {
            if (!preg_match('/^city_[0-9]+$/', (string) $cityIdRaw)) {
                Response::json([
                    'error' => 'city_id must look like city_<integer>',
                    'code'  => 'invalid_city_id',
                ], 400);
            }
            $intId = (int) substr((string) $cityIdRaw, 5);
            if (CityRepository::findById($intId) === null) {
                Response::json(['error' => 'Unknown city', 'code' => 'unknown_city'], 404);
            }
            $cityId = $cityIdRaw;
        } else {
            $stmt = Database::pdo()->prepare("SELECT current_city_id FROM users WHERE id = ?");
            $stmt->execute([$callerId]);
            $cityId = $stmt->fetchColumn() ?: null;
            if ($cityId === null) {
                Response::json([
                    'error' => 'No city set - pick a city before viewing the leaderboard.',
                    'code'  => 'no_city',
                ], 400);
            }
        }
    }

    // Scoring v2: one points total everywhere. Players (world / city) read the same ledger sums
    // as World › Players (Ranks, by challenge date): month = this season, alltime = all time.
    // The city is where the points were earned, as in World › Players.
    if ($scope !== 'cities') {
        $rows  = Ranks::playerRows($period === 'month' ? 'season' : 'alltime', $scope === 'city' ? $cityId : null, DailyClock::currentDate());
        $ranks = Ranks::rankBy($rows, 'id', 'points');
        $entries = [];
        foreach (array_slice($rows, $offset, $limit) as $i => $r) {
            $entries[] = [
                'rank'           => $offset + $i + 1,
                'user_id'        => $r['id'],
                'displayName'    => $r['display_name'],
                'thumbAvatarUrl' => R2Uploader::thumbProxy($r['thumb']),
                'points'         => (int) $r['points'],
                'cityName'       => $r['city_name'] ?? null,
                'cityCountry'    => $r['city_country'] ?? null,
            ];
        }
        $mine = $callerId !== null && isset($ranks[$callerId]) ? $rows[$ranks[$callerId] - 1] : null;
        Response::json([
            'scope'     => $scope,
            'period'    => $period,
            'city_id'   => $scope === 'city' ? $cityId : null,
            'month_ref' => $period === 'month' ? $currentMonth : null,
            'limit'     => $limit,
            'offset'    => $offset,
            'entries'   => $entries,
            'me'        => ['user_id' => $callerId, 'rank' => $mine !== null ? $ranks[$callerId] : null, 'points' => $mine !== null ? (int) $mine['points'] : 0],
        ]);
    }

    $pdo = Database::pdo();
    $listRows = [];
    $myPoints = 0;
    $myRank   = null;

    if ($scope === 'world') {
        if ($period === 'alltime') {
            $list = $pdo->prepare("
                SELECT u.id, u.display_name,
                       -- PR39 - fall back to the full photo URL when the
                       -- thumbnail column hasn't been backfilled (legacy
                       -- uploads pre-date the thumb pipeline). Matches the
                       -- UserResource serializer used everywhere else.
                       COALESCE(u.profile_thumb_photo_url, u.profile_photo_url) AS profile_thumb_photo_url,
                       u.score_alltime AS points,
                       city_ch.name AS city_name, city_meta.country AS city_country
                FROM users u
                LEFT JOIN channels city_ch  ON city_ch.id        = u.current_city_id
                LEFT JOIN cities   city_meta ON city_meta.channel_id = u.current_city_id
                -- Zero-point users (incl. the @hilads admin) are shown too, ranked
                -- last. Pagination bounds the volume; page 1 still shows top scorers.
                WHERE u.deleted_at IS NULL AND NOT u.hidden_from_rankings
                ORDER BY u.score_alltime DESC, u.id ASC
                LIMIT :limit OFFSET :offset
            ");
            $list->execute([':limit' => $limit, ':offset' => $offset]);
            $listRows = $list->fetchAll(\PDO::FETCH_ASSOC);

            $me = $pdo->prepare("
                SELECT u.score_alltime AS my_points,
                       (SELECT COUNT(*) FROM users u2
                          WHERE u2.deleted_at IS NULL AND NOT u2.hidden_from_rankings
                            AND (u2.score_alltime > u.score_alltime
                                 OR (u2.score_alltime = u.score_alltime AND u2.id < u.id))) + 1 AS my_rank
                FROM users u
                WHERE u.id = ?
            ");
            $me->execute([$callerId]);
            $row = $me->fetch(\PDO::FETCH_ASSOC);
            $myPoints = $row ? (int) $row['my_points'] : 0;
            $myRank   = $row ? (int) $row['my_rank'] : null;
        } else {
            // Effective month points = 0 when the user hasn't scored THIS month
            // (stale/absent ref). Shows every user, incl. 0-pt + @hilads, ranked last.
            $list = $pdo->prepare("
                SELECT u.id, u.display_name,
                       COALESCE(u.profile_thumb_photo_url, u.profile_photo_url) AS profile_thumb_photo_url,
                       (CASE WHEN u.score_month_ref = :month THEN u.score_month ELSE 0 END) AS points,
                       city_ch.name AS city_name, city_meta.country AS city_country
                FROM users u
                LEFT JOIN channels city_ch   ON city_ch.id           = u.current_city_id
                LEFT JOIN cities   city_meta ON city_meta.channel_id = u.current_city_id
                WHERE u.deleted_at IS NULL AND NOT u.hidden_from_rankings
                ORDER BY (CASE WHEN u.score_month_ref = :month THEN u.score_month ELSE 0 END) DESC, u.id ASC
                LIMIT :limit OFFSET :offset
            ");
            $list->execute([':month' => $currentMonth, ':limit' => $limit, ':offset' => $offset]);
            $listRows = $list->fetchAll(\PDO::FETCH_ASSOC);

            $me1 = $pdo->prepare("SELECT score_month, score_month_ref FROM users WHERE id = ?");
            $me1->execute([$callerId]);
            $r1 = $me1->fetch(\PDO::FETCH_ASSOC);
            $myPoints = ($r1 && $r1['score_month_ref'] === $currentMonth) ? (int) $r1['score_month'] : 0;

            $me2 = $pdo->prepare("
                SELECT COUNT(*) + 1 FROM users
                WHERE deleted_at IS NULL AND NOT hidden_from_rankings
                  AND ((CASE WHEN score_month_ref = :month THEN score_month ELSE 0 END) > :mine
                       OR ((CASE WHEN score_month_ref = :month THEN score_month ELSE 0 END) = :mine AND id < :uid))
            ");
            $me2->execute([':month' => $currentMonth, ':mine' => $myPoints, ':uid' => $callerId]);
            $myRank = (int) $me2->fetchColumn();
        }
    } elseif ($scope === 'cities') {
        // Cities leaderboard - rank cities by the SUM of their members'
        // scores. Each city's total is the sum of users.score_alltime (or
        // score_month) of every user whose current_city_id resolves to
        // that city, restricted to users with > 0 points so dormant
        // accounts don't pad the total. Same join shape as the world
        // query for city name + country flag.
        if ($period === 'alltime') {
            $list = $pdo->prepare("
                SELECT u.current_city_id AS city_id,
                       SUM(u.score_alltime) AS points,
                       COUNT(*) AS user_count,
                       city_ch.name AS city_name,
                       city_meta.country AS city_country
                FROM users u
                LEFT JOIN channels city_ch   ON city_ch.id           = u.current_city_id
                LEFT JOIN cities   city_meta ON city_meta.channel_id = u.current_city_id
                WHERE u.deleted_at      IS NULL AND NOT u.hidden_from_rankings
                  AND u.current_city_id IS NOT NULL
                  AND u.score_alltime   > 0
                GROUP BY u.current_city_id, city_ch.name, city_meta.country
                HAVING SUM(u.score_alltime) > 0
                ORDER BY SUM(u.score_alltime) DESC, u.current_city_id ASC
                LIMIT :limit OFFSET :offset
            ");
            $list->execute([':limit' => $limit, ':offset' => $offset]);
            $listRows = $list->fetchAll(\PDO::FETCH_ASSOC);

            // "Me" on the cities tab = the caller's city's rank. Surface
            // it the same way (the row already appears in the list, but
            // the pinned variant carries the user out to it when ranked
            // outside the page).
            $me = $pdo->prepare("
                SELECT u.current_city_id, u.score_alltime
                FROM users u WHERE u.id = ?
            ");
            $me->execute([$callerId]);
            $r = $me->fetch(\PDO::FETCH_ASSOC);
            $myCityId = $r['current_city_id'] ?? null;
            if ($myCityId) {
                $tot = $pdo->prepare("
                    SELECT COALESCE(SUM(score_alltime), 0) AS total
                    FROM users
                    WHERE current_city_id = :city
                      AND deleted_at      IS NULL AND NOT hidden_from_rankings
                      AND score_alltime   > 0
                ");
                $tot->execute([':city' => $myCityId]);
                $myPoints = (int) $tot->fetchColumn();

                if ($myPoints > 0) {
                    $rk = $pdo->prepare("
                        WITH city_totals AS (
                            SELECT current_city_id, SUM(score_alltime) AS pts
                            FROM users
                            WHERE deleted_at      IS NULL AND NOT hidden_from_rankings
                              AND current_city_id IS NOT NULL
                              AND score_alltime   > 0
                            GROUP BY current_city_id
                            HAVING SUM(score_alltime) > 0
                        )
                        SELECT COUNT(*) + 1 FROM city_totals WHERE pts > :mine
                    ");
                    $rk->execute([':mine' => $myPoints]);
                    $myRank = (int) $rk->fetchColumn();
                }
            }
        } else {
            $list = $pdo->prepare("
                SELECT u.current_city_id AS city_id,
                       SUM(u.score_month) AS points,
                       COUNT(*) AS user_count,
                       city_ch.name AS city_name,
                       city_meta.country AS city_country
                FROM users u
                LEFT JOIN channels city_ch   ON city_ch.id           = u.current_city_id
                LEFT JOIN cities   city_meta ON city_meta.channel_id = u.current_city_id
                WHERE u.deleted_at      IS NULL AND NOT u.hidden_from_rankings
                  AND u.current_city_id IS NOT NULL
                  AND u.score_month_ref = :month
                  AND u.score_month     > 0
                GROUP BY u.current_city_id, city_ch.name, city_meta.country
                HAVING SUM(u.score_month) > 0
                ORDER BY SUM(u.score_month) DESC, u.current_city_id ASC
                LIMIT :limit OFFSET :offset
            ");
            $list->execute([':month' => $currentMonth, ':limit' => $limit, ':offset' => $offset]);
            $listRows = $list->fetchAll(\PDO::FETCH_ASSOC);

            $me = $pdo->prepare("
                SELECT u.current_city_id
                FROM users u WHERE u.id = ?
            ");
            $me->execute([$callerId]);
            $r = $me->fetch(\PDO::FETCH_ASSOC);
            $myCityId = $r['current_city_id'] ?? null;
            if ($myCityId) {
                $tot = $pdo->prepare("
                    SELECT COALESCE(SUM(score_month), 0) AS total
                    FROM users
                    WHERE current_city_id = :city
                      AND deleted_at      IS NULL AND NOT hidden_from_rankings
                      AND score_month_ref = :month
                      AND score_month     > 0
                ");
                $tot->execute([':city' => $myCityId, ':month' => $currentMonth]);
                $myPoints = (int) $tot->fetchColumn();

                if ($myPoints > 0) {
                    $rk = $pdo->prepare("
                        WITH city_totals AS (
                            SELECT current_city_id, SUM(score_month) AS pts
                            FROM users
                            WHERE deleted_at      IS NULL AND NOT hidden_from_rankings
                              AND current_city_id IS NOT NULL
                              AND score_month_ref = :month
                              AND score_month     > 0
                            GROUP BY current_city_id
                            HAVING SUM(score_month) > 0
                        )
                        SELECT COUNT(*) + 1 FROM city_totals WHERE pts > :mine
                    ");
                    $rk->execute([':month' => $currentMonth, ':mine' => $myPoints]);
                    $myRank = (int) $rk->fetchColumn();
                }
            }
        }
    } else {
        // City leaderboard - scoped by the USER's home city (the geolocated
        // current_city_id), NOT by score_events.city_id. A user appears on a
        // city's leaderboard iff they live there now; their total score (the
        // cached users.score_alltime / score_month) carries with them when
        // they move. Mirrors the world branch above and uses the same
        // u.current_city_id source the World tab badges with, so the two
        // views are always consistent.
        //
        // score_events.city_id is left intact as a historical tag (where
        // each event was awarded) but no longer drives leaderboard scoping.
        if ($period === 'alltime') {
            $list = $pdo->prepare("
                SELECT u.id, u.display_name,
                       COALESCE(u.profile_thumb_photo_url, u.profile_photo_url) AS profile_thumb_photo_url,
                       u.score_alltime AS points,
                       city_ch.name AS city_name, city_meta.country AS city_country
                FROM users u
                LEFT JOIN channels city_ch   ON city_ch.id           = u.current_city_id
                LEFT JOIN cities   city_meta ON city_meta.channel_id = u.current_city_id
                -- City members with 0 points are shown too (ranked last).
                WHERE u.deleted_at      IS NULL AND NOT u.hidden_from_rankings
                  AND u.current_city_id = :city
                ORDER BY u.score_alltime DESC, u.id ASC
                LIMIT :limit OFFSET :offset
            ");
            $list->execute([':city' => $cityId, ':limit' => $limit, ':offset' => $offset]);
            $listRows = $list->fetchAll(\PDO::FETCH_ASSOC);

            $me1 = $pdo->prepare("
                SELECT u.score_alltime, u.current_city_id
                FROM users u WHERE u.id = ?
            ");
            $me1->execute([$callerId]);
            $r1 = $me1->fetch(\PDO::FETCH_ASSOC);
            $inThisCity = $r1 && $r1['current_city_id'] === $cityId;
            $myPoints = $inThisCity ? (int) $r1['score_alltime'] : 0;

            if ($inThisCity) {
                $me2 = $pdo->prepare("
                    SELECT COUNT(*) + 1 FROM users
                    WHERE deleted_at      IS NULL AND NOT hidden_from_rankings
                      AND current_city_id = :city
                      AND (score_alltime > :mine OR (score_alltime = :mine AND id < :uid))
                ");
                $me2->execute([':city' => $cityId, ':mine' => $myPoints, ':uid' => $callerId]);
                $myRank = (int) $me2->fetchColumn();
            }
        } else {
            // Effective month points = 0 when the member hasn't scored THIS month;
            // shows every city member (incl. 0-pt), ranked last.
            $list = $pdo->prepare("
                SELECT u.id, u.display_name,
                       COALESCE(u.profile_thumb_photo_url, u.profile_photo_url) AS profile_thumb_photo_url,
                       (CASE WHEN u.score_month_ref = :month THEN u.score_month ELSE 0 END) AS points,
                       city_ch.name AS city_name, city_meta.country AS city_country
                FROM users u
                LEFT JOIN channels city_ch   ON city_ch.id           = u.current_city_id
                LEFT JOIN cities   city_meta ON city_meta.channel_id = u.current_city_id
                WHERE u.deleted_at      IS NULL AND NOT u.hidden_from_rankings
                  AND u.current_city_id = :city
                ORDER BY (CASE WHEN u.score_month_ref = :month THEN u.score_month ELSE 0 END) DESC, u.id ASC
                LIMIT :limit OFFSET :offset
            ");
            $list->execute([':city' => $cityId, ':month' => $currentMonth, ':limit' => $limit, ':offset' => $offset]);
            $listRows = $list->fetchAll(\PDO::FETCH_ASSOC);

            $me1 = $pdo->prepare("
                SELECT u.score_month, u.score_month_ref, u.current_city_id
                FROM users u WHERE u.id = ?
            ");
            $me1->execute([$callerId]);
            $r1 = $me1->fetch(\PDO::FETCH_ASSOC);
            $inThisCity = $r1 && $r1['current_city_id'] === $cityId;
            $myPoints   = ($inThisCity && $r1['score_month_ref'] === $currentMonth)
                ? (int) $r1['score_month'] : 0;

            if ($inThisCity) {
                $me2 = $pdo->prepare("
                    SELECT COUNT(*) + 1 FROM users
                    WHERE deleted_at      IS NULL AND NOT hidden_from_rankings
                      AND current_city_id = :city
                      AND ((CASE WHEN score_month_ref = :month THEN score_month ELSE 0 END) > :mine
                           OR ((CASE WHEN score_month_ref = :month THEN score_month ELSE 0 END) = :mine AND id < :uid))
                ");
                $me2->execute([':city' => $cityId, ':month' => $currentMonth, ':mine' => $myPoints, ':uid' => $callerId]);
                $myRank = (int) $me2->fetchColumn();
            }
        }
    }

    $entries = [];
    foreach ($listRows as $i => $r) {
        if ($scope === 'cities') {
            // Cities-scope rows describe a city, not a user. Same `rank`
            // + `points` + `cityName/cityCountry` keys as the user rows so
            // the frontend can share the basic row shape; user_id / avatar
            // are intentionally omitted (the row renders the flag + city
            // name instead).
            $entries[] = [
                'rank'        => $offset + $i + 1,
                'city_id'     => $r['city_id']      ?? null,
                'cityName'    => $r['city_name']    ?? null,
                'cityCountry' => $r['city_country'] ?? null,
                'userCount'   => (int) ($r['user_count'] ?? 0),
                'points'      => (int) $r['points'],
            ];
        } else {
            $entries[] = [
                'rank'           => $offset + $i + 1,
                'user_id'        => $r['id'],
                'displayName'    => $r['display_name'],
                'thumbAvatarUrl' => R2Uploader::thumbProxy($r['profile_thumb_photo_url']),
                'points'         => (int) $r['points'],
                // PR13: city + country for world-scope rendering. Null when the
                // user has no current_city_id set yet (rare). UI only renders
                // the pill on scope='world'; city scope hides it as redundant.
                'cityName'       => $r['city_name']    ?? null,
                'cityCountry'    => $r['city_country'] ?? null,
            ];
        }
    }

    Response::json([
        'scope'      => $scope,
        'period'     => $period,
        'city_id'    => $scope === 'city' ? $cityId : null,
        'month_ref'  => $period === 'month' ? $currentMonth : null,
        'limit'      => $limit,
        'offset'     => $offset,
        'entries'    => $entries,
        'me' => [
            'user_id' => $callerId,
            'rank'    => $myRank,
            'points'  => $myPoints,
        ],
    ]);
});

// GET /api/v1/leaderboard/week?scope=city|world&cityId=&limit=&offset= - weekly
// Most Local (V3-04, SPEC 9.8): points of the current Monday-to-Sunday week
// (by challenge date) from the score kinds with score_rules.counts_weekly, in
// the city where they were earned. Users without points this week are not
// listed. Open to guests (no `me` rank for them).
$router->add('GET', '/api/v1/leaderboard/week', function () {
    spotsRateLimit();
    $user  = AuthService::currentUser();
    $scope = ($_GET['scope'] ?? 'city') === 'world' ? 'world' : 'city';
    $cityId = null;
    if ($scope === 'city') {
        $cityId = dailyCityParam($user);
        if ($cityId === null) {
            Response::json(['error' => 'Give a cityId', 'code' => 'invalid_city'], 400);
        }
    }
    $limit  = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    [$from, $to] = Spots::week(DailyClock::currentDate());

    $entries = [];
    foreach (WeeklyLeaderboard::rows($cityId, $from, $to, $limit, $offset) as $i => $r) {
        $entries[] = [
            'rank'           => $offset + $i + 1,
            'user_id'        => $r['id'],
            'displayName'    => $r['display_name'],
            'thumbAvatarUrl' => R2Uploader::thumbProxy($r['profile_thumb_photo_url']),
            'points'         => (int) $r['points'],
            'cityName'       => $r['city_name'],
            'cityCountry'    => $r['city_country'],
        ];
    }
    $me = $user !== null ? WeeklyLeaderboard::mine($user['id'], $cityId, $from, $to) : ['rank' => null, 'points' => 0];
    Response::json([
        'scope'   => $scope,
        'period'  => 'week',
        'city_id' => $cityId !== null ? (int) substr($cityId, 5) : null,
        'week'    => ['from' => $from, 'to' => $to],
        'limit'   => $limit,
        'offset'  => $offset,
        'entries' => $entries,
        'me'      => ['user_id' => $user['id'] ?? null] + $me,
    ]);
});

// GET /api/v1/ranks?tab=players|cities|photos&period=today|yesterday|week|alltime&scope=city|world&cityId=
// The Ranks tab (V6). players: {entries[{rank, prevRank, points, user, city}], me{…, gap, next}}; cities:
// {entries[{rank, prevRank, city, photos, players, likes}], mine{…, gap, next}}; photos: {items[{rank, proof, prevRank (week)}] (a page:
// offset / limit, nextOffset, total; ranked by likes, comments, earliest posted), me{rank, proofId, votes, comments, gap},
// cityBest[{cityId, proof}] (yesterday), endsAt + played (today)}; players today: played too. prevRank null = new (or today: no movement).
$router->add('GET', '/api/v1/ranks', function () {
    spotsRateLimit();
    // Pull to refresh (?fresh=1, 2026-12-21): this request skips the rankings cache.
    Ranks::$fresh = ($_GET['fresh'] ?? '') === '1';
    $user   = AuthService::currentUser();
    $tab    = in_array($_GET['tab'] ?? '', ['players', 'cities', 'photos'], true) ? $_GET['tab'] : 'photos';
    $period = in_array($_GET['period'] ?? '', Ranks::PERIODS, true) ? $_GET['period'] : 'today';
    $scope  = in_array($_GET['scope'] ?? 'world', ['city', 'friends'], true) ? $_GET['scope'] : 'world';
    $today  = DailyClock::currentDate();
    $cityId = null;
    // The friends ranking (2026-12-23): me and my friends, the World's numbers. Signed in, Photos and Players only.
    $friendIds = null;
    if ($scope === 'friends') {
        if ($user === null || $tab === 'cities') $scope = 'world';
        else $friendIds = [$user['id'], ...FriendStreaks::friendIds($user['id'])];
    }
    if ($scope === 'city' && $tab !== 'cities') {
        $cityId = dailyCityParam($user);
        if ($cityId === null) $scope = 'world';
    }
    $base = ['tab' => $tab, 'period' => $period, 'scope' => $scope, 'cityId' => $cityId !== null ? (int) substr($cityId, 5) : null, 'date' => $today];
    // Scoring v2: this season (key, end, days left, pre-season) for the season tab and its header.
    if ($period === 'season') $base['season'] = Scoring::season($today);

    if ($tab === 'players') {
        if ($period === 'yesterday') $period = 'today';
        $out = $base + Ranks::players($period, $cityId, $user['id'] ?? null, $today, 50, $friendIds);
        if ($friendIds !== null) $out['friends'] = count($friendIds) - 1;
        if ($period === 'today') {
            // Whether I've played today (the podium's empty places: play, or invite a friend).
            $challenge = DailyChallengeRepository::findPublishedByDate($today);
            $out['played'] = $user !== null && $challenge !== null && DailyProofRepository::findMine((string) $challenge['id'], $user['id']) !== null;
        }
        Response::json($out);
    }
    if ($tab === 'cities') {
        if ($period === 'yesterday') $period = 'today';
        $mineCity = dailyCityParam($user);
        Response::json($base + Ranks::cities($period, $mineCity, $today));
    }

    // Photos: formatted proofs in ranking order (blocked authors left out).
    $format = static function (array $ids) use ($user): array {
        if ($ids === []) return [];
        $rows = DailyVotes::annotate(filterByBlocks(DailyProofRepository::findApprovedMany($ids), dailyBlocks($user), 'user_id', 'guest_id'), $user['id'] ?? null);
        $byId = [];
        foreach ($rows as $r) $byId[$r['id']] = DailyProofRepository::format($r, $user['id'] ?? null);
        return array_values(array_filter(array_map(static fn($id) => $byId[$id] ?? null, $ids)));
    };
    // The ranking (likes, then the earliest posted), a page at a time: each
    // photo keeps its rank in the whole ranking (a hidden author's photo leaves a gap, not a shift).
    $rows   = Ranks::photoRows($period, $cityId, $today);
    if ($friendIds !== null) {
        $keep = array_fill_keys($friendIds, true);
        $rows = array_values(array_filter($rows, static fn($r) => isset($keep[$r['user_id']])));
    }
    $limit  = max(1, min(50, (int) ($_GET['limit'] ?? 30)));
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $page   = array_slice($rows, $offset, $limit);
    $rankOf = [];
    foreach ($page as $i => $r) $rankOf[$r['id']] = $offset + $i + 1;
    // Week: each photo's movement since yesterday (prevRank null = new on the board).
    $prevOf = $period === 'week' ? Ranks::photoPrevRanks($rows) : null;
    $items = [];
    foreach ($format(array_column($page, 'id')) as $proof) {
        $items[] = ['rank' => $rankOf[$proof['id']], 'proof' => $proof]
            + ($prevOf !== null ? ['prevRank' => $prevOf[$proof['id']] ?? null] : []);
    }
    $out = $base + [
        'items'      => $items,
        'total'      => count($rows),
        'nextOffset' => $offset + $limit < count($rows) ? $offset + $limit : null,
        // My best photo of the period (the "You" bar), and today: whether I've played (the podium's empty places).
        'me'         => $user !== null ? Ranks::myBestPhoto($rows, $user['id']) : null,
    ];
    if ($friendIds !== null) {
        $out['friends'] = count($friendIds) - 1;
        // "N likes to pass [name]": the name of the photo above mine, among friends.
        if (($out['me']['rank'] ?? 1) > 1) {
            $above = $rows[$out['me']['rank'] - 2] ?? null;
            if ($above !== null) {
                $st = Database::pdo()->prepare("SELECT username, display_name FROM users WHERE id = ?");
                $st->execute([$above['user_id']]);
                $u = $st->fetch(PDO::FETCH_ASSOC) ?: [];
                $out['me']['next'] = ['displayName' => $u['display_name'] ?? null, 'username' => $u['username'] ?? null];
            }
        }
    }
    if ($period === 'yesterday' && $cityId === null && $friendIds === null) {
        $best = Ranks::cityBestIds(Ranks::dates('yesterday', $today)[0]);
        $out['cityBest'] = array_map(static fn(array $p) => ['proof' => $p], $format(array_values($best)));
    }
    if ($period === 'today') {
        $challenge = DailyChallengeRepository::findPublishedByDate($today);
        $out['endsAt'] = $challenge !== null ? DailyClock::window($today)[1]->getTimestamp() : null;
        $out['played'] = $user !== null && $challenge !== null && DailyProofRepository::findMine((string) $challenge['id'], $user['id']) !== null;
        // No liked photo yet: today's photos (newest first, "Be the first to vote"), and when there's none at all,
        // yesterday's podium so the screen is never empty.
        if ($rows === [] && $offset === 0) {
            $out['unliked'] = $format(Ranks::unlikedToday($cityId, $today, 30, $friendIds));
            if ($out['unliked'] === [] && $friendIds === null) {
                $out['yesterdayTop'] = [];
                foreach ($format(array_column(array_slice(Ranks::photoRows('yesterday', $cityId, $today), 0, 3), 'id')) as $i => $p) {
                    $out['yesterdayTop'][] = ['rank' => $i + 1, 'proof' => $p];
                }
            }
        }
    }
    Response::json($out);
});

// GET /api/v1/app/config - versions and switches for the app (V3-04). From
// 1.8.0 the app reads it at launch and on foreground: below latestVersion an
// "Update available" banner, below minVersion a blocking "Update required".
// The versions are the caller's platform's (X-Platform), set in Admin › App versions.
$router->add('GET', '/api/v1/app/config', function () {
    // Private: dualPhoto depends on who asks (the testers' allowlist).
    header('Cache-Control: private, max-age=300');
    header('Vary: X-Platform, Authorization, Cookie');
    $user = AuthService::currentUser();
    // The seasonal event (event mode), as on /daily/today; any failure: no event.
    try {
        $event = SeasonalEvents::forViewer(DailyClock::currentDate(), $user);
    } catch (\Throwable $e) {
        $event = null;
    }
    Response::json(AppConfig::payload(Request::platform(), $user['id'] ?? null) + ['event' => $event]);
});

// GET /api/v1/channels/{cityId}/people - the Chat people row (V3-04, SPEC 9.6):
// {nearby, hiNow, arrivalsWeek, tonight: [{id, title, startsAt, going}], min}.
// Counts below PeopleCounts::MIN are null. Open to guests, cached 30 s.
$router->add('GET', '/api/v1/channels/{cityId}/people', function (array $params) {
    spotsRateLimit();
    $n = filter_var($params['cityId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($n === false || CityRepository::findById($n) === null) {
        Response::json(['error' => 'Unknown city', 'code' => 'invalid_city'], 404);
    }
    Response::json(PeopleCounts::forCity($n));
});

// GET /api/v1/challenges/{challengeId}/acceptances
// Creator-only - list of who took on this challenge. For the challenge
// detail "Threads" tab in the new UI.
$router->add('GET', '/api/v1/challenges/{challengeId}/acceptances', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser  = AuthService::requireAuth();
    // Creator-only - own gate via created_by check below, so visibility
    // is irrelevant here (creator always passes the visibility filter
    // anyway, but unchecked makes the intent explicit).
    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null || $challenge['created_by'] !== $authUser['id']) {
        Response::json(['error' => 'Not allowed'], 403);
    }
    Response::json([
        'acceptances' => ChallengeAcceptanceRepository::getByChallenge($challengeId),
    ]);
});

// ── Personal invitations ─────────────────────────────────────────────────────
// After publishing, the creator can hand-pick city members and ping them with
// an in-app notification + push (with Accept / Ignore action buttons in the
// notification tray on native). Accepting just runs the same gated take-on
// path everyone else uses - invitations don't bypass mode/in-progress checks.

// POST /api/v1/challenges/{challengeId}/invite - body { userIds: [...] }
$router->add('POST', '/api/v1/challenges/{challengeId}/invite', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $inviter  = $authUser['id'];

    // Unchecked - creator gate below is the real authorization; creator
    // always passes visibility anyway.
    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    // Creator-only (the "invite people to take this on" button only shows for
    // the creator anyway - defence in depth).
    if (($challenge['created_by'] ?? null) !== $inviter) {
        Response::json(['error' => 'Only the creator can invite'], 403);
    }

    $body    = Request::json() ?? [];
    $userIds = array_values(array_filter(array_unique($body['userIds'] ?? []), fn($v) => is_string($v) && $v !== ''));
    if (empty($userIds)) {
        Response::json(['error' => 'No invitees'], 400);
    }
    // Cap fan-out per call - keeps the in-request loop bounded on non-FPM
    // (every send is in-request). 50 is plenty for a hand-picked list.
    if (count($userIds) > 50) {
        Response::json(['error' => 'Too many invitees (max 50)'], 400);
    }
    // No self-invite.
    $userIds = array_values(array_filter($userIds, fn($u) => $u !== $inviter));

    enforceRateLimit('challenge_invite', 60, 3600, $inviter);

    $inviterName = $authUser['display_name'] ?? 'Someone';
    $title       = $challenge['title'] ?? '';

    // Every selected invitee gets a fresh push. We used to skip people whose
    // invitation row was already 'accepted' on the assumption "they're in the
    // flow, no need to re-ping" - but that broke the creator's mental model:
    // they pick a name, hit send, see "Sent to 0", and assume the feature is
    // broken. A prior acceptance can also be stale (the take-on may have
    // since been cancelled / completed). The recipient is the better judge -
    // we send, the rate limit (60/h per inviter) prevents abuse, the accept
    // endpoint re-checks the take-on gates on tap.
    $sent   = [];
    $failed = [];
    foreach ($userIds as $inviteeId) {
        try {
            $res = ChallengeInvitationRepository::createOrTouch($challengeId, $inviter, $inviteeId);
            if ($res === null) {
                $failed[] = $inviteeId;
                continue;
            }
            $invitation = $res['row'];
            NotificationRepository::create(
                $inviteeId,
                'challenge_invitation',
                "{$inviterName} challenges you",
                $title,
                [
                    'challengeId'   => $challengeId,
                    'invitationId'  => $invitation['id'],
                    'inviterUserId' => $inviter,
                    'inviterName'   => $inviterName,
                    'challengeTitle'=> $title,
                ],
            );
            $sent[] = $inviteeId;
            error_log("[invite] sent challenge_invitation ch={$challengeId} from={$inviter} to={$inviteeId} invId=" . ($invitation['id'] ?? 'null'));
        } catch (\Throwable $e) {
            error_log('[challenges] invite send failed inv=' . $inviteeId . ': ' . $e->getMessage());
            $failed[] = $inviteeId;
        }
    }

    Response::json([
        'invited' => $sent,
        'count'   => count($sent),
        // `duplicates` kept for back-compat with older clients - now strictly
        // equals failed (the only non-sent bucket).
        'duplicates' => count($failed),
    ], 201);
});

// POST /api/v1/invitations/{invitationId}/accept
// Called from the push action button OR from the in-app notification list.
// Marks the invitation accepted, then joins the group challenge (same gates as
// /challenges/:id/accept). If the join can't proceed (closed, legacy row…), we
// still mark the invitation accepted but return the gate error so the client
// can show it.
$router->add('POST', '/api/v1/invitations/{invitationId}/accept', function (array $params) {
    $invitationId = $params['invitationId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $invitationId)) {
        Response::json(['error' => 'Invalid invitationId'], 400);
    }
    $authUser   = AuthService::requireAuth();
    $userId     = $authUser['id'];

    $invitation = ChallengeInvitationRepository::findById($invitationId);
    if ($invitation === null) {
        Response::json(['error' => 'Invitation not found'], 404);
    }
    if ($invitation['invitee_user_id'] !== $userId) {
        Response::json(['error' => 'Not your invitation'], 403);
    }

    ChallengeInvitationRepository::respond($invitationId, $userId, 'accepted');

    // Mirror the gates of /challenges/:id/accept. If any fails, the
    // invitation is marked accepted but we surface the gate error so the
    // client can deep-link them to the challenge page with the right toast.
    $challengeId = $invitation['challenge_id'];
    // Unchecked - the invitation row itself is the authorization. Invitees
    // need to reach private/friends challenges even when they aren't yet
    // in the visibility scope.
    $challenge   = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found', 'code' => 'gone'], 404);
    }
    if ($challenge['created_by'] === $userId) {
        Response::json(['error' => 'You created this', 'code' => 'not_creator', 'challengeId' => $challengeId], 403);
    }

    $existing = ChallengeAcceptanceRepository::findExisting($challengeId, $userId);
    if ($existing !== null) {
        Response::json(['acceptance' => $existing, 'challengeId' => $challengeId]);
    }

    // Legacy 1-to-1 take-ons were retired in Phase 5: an invitation to a
    // legacy row can't be taken on any more. Group rows join like /accept.
    if (($challenge['challenge_format'] ?? 'legacy') !== 'group') {
        Response::json(['error' => 'This challenge can no longer be taken on', 'code' => 'legacy_retired', 'challengeId' => $challengeId], 409);
    }
    if (!empty($challenge['closed_to_new_joins'])) {
        Response::json(['error' => 'This challenge is closed to new joins.', 'code' => 'closed_to_new_joins', 'challengeId' => $challengeId], 403);
    }

    try {
        $acceptance = ChallengeAcceptanceRepository::joinGroup($challengeId, $userId);
    } catch (\Throwable $e) {
        error_log('[invite-accept] group join failed ch=' . $challengeId . ' uid=' . $userId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to join challenge'], 500);
    }

    // Live update both sides (same payload shape as /accept's group join).
    try {
        $acceptedPayload = [
            'acceptance' => $acceptance,
            'challenge'  => [
                'id'             => $challenge['id'],
                'title'          => $challenge['title'],
                'challenge_type' => $challenge['challenge_type'],
                'mode'           => $challenge['mode'] ?? 'local',
            ],
            'acceptor' => [
                'id'             => $userId,
                'displayName'    => $authUser['display_name'] ?? null,
                'thumbAvatarUrl' => R2Uploader::thumbProxy($authUser['profile_thumb_photo_url'] ?? null),
            ],
        ];
        if (!empty($challenge['created_by'])) {
            broadcastChallengeAcceptedToWs($challenge['created_by'], $acceptedPayload);
        }
        broadcastChallengeAcceptedToWs($userId, $acceptedPayload);
    } catch (\Throwable $e) {
        error_log('[invite-accept] ws broadcast failed (non-fatal): ' . $e->getMessage());
    }
    try {
        if (!empty($challenge['created_by'])) {
            $acceptorName = $authUser['display_name'] ?? 'Someone';
            NotificationRepository::create(
                $challenge['created_by'],
                'challenge_group_join',
                'New joiner',
                "{$acceptorName} joined your challenge \"{$challenge['title']}\"",
                [
                    'challengeId'    => $challengeId,
                    'acceptanceId'   => $acceptance['id'] ?? null,
                    'acceptorName'   => $acceptorName,
                    'challengeTitle' => $challenge['title'] ?? '',
                    'mode'           => $challenge['mode'] ?? 'local',
                ],
            );
        }
    } catch (\Throwable $e) {
        error_log('[invite-accept] group join push failed (non-fatal): ' . $e->getMessage());
    }

    // The +2 join trigger fired inline → recalc the joiner's rank.
    try { MonthlyRankService::recalcAfterScoreChange($userId); } catch (\Throwable $e) {}

    Response::json(['acceptance' => $acceptance, 'challengeId' => $challengeId], 201);
});

// POST /api/v1/invitations/{invitationId}/ignore
$router->add('POST', '/api/v1/invitations/{invitationId}/ignore', function (array $params) {
    $invitationId = $params['invitationId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $invitationId)) {
        Response::json(['error' => 'Invalid invitationId'], 400);
    }
    $authUser   = AuthService::requireAuth();
    $userId     = $authUser['id'];

    $invitation = ChallengeInvitationRepository::findById($invitationId);
    if ($invitation === null) {
        Response::json(['error' => 'Invitation not found'], 404);
    }
    if ($invitation['invitee_user_id'] !== $userId) {
        Response::json(['error' => 'Not your invitation'], 403);
    }

    $updated = ChallengeInvitationRepository::respond($invitationId, $userId, 'ignored');
    Response::json($updated);
});

// Thread message routes removed - the 1:1 chat between creator + acceptor
// moved into the unified challenge channel (see /challenges/:id/messages).
// Acceptances no longer get an auto-created thread channel; the column
// stays on challenge_acceptances for historical rows but isn't surfaced.

// GET /api/v1/users/{userId}/challenges - challenges the user created or
// accepted, for the profile "Challenges" tab. Each item carries `is_owner`.
$router->add('GET', '/api/v1/users/{userId}/challenges', function (array $params) {
    $userId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $userId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }
    $user = UserRepository::findById($userId) ?? UserRepository::findByGuestId($userId);
    if ($user === null) {
        Response::json(['challenges' => []]);
        return;
    }
    // Visibility-aware: anon visitor sees public-only; logged-in viewer
    // also sees friends rows the profile-owner is in (via friend-of-creator
    // OR friend-of-acceptor branches in the helper) + private rows when
    // the viewer is the counterparty.
    $viewerId = AuthService::currentUser()['id'] ?? null;
    Response::json(['challenges' => ChallengeRepository::getByUser($user['id'], $viewerId)]);
});

// GET /api/v1/challenges/{challengeId}/participants
// LEGACY acceptor list - used by older read paths that want the active taker
// row + display name. Kept for back-compat with the existing mobile build.
// New code uses /channel-participants below.
$router->add('GET', '/api/v1/challenges/{challengeId}/participants', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    Response::json([
        'participants' => ChallengeRepository::getParticipants($challengeId),
        'count'        => ChallengeRepository::participantCount($challengeId),
    ]);
});

// GET /api/v1/challenges/{challengeId}/channel-participants
// Publicly visible list of channel members (people who clicked Join). Per
// spec the list is open - anyone can see who's in. Creator + active taker
// are NOT injected here (they have their own surfaces); a UI overlay
// composes "Challenger / Taker / Members" client-side.
//
// Capped at 100; clients can paginate later if a single challenge ever
// reaches that bound.
$router->add('GET', '/api/v1/challenges/{challengeId}/channel-participants', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    // Visibility-aware: anon hitting a friends/private challenge gets 404
    // (matches the rest of the surface; the list reveals existence too).
    $viewerId  = AuthService::currentUser()['id'] ?? null;
    if (ChallengeRepository::findById($challengeId, $viewerId) === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    Response::json([
        'members' => ChallengeParticipantRepository::listForChannel($challengeId, 100),
        'count'   => ChallengeParticipantRepository::countForChannel($challengeId),
    ]);
});

// GET /api/v1/challenges/{challengeId}/messages
// Channel chat - participation-gated. Creator + active acceptor are implicit
// participants; everyone else needs a challenge_participants row (created by
// clicking "Join this challenge"). Non-participants get 403 with
// code:'not_participant' so the client can render the public detail page
// instead of the chat.
$router->add('GET', '/api/v1/challenges/{challengeId}/messages', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }

    try {
        $viewerId = AuthService::currentUser()['id'] ?? null;
        // Visibility-aware existence check - anon/out-of-scope viewers
        // can't read messages on a friends/private challenge.
        $challenge = ChallengeRepository::findById($challengeId, $viewerId);
        if ($challenge === null) {
            Response::json(['error' => 'Challenge not found'], 404);
        }
        // PUBLIC challenges: skip the participation gate entirely. The
        // conversation is part of the public surface - any viewer
        // (including anon guests) can read. Same model city channels use.
        // FRIENDS / PRIVATE: keep the participation gate so only the
        // creator + active taker (+ explicit joiners) can read.
        $visibility = $challenge['visibility'] ?? 'public';
        if ($visibility !== 'public'
            && !ChallengeParticipantRepository::isParticipant($challengeId, $viewerId)) {
            Response::json([
                'error' => 'This challenge is private.',
                'code'  => 'not_participant',
            ], 403);
        }

        $beforeId = isset($_GET['before_id']) && is_string($_GET['before_id']) ? trim($_GET['before_id']) : null;
        $limit    = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
        // Legacy 1-1: each acceptance run is its own chat lane - read only the
        // active acceptance's messages (or NULL-stamped between runs). GROUP
        // challenges share ONE channel where every taker's submission must be
        // visible, so we read ALL lanes ('*').
        $isGroupChannel     = ($challenge['challenge_format'] ?? 'legacy') === 'group';
        $activeAcceptanceId = $isGroupChannel ? '*' : ChallengeAcceptanceRepository::findActiveAcceptanceId($challengeId);
        $res = MessageRepository::getByChallengeChannel($challengeId, $activeAcceptanceId, $beforeId ?: null, $limit);

        // PR58 - enrich each text/image message with the sender's
        // mode + vibe + primaryBadge so the author chip renders the
        // right pill (Local vs Traveler vs Ghost). Without this,
        // historical messages came back with no mode, the client
        // defaulted to 'exploring', and a Local user reading their
        // own past chat saw themselves labelled "Traveler" - the
        // user-reported bug. Mirrors the city-bootstrap path (see
        // routes/api.php around line 3088).
        $msgUserIds = [];
        foreach ($res['messages'] as $msg) {
            $t = $msg['type'] ?? 'text';
            if (($t === 'text' || $t === 'image') && !empty($msg['userId'])) {
                $msgUserIds[] = $msg['userId'];
            }
        }
        $msgUserIds = array_values(array_unique($msgUserIds));
        if (!empty($msgUserIds)) {
            $in   = implode(',', array_fill(0, count($msgUserIds), '?'));
            $stmt = Database::pdo()->prepare(
                "SELECT id, mode, vibe, created_at, profile_thumb_photo_url, profile_photo_url FROM users WHERE id IN ($in)"
            );
            $stmt->execute($msgUserIds);
            $userInfo = [];
            foreach ($stmt->fetchAll() as $row) {
                $userInfo[$row['id']] = [
                    'mode'         => $row['mode'] ?? null,
                    'vibe'         => $row['vibe'] ?? null,
                    'primaryBadge' => UserBadgeService::primaryForUser($row),
                    // Small proxied avatar thumbnail (other authors' bubbles).
                    'thumbAvatarUrl' => R2Uploader::thumbProxy($row['profile_thumb_photo_url'] ?? $row['profile_photo_url'] ?? null),
                ];
            }
            foreach ($res['messages'] as &$msg) {
                $t   = $msg['type'] ?? 'text';
                if ($t !== 'text' && $t !== 'image') continue;
                $uid = $msg['userId'] ?? null;
                if ($uid && isset($userInfo[$uid])) {
                    $msg['mode']         = $userInfo[$uid]['mode'];
                    $msg['vibe']         = $userInfo[$uid]['vibe'];
                    $msg['primaryBadge'] = $userInfo[$uid]['primaryBadge'];
                    $msg['contextBadge'] = null; // no host badge on challenge channels
                    $msg['thumbAvatarUrl'] = $userInfo[$uid]['thumbAvatarUrl'];
                } else {
                    // No user row resolved → ghost (anonymous or deleted).
                    $msg['mode']         = null;
                    $msg['vibe']         = null;
                    $msg['primaryBadge'] = ['key' => 'ghost', 'label' => 'Ghost'];
                    $msg['contextBadge'] = null;
                    $msg['thumbAvatarUrl'] = null;
                }
            }
            unset($msg);
        }

        // Hydrate emoji reactions - mirrors the city + event + conversation
        // GETs. Without this, reactions written via POST .../reactions live
        // in message_reactions but never come back to the client on history
        // load, so leaving + reopening the challenge channel reads as "the
        // reaction was lost". One query batched across the page of messages.
        $viewerGuestId = $_SERVER['HTTP_X_GUEST_ID'] ?? ($_COOKIE['guestId'] ?? null);
        MessageRepository::attachReactions($res['messages'], $viewerGuestId ?: null, $viewerId);

        Response::json(['messages' => $res['messages'], 'hasMore' => $res['hasMore']]);
    } catch (\Throwable $e) {
        error_log('[challenge-messages] GET failed for challenge ' . $challengeId . ': ' . $e->getMessage());
        Response::json(['error' => 'Failed to load messages'], 500);
    }
});

// POST /api/v1/challenges/{challengeId}/messages
// Send a message in the participation-gated channel. Only participants
// (creator / active taker implicitly, anyone else who joined) can post.
// Guest senders no longer have a path in - the new model is registered-only.
$router->add('POST', '/api/v1/challenges/{challengeId}/messages', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }

    // Visibility-aware - anon/out-of-scope can't post to a friends/private
    // challenge. PUBLIC channels open the post path to anyone (mirrors
    // the city channel post route - guestId + nickname is enough).
    $viewerIdForVisibility = AuthService::currentUser()['id'] ?? null;
    $challenge = ChallengeRepository::findById($challengeId, $viewerIdForVisibility);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    $visibility = $challenge['visibility'] ?? 'public';
    if ($visibility !== 'public'
        && !ChallengeParticipantRepository::isParticipant($challengeId, $viewerIdForVisibility)) {
        Response::json([
            'error' => 'This challenge is private.',
            'code'  => 'not_participant',
        ], 403);
    }

    $body = Request::json();
    if ($body === null) {
        Response::json(['error' => 'Invalid JSON body'], 400);
    }

    $guestId  = $body['guestId']  ?? null;
    $nickname = $body['nickname'] ?? null;
    $content  = $body['content']  ?? null;
    $type     = $body['type']     ?? 'text';
    $imageUrl = $body['imageUrl'] ?? null;

    enforceRateLimit('challenge_message', 45, 300, $challengeId);
    // Bans (security audit M7: these chats had no check; the account too, not only the guest id and network).
    if (BanRepository::isBanned(GuestIdentity::current(), Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }
    // Guest-specific global cap. Per-IP, NOT scoped to a single
    // challenge - stops a single attacker from rotating across many
    // public challenges to bypass the per-challenge bucket above.
    // Registered users skip this; their per-challenge cap already
    // applies and they're identified.
    if ($viewerIdForVisibility === null) {
        enforceRateLimit('guest_challenge_message', 90, 300);
    }

    if (!isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId is required'], 400);
    }
    if (empty($nickname) || !is_string($nickname)) {
        Response::json(['error' => 'nickname is required'], 400);
    }
    $nickname = mb_substr(trim(strip_tags($nickname)), 0, 32);
    if ($nickname === '') {
        Response::json(['error' => 'nickname must not be empty'], 400);
    }
    if (!in_array($type, ['text', 'image'], true)) {
        Response::json(['error' => 'type must be text or image'], 400);
    }

    $senderUser   = AuthService::currentUser();
    $senderUserId = $senderUser['id'] ?? null;

    // Stamp every write with the currently-active acceptance so the chat
    // is scoped per run. NULL is correct when there is no active run (the
    // creator chatting between acceptances, etc.) - those messages will
    // be hidden the moment a new acceptor lands and the read filter
    // tightens to the new acceptance id.
    $activeAcceptanceId = ChallengeAcceptanceRepository::findActiveAcceptanceId($challengeId);

    if ($type === 'image') {
        if (empty($imageUrl) || !is_string($imageUrl)) {
            Response::json(['error' => 'imageUrl is required for image messages'], 400);
        }
        $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/') . '/';
        if (!str_starts_with($imageUrl, $r2Base)) {
            Response::json(['error' => 'Invalid image URL'], 400);
        }
        $filename = basename(parse_url($imageUrl, PHP_URL_PATH) ?? '');
        if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $filename)) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }
        // Only an upload of the caller's own (security audit H4: never someone else's photo).
        if (!Uploads::useBy($filename, AuthService::currentUser()['id'] ?? null, GuestIdentity::current())) {
            Response::json(['error' => 'Invalid image reference'], 400);
        }
        try {
            $message = MessageRepository::addImage($challengeId, $guestId, $nickname, $imageUrl, $senderUserId, $activeAcceptanceId);
        } catch (\Throwable $e) {
            error_log("[challenge-msg] DB error inserting image message challengeId={$challengeId}: " . $e->getMessage());
            Response::json(['error' => 'Failed to send message'], 500);
        }
    } else {
        if (empty($content) || !is_string($content)) {
            Response::json(['error' => 'content is required'], 400);
        }
        if (strlen($content) > 1000) {
            Response::json(['error' => 'content must not exceed 1000 characters'], 400);
        }
        $modMsgHit = ModerationService::check($content);
        if ($modMsgHit !== null) {
            error_log("[moderation] challenge message blocked challengeId={$challengeId} reason={$modMsgHit['reason']} hit={$modMsgHit['hit']}");
            Response::json([
                'error' => 'Your message was flagged by moderation - please rephrase.',
                'code'  => 'moderation_blocked',
            ], 422);
        }
        try {
            $replySnap = resolveReplySnapshot($body['replyToMessageId'] ?? null);
            $mentions  = sanitizeMentions($body['mentions'] ?? null, 'challenge', $challengeId, $content);
            $message = MessageRepository::add(
                $challengeId, $guestId, $nickname, $content, $senderUserId,
                $replySnap['id'] ?? null,
                $replySnap['nickname'] ?? null,
                $replySnap['content']  ?? null,
                $replySnap['type']     ?? 'text',
                $mentions,
                $activeAcceptanceId
            );
        } catch (\Throwable $e) {
            error_log("[challenge-msg] DB error inserting message challengeId={$challengeId}: " . $e->getMessage());
            Response::json(['error' => 'Failed to send message'], 500);
        }
    }

    $message = enrichBroadcastMessage($message, $senderUser ?? null);
    broadcastMessageToWs($challengeId, $message);

    // Fan out a push to everyone watching the challenge chat (creator +
    // active takers + explicit spectators), minus the sender. The
    // per-channel toggle pill controls who actually receives it - 'off'
    // suppresses, anything else allows. Non-fatal: a notification failure
    // must not prevent the message response from reaching the sender.
    try {
        $chForNotif = ChallengeRepository::findByIdUnchecked($challengeId);
        $chTitle    = is_array($chForNotif) ? ($chForNotif['title'] ?? '') : '';
        $titleLine  = $chTitle !== '' ? ($nickname . ' in ' . $chTitle) : $nickname;
        $bodyPreview = $type === 'image' ? 'Sent an image' : mb_substr((string)($content ?? ''), 0, 100);
        NotificationRepository::notifyChallengeChannelMessage(
            $challengeId,
            $senderUserId,
            'challenge_message',
            $titleLine,
            $bodyPreview,
            [
                'challengeId'    => $challengeId,
                'challengeTitle' => $chTitle,
                'senderName'     => $nickname,
                'senderUserId'   => $senderUserId,
                'messageId'      => $message['id'] ?? null,
            ],
            mentionUserIds($mentions ?? []),
        );
        // @mention notifications - higher-signal than the participant ping above.
        if (!empty($mentions ?? [])) {
            notifyMentions(
                $mentions,
                $senderUserId,
                $nickname . ' mentioned you in ' . $chTitle,
                $bodyPreview,
                ['challengeId' => $challengeId, 'challengeTitle' => $chTitle, 'messageId' => $message['id'] ?? null, 'senderName' => $nickname, 'senderUserId' => $senderUserId],
            );
        }
    } catch (\Throwable $e) {
        error_log("[challenge-msg] notification error challengeId={$challengeId}: " . get_class($e) . ': ' . $e->getMessage());
        // Do not rethrow - the message was saved and broadcast successfully.
    }

    Response::json($message, 201);
});

// POST /api/v1/challenges/{challengeId}/messages/{messageId}/reactions
// Toggle a reaction on a challenge-channel message. Mirrors the city +
// event endpoints - same 5 allowed emojis, same toggleMessageReaction
// semantics, broadcasts via WS to the challenge channel so other readers
// see the pill update live without polling.
$router->add('POST', '/api/v1/challenges/{challengeId}/messages/{messageId}/reactions', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    $messageId   = $params['messageId']   ?? '';

    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    if ($messageId === '') {
        Response::json(['error' => 'Invalid messageId'], 400);
    }

    $body    = Request::json();
    $emoji   = trim((string) ($body['emoji'] ?? ''));
    $guestId = $body['guestId'] ?? null;

    $allowedEmojis = ['❤️', '👍', '😂', '😮', '🔥'];
    if (!in_array($emoji, $allowedEmojis, true)) {
        Response::json(['error' => 'Invalid emoji'], 400);
    }

    $userId = AuthService::currentUser()['id'] ?? null;
    if ($userId === null && !isValidGuestId($guestId)) {
        Response::json(['error' => 'guestId or auth token required'], 400);
    }

    // Participation gate mirrors GET/POST messages: skipped on PUBLIC
    // challenges so any reader can react. Friends/private remain gated.
    $challenge = ChallengeRepository::findById($challengeId, $userId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    $visibility = $challenge['visibility'] ?? 'public';
    if ($visibility !== 'public'
        && !ChallengeParticipantRepository::isParticipant($challengeId, $userId)) {
        Response::json(['error' => 'Not a participant', 'code' => 'not_participant'], 403);
    }

    $result = toggleMessageReaction($messageId, $emoji, $guestId, $userId);
    // Use the challenge id directly - broadcastReactionToWs accepts string
    // channel ids (mirrors how broadcastMessageToWs is called above).
    broadcastReactionToWs($challengeId, $messageId, $result['reactions']);

    Response::json(['reactions' => $result['reactions']]);
});

// ── Challenge privacy votes ─────────────────────────────────────────────────
//
// Mutual go-private flow for Local challenges (International is always
// public, enforced in ChallengeRepository::update/create). Both the creator
// and the single acceptor must vote 'agreed' before the channel flips to
// visibility='private'. Spec confirmed: no notification fires on the
// public → private transition itself (silent flip), only on the initial
// request so the other party knows to respond.

// GET /api/v1/challenges/{challengeId}/privacy
// Returns both vote rows (if any) + a small `state` summary the UI uses
// to render the privacy panel. Available to creator + acceptor only.
$router->add('GET', '/api/v1/challenges/{challengeId}/privacy', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser  = AuthService::requireAuth();
    $userId    = $authUser['id'];
    // Unchecked - privacy view is gated by participation (creator OR
    // acceptor); we don't want to leak the row's existence to friends
    // who happen to see it on the public surface.
    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }

    // Participation is signalled as a flag, not a status code, so the
    // browser console stays clean. Non-participants get a minimal payload
    // (mode + isParticipant=false) - enough for the client to silently
    // hide the panel. International rows are kept on the 200 path too (the
    // panel still has work to do for them: the intl-locked explainer +
    // the current-visibility line).
    $isCreator  = ($challenge['created_by'] ?? null) === $userId;
    $acceptance = ChallengeAcceptanceRepository::findExisting($challengeId, $userId);
    $isAcceptor = $acceptance !== null && ($acceptance['phase'] ?? null) !== 'rejected';
    $mode       = $challenge['mode'] ?? 'local';

    if (!$isCreator && !$isAcceptor) {
        Response::json([
            'mode'              => $mode,
            'currentVisibility' => $challenge['visibility'] ?? 'public',
            'isParticipant'     => false,
            'canVote'           => false,
            'votes'             => [],
        ]);
    }

    $votes        = ($mode === 'local')
        ? ChallengePrivacyRepository::getByChallenge($challengeId)
        : [];
    $byUser       = [];
    foreach ($votes as $v) { $byUser[$v['user_id']] = $v; }
    $myVote       = $byUser[$userId]['status']                     ?? null;
    $creatorVote  = $byUser[$challenge['created_by'] ?? '']['status'] ?? null;
    $acceptorRow  = ChallengeAcceptanceRepository::getByChallenge($challengeId)[0] ?? null;
    $acceptorId   = $acceptorRow['acceptor_user_id'] ?? null;
    $acceptorVote = $acceptorId !== null ? ($byUser[$acceptorId]['status'] ?? null) : null;

    Response::json([
        'mode'              => $mode,
        'currentVisibility' => $challenge['visibility'] ?? 'public',
        'isParticipant'     => true,
        'myVote'            => $myVote,
        'creatorVote'       => $creatorVote,
        'acceptorVote'      => $acceptorVote,
        'acceptorUserId'    => $acceptorId,
        // canVote = Local + counterparty exists + not already private. The
        // panel hides the vote block when this is false (and shows the
        // appropriate hint instead).
        'canVote'           => $mode === 'local'
                                 && $acceptorId !== null
                                 && ($challenge['visibility'] ?? 'public') !== 'private',
        'votes'             => $votes,
    ]);
});

// POST /api/v1/challenges/{challengeId}/privacy/vote - body { vote: 'agreed' | 'denied' }
// Records the caller's vote. On the second 'agreed' we flip visibility to
// 'private' and clear the vote rows (so a future round starts clean).
$router->add('POST', '/api/v1/challenges/{challengeId}/privacy/vote', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }
    if ($challenge['mode'] !== 'local') {
        Response::json(['error' => 'International challenges are always public', 'code' => 'intl_locked'], 422);
    }
    if (($challenge['visibility'] ?? 'public') === 'private') {
        Response::json(['error' => 'Already private', 'code' => 'already_private'], 409);
    }

    $body = Request::json();
    $vote = is_array($body) ? ($body['vote'] ?? null) : null;
    if (!in_array($vote, ChallengePrivacyRepository::ALLOWED_STATUSES, true)) {
        Response::json([
            'error' => 'vote must be "agreed" or "denied"',
            'code'  => 'invalid_vote',
        ], 400);
    }

    $isCreator  = ($challenge['created_by'] ?? null) === $userId;
    $acceptance = ChallengeAcceptanceRepository::findExisting($challengeId, $userId);
    $isAcceptor = $acceptance !== null && ($acceptance['phase'] ?? null) !== 'rejected';
    if (!$isCreator && !$isAcceptor) {
        Response::json(['error' => 'Not a participant', 'code' => 'not_participant'], 403);
    }

    // Need a counterparty for the mutual flow - refuse the vote if the
    // challenge is still available (no acceptor yet) or the acceptor's
    // row is rejected. Frontend should hide the action in those states
    // anyway; this is defence-in-depth.
    $acceptances = ChallengeAcceptanceRepository::getByChallenge($challengeId);
    $acceptorId  = null;
    foreach ($acceptances as $a) {
        if (($a['phase'] ?? null) !== 'rejected') {
            $acceptorId = $a['acceptor_user_id'];
            break;
        }
    }
    if ($acceptorId === null) {
        Response::json([
            'error' => 'No counterparty - challenge has not been taken on yet',
            'code'  => 'no_counterparty',
        ], 409);
    }

    enforceRateLimit('challenge_privacy_vote', 20, 300, $challengeId);

    ChallengePrivacyRepository::vote($challengeId, $userId, $vote);

    $creatorId = $challenge['created_by'] ?? null;
    $flipped   = false;
    if ($vote === 'agreed' && $creatorId !== null
        && ChallengePrivacyRepository::bothAgreed($challengeId, $creatorId, $acceptorId)) {
        // Use the internal setVisibility - update()'s owner gate would
        // reject the acceptor as caller, and update()'s input rule strips
        // 'private'. Both are correct for the regular edit form; the
        // mutual flow is the one exception.
        ChallengeRepository::setVisibility($challengeId, 'private');
        ChallengePrivacyRepository::reset($challengeId);
        $flipped = true;
    }

    // Notify the other party of the vote (only on first signal, not on the
    // silent flip - spec). We don't push when the action was 'agreed' AND
    // it caused the flip - the other side already voted 'agreed', they
    // know what's happening; the visibility change itself is intentionally
    // quiet (no surprise UI for them).
    if (!$flipped) {
        $otherId = $userId === $creatorId ? $acceptorId : $creatorId;
        if ($otherId !== null) {
            try {
                $voterUser  = UserRepository::findById($userId);
                $voterName  = $voterUser['display_name'] ?? 'Someone';
                $title      = $challenge['title']        ?? 'this challenge';
                $body       = $vote === 'agreed'
                    ? "{$voterName} wants to make \"{$title}\" private - your turn to vote"
                    : "{$voterName} declined to make \"{$title}\" private";
                NotificationRepository::create(
                    $otherId,
                    'challenge_privacy_vote',
                    $vote === 'agreed' ? 'Go private?' : 'Stays public',
                    $body,
                    [
                        'challengeId' => $challengeId,
                        'vote'        => $vote,
                        'voterUserId' => $userId,
                        'voterName'   => $voterName,
                    ]
                );
            } catch (\Throwable $e) {
                error_log('[challenges] privacy-vote notif failed (non-fatal): ' . $e->getMessage());
            }
        }
    }

    Response::json([
        'ok'              => true,
        'myVote'          => $vote,
        'flippedToPrivate' => $flipped,
        'visibility'      => $flipped ? 'private' : ($challenge['visibility'] ?? 'public'),
    ]);
});

// DELETE /api/v1/challenges/{challengeId}/privacy/vote
// Withdraw the caller's vote. Used when a user opens the privacy flow
// then changes their mind before the other party has responded.
$router->add('DELETE', '/api/v1/challenges/{challengeId}/privacy/vote', function (array $params) {
    $challengeId = $params['challengeId'] ?? '';
    if (!preg_match('/^[a-f0-9]{16}$/', $challengeId)) {
        Response::json(['error' => 'Invalid challengeId'], 400);
    }
    $authUser = AuthService::requireAuth();
    $userId   = $authUser['id'];

    $challenge = ChallengeRepository::findByIdUnchecked($challengeId);
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found'], 404);
    }

    $cleared = ChallengePrivacyRepository::clearVote($challengeId, $userId);
    Response::json(['ok' => true, 'cleared' => $cleared]);
});

// Challenge anonymization endpoints removed - pseudonymous-by-default
// identities already serve this purpose. The SSR layer strips participant
// usernames from indexable HTML/JSON-LD (see composeChallengeJsonLd) so
// crawlers never index member display names anyway; in-app the UI keeps
// showing the real username (chosen by the user, expected by them).

// Challenge comments lane endpoints removed - Hilads channels are
// conversational by default, so we use the unified challenge channel
// (existing /challenges/:id/messages) for ALL chatter. Participant roles
// surface as render-time badges on the message rows (Challenger / Taker).

// GET /api/v1/sitemap/challenges
// All indexable challenges (open + validated) across every city. Validated
// ones stay indexed - they're permanent content, not removed pages. Used by
// apps/web/api/sitemap.mjs to advertise /challenge/<slug>-<id> to crawlers.
// LIMIT 40000 = one sitemap file; realistic counts are far below it.
$router->add('GET', '/api/v1/sitemap/challenges', function () {
    // updated_at is bumped on every edit + validate, so this is a real
    // change-signal - Google re-crawls when the <lastmod> moves. Pre-migration
    // rows defaulted to migration time, so they had a single "everything
    // changed" wave once and then went quiet.
    // Only public challenges are indexable. Friends/private rows are kept
    // out of the sitemap and rely on the per-page meta tag (`noindex` for
    // non-public) to keep crawlers from caching them via direct URL.
    $stmt = Database::pdo()->query("
        SELECT cc.channel_id                              AS id,
               cc.title                                   AS title,
               EXTRACT(EPOCH FROM cc.updated_at)::INTEGER AS updated_at
        FROM channel_challenges cc
        JOIN channels c ON c.id = cc.channel_id
        WHERE c.status = 'active'
          AND cc.visibility = 'public'
        ORDER BY cc.updated_at DESC
        LIMIT 40000
    ");
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    Response::json([
        'challenges' => array_map(static fn(array $r) => [
            'id'         => $r['id'],
            'title'      => $r['title'],
            'updated_at' => (int) $r['updated_at'],
        ], $rows),
        'total'      => count($rows),
    ]);
});

// ── TEMPORARY: Sentry test endpoint ──────────────────────────────────────────
// Remove this route once Sentry integration is confirmed.
// Protected: only active when MIGRATION_KEY is set in env.
// Usage: GET /internal/sentry-test?key=YOUR_MIGRATION_KEY
$router->add('GET', '/internal/sentry-test', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals($expectedKey, $providedKey)) {
        Response::json(['error' => 'Forbidden'], 403);
    }

    \Sentry\captureMessage('Hilads backend Sentry test - OK');

    Response::json(['ok' => true, 'message' => 'Sentry test event sent']);
});
// ── END TEMPORARY ─────────────────────────────────────────────────────────────

// ══════════════════════════════════════════════════════════════════════════════
// DAILY CHALLENGE - docs/daily-challenge/API.md
// ══════════════════════════════════════════════════════════════════════════════
// One universal challenge per day, live from the daily drop (DAILY_DROP_UTC,
// default 02:00) until the next. Reads are public (guests can view); posting a
// proof needs an account (AUDIT Q4). Moderation, channel cards and the drop
// cron come in later prompts.

/** 'city_N' from ?cityId=N, else the viewer's current city, else null. */
function dailyCityParam(?array $user): ?string
{
    if (isset($_GET['cityId'])) {
        $n = filter_var($_GET['cityId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($n === false || CityRepository::findById($n) === null) {
            Response::json(['error' => 'Unknown city', 'code' => 'invalid_city'], 400);
        }
        return 'city_' . $n;
    }
    $current = $user['current_city_id'] ?? null;
    return is_string($current) && preg_match('/^city_\d+$/', $current) ? $current : null;
}

/**
 * ", current_city_source = '<source>'" for a users.current_city_id write, or
 * "" until migrate.php added the column (so a deploy before the migration
 * keeps placing users). Cached 5 min per server (a static alone only lasted
 * one request under mod_php); an error is not cached.
 */
function citySourceSql(string $source): string
{
    static $has = null;
    if ($has === null) {
        $r = Cache::remember('schema_users_current_city_source_v1', 300, static function (): ?array {
            try {
                $stmt = Database::pdo()->query("
                    SELECT 1 FROM information_schema.columns WHERE table_name = 'users' AND column_name = 'current_city_source'
                ");
                return ['ok' => $stmt !== false && $stmt->fetchColumn() !== false];
            } catch (\Throwable) {
                return null;
            }
        });
        $has = (bool) ($r['ok'] ?? false);
    }
    return $has ? ", current_city_source = '{$source}'" : '';
}

/**
 * Where the viewer is (Today's "Answer for [city]", Represent your city): the
 * account's current city, else a guest's ?hereId= (&hereSource=gps|ip). Not
 * the browsed scope (?cityId=). {id, name, country, source: gps | set | ip,
 * presence} or null when unknown. source ip = a guess (an IP-placed first
 * join, a profile's home city): Today offers "Not in [city]? Change".
 */
function dailyHere(?array $user, ?array $challenge, ?string $scopeCityId, ?array $scopePresence): ?array
{
    if ($user !== null) {
        $cityId = $user['current_city_id'] ?? null;
        $source = match ($user['current_city_source'] ?? null) { 'gps' => 'gps', 'manual' => 'set', default => 'ip' };
    } else {
        $n      = filter_var($_GET['hereId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $cityId = $n !== false && $n !== null ? 'city_' . $n : null;
        $source = ($_GET['hereSource'] ?? null) === 'gps' ? 'gps' : 'ip';
    }
    if (!is_string($cityId) || !preg_match('/^city_(\d+)$/', $cityId, $m) || ($row = CityRepository::findById((int) $m[1])) === null) {
        return null;
    }
    $presence = null;
    if ($challenge !== null) {
        try {
            $presence = $cityId === $scopeCityId && $scopePresence !== null ? $scopePresence
                : DailyPresence::payload($cityId, (string) $challenge['id'],
                                         $user !== null ? (DailyProofRepository::findMine($challenge['id'], $user['id']) ?: null) : null);
        } catch (\Throwable $e) {
            error_log('[daily] here presence failed: ' . $e->getMessage());
        }
    }
    return ['id' => (int) $m[1], 'name' => $row['name'] ?? null, 'country' => CityRepository::countryOf((int) $m[1]),
            'source' => $source, 'presence' => $presence];
}

/** Load a proof the viewer owns, or answer 404/403. */
function dailyOwnProof(string $proofId, array $user): array
{
    $proof = preg_match('/^[a-f0-9]{16}$/', $proofId) ? DailyProofRepository::findById($proofId) : null;
    if ($proof === null) {
        Response::json(['error' => 'Proof not found', 'code' => 'not_found'], 404);
    }
    if ($proof['user_id'] !== $user['id']) {
        Response::json(['error' => 'Not your proof', 'code' => 'forbidden'], 403);
    }
    return $proof;
}

/**
 * Gate a proof write: banned users are refused, the caption passes the text
 * filter. Answers 403/422 itself.
 */
function dailyGateProofWrite(array $user, array $fields): void
{
    // An unconfirmed account posts like any other (2026-12-20, owner: the code stopped 4 of 6 first photos). Its contest
    // points wait for the email (Contest::load); the app asks gently after the first photo.
    if (BanRepository::isBanned($user['guest_id'] ?? null, Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }
    if (isset($fields['caption']) && ModerationService::check($fields['caption']) !== null) {
        Response::json(['error' => 'Your caption was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked'], 422);
    }
}

/**
 * After a proof is written (or edited) it goes live at once - no review queue
 * (the founder's call, 2026-10-21). Players are the moderation: 3 reports hide
 * a photo and send it back to review with an alert to the admin
 * (DailyModerationService::report; an edit does not bring it back), and the
 * back office can still remove it. Returns the row.
 */
function dailyAfterProofWrite(string $proofId): array
{
    // A photo hidden by reports stays hidden when edited: the admin decides.
    if (DailyModerationService::heldByReports($proofId)) {
        $proof = DailyProofRepository::findById($proofId);
        DailyModerationService::alertAdminQueue($proof);
        return $proof;
    }
    DailyAdminService::$actor = 'auto-approve';
    return DailyModerationService::approveProof($proofId);
}

/** Viewer's two-way block set, for guests too (?guestId=). */
function dailyBlocks(?array $user): array
{
    $guestId = isValidGuestId($_GET['guestId'] ?? null) ? $_GET['guestId'] : null;
    return viewerBlockSet($user['id'] ?? null, $user === null ? $guestId : null);
}

const DAILY_ERRORS = [
    'invalid_photo'   => 'The photo must be uploaded through /api/v1/uploads.',
    'invalid_selfie'  => 'The selfie must be uploaded through /api/v1/uploads.',
    'invalid_caption' => 'The caption must be one sentence of at most 140 characters.',
    'invalid_price'   => 'The price needs an amount and a 3-letter currency code.',
    'invalid_place'   => 'The place needs a valid latitude and longitude.',
    // SPEC 10: the answer to the challenge's question, and Back home.
    'invalid_answer'    => 'The answer does not match the question: a word (30 characters), a line (80), a whole number or a time.',
    'invalid_back_home' => 'Back home needs a city and an answer, a price or a line (80 characters).',
    'answer_required'   => "Answer today's question to post your proof.",
];

/**
 * The answer and Back home columns of a proof write (SPEC 10.2, 10.4), for
 * $challenge. On a create from an app that asks the question (X-Compare: 1),
 * the answer is required. Free text goes through the caption filter.
 */
function dailyCompareFields(array $challenge, array $body, bool $create): array
{
    $type = $challenge['compare_type'] ?? null;
    [$fields, $err] = DailyCompare::validateProofInput($body, $type, static fn(int $id): ?array => CityRepository::findById($id));
    if ($err !== null) {
        Response::json(['error' => DAILY_ERRORS[$err], 'code' => $err], 422);
    }
    if ($create && $type !== null && DailyCompare::clientSupports() && !DailyCompare::hasAnswer($fields)) {
        Response::json(['error' => DAILY_ERRORS['answer_required'], 'code' => 'answer_required'], 422);
    }
    foreach (['answer_text', 'home_answer_text', 'home_line'] as $col) {
        if (($fields[$col] ?? null) !== null && ModerationService::check($fields[$col]) !== null) {
            Response::json(['error' => 'Your text was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked'], 422);
        }
    }
    return $fields;
}

// V3-02 place errors: [status, message].
const DAILY_PLACE_ERRORS = [
    'place_required'     => [422, 'Pick the place of your proof, or add a new one.'],
    'place_not_allowed'  => [422, 'This challenge has no place.'],
    'place_not_found'    => [404, 'That place is not available.'],
    'invalid_place'      => [422, 'Pick an existing place or add a new one, not both.'],
    'invalid_place_name' => [422, 'The place name must be 1 to ' . Places::NAME_MAX . ' characters.'],
    'place_name_blocked' => [422, 'That place name was flagged by moderation - please rephrase.'],
    'invalid_position'   => [422, 'Your position is needed to post this proof.'],
    'too_far'            => [422, 'You are too far from this place to post a proof for it.'],
];

/**
 * The place columns of a proof write (V3-02). The V3 format (spotId |
 * newPlace, position) is checked against the challenge's theme, then the
 * distance check runs; a new place is only marked here (_new_place) and
 * written by dailyCommitPlace once the proof can be created. The 1.7.1 pin
 * (place: {lat, lng, name}) keeps working and is marked _legacy_pin.
 * Answers 4xx itself.
 */
function dailyPlaceFields(array $user, array $challenge, array $body, array $fields): array
{
    $theme = DailyThemes::effective($challenge['theme'] ?? null, (string) $challenge['challenge_date']);

    // Photo location privacy (2026-11-20): GPS is never required. Area: only the ~400 m cell of
    // the position is stored (no place; no position = city); city: no position at all. Both count
    // for the city (the proof's city is the user's current city), never a spot. Exact: the rules below.
    $precision = Places::precisionOf($body);
    if ($precision === 'area' || $precision === 'city') {
        $fields = array_merge($fields, ['place_id' => null, 'distance_m' => null,
                                        'place_lat' => null, 'place_lng' => null, 'place_name' => null]);
        $pos = $body['position'] ?? null;
        if ($precision === 'area' && is_array($pos) && is_numeric($pos['lat'] ?? null) && is_numeric($pos['lng'] ?? null)
            && abs((float) $pos['lat']) <= 90 && abs((float) $pos['lng']) <= 180) {
            [$fields['place_lat'], $fields['place_lng']] = Places::fuzz((float) $pos['lat'], (float) $pos['lng']);
        } else {
            $precision = 'city';
        }
        $fields['location_precision'] = $precision;
        return $fields;
    }
    if ($precision === 'exact') {
        $fields['location_precision'] = 'exact';
    }

    if (!Places::usesNewFormat($body)) {
        if (array_key_exists('place_lat', $fields)) {
            $fields['place_id']   = null;
            $fields['distance_m'] = null;
            if ($fields['place_lat'] !== null && Places::isPlaceTheme($theme)) {
                $fields['_legacy_pin'] = true;
            }
        }
        return $fields;
    }

    $fail = static function (string $code, array $extra = []): never {
        [$status, $msg] = DAILY_PLACE_ERRORS[$code] ?? [422, 'Invalid place'];
        Response::json(['error' => $msg, 'code' => $code] + $extra, $status);
    };
    [$in, $err] = Places::parseProofInput($body);
    if ($err !== null) {
        $fail($err);
    }
    $err = Places::checkForTheme($theme, $in);
    if ($err !== null) {
        $fail($err);
    }

    // The V3 format owns the place columns: a legacy pin in the same body is ignored.
    $fields = array_merge($fields, ['place_id' => null, 'distance_m' => null,
                                    'place_lat' => null, 'place_lng' => null, 'place_name' => null]);
    if ($in['spotId'] === null && $in['newName'] === null) {
        return $fields;   // Language: no place
    }
    try {
        $r = Places::resolveForProof($in, $user['id']);
    } catch (PlaceTooFarException $e) {
        $fail('too_far', ['distanceM' => $e->distanceM, 'radiusM' => Places::PROOF_RADIUS_M]);
    } catch (InvalidArgumentException $e) {
        $fail($e->getMessage());
    }
    if ($r['place'] !== null) {
        return array_merge($fields, Places::proofFields($r['place'], $r['distanceM']));
    }
    $fields['_new_place'] = ['name' => $r['newName'], 'lat' => $in['lat'], 'lng' => $in['lng']];
    return $fields;
}

/** Write the new place marked by dailyPlaceFields (in review) and return the proof columns. */
function dailyCommitPlace(array $user, array $fields): array
{
    $cityId = is_string($user['current_city_id'] ?? null) && preg_match('/^city_\d+$/', $user['current_city_id'])
        ? $user['current_city_id'] : null;
    if (isset($fields['_new_place'])) {
        $n     = $fields['_new_place'];
        $place = Places::create($n['name'], $n['lat'], $n['lng'], $cityId, $user['id']);
        // The device position is the place: distance 0.
        $fields = array_merge($fields, Places::proofFields($place, 0));
    }
    if (isset($fields['_legacy_pin'])) {
        $fields['place_id'] = Places::fromLegacyPin($fields, $cityId, $user['id']);
    }
    unset($fields['_new_place'], $fields['_legacy_pin']);
    return $fields;
}

// GET /api/v1/daily/today?cityId= - today's challenge for the home card.
// GET /api/v1/daily/points: every value of the scoring rules (config/scoring.php, scoring v2) for the
// app's "How it works" screen, the Passport and the victory modal, plus today's season. Public.
// proof / vote / top / minVotesToWin keep their meaning for older apps (vote is 0 once v2 is live).
$router->add('GET', '/api/v1/daily/points', function () {
    $today = DailyClock::currentDate();
    $data = Cache::remember('daily_points_v3_' . $today, 300, static function () use ($today): array {
        $cfg = Scoring::config();
        $v2  = Scoring::isV2($today);
        return [
            'proof'            => DailyPoints::rule('daily_proof'),
            'vote'             => $v2 ? 0 : DailyPoints::rule('daily_vote'),
            'top'              => [DailyPoints::rule('daily_top1'), DailyPoints::rule('daily_top2'), DailyPoints::rule('daily_top3')],
            'minVotesToWin'    => DailyResults::MIN_VOTES_TO_WIN,
            'v2'               => $v2,
            'perfectWeek'      => Scoring::points('perfect_week'),
            'friendJoined'     => Scoring::points('friend_joined'),
            'crewBonus'        => Scoring::points('crew_bonus'),
            'invitesPerSeason' => (int) $cfg['invites_per_season'],
            'crewSize'         => (int) $cfg['crew_size'],
            // The day's places 4 to 10 (2026-12-09): {points, minPhotos}, null when they pay nothing.
            'top10'            => Scoring::top10Info(),
        ];
    }) ?? [];
    // The season is computed per request (daysLeft moves).
    $data['season'] = Scoring::season($today);
    header('Cache-Control: public, max-age=300');
    Response::json($data);
});

$router->add('GET', '/api/v1/daily/today', function () {
    $user = AuthService::currentUser();
    $scopeCityId = dailyCityParam($user);
    $out  = DailyChallengeRepository::header(DailyClock::currentDate(), $scopeCityId, $user);
    // Kept a minute for this viewer: the sheet the app prefetches next reuses it (DailyChallengeRepository::headerFor).
    DailyChallengeRepository::keepHeader($out, DailyClock::currentDate(), $scopeCityId, $user);
    // Where the viewer is, apart from the browsed city: the answer button and Represent your city use it.
    $out['here'] = dailyHere($user, $out['challenge'] !== null ? DailyChallengeRepository::findPublishedByDate(DailyClock::currentDate()) : null,
                             $scopeCityId, $out['presence'] ?? null);
    // Locals of a live city: tomorrow's Local Twist proposal (entry point on the hero card).
    $out['twistProposal'] = $user !== null ? DailyTwistProposals::summaryFor($user) : null;
    // Ever posted a proof: Today's brand line shows until the first one (SPEC 9.3).
    $out['hasProof'] = $user !== null && DailyProofRepository::hasAny($user['id']);
    // Today's played hero (2026-12-03): where my approved photo stands in the World podium right now.
    $out['myStanding'] = null;
    if ($user !== null && ($out['myProof']['status'] ?? null) === 'approved' && !empty($out['challenge']['id'])) {
        try {
            $out['myStanding'] = DailyStanding::forProof((string) $out['challenge']['id'], (string) $out['myProof']['id'], DailyI18n::current());
        } catch (\Throwable $e) {
            error_log('[daily] standing failed: ' . $e->getMessage());
        }
    }
    // Share my photo in Hi World (2026-12-26, HiWorldPhotos): shared or not, the likes since, the people in Hi World.
    $out['hiWorld'] = null;
    if ($user !== null && ($out['myProof']['status'] ?? null) === 'approved') {
        try {
            $out['hiWorld'] = HiWorldPhotos::state($user, $out['myProof'] + ['challenge_id' => (string) ($out['challenge']['id'] ?? '')]);
        } catch (\Throwable $e) {
            error_log('[daily] hi world state failed: ' . $e->getMessage());
        }
    }
    // A seasonal event's look (Halloween...): its theme and phase on this challenge date, else null.
    try {
        $out['event'] = SeasonalEvents::forViewer(DailyClock::currentDate(), $user);
    } catch (\Throwable $e) {
        error_log('[daily] seasonal event failed: ' . $e->getMessage());
        $out['event'] = null;
    }
    // SPEC 9.3: the hero's photo, the day's most voted answer in my city and in the world (the app picks by scope).
    $out['heroCover'] = null;
    if ($out['challenge'] !== null) {
        try {
            $hc = DailyChallengeRepository::findPublishedByDate(DailyClock::currentDate());
            // Players' photos only (2026-10-22: Hilads picks live on the Map and Spots near
            // you, never next to players' photos): before the first one, the cover picked in
            // the back office or the theme's.
            $sugg = false;
            $out['heroCover'] = $hc !== null ? [
                'city'  => $scopeCityId !== null ? DailyProofRepository::heroCover((string) $hc['id'], $scopeCityId, $sugg) : null,
                'world' => DailyProofRepository::heroCover((string) $hc['id'], null, $sugg),
            ] : null;
        } catch (\Throwable $e) {
            error_log('[daily] hero cover failed: ' . $e->getMessage());
        }
    }
    // SPEC 10.6: the live world teaser ("Answered in 5 countries: ..."), once 2 cities answered.
    $out['world'] = null;
    if ($out['challenge'] !== null) {
        try {
            $challenge    = DailyChallengeRepository::findPublishedByDate(DailyClock::currentDate());
            $out['world'] = $challenge !== null
                ? DailyBoard::teaser($challenge, dailyCityParam($user), dailyBlocks($user)['user_ids'] ?? []) : null;
        } catch (\Throwable $e) {
            error_log('[daily] world teaser failed: ' . $e->getMessage());
        }
    }
    Response::json($out);
});

// POST /api/v1/daily/remind-me - "Remind me later" on Today's how-it-works
// sheet: today's evening reminder for me (within the push cap). → {queued}
// (false: no device, Daily pushes off, or the reminder time has passed).
$router->add('POST', '/api/v1/daily/remind-me', function () {
    $user = AuthService::requireAuth();
    Response::json(['queued' => DailyPushes::queueReminderFor($user['id'], new DateTimeImmutable('now'))]);
});

// GET /api/v1/daily/today/proofs?scope=world|city|cities&cityId=&limit= - Today's proof
// strip (SPEC 9.3): the scope's approved proofs, most voted then newest, with
// its proof and country counts; scope=cities: one proof per city, its most
// voted, the cities with the most answers first (cityCount). A city with no proof yet falls back to World.
// rank 1-3 marks the first three voted proofs once the leaderboard ranks
// (MIN_PROOFS); blocked authors are hidden without renumbering. order=new:
// Today's photos (the feed): newest first, players' photos only, up to 60, no rank.
$router->add('GET', '/api/v1/daily/today/proofs', function () {
    $user      = AuthService::currentUser();
    $date      = DailyClock::currentDate();
    $challenge = DailyChallengeRepository::findPublishedByDate($date);
    $out = ['date' => $date, 'scope' => 'world', 'city' => null, 'total' => 0, 'countries' => 0, 'ranked' => false, 'proofs' => []];
    if ($challenge === null) {
        Response::json($out);
    }
    $feed   = ($_GET['order'] ?? '') === 'new';
    $limit  = max(1, min($feed ? 60 : 20, (int) ($_GET['limit'] ?? 12)));
    // Today around the world: one card per city, its most voted answer (V4 votes).
    if (($_GET['scope'] ?? 'world') === 'cities') {
        // players=1 (the web's Today landing): players' photos only (no demo, seed or suggestion), and the cities count.
        $strip = DailyProofRepository::perCity($challenge['id'], $limit, ($_GET['players'] ?? '') === '1');
        $viewerId = $user['id'] ?? null;
        $visible  = DailyVotes::annotate(filterByBlocks($strip['rows'], dailyBlocks($user), 'user_id', 'guest_id'), $viewerId);
        Response::json(['date' => $date, 'scope' => 'cities', 'city' => null, 'total' => $strip['total'], 'countries' => $strip['countries'],
                        'cities' => $strip['cities'] ?? null, 'endsAt' => DailyClock::nextDropAt()->getTimestamp(),
                        'challenge' => ['text' => DailyChallengeRepository::formatChallenge($challenge, null, DailyI18n::current())['text'] ?? null],
                        'ranked' => false, 'proofs' => array_map(
                            static fn(array $r): array => DailyProofRepository::format($r, $viewerId) + ['rank' => null, 'cityCount' => (int) $r['city_count']],
                            $visible)]);
    }
    $cityId = ($_GET['scope'] ?? 'world') === 'city' ? dailyCityParam($user) : null;
    $strip  = $cityId !== null ? DailyProofRepository::strip($challenge['id'], $cityId, $limit, false, $feed) : null;
    if ($strip === null || $strip['total'] === 0) {
        $cityId = null;
        $strip  = DailyProofRepository::strip($challenge['id'], null, $limit, false, $feed);
    }

    $ranked = !$feed && $strip['total'] >= DailyLeaderboard::MIN_PROOFS;
    $rows   = $strip['rows'];
    foreach ($rows as $i => &$r) {
        $r['strip_rank'] = $ranked && $i < 3 && (int) $r['vote_count'] > 0 && !DailyProofRepository::bool($r['is_suggestion'] ?? false) ? $i + 1 : null;
    }
    unset($r);
    $viewerId = $user['id'] ?? null;
    $visible  = DailyVotes::annotate(filterByBlocks($rows, dailyBlocks($user), 'user_id', 'guest_id'), $viewerId);

    $out['scope']     = $cityId !== null ? 'city' : 'world';
    $out['city']      = $cityId !== null
        ? ['id' => (int) substr($cityId, 5), 'name' => CityRepository::findById((int) substr($cityId, 5))['name'] ?? null, 'country' => CityRepository::countryOf($cityId)]
        : null;
    $out['total']     = $strip['total'];
    $out['countries'] = $strip['countries'];
    $out['ranked']    = $ranked;
    $out['proofs']    = array_map(
        static fn(array $r): array => DailyProofRepository::format($r, $viewerId) + ['rank' => $r['strip_rank']],
        $visible,
    );
    Response::json($out);
});

// GET /api/v1/daily/today/countries?date=&cityId=&guestId=&locale= - Today's stories
// row and mosaic in one request: today's players' photos grouped by country
// (never a Hilads suggestion; blocked authors left out). Each item: {country,
// city: {id, name, country}, count, latestAt, unseen (signed in: a photo I
// haven't viewed, else null: the app keeps a guest's on the device), ids (the
// country's photos, newest first: the story order), top (its most voted photo,
// newest on a tie, as a proof)}. Order: the country of cityId (else my current
// city) first, then the countries with unseen photos, then the most recent.
// date (YYYY-MM-DD, a past published challenge: the challenge screen of that
// day) defaults to today. {date, total, countries, items}; no challenge = empty.
// ?answers=1 adds `answers`: one compact entry per photo (the challenge screen).
$router->add('GET', '/api/v1/daily/today/countries', function () {
    $user      = AuthService::currentUser();
    $date      = DailyClock::currentDate();
    if (isset($_GET['date'])) {
        $asked = (string) $_GET['date'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked) || $asked > $date) {
            Response::json(['error' => 'date must be YYYY-MM-DD, today or before', 'code' => 'invalid_date'], 400);
        }
        $date = $asked;
    }
    $challenge = DailyChallengeRepository::findPublishedByDate($date);
    if ($challenge === null) {
        Response::json(['date' => $date, 'total' => 0, 'countries' => 0, 'items' => [], 'cityCount' => 0, 'cities' => []]);
    }
    $viewerId = $user['id'] ?? null;
    $rows     = filterByBlocks(DailyProofRepository::countryRows($challenge['id']), dailyBlocks($user), 'user_id', 'guest_id');
    $here     = dailyCityParam($user);
    $first    = $here !== null ? strtoupper((string) CityRepository::countryOf($here)) : null;
    $seen     = $viewerId !== null ? DailyProofRepository::seenSet($viewerId, array_column($rows, 'id')) : null;
    $groups   = DailyProofRepository::groupByCountry($rows, $first, $seen);
    $firstCity = $here !== null ? (str_starts_with((string) $here, 'city_') ? (string) $here : 'city_' . $here) : null;
    $cityGroups = DailyProofRepository::groupByCity($rows, $firstCity, $seen);

    $tops = DailyProofRepository::rowsByIds(array_values(array_unique(array_merge(array_column($groups, 'topId'), array_column($cityGroups, 'topId')))));
    $tops = array_column(DailyVotes::annotate(array_values($tops), $viewerId), null, 'id');
    $items = [];
    foreach ($groups as $g) {
        if (!isset($tops[$g['topId']])) {
            continue;
        }
        $items[] = [
            'country'  => $g['country'],
            'city'     => ['id' => (int) substr((string) $g['cityId'], 5), 'name' => $g['cityName'], 'country' => $g['country']],
            'count'    => $g['count'],
            'latestAt' => $g['latestAt'],
            'unseen'   => $g['unseen'],
            'ids'      => $g['ids'],
            'top'      => DailyProofRepository::format($tops[$g['topId']], $viewerId),
        ];
    }
    // By city (V3 polish): Today's live strip, stories and mosaic. Every city with
    // its photo count, distinct authors (3 avatars), likes, ids best first and its top.
    $authors = DailyProofRepository::authorsByIds(array_merge(...array_map(
        static fn(array $g): array => array_slice($g['authorIds'], 0, 3), $cityGroups ?: [['authorIds' => []]])));
    $cities = [];
    foreach ($cityGroups as $g) {
        if (!isset($tops[$g['topId']])) {
            continue;
        }
        $cities[] = [
            'city'        => ['id' => (int) substr((string) $g['cityId'], 5), 'name' => $g['cityName'], 'country' => $g['country']],
            'count'       => $g['count'],
            'authorCount' => count($g['authorIds']),
            'authors'     => array_values(array_filter(array_map(static fn(string $id) => $authors[$id] ?? null, array_slice($g['authorIds'], 0, 3)))),
            'totalLikes'  => $g['totalLikes'],
            'totalComments' => $g['totalComments'],
            'latestAt'    => $g['latestAt'],
            'unseen'      => $g['unseen'],
            'ids'         => $g['ids'],
            'top'         => DailyProofRepository::format($tops[$g['topId']], $viewerId),
        ];
    }
    $out = ['date' => $date, 'total' => count($rows), 'countries' => count($items), 'items' => $items,
            'cityCount' => count($cities), 'cities' => $cities];
    // ?answers=1 (the challenge screen's "The world says"): every photo's answer, compact, newest first (300 at
    // most): {id, city, caption, answer, spot, place, mine, votes}. The app groups them by city and answer.
    if (($_GET['answers'] ?? '') === '1') {
        $byId = DailyProofRepository::rowsByIds(array_slice(array_column($rows, 'id'), 0, 300));
        $byId = array_column(array_values($byId), null, 'id');
        $out['answers'] = [];
        foreach (array_slice(array_column($rows, 'id'), 0, 300) as $id) {
            if (!isset($byId[$id])) continue;
            $p = DailyProofRepository::format($byId[$id], $viewerId);
            if ($p['city'] === null) continue;
            $out['answers'][] = [
                'id' => $p['id'], 'city' => $p['city'], 'caption' => $p['caption'], 'answer' => $p['answer'] ?? null,
                'backHome' => ($p['backHome'] ?? null) !== null, 'spot' => $p['spot']['name'] ?? null, 'place' => $p['place']['name'] ?? null,
                'mine' => $p['isMine'], 'votes' => $p['voteCount'],
            ];
        }
    }
    Response::json($out);
});

// POST /api/v1/daily/proofs/seen {ids: [...]} - the photos I've just viewed
// (Today's stories: a country's ring turns neutral once all its photos are
// seen). Signed in; at most 100 ids per call, unknown ids are skipped. {added}.
$router->add('POST', '/api/v1/daily/proofs/seen', function () {
    $user = AuthService::requireAuth('daily');
    if (!DbRateLimiter::allow('daily_seen|' . $user['id'], 120, 600)) {
        Response::json(['error' => 'Too many requests - slow down.', 'code' => 'rate_limited'], 429);
    }
    $ids  = Request::json()['ids'] ?? null;
    if (!is_array($ids)) {
        Response::json(['error' => 'ids must be a list of proof ids.', 'code' => 'invalid_ids'], 422);
    }
    $ids = array_values(array_unique(array_filter($ids, static fn($id): bool => is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1)));
    Response::json(['added' => DailyProofRepository::markSeen($user['id'], array_slice($ids, 0, 100))]);
});

// GET /api/v1/daily/podium?scope=world|city&cityId= - Today's "Yesterday's
// podium" (SPEC 9.3): yesterday's top 3 approved proofs of the scope in the
// official results order, with its proof and country counts. A city with no
// proof yesterday falls back to World; no proofs at all = empty list.
$router->add('GET', '/api/v1/daily/podium', function () {
    $user      = AuthService::currentUser();
    $date      = (new DateTimeImmutable(DailyClock::currentDate(), new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
    $challenge = DailyChallengeRepository::findPublishedByDate($date);
    $out = ['date' => $date, 'scope' => 'world', 'city' => null, 'total' => 0, 'countries' => 0, 'proofs' => []];
    if ($challenge === null) {
        Response::json($out);
    }
    $cityId = ($_GET['scope'] ?? 'world') === 'city' ? dailyCityParam($user) : null;
    $strip  = $cityId !== null ? DailyProofRepository::strip($challenge['id'], $cityId, 3, true) : null;
    if ($strip === null || $strip['total'] === 0) {
        $cityId = null;
        $strip  = DailyProofRepository::strip($challenge['id'], null, 3, true);
    }
    $viewerId = $user['id'] ?? null;
    $rows     = $strip['rows'];
    foreach ($rows as $i => &$r) {
        $r['podium_rank'] = $i + 1;
    }
    unset($r);
    $visible = DailyVotes::annotate(filterByBlocks($rows, dailyBlocks($user), 'user_id', 'guest_id'), $viewerId);

    $out['scope']     = $cityId !== null ? 'city' : 'world';
    $out['city']      = $cityId !== null
        ? ['id' => (int) substr($cityId, 5), 'name' => CityRepository::findById((int) substr($cityId, 5))['name'] ?? null, 'country' => CityRepository::countryOf($cityId)]
        : null;
    $out['total']     = $strip['total'];
    $out['countries'] = $strip['countries'];
    $out['proofs']    = array_map(
        static fn(array $r): array => DailyProofRepository::format($r, $viewerId) + ['rank' => $r['podium_rank']],
        $visible,
    );
    Response::json($out);
});

// GET /api/v1/daily/challenges/{date}?scope=world|city&cityId=&before=&limit=
// Challenge sheet: header + approved proofs (paged) + practical info.
$router->add('GET', '/api/v1/daily/challenges/{date}', function (array $params) {
    $date = $params['date'];
    if (!DailyClock::isValidDate($date) || $date > DailyClock::currentDate()
        || DailyChallengeRepository::findPublishedByDate($date) === null) {
        Response::json(['error' => 'Challenge not found', 'code' => 'not_found'], 404);
    }
    $user   = AuthService::currentUser();
    $cityId = dailyCityParam($user);
    $scope  = ($_GET['scope'] ?? 'world') === 'city' ? 'city' : 'world';
    if ($scope === 'city' && $cityId === null) {
        Response::json(['error' => 'scope=city needs a city', 'code' => 'invalid_city'], 400);
    }
    $limit  = max(1, min(50, (int) ($_GET['limit'] ?? 20)));
    $before = isset($_GET['before']) ? (int) $_GET['before'] : null;

    $out   = DailyChallengeRepository::headerFor($date, $cityId, $user);   // Today's, when just built for me
    $id    = $out['challenge']['id'];
    $proofCity = $scope === 'city' ? $cityId : null;
    $rows  = DailyProofRepository::listApproved($id, $proofCity, $before, $limit);
    $out['scope']    = $scope;
    // hasMore and the cursor follow the unfiltered page; blocked authors are dropped after.
    $blocks          = dailyBlocks($user);
    $visible         = DailyVotes::annotate(filterByBlocks($rows, $blocks, 'user_id', 'guest_id'), $user['id'] ?? null);
    $out['proofs']   = array_map(fn(array $r) => DailyProofRepository::format($r, $user['id'] ?? null), $visible);
    $out['hasMore']  = count($rows) >= $limit;
    $out['nextBefore'] = $rows !== [] ? DailyProofRepository::ts(end($rows)['approved_at']) : null;
    $out['practical'] = DailyChallengeRepository::practical($id, $proofCity, $blocks['user_ids'] ?? []);
    // Once closed: World top 3, the city's best proof, every live city's best (null before the results).
    $out['results']   = DailyResults::forSheet($id, $cityId, $user['id'] ?? null, $blocks['user_ids'] ?? []);
    Response::json($out);
});

// GET /api/v1/daily/challenges/{date}/compare - how the world answered (SPEC 10.6):
// one row per city with the answer of its best proof, its median price (EUR)
// and its proof count, plus the range for number and time questions. Public.
$router->add('GET', '/api/v1/daily/challenges/{date}/compare', function (array $params) {
    $date      = $params['date'];
    $challenge = DailyClock::isValidDate($date) && $date <= DailyClock::currentDate()
        ? DailyChallengeRepository::findPublishedByDate($date) : null;
    if ($challenge === null) {
        Response::json(['error' => 'Challenge not found', 'code' => 'not_found'], 404);
    }
    $user = AuthService::currentUser();
    // "Meanwhile, from our picks": editorial context next to the board, never in it.
    Response::json(['date' => $date] + DailyBoard::board($challenge, dailyBlocks($user)['user_ids'] ?? []) + ['picks' => Spots::picksFor($challenge, null, $user['id'] ?? null)]);
});

// GET /api/v1/daily/tour?date=YYYY-MM-DD&cityId= - Yesterday around the world
// (SPEC 10.7): one slide per city of a closed challenge (default: yesterday's),
// in the viewer's order, and today's challenge for the last slide. Public.
$router->add('GET', '/api/v1/daily/tour', function () {
    $date = isset($_GET['date']) ? (string) $_GET['date']
        : (new DateTimeImmutable(DailyClock::currentDate(), new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
    $challenge = DailyClock::isValidDate($date) && $date < DailyClock::currentDate()
        ? DailyChallengeRepository::findPublishedByDate($date) : null;
    if ($challenge === null) {
        Response::json(['error' => 'No tour for this date', 'code' => 'not_found'], 404);
    }
    $user = AuthService::currentUser();
    Response::json(DailyTour::forViewer($challenge, dailyCityParam($user), $user['id'] ?? null, dailyBlocks($user)['user_ids'] ?? []));
});

// GET /api/v1/daily/index?week=YYYY-MM-DD - the Hilads Index (SPEC 10.9): the
// price and time cards of a week (its Monday; default: last week). Public.
$router->add('GET', '/api/v1/daily/index', function () {
    $week = isset($_GET['week']) && DailyClock::isValidDate((string) $_GET['week'])
        ? DailyIndex::weekStart((string) $_GET['week']) : DailyIndex::lastWeek(DailyClock::currentDate());
    if ($week > DailyIndex::lastWeek(DailyClock::currentDate())) {
        Response::json(['error' => 'This week is not over yet', 'code' => 'not_found'], 404);
    }
    Response::json(DailyIndex::forWeek($week));
});

// GET /api/v1/daily/compared?scope=week|all&locale= - the world, compared (SPEC
// 10.9): the comparisons by shared key, last week (Today's carousel) or all
// time (the Index screen). Public.
$router->add('GET', '/api/v1/daily/compared', function () {
    $scope = ($_GET['scope'] ?? 'all') === 'week' ? 'week' : 'all';
    Response::json(DailyComparisons::forScope($scope, DailyI18n::current()));
});

// GET /api/v1/daily/archive?scope=world|city&cityId=&before=YYYY-MM-DD&limit=&theme= - past
// challenges, newest first: the "All past challenges" archive. Public.
$router->add('GET', '/api/v1/daily/archive', function () {
    $user   = AuthService::currentUser();
    $before = $_GET['before'] ?? null;
    if ($before !== null && !DailyClock::isValidDate((string) $before)) {
        Response::json(['error' => 'before must be YYYY-MM-DD', 'code' => 'invalid_date'], 400);
    }
    $limit = max(1, min(30, (int) ($_GET['limit'] ?? 20)));
    $theme = null;
    if (isset($_GET['theme']) && $_GET['theme'] !== '') {
        $theme = DailyThemes::normalize($_GET['theme']);
        if ($theme === null) {
            Response::json(['error' => 'Unknown theme', 'code' => 'invalid_theme'], 400);
        }
    }
    // scope=world: every city's proofs (Today's "All past challenges" in World scope).
    $cityId = ($_GET['scope'] ?? null) === 'world' ? null : dailyCityParam($user);
    $out    = DailyChallengeRepository::archive($cityId, $before, $limit, $theme, $user['id'] ?? null);
    // All challenges' collection banner (2026-12-01): how many I played, on the first page only (the cached history).
    if ($user !== null && $before === null) $out['collection'] = ['played' => DailyResults::playedCount($user['id'])];
    $blocked = array_flip(dailyBlocks($user)['user_ids'] ?? []);
    foreach ($out['items'] as &$item) {
        if ($item['bestProof'] !== null && isset($blocked[$item['bestProof']['user']['id']])) {
            $item['bestProof'] = null;
        }
    }
    unset($item);
    Response::json($out);
});

// GET /api/v1/daily/web/challenges?locale= - the web's /challenges archive and
// sitemap: every closed challenge with its counts, and the cities that played. Public.
$router->add('GET', '/api/v1/daily/web/challenges', function () {
    header('Cache-Control: public, max-age=300');
    Response::json(DailyWeb::challenges(DailyI18n::current()));
});

// GET /api/v1/daily/web/challenges/{date}?locale= - a closed challenge's web
// page: each country's top photo, answer and photo count. Public.
$router->add('GET', '/api/v1/daily/web/challenges/{date}', function (array $params) {
    $page = DailyWeb::challenge((string) $params['date'], DailyI18n::current());
    if ($page === null) {
        Response::json(['error' => 'Challenge not found', 'code' => 'not_found'], 404);
    }
    header('Cache-Control: public, max-age=300');
    Response::json($page);
});

// GET /api/v1/daily/web/cities/{id}?locale= - a city page's photos of the last
// challenges it played (id: the numeric city id). Public.
$router->add('GET', '/api/v1/daily/web/cities/{id}', function (array $params) {
    if (!ctype_digit((string) $params['id'])) {
        Response::json(['error' => 'Unknown city', 'code' => 'invalid_city'], 400);
    }
    header('Cache-Control: public, max-age=300');
    Response::json(DailyWeb::city('city_' . $params['id'], DailyI18n::current()));
});

// GET /api/v1/daily/calendar?from=&to= - week strip and month calendar: per day
// its theme, whether it was published and my proof's status, plus my streak.
$router->add('GET', '/api/v1/daily/calendar', function () {
    $user = AuthService::currentUser();
    $from = (string) ($_GET['from'] ?? '');
    $to   = (string) ($_GET['to'] ?? '');
    if (!DailyClock::isValidDate($from) || !DailyClock::isValidDate($to) || $from > $to
        || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 61) {
        Response::json(['error' => 'from and to must be YYYY-MM-DD, at most 62 days apart', 'code' => 'invalid_range'], 400);
    }
    Response::json(DailyChallengeRepository::calendar($from, $to, $user['id'] ?? null));
});

// GET /api/v1/daily/guide?cityId= - city guide: one summary per weekly theme
// (a dead city gets the World selection), plus my Local Pass progress there.
$router->add('GET', '/api/v1/daily/guide', function () {
    $user   = AuthService::currentUser();
    $cityId = dailyCityParam($user);
    $out    = DailyChallengeRepository::guide($cityId, dailyBlocks($user)['user_ids'] ?? []);
    $out['localPass'] = $user !== null && $cityId !== null ? DailyLocalPass::progressIn($user['id'], $cityId) : null;
    Response::json($out);
});

// GET /api/v1/daily/places?cityId=&limit= - "Already done" map: pinned places of
// past challenges (a live city's, else the World selection), newest first.
$router->add('GET', '/api/v1/daily/places', function () {
    $user  = AuthService::currentUser();
    $limit = max(1, min(300, (int) ($_GET['limit'] ?? 200)));
    Response::json(DailyChallengeRepository::places(dailyCityParam($user), $limit, dailyBlocks($user)['user_ids'] ?? []));
});

// GET /api/v1/daily/live-cities - live cities (for the archive city picker).
$router->add('GET', '/api/v1/daily/live-cities', function () {
    $items = [];
    foreach (DailyRules::liveCityIds() as $cityId) {
        $city = CityRepository::findById((int) substr($cityId, 5));
        if ($city !== null) {
            $items[] = ['id' => $city['id'], 'name' => $city['name']];
        }
    }
    Response::json(['items' => $items]);
});

// GET /api/v1/daily/rates - the day's reference exchange rates (SPEC 10.5),
// EUR base: {base, date, rates: {code: units per 1 EUR}}, null before the first
// fetch. The apps convert prices to the viewer's currency with them. Public.
$router->add('GET', '/api/v1/daily/rates', function () {
    header('Cache-Control: public, max-age=3600');
    Response::json(Currencies::rates() ?? ['base' => Currencies::BASE, 'date' => null, 'rates' => (object) []]);
});

// GET /api/v1/daily/proofs/state?ids=a,b,c - live vote state of up to 50
// approved proofs (channel cards carry a snapshot), plus my votes left today.
$router->add('GET', '/api/v1/daily/proofs/state', function () {
    $user = AuthService::currentUser();
    $ids  = array_values(array_unique(array_filter(
        explode(',', (string) ($_GET['ids'] ?? '')),
        static fn(string $id): bool => (bool) preg_match('/^[a-f0-9]{16}$/', $id),
    )));
    if ($ids === [] || count($ids) > 50) {
        Response::json(['error' => 'ids must list 1 to 50 proof ids', 'code' => 'invalid_ids'], 400);
    }
    $myVotes = null;
    if ($user !== null) {
        $today   = DailyChallengeRepository::findPublishedByDate(DailyClock::currentDate());
        $mine    = $today !== null ? DailyVotes::mine($today['id'], $user['id']) : null;
        $myVotes = $mine !== null ? ['used' => $mine['used'], 'left' => $mine['left']] : null;
    }
    $blocked = dailyBlocks($user)['user_ids'] ?? [];
    $items   = DailyVotes::states($ids, $user['id'] ?? null, $blocked);
    // Comments (PhotoComments): the count and the 2 latest, for the chat card's preview.
    $counts  = PhotoComments::counts(array_keys($items));
    $latest  = PhotoComments::latest(array_keys($items), $user['id'] ?? null, $blocked);
    $reactions = PhotoReactions::summary(array_keys($items), $user['id'] ?? null);
    foreach ($items as $id => &$state) {
        $state['commentCount']   = $counts[$id] ?? 0;
        $state['latestComments'] = $latest[$id] ?? [];
        // 🔥 😍 😂 (2026-12-26): counts and mine; older apps ignore it.
        $state['reactions']      = $reactions[$id] ?? null;
    }
    unset($state);
    Response::json([
        'items'   => (object) $items,
        'myVotes' => $myVotes,
    ]);
});

// GET /api/v1/daily/leaderboard - provisional ranking of the active challenge
// (World top 10, top 3 of each live city, my rank). Polled every 30 s by the
// app: the ranking is cached and shared (DailyLeaderboard), and an ETag answers
// 304 when nothing changed.
$router->add('GET', '/api/v1/daily/leaderboard', function () {
    $user = AuthService::currentUser();
    $out  = DailyLeaderboard::forViewer($user['id'] ?? null, dailyBlocks($user)['user_ids'] ?? []);
    $body = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $etag = '"' . md5($body) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: private, no-cache');
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    Response::json($out, 200, $body);
});

// POST /api/v1/daily/proofs/{id}/hi-world - share my approved photo of today in Hi World (2026-12-26, HiWorldPhotos):
// one World chat message, once per day, accounts only. No push: it follows the World chat's unread rules.
$router->add('POST', '/api/v1/daily/proofs/{id}/hi-world', function (array $params) {
    $user = AuthService::currentUser();
    if ($user === null) Response::json(['error' => 'Sign in to share', 'code' => 'auth_required'], 401);
    if (!preg_match('/^[a-f0-9]{16}$/', (string) $params['id'])) Response::json(['error' => 'Photo not found', 'code' => 'not_found'], 404);
    [$status, $body] = HiWorldPhotos::share($user, (string) $params['id']);
    if ($status === 201) {
        $message = enrichBroadcastMessage($body['message'], $user);
        // Everyone else gets the photo as a viewer, not as its owner (the app asks its own like state anyway).
        $live = $message;
        if (isset($live['dailyPhoto']['proof'])) $live['dailyPhoto']['proof'] = ['isMine' => false, 'myVote' => false] + $live['dailyPhoto']['proof'];
        broadcastMessageToWs(WorldRepository::WORLD_ID, $live);
        $body['message'] = $message;
        AnalyticsService::defer('hi_world_photo_shared', (string) $user['id'], [
            'user_id' => $user['id'], 'rank' => $body['message']['dailyPhoto']['rank'] ?? null, 'likes' => $body['message']['dailyPhoto']['proof']['voteCount'] ?? null,
        ]);
    }
    Response::json($body, $status);
});

// GET /api/v1/daily/proofs?ids=a,b,c - up to 50 approved proofs in that order
// (the gallery of a daily_proof_group card, V2-08). Blocked authors left out.
$router->add('GET', '/api/v1/daily/proofs', function () {
    $user = AuthService::currentUser();
    $ids  = array_values(array_unique(array_filter(
        explode(',', (string) ($_GET['ids'] ?? '')),
        static fn(string $id): bool => (bool) preg_match('/^[a-f0-9]{16}$/', $id),
    )));
    if ($ids === [] || count($ids) > 50) {
        Response::json(['error' => 'ids must list 1 to 50 proof ids', 'code' => 'invalid_ids'], 400);
    }
    $rows = DailyVotes::annotate(filterByBlocks(DailyProofRepository::findApprovedMany($ids), dailyBlocks($user), 'user_id', 'guest_id'),
                                 $user['id'] ?? null);
    Response::json(['items' => array_map(fn(array $r) => DailyProofRepository::format($r, $user['id'] ?? null), $rows)]);
});

// GET /api/v1/daily/proofs/{id} - one proof: approved, or any status for its owner.
$router->add('GET', '/api/v1/daily/proofs/{id}', function (array $params) {
    $user  = AuthService::currentUser();
    $proof = preg_match('/^[a-f0-9]{16}$/', $params['id']) ? DailyProofRepository::findById($params['id']) : null;
    $mine  = $proof !== null && $user !== null && $proof['user_id'] === $user['id'];
    if ($proof === null || (!$mine && $proof['moderation_status'] !== 'approved')) {
        Response::json(['error' => 'Proof not found', 'code' => 'not_found'], 404);
    }
    $proof = DailyVotes::annotate([$proof], $user['id'] ?? null)[0];
    Response::json(['proof' => DailyProofRepository::format($proof, $user['id'] ?? null)]);
});

// GET /api/v1/passport/{username}?locale= - a player's public passport (hilads.live/pp/{username}, the passport
// share card's link, 2026-12-03): only what the card shows (PublicPassport), no account needed. Hidden, deleted,
// fake, demo, review or banned players: 404.
$router->add('GET', '/api/v1/passport/{username}', function (array $params) {
    $locale = preg_match('/^[a-z]{2}(-[a-z]{2,4})?$/', (string) ($_GET['locale'] ?? 'en')) ? (string) $_GET['locale'] : 'en';
    $out = PublicPassport::byUsername((string) ($params['username'] ?? ''), $locale);
    if ($out === null) {
        Response::json(['error' => 'Passport not found', 'code' => 'not_found'], 404);
    }
    Response::json($out);
});

// GET /api/v1/daily/proofs/{id}/share?locale= - a shared proof link's public
// page (hilads.live/p/{id}): state 'live' with the proof once approved, or
// 'review' while it waits for moderation (no photo, only its date), always
// with its day's challenge. Rejected, removed or unknown: 404.
$router->add('GET', '/api/v1/daily/proofs/{id}/share', function (array $params) {
    $proof = preg_match('/^[a-f0-9]{16}$/', $params['id']) ? DailyProofRepository::findById($params['id']) : null;
    $state = match ($proof['moderation_status'] ?? null) { 'approved' => 'live', 'pending' => 'review', default => null };
    $challenge = $state !== null ? DailyChallengeRepository::findPublishedByDate((string) $proof['challenge_date']) : null;
    if ($state === null || $challenge === null) {
        Response::json(['error' => 'Proof not found', 'code' => 'not_found'], 404);
    }
    Response::json([
        'state'     => $state,
        'date'      => (string) $proof['challenge_date'],
        'challenge' => DailyChallengeRepository::formatChallenge($challenge),
        'proof'     => $state === 'live' ? DailyProofRepository::format($proof) : null,
    ]);
});

const DAILY_VOTE_ERRORS = [
    'not_found'     => [404, 'Proof not found'],
    'own_proof'     => [403, 'You cannot vote for your own proof.'],
    'voting_closed' => [409, 'Voting closed with the challenge.'],
    // Scoring v2 switch vote_requires_play (Admin › Scoring): post today's photo to like today's photos.
    'play_first'    => [403, "Post today's photo to like the others."],
    'vote_limit'    => [409, 'You already used your 3 votes for this challenge.'],
];

/**
 * Shared by vote / unvote: auth, rate limit, load a proof the viewer can see
 * (approved, author not blocked). Answers errors itself.
 */
function dailyVoteTarget(array $params): array
{
    $user = AuthService::requireAuth('vote');
    if (!DbRateLimiter::allow('daily_vote|' . $user['id'], 30, 600)) {
        Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
    }
    $proof = preg_match('/^[a-f0-9]{16}$/', $params['id']) ? DailyProofRepository::findById($params['id']) : null;
    if ($proof === null || in_array($proof['user_id'], dailyBlocks($user)['user_ids'] ?? [], true)) {
        Response::json(['error' => 'Proof not found', 'code' => 'not_found'], 404);
    }
    return [$user, $proof];
}

/** Vote response: my state on the proof plus its fresh counts. */
function dailyVoteResponse(array $proof, array $user): void
{
    $fresh = DailyProofRepository::findById($proof['id']) ?? $proof;
    $mine  = DailyVotes::mine($proof['challenge_id'], $user['id']);
    Response::json([
        'voted'            => in_array($proof['id'], $mine['proofIds'], true),
        'votesLeft'        => $mine['left'],
        'voteCount'        => (int) $fresh['vote_count'],
        'validatedByLocal' => (int) $fresh['local_vote_count'] > 0,
    ]);
}

// POST / DELETE /api/v1/daily/picks/{placeId}/vote - vote for a Hilads pick of today's challenge
// (its own count: never rankings, podiums, the world tour, the Index or points).
foreach (['POST' => true, 'DELETE' => false] as $pickVoteMethod => $pickVoteOn) {
    $router->add($pickVoteMethod, '/api/v1/daily/picks/{id}/vote', function (array $params) use ($pickVoteOn) {
        $on = $pickVoteOn;
        $user = AuthService::requireAuth('vote');
        if (!DbRateLimiter::allow('daily_vote|' . $user['id'], 30, 600)) {
            Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
        }
        if (!preg_match('/^[a-f0-9]{16}$/', $params['id'])) {
            Response::json(['error' => 'Pick not found', 'code' => 'not_found'], 404);
        }
        try {
            Response::json(Spots::pickVote($params['id'], $user['id'], $on));
        } catch (InvalidArgumentException $e) {
            [$status, $msg] = DAILY_VOTE_ERRORS[$e->getMessage()] ?? [409, 'Vote refused'];
            Response::json(['error' => $msg, 'code' => $e->getMessage()], $status);
        }
    });
}

// GET /api/v1/daily/proofs/{id}/voters - who liked a photo (2026-12-21: anyone may see it, guests too; was its author only).
// {total, items}: older apps read items only. A photo I can't see (not approved and not mine, or its author blocked) is not found.
$router->add('GET', '/api/v1/daily/proofs/{id}/voters', function (array $params) {
    $user  = AuthService::currentUser();
    enforceRateLimit('daily_voters', 120, 600);
    $proof = preg_match('/^[a-f0-9]{16}$/', $params['id']) ? DailyProofRepository::findById($params['id']) : null;
    $mine  = $proof !== null && $user !== null && $proof['user_id'] === $user['id'];
    $blocked = array_map('strval', dailyBlocks($user)['user_ids'] ?? []);
    if ($proof === null || (!$mine && ($proof['moderation_status'] ?? null) !== 'approved') || in_array((string) $proof['user_id'], $blocked, true)) {
        Response::json(['error' => 'Proof not found', 'code' => 'not_found'], 404);
    }
    Response::json(DailyVotes::likers($proof['id'], $user['id'] ?? null, $blocked));
});

// POST /api/v1/daily/proofs/{id}/reactions {emoji} - toggle my 🔥 😍 😂 on a photo (PhotoReactions, 2026-12-26):
// {reactions: {counts, mine}}. Never on my own photo (403 own_photo).
$router->add('POST', '/api/v1/daily/proofs/{id}/reactions', function (array $params) {
    $user = AuthService::requireAuth();
    enforceRateLimit('photo_reaction', 120, 600);
    $id = preg_match('/^[a-f0-9]{16}$/', $params['id']) ? $params['id'] : '';
    $r = $id === '' ? 'not_found' : PhotoReactions::toggle($id, (string) $user['id'], (string) ((Request::json() ?? [])['emoji'] ?? ''));
    if (is_string($r)) {
        Response::json(['error' => $r, 'code' => $r], ['not_found' => 404, 'own_photo' => 403, 'invalid_emoji' => 422][$r] ?? 400);
    }
    Response::json(['reactions' => $r]);
});

// GET /api/v1/reactions/{kind}/{messageId}[?guestId=] - who reacted to a chat message (2026-12-23, MessageReactors).
// kind: chat (Hi World, city chats, question-of-the-day answers) | dm (a private chat I'm in). {total, summary, items}.
$router->add('GET', '/api/v1/reactions/{kind}/{messageId}', function (array $params) {
    $kind = in_array($params['kind'], ['dm', 'chat', 'photo'], true) ? $params['kind'] : null;
    $messageId = (string) ($params['messageId'] ?? '');
    if ($kind === null || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $messageId)) {
        Response::json(['error' => 'Not found', 'code' => 'not_found'], 404);
    }
    enforceRateLimit('message_reactors', 120, 600);
    $user = AuthService::currentUser();
    $guestId = isValidGuestId($_GET['guestId'] ?? null) ? (string) $_GET['guestId'] : null;
    $out = MessageReactors::list($kind, $messageId, $user['id'] ?? null, $user === null ? $guestId : null,
                                 viewerBlockSet($user['id'] ?? null, $user === null ? $guestId : null));
    if ($out === null) {
        Response::json(['error' => 'Not found', 'code' => 'not_found'], 404);
    }
    Response::json($out);
});

// POST /api/v1/daily/proofs/{id}/vote - vote for a proof (one per proof, no limit per challenge).
// Voting twice for the same proof is a no-op.
$router->add('POST', '/api/v1/daily/proofs/{id}/vote', function (array $params) {
    [$user, $proof] = dailyVoteTarget($params);
    try {
        if (DailyVotes::cast($proof, $user) === 'voted') {
            apiLog('daily', 'vote', ['proof' => $proof['id'], 'user' => $user['id']]);
            // The author's bell, live; the first vote's push (prompt 12).
            DailyNotify::onVote($proof, $user);
        }
    } catch (InvalidArgumentException $e) {
        [$status, $msg] = DAILY_VOTE_ERRORS[$e->getMessage()] ?? [400, 'Invalid vote'];
        Response::json(['error' => $msg, 'code' => $e->getMessage()], $status);
    }
    dailyVoteResponse($proof, $user);
});

// ── Comments on Daily photos (PhotoComments) ─────────────────────────────

/** An approved photo the viewer can see (author not blocked), or a 404. */
function photoCommentsTarget(string $photoId, ?array $user): array
{
    $proof = preg_match('/^[a-f0-9]{16}$/', $photoId) ? DailyProofRepository::findById($photoId) : null;
    if ($proof === null || $proof['moderation_status'] !== 'approved'
        || in_array($proof['user_id'], dailyBlocks($user)['user_ids'] ?? [], true)) {
        Response::json(['error' => 'Photo not found', 'code' => 'not_found'], 404);
    }
    return $proof;
}

/**
 * Tell the photo's watchers (WS proofComment) what changed, with the fresh count
 * and the 2 latest for previews. Viewer-neutral: each app works out isMine,
 * canDelete and its blocks itself. Best effort.
 */
function photoCommentBroadcast(string $photoId, array $change): void
{
    try {
        $change += [
            'commentCount'   => PhotoComments::counts([$photoId])[$photoId] ?? 0,
            'latestComments' => PhotoComments::latest([$photoId], null, [])[$photoId] ?? [],
        ];
        postToWs('/broadcast/proof-comment', ['proofId' => $photoId] + $change);
    } catch (\Throwable $e) {
        error_log('[comments] broadcast failed: ' . $e->getMessage());
    }
}

/** A visible comment whose writer the viewer did not block, or a 404. */
function photoCommentTarget(string $id, ?array $user): array
{
    $comment = ctype_digit($id) ? PhotoComments::find((int) $id, $user['id'] ?? null) : null;
    if ($comment === null || in_array($comment['user_id'], dailyBlocks($user)['user_ids'] ?? [], true)) {
        Response::json(['error' => 'Comment not found', 'code' => 'not_found'], 404);
    }
    return $comment;
}

// GET /api/v1/daily/proofs/{id}/comments?before= - a page of the photo's
// thread, oldest first (the latest 30, or the 30 before a comment id), blocked
// people left out: {items, hasMore, commentCount}. Public.
$router->add('GET', '/api/v1/daily/proofs/{id}/comments', function (array $params) {
    $user  = AuthService::currentUser();
    $proof = photoCommentsTarget($params['id'], $user);
    $before = ctype_digit((string) ($_GET['before'] ?? '')) ? (int) $_GET['before'] : null;
    $page  = PhotoComments::list($proof['id'], $user['id'] ?? null, dailyBlocks($user)['user_ids'] ?? [], $before);
    Response::json($page + ['commentCount' => (int) ($proof['comment_count'] ?? 0)]);
});

// POST /api/v1/daily/proofs/{id}/comments {body, replyToId?} - comment a photo
// (registered users, 300 characters, 10 a minute). @handles of registered
// users become mentions. Answers {comment, commentCount}.
$router->add('POST', '/api/v1/daily/proofs/{id}/comments', function (array $params) {
    $user  = AuthService::requireAuth('comment');
    $proof = photoCommentsTarget($params['id'], $user);
    if (!DbRateLimiter::allow('photo_comment|' . $user['id'], PhotoComments::RATE_LIMIT, 60)) {
        Response::json(['error' => 'Too many comments - slow down.', 'code' => 'rate_limited'], 429);
    }
    $body    = Request::json() ?? [];
    $replyTo = $body['replyToId'] ?? null;
    try {
        $row = PhotoComments::create($proof, $user, is_string($body['body'] ?? null) ? $body['body'] : '',
                                     is_int($replyTo) || ctype_digit((string) $replyTo) ? (int) $replyTo : null);
    } catch (InvalidArgumentException $e) {
        $errors = [
            'invalid_body'       => 'A comment is 1 to ' . PhotoComments::MAX_LENGTH . ' characters.',
            'moderation_blocked' => 'This comment was blocked by moderation.',
            'invalid_reply'      => 'The comment you reply to is gone.',
        ];
        Response::json(['error' => $errors[$e->getMessage()] ?? 'Invalid comment', 'code' => $e->getMessage()], 422);
    }
    $count = PhotoComments::counts([$proof['id']])[$proof['id']] ?? 0;
    apiLog('daily', 'comment', ['proof' => $proof['id'], 'user' => $user['id']]);
    photoCommentBroadcast($proof['id'], ['kind' => 'created', 'comment' => PhotoComments::format($row, null)]);
    // The photo's author, the people mentioned or replied to, earlier commenters (bell + push).
    PhotoCommentNotify::onComment($proof, $row, $user);
    Response::json(['comment' => PhotoComments::format($row, $user['id']), 'commentCount' => $count], 201);
});

// GET /api/v1/daily/proofs/{id}/mention-suggestions?q= - @ autocomplete in a
// photo's comments: its author and thread first, then its city. Same shape as
// the chat's {suggestions}.
$router->add('GET', '/api/v1/daily/proofs/{id}/mention-suggestions', function (array $params) {
    $user  = AuthService::requireAuth();
    enforceRateLimit('mention_suggest', 120, 60);
    $proof = photoCommentsTarget($params['id'], $user);
    $q     = substr(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($_GET['q'] ?? '')) ?? '', 0, 30);
    Response::json(['suggestions' => PhotoComments::mentionSuggestions($proof, $q, $user['id'], dailyBlocks($user)['user_ids'] ?? [])]);
});

// PATCH /api/v1/daily/comments/{id} {body} - edit my comment (2026-12-11). The writer is the
// signed-in account (never a client id); the text goes through the same checks as POST: the same
// rate limit bucket, 300 characters, moderation. The photo must still be visible to me. A hidden
// (reported) or deleted comment is 404: an edit never brings it back. Only newly mentioned people
// are told. Answers {comment}.
$router->add('PATCH', '/api/v1/daily/comments/{id}', function (array $params) {
    $user = AuthService::requireAuth('comment');
    if (!DbRateLimiter::allow('photo_comment|' . $user['id'], PhotoComments::RATE_LIMIT, 60)) {
        Response::json(['error' => 'Too many comments - slow down.', 'code' => 'rate_limited'], 429);
    }
    $current = photoCommentTarget($params['id'], $user);
    $proof   = photoCommentsTarget((string) $current['photo_id'], $user);
    $body    = Request::json() ?? [];
    try {
        [$row, $mentioned] = PhotoComments::edit((int) $current['id'], $user, is_string($body['body'] ?? null) ? $body['body'] : '');
    } catch (InvalidArgumentException $e) {
        $code = $e->getMessage();
        if ($code === 'not_found' || $code === 'forbidden') {
            Response::json(['error' => $code === 'forbidden' ? 'Not your comment' : 'Comment not found', 'code' => $code], $code === 'forbidden' ? 403 : 404);
        }
        $errors = [
            'invalid_body'       => 'A comment is 1 to ' . PhotoComments::MAX_LENGTH . ' characters.',
            'moderation_blocked' => 'This comment was blocked by moderation.',
        ];
        Response::json(['error' => $errors[$code] ?? 'Invalid comment', 'code' => $code], 422);
    }
    if ($row['edited_at'] !== $current['edited_at'] || $row['body'] !== $current['body']) {
        apiLog('daily', 'comment_edit', ['proof' => $proof['id'], 'user' => $user['id'], 'comment' => (int) $row['id']]);
        photoCommentBroadcast($proof['id'], ['kind' => 'edited', 'comment' => PhotoComments::format($row, null)]);
        PhotoCommentNotify::onEdit($proof, $row, $user, $mentioned);
    }
    Response::json(['comment' => PhotoComments::format($row, $user['id'])]);
});

// DELETE /api/v1/daily/comments/{id} - delete my comment, or any comment on my photo.
$router->add('DELETE', '/api/v1/daily/comments/{id}', function (array $params) {
    $user = AuthService::requireAuth();
    try {
        $photoId = PhotoComments::delete(ctype_digit($params['id']) ? (int) $params['id'] : 0, $user);
    } catch (InvalidArgumentException $e) {
        $forbidden = $e->getMessage() === 'forbidden';
        Response::json(['error' => $forbidden ? 'Not your comment' : 'Comment not found', 'code' => $e->getMessage()],
                       $forbidden ? 403 : 404);
    }
    photoCommentBroadcast($photoId, ['kind' => 'deleted', 'commentId' => (int) $params['id']]);
    Response::json(['ok' => true, 'commentCount' => PhotoComments::counts([$photoId])[$photoId] ?? 0]);
});

// POST / DELETE /api/v1/daily/comments/{id}/like - heart a comment, or take it back.
foreach (['POST' => true, 'DELETE' => false] as $commentLikeMethod => $commentLikeOn) {
    $router->add($commentLikeMethod, '/api/v1/daily/comments/{id}/like', function (array $params) use ($commentLikeOn) {
        $user = AuthService::requireAuth('like');
        if (!DbRateLimiter::allow('comment_like|' . $user['id'], 60, 60)) {
            Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
        }
        $comment = photoCommentTarget($params['id'], $user);
        $like = PhotoComments::like((int) $comment['id'], $user['id'], $commentLikeOn);
        postToWs('/broadcast/proof-comment', ['proofId' => $comment['photo_id'], 'kind' => 'liked',
                                              'commentId' => (int) $comment['id'], 'likeCount' => $like['likeCount']]);
        Response::json($like);
    });
}

// POST /api/v1/daily/comments/{id}/report {reasonCode, guestId?} - report a
// comment (guests too). Hidden for everyone at three open reports.
$router->add('POST', '/api/v1/daily/comments/{id}/report', function (array $params) {
    $user    = AuthService::currentUser();
    $body    = Request::json() ?? [];
    $guestId = $user === null && isValidGuestId($body['guestId'] ?? null) ? $body['guestId'] : null;
    if ($user === null && $guestId === null) {
        Response::json(['error' => 'Identity required'], 401);
    }
    if (!Reports::allowIp(Request::ip())) {
        Response::json(['error' => 'Too many reports - slow down.', 'code' => 'rate_limited'], 429);
    }
    if (!DbRateLimiter::allow('comment_report|' . ($user['id'] ?? $guestId), 10, 3600)) {
        Response::json(['error' => 'Too many reports - slow down.', 'code' => 'rate_limited'], 429);
    }
    $comment = photoCommentTarget($params['id'], $user);
    try {
        $result = PhotoComments::report($comment, $user['id'] ?? null, $guestId, (string) ($body['reasonCode'] ?? ''));
    } catch (InvalidArgumentException $e) {
        $map = [
            'invalid_reason' => 'reasonCode must be one of: ' . implode(', ', PhotoComments::REPORT_REASONS),
            'own_comment'    => 'You cannot report your own comment.',
        ];
        Response::json(['error' => $map[$e->getMessage()] ?? 'Invalid report', 'code' => $e->getMessage()], 422);
    }
    if ($result === 'already_reported') {
        Response::json(['error' => 'You already reported this comment.', 'code' => 'already_reported'], 409);
    }
    if ($result === 'reported_hidden') {
        photoCommentBroadcast($comment['photo_id'], ['kind' => 'deleted', 'commentId' => (int) $comment['id']]);
    }
    Response::json(['ok' => true, 'hidden' => $result === 'reported_hidden']);
});

// DELETE /api/v1/daily/proofs/{id}/vote - withdraw my vote (gives it back), until the drop.
$router->add('DELETE', '/api/v1/daily/proofs/{id}/vote', function (array $params) {
    [$user, $proof] = dailyVoteTarget($params);
    try {
        DailyVotes::withdraw($proof, $user);
    } catch (InvalidArgumentException $e) {
        [$status, $msg] = DAILY_VOTE_ERRORS[$e->getMessage()] ?? [400, 'Invalid vote'];
        Response::json(['error' => $msg, 'code' => $e->getMessage()], $status);
    }
    dailyVoteResponse($proof, $user);
});

// GET /api/v1/users/{userId}/daily - Daily Challenge profile stats: streaks,
// challenges completed, best proofs. Same access rule as GET /users/{userId}.
$router->add('GET', '/api/v1/users/{userId}/daily', function (array $params) {
    $userId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $userId)) {
        Response::json(['error' => 'Invalid userId'], 400);
    }
    $viewer = AuthService::currentUser();
    if ($viewer === null) {
        Response::json(['error' => 'PROFILE_LOCKED', 'message' => 'Profile access requires registration'], 403);
    }
    // My own Passport: the row the session already loaded (no second read of users).
    $user = $userId === $viewer['id'] ? $viewer : UserRepository::findById($userId);
    if ($user === null || !empty($user['deleted_at'])
        || in_array($user['id'], viewerBlockSet($viewer['id'], null)['user_ids'], true)) {
        Response::json(['error' => 'User not found'], 404);
    }
    // Scoring v2: season medals ([{season, rank, points}]) and this week's Perfect week progress.
    $today = DailyClock::currentDate();
    Response::json(DailyResults::userStats($user['id'], $viewer['id'], $user) + [
        // My own Passport: "{n} profile visitors this week" (2026-12-20; others never see it).
        'profileVisitorsWeek' => $userId === $viewer['id'] ? ProfileViews::weekCount($user) : null,
        'seasonMedals' => DailySeasons::medals($user['id']),
        'invitedBy'    => Invites::invitedBy($user['id']),
        'week'         => Scoring::isV2(Scoring::week($today)[1])
            ? (ScoreWin::weekProgress($user['id'], $today) ?? null) + ['points' => Scoring::points('perfect_week'), 'from' => Scoring::week($today)[0]]
            : null,
    ]);
});

// The player profile ("mini Passport", ProfileCard): the same access rule as GET /users/{id}
// (a registered viewer, not blocked either way). Returns the target user row.
function profileTarget(array $params): array
{
    $userId = $params['userId'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $userId)) Response::json(['error' => 'Invalid userId'], 400);
    $viewer = AuthService::currentUser();
    if ($viewer === null) Response::json(['error' => 'PROFILE_LOCKED', 'message' => 'Profile access requires registration'], 403);
    $user = UserRepository::findById($userId);
    if ($user === null || !empty($user['deleted_at'])
        || in_array($user['id'], viewerBlockSet($viewer['id'], null)['user_ids'], true)) {
        Response::json(['error' => 'User not found'], 404);
    }
    return [$user, $viewer];
}

// GET /api/v1/users/{userId}/card - the profile's game summary: daily wins, this season's
// ranks (city + World, as World › Players), the crown, the first photos (best first), and the
// viewer vs the player (score + the 3 latest duels; none on my own profile).
$router->add('GET', '/api/v1/users/{userId}/card', function (array $params) {
    [$user, $viewer] = profileTarget($params);
    $out = ProfileCard::card($user['id'], $viewer['id']);
    $out['duels'] = $viewer['id'] !== $user['id'] ? ProfileCard::duels($viewer['id'], $user['id'], 3) : null;
    Response::json($out);
});

// GET /api/v1/users/{userId}/photos?offset= - the player's photos, best first, a page at a time ("See all").
$router->add('GET', '/api/v1/users/{userId}/photos', function (array $params) {
    [$user, $viewer] = profileTarget($params);
    Response::json(ProfileCard::photos($user['id'], $viewer['id'], max(0, (int) ($_GET['offset'] ?? 0)), 30));
});

// GET /api/v1/users/{userId}/duels?offset= - every duel between the viewer and the player (the face-off).
$router->add('GET', '/api/v1/users/{userId}/duels', function (array $params) {
    [$user, $viewer] = profileTarget($params);
    if ($viewer['id'] === $user['id']) Response::json(['me' => 0, 'them' => 0, 'total' => 0, 'duels' => [], 'nextOffset' => null]);
    Response::json(ProfileCard::duels($viewer['id'], $user['id'], 20, max(0, (int) ($_GET['offset'] ?? 0))));
});

// GET /api/v1/me/invite - my invite link and this season's crew (the Passport's "Bring your crew" card).
$router->add('GET', '/api/v1/me/invite', function () {
    $user = AuthService::requireAuth();
    Response::json(Invites::crew($user['id']));
});

// GET /api/v1/invites/{code} - who sends this link ("Invited by @minh" on the sign-up screen). Public.
$router->add('GET', '/api/v1/invites/{code}', function (array $params) {
    enforceRateLimit('invite_lookup', 60, 600);
    $inviter = Invites::inviter($params['code'] ?? '');
    if ($inviter === null) Response::json(['error' => 'Unknown invite', 'code' => 'unknown_invite'], 404);
    Response::json(['code' => Invites::normalize($params['code']), 'inviter' => [
        'username' => $inviter['username'], 'displayName' => $inviter['display_name'], 'photoUrl' => R2Uploader::thumbProxy($inviter['thumb']),
    ]]);
});

// POST /api/v1/invites/click {code} - an invite link was opened (web landing, or the app on it). Public.
$router->add('POST', '/api/v1/invites/click', function () {
    enforceRateLimit('invite_click', 30, 600);
    $body = Request::json() ?? [];
    Response::json(['ok' => Invites::recordClick((string) ($body['code'] ?? ''))]);
});

// ── Launch Season (Contest): a separate contest layer, never the permanent score ──
// GET /api/v1/contest - the season I see (test seasons: testers only), the prize counter
// and me (joined + my points, or whether I can join). {season: null} when none.
$router->add('GET', '/api/v1/contest', function () {
    $user = AuthService::currentUser();
    $locale = in_array($_GET['locale'] ?? '', Contest::LOCALES, true) ? (string) $_GET['locale'] : null;
    Response::json(Contest::overview($user['id'] ?? null, $locale));
});

// GET /api/v1/contest/landing?locale= - the /join page's campaign content (Contest::landing). Public, cached.
$router->add('GET', '/api/v1/contest/landing', function () {
    $locale = in_array($_GET['locale'] ?? '', Contest::LOCALES, true) ? (string) $_GET['locale'] : 'en';
    header('Cache-Control: public, max-age=300');
    Response::json(Cache::remember('contest_landing_' . $locale, 120, static fn(): array => Contest::landing($locale)));
});

// GET /api/v1/contest/bonus-preview?k= - may this visitor see /join?preview=bonus? Admin's signed link (k), or an
// internal account, guest or install (JoinPreview). {ok: bool}; never cached.
$router->add('GET', '/api/v1/contest/bonus-preview', function () {
    $user = AuthService::currentUser();
    $guestId = $user === null && class_exists('GuestIdentity') ? GuestIdentity::current() : null;
    $installId = class_exists('Invites') ? Invites::installId() : null;
    header('Cache-Control: no-store');
    Response::json(['ok' => JoinPreview::allowed(isset($_GET['k']) ? substr((string) $_GET['k'], 0, 80) : null, $user['id'] ?? null, $guestId, $installId)]);
});

// POST /api/v1/contest/join {seasonId, ageConfirmed: true, country: 'FR', rulesAccepted: true}
$router->add('POST', '/api/v1/contest/join', function () {
    $user = AuthService::requireAuth('contest_join');
    enforceRateLimit('contest_join', 10, 600);
    $body   = Request::json() ?? [];
    $season = Contest::visibleFor($user['id']);
    if ($season === null || (int) ($body['seasonId'] ?? 0) !== $season['id']) {
        Response::json(['error' => 'No Launch Season to join', 'code' => 'closed'], 409);
    }
    try {
        $r = Contest::join($season, $user['id'], $body, Contest::isDevBuild());
        if ($r === 'joined') PlayerAnalytics::contestJoined($season, $user['id'], strtoupper(trim((string) ($body['country'] ?? ''))) ?: null);
    } catch (InvalidArgumentException $e) {
        $code = $e->getMessage();
        Response::json(['error' => 'Cannot join', 'code' => $code], str_starts_with($code, 'invalid_') ? 400 : 403);
    }
    $locale = in_array($_GET['locale'] ?? '', Contest::LOCALES, true) ? (string) $_GET['locale'] : null;
    Response::json(['result' => $r] + Contest::overview($user['id'], $locale));
});

// POST /api/v1/contest/notify {seasonId} - the Upcoming phase's "Notify me" (no age / country / rules
// yet): one push when the season starts (ContestNotify). Idempotent.
// Without an account: {seasonId, guestId} from the app (the push goes to that guest's device) or
// {seasonId, email} from the web (one email, ContestNotify::sendEmail).
$router->add('POST', '/api/v1/contest/notify', function () {
    $user = AuthService::currentUser();
    enforceRateLimit('contest_notify', 20, 600);
    $body   = Request::json() ?? [];
    $locale = in_array($_GET['locale'] ?? '', Contest::LOCALES, true) ? (string) $_GET['locale'] : null;
    $season = Contest::visibleFor($user['id'] ?? null);
    // "I'm in" before the start, and since 2026-12-09 during the guessing teaser too (the same pre-registration).
    if ($season === null || (int) ($body['seasonId'] ?? 0) !== $season['id'] || !in_array(Contest::phase($season), ['upcoming', 'teaser'], true)) {
        Response::json(['error' => 'Nothing to be notified about', 'code' => 'closed'], 409);
    }
    // Where it came from (Admin's stats, 2026-12-10): country, platform, a web visitor's campaign tags.
    $origin = ContestNotify::origin($body);
    if ($user !== null) {
        // emailOk: the tap was made under "We'll send you a notification and one email on start day" (the consent).
        $new = ContestNotify::register($season['id'], $user['id'], ($body['emailOk'] ?? null) === true, $origin);
    } else {
        $guestId = trim((string) ($body['guestId'] ?? ''));
        $email   = trim((string) ($body['email'] ?? ''));
        if ($email !== '') {
            if (!ContestNotify::validEmail($email)) Response::json(['error' => 'Invalid email', 'code' => 'invalid_email'], 400);
            $new = ContestNotify::registerEmail($season['id'], $email, $locale, $origin + ['guestId' => GuestIdentity::current()]);
        } elseif (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $guestId)) {
            $new = ContestNotify::registerGuest($season['id'], $guestId, $locale, $origin);
        } else {
            Response::json(['error' => 'Sign in, or send a guestId or an email', 'code' => 'invalid'], 400);
        }
    }
    // The owner hears about it (TeaserAlerts: never internal or test people), pushed after the answer went out.
    if ($new && class_exists('TeaserAlerts')) {
        $isEmail = $user === null && trim((string) ($body['email'] ?? '')) !== '';
        TeaserAlerts::record($season, $isEmail ? 'email' : 'in', $user['id'] ?? null,
            $user !== null ? null : ($isEmail ? GuestIdentity::current() : trim((string) ($body['guestId'] ?? ''))),
            null, $origin, $isEmail ? trim((string) $body['email']) : null, Invites::installId());
    }
    // preregistered: a new "I'm in" (the apps send contest_preregistered once, with their utm tags and platform).
    $out = ['ok' => true, 'preregistered' => $new] + Contest::overview($user['id'] ?? null, $locale);
    if (class_exists('TeaserAlerts') && TeaserAlerts::hasPending()) {
        Response::jsonAndContinue($out);
        TeaserAlerts::flush();
        exit;
    }
    Response::json($out);
});

// POST /api/v1/contest/guess {seasonId, option: a|b|c} - the guessing teaser (2026-12-09): guess, or change the guess,
// until the reveal. An account, else a guest (its public id from X-Guest-Key) and its app install. Returns the overview
// (with the results, now that I guessed) and result: new | changed | same.
$router->add('POST', '/api/v1/contest/guess', function () {
    $user = AuthService::currentUser();
    enforceRateLimit('contest_guess', 30, 600);
    $body   = Request::json() ?? [];
    $locale = in_array($_GET['locale'] ?? '', Contest::LOCALES, true) ? (string) $_GET['locale'] : null;
    $season = Contest::visibleFor($user['id'] ?? null);
    if ($season === null || (int) ($body['seasonId'] ?? 0) !== $season['id'] || Contest::phase($season) !== 'teaser') {
        Response::json(['error' => 'No guess to make', 'code' => 'closed'], 409);
    }
    $guestId = $user === null ? GuestIdentity::current() : null;
    if ($user === null && $guestId === null) Response::json(['error' => 'No identity', 'code' => 'no_identity'], 400);
    $origin = ContestNotify::origin($body);
    try {
        $result = ContestTeaser::guess($season, $user['id'] ?? null, $guestId, Invites::installId(), Invites::ipHash(), (string) ($body['option'] ?? ''),
                                       $origin + ['lang' => $locale]);
    } catch (InvalidArgumentException $e) {
        Response::json(['error' => 'Cannot guess', 'code' => $e->getMessage()], 400);
    }
    // The owner hears about it (TeaserAlerts: never internal or test people), pushed after the answer went out.
    if ($result !== 'same' && class_exists('TeaserAlerts')) {
        TeaserAlerts::record($season, $result === 'new' ? 'guess' : 'change', $user['id'] ?? null, $guestId,
            (string) $body['option'], $origin, null, Invites::installId());
    }
    $out = ['result' => $result] + Contest::overview($user['id'] ?? null, $locale);
    if (class_exists('TeaserAlerts') && TeaserAlerts::hasPending()) {
        Response::jsonAndContinue($out);
        TeaserAlerts::flush();
        exit;
    }
    Response::json($out);
});

// GET /api/v1/contest/ranking?phase=season|final - the contest's own ranking (top 100 + me).
$router->add('GET', '/api/v1/contest/ranking', function () {
    $user = AuthService::currentUser();
    $r = Contest::ranking($user['id'] ?? null, (string) ($_GET['phase'] ?? 'season'));
    if ($r === null) Response::json(['error' => 'No Launch Season', 'code' => 'none'], 404);
    Response::json($r);
});

// GET /api/v1/contest/rules?locale=fr&season=3 - the public rules (hilads.live/launch-season/rules). Public.
$router->add('GET', '/api/v1/contest/rules', function () {
    $locale = preg_match('/^[a-z]{2,3}(-[a-z]{2,4})?$/', (string) ($_GET['locale'] ?? '')) ? (string) $_GET['locale'] : 'en';
    $season = isset($_GET['season']) && ctype_digit((string) $_GET['season']) ? (int) $_GET['season'] : null;
    header('Cache-Control: public, max-age=60');
    Response::json(Contest::rules($season, $locale));
});

// GET /api/v1/me/season-result - my latest finished season not celebrated yet (the app's
// season results screen), else {result: null}. POST .../seen {season} - shown.
$router->add('GET', '/api/v1/me/season-result', function () {
    $user = AuthService::currentUser();
    Response::json(['result' => $user !== null ? DailySeasons::unseenResult($user['id']) : null]);
});
$router->add('POST', '/api/v1/me/season-result/seen', function () {
    $user = AuthService::requireAuth();
    $body = Request::json();
    $key  = (string) ($body['season'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $key)) {
        Response::json(['error' => 'season must be YYYY-MM'], 400);
    }
    DailySeasons::markSeen($user['id'], $key);
    Response::json(['ok' => true]);
});

// GET /api/v1/users/{userId}/daily/rivals/{cityId}?locale= - a face-off (V6): every challenge
// the user and that city both played, newest first, the user's photo vs the city's best, the
// score (more likes wins a duel), and whether the city played today. Same access as /daily.
$router->add('GET', '/api/v1/users/{userId}/daily/rivals/{cityId}', function (array $params) {
    $userId = $params['userId'] ?? '';
    $cityN  = filter_var($params['cityId'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!preg_match('/^[a-f0-9]{32}$/', $userId) || $cityN === false) {
        Response::json(['error' => 'Invalid userId or cityId'], 400);
    }
    $viewer = AuthService::currentUser();
    if ($viewer === null) {
        Response::json(['error' => 'PROFILE_LOCKED', 'message' => 'Profile access requires registration'], 403);
    }
    $user = UserRepository::findById($userId);
    $city = CityRepository::findById($cityN);
    $blocks = dailyBlocks($viewer);
    if ($user === null || !empty($user['deleted_at']) || $city === null
        || in_array($user['id'], viewerBlockSet($viewer['id'], null)['user_ids'], true)) {
        Response::json(['error' => 'Not found'], 404);
    }
    $locale = DailyI18n::normalize($_GET['locale'] ?? ($viewer['locale'] ?? null));
    $rows   = DailyResults::faceoff($user['id'], 'city_' . $cityN);
    $ids    = array_values(array_unique(array_merge(array_column($rows, 'mine_id'), array_column($rows, 'theirs_id'))));
    $proofs = [];
    foreach (array_chunk($ids, 50) as $chunk) {
        $found = DailyVotes::annotate(filterByBlocks(DailyProofRepository::findApprovedMany($chunk), $blocks, 'user_id', 'guest_id'), $viewer['id']);
        foreach ($found as $r) $proofs[$r['id']] = DailyProofRepository::format($r, $viewer['id']);
    }
    $duels = [];
    $me = $them = 0;
    foreach ($rows as $r) {
        $mine   = $proofs[$r['mine_id']] ?? null;
        $theirs = $proofs[$r['theirs_id']] ?? null;
        if ($mine === null || $theirs === null) continue;
        $winner = (int) $r['mine_votes'] > (int) $r['theirs_votes'] ? 'me' : ((int) $r['mine_votes'] < (int) $r['theirs_votes'] ? 'them' : 'tie');
        $me   += $winner === 'me' ? 1 : 0;
        $them += $winner === 'them' ? 1 : 0;
        $i18n = json_decode((string) ($r['text_i18n'] ?? ''), true) ?: [];
        $duels[] = [
            'date'      => (string) $r['challenge_date'],
            'challenge' => ['text' => DailyI18n::localize($i18n, (string) ($i18n['en'] ?? ''), $locale)[0],
                            'theme' => DailyThemes::effective($r['theme'], (string) $r['challenge_date'])],
            'mine'      => $mine,
            'theirs'    => $theirs,
            'winner'    => $winner,
        ];
    }
    $today = DailyClock::currentDate();
    Response::json([
        'city'        => ['id' => $cityN, 'name' => $city['name'], 'country' => $city['country'] ?? null],
        'score'       => ['me' => $me, 'them' => $them],
        'duels'       => $duels,
        'playedToday' => DailyResults::cityPlayed('city_' . $cityN, $today),
        'date'        => $today,
    ]);
});

const DAILY_TWIST_ERRORS = [
    'no_city'            => [409, 'Set your city first.'],
    'city_not_live'      => [409, 'Local Twists are only proposed in live cities.'],
    'not_local'          => [403, 'Only locals of this city can propose its Local Twist.'],
    'no_challenge'       => [409, "Tomorrow's challenge is not scheduled yet."],
    'closed'             => [409, 'Proposals for tomorrow are closed.'],
    'already_proposed'   => [409, 'You already proposed a Local Twist for tomorrow.'],
    'invalid_text'       => [422, 'The twist must be 1 to ' . DailyAdminService::TWIST_MAX . ' characters.'],
    'moderation_blocked' => [422, 'Your twist was flagged by moderation - please rephrase.'],
    'not_found'          => [404, 'No proposal to change.'],
    'not_editable'       => [409, 'This proposal can no longer be changed.'],
];

/** Run a twist proposal action and answer its InvalidArgumentException codes. */
function dailyTwistAction(callable $fn): mixed
{
    try {
        return $fn();
    } catch (InvalidArgumentException $e) {
        [$status, $msg] = DAILY_TWIST_ERRORS[$e->getMessage()] ?? [400, 'Invalid request'];
        Response::json(['error' => $msg, 'code' => $e->getMessage()], $status);
    }
}

/** Auth, ban check and rate limit for twist proposal writes. */
function dailyTwistWriter(): array
{
    $user = AuthService::requireAuth('proposal');
    if (BanRepository::isBanned($user['guest_id'] ?? null, Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }
    if (!DbRateLimiter::allow('daily_twist|' . $user['id'], 10, 3600)) {
        Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
    }
    return $user;
}

// GET /api/v1/daily/twist-proposal - tomorrow's Local Twist proposal screen:
// window, my city, whether I can propose, tomorrow's challenge (locals of a live city), my proposal.
$router->add('GET', '/api/v1/daily/twist-proposal', function () {
    Response::json(DailyTwistProposals::forViewer(AuthService::requireAuth()));
});

// POST /api/v1/daily/twist-proposal {text} - propose tomorrow's Local Twist for my city (one per day).
$router->add('POST', '/api/v1/daily/twist-proposal', function () {
    $user     = dailyTwistWriter();
    $proposal = dailyTwistAction(fn() => DailyTwistProposals::propose($user, Request::json()['text'] ?? null));
    apiLog('daily', 'twist proposed', ['twist' => $proposal['id'], 'user' => $user['id']]);
    Response::json(['proposal' => $proposal], 201);
});

// PATCH /api/v1/daily/twist-proposal {text} - edit it while open and not picked.
$router->add('PATCH', '/api/v1/daily/twist-proposal', function () {
    $user = dailyTwistWriter();
    Response::json(['proposal' => dailyTwistAction(fn() => DailyTwistProposals::edit($user, Request::json()['text'] ?? null))]);
});

// DELETE /api/v1/daily/twist-proposal - withdraw it while open and not picked.
$router->add('DELETE', '/api/v1/daily/twist-proposal', function () {
    $user = dailyTwistWriter();
    dailyTwistAction(fn() => DailyTwistProposals::withdraw($user));
    Response::json(['ok' => true]);
});

const DAILY_PROPOSAL_ERRORS = [
    'invalid_text'       => [422, 'The challenge must be 1 to ' . DailyProposals::TEXT_MAX . ' characters.'],
    'invalid_theme'      => [422, 'Pick one of the 7 themes.'],
    'invalid_why'        => [422, 'Keep the why under ' . DailyProposals::WHY_MAX . ' characters.'],
    'invalid_twist'      => [422, 'The Local Twist must be at most ' . DailyAdminService::TWIST_MAX . ' characters.'],
    'twist_not_allowed'  => [403, 'Only locals of a live city can add a Local Twist.'],
    'moderation_blocked' => [422, 'Your proposal was flagged by moderation - please rephrase.'],
    'pending_exists'     => [409, 'You already have a proposal waiting for review.'],
    'not_found'          => [404, 'Proposal not found.'],
    'not_editable'       => [409, 'This proposal was already reviewed.'],
];

/** Run a proposal action and answer its InvalidArgumentException codes. */
function dailyProposalAction(callable $fn): mixed
{
    try {
        return $fn();
    } catch (InvalidArgumentException $e) {
        [$status, $msg] = DAILY_PROPOSAL_ERRORS[$e->getMessage()] ?? [400, 'Invalid request'];
        Response::json(['error' => $msg, 'code' => $e->getMessage()], $status);
    }
}

// POST /api/v1/daily/proposals {text, theme, why?, twistText?} - propose a Daily
// Challenge (registered users, one pending at a time). Reviewed in the back office.
$router->add('POST', '/api/v1/daily/proposals', function () {
    $user = AuthService::requireAuth('proposal');
    if (BanRepository::isBanned($user['guest_id'] ?? null, Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }
    if (!DbRateLimiter::allow('daily_proposal|' . $user['id'], 10, 3600)) {
        Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
    }
    $proposal = dailyProposalAction(fn() => DailyProposals::propose($user, Request::json() ?? []));
    apiLog('daily', 'challenge proposed', ['proposal' => $proposal['id'], 'user' => $user['id']]);
    Response::json(['proposal' => $proposal], 201);
});

// GET /api/v1/daily/proposals/mine - my challenge and Local Twist proposals with their status.
$router->add('GET', '/api/v1/daily/proposals/mine', function () {
    $user = AuthService::requireAuth();
    Response::json(['items' => DailyProposals::mine($user['id']), 'maxPending' => DailyProposals::MAX_PENDING]);
});

// DELETE /api/v1/daily/proposals/{id} - withdraw my proposal while it is pending.
$router->add('DELETE', '/api/v1/daily/proposals/{id}', function (array $params) {
    $user = AuthService::requireAuth();
    dailyProposalAction(fn() => DailyProposals::withdraw($user, (string) $params['id']));
    Response::json(['ok' => true]);
});

// The day's winner sets a challenge (WinnerChallenge, 2026-12-22). GET: my right (open, sent, scheduled) and my
// challenge live today; both null otherwise (older apps never call it).
$router->add('GET', '/api/v1/daily/winner', function () {
    $user = AuthService::requireAuth();
    Response::json(WinnerChallenge::state($user['id']));
});

// POST /api/v1/daily/winner/seen {id} - the celebration was shown (once per right).
$router->add('POST', '/api/v1/daily/winner/seen', function () {
    $user = AuthService::requireAuth();
    WinnerChallenge::seen($user['id'], (string) ((Request::json() ?? [])['id'] ?? ''));
    Response::json(['ok' => true]);
});

// POST /api/v1/welcome/tapped {action} - the button under @jaclette's welcome message was tapped (Welcome).
$router->add('POST', '/api/v1/welcome/tapped', function () {
    $user = AuthService::requireAuth();
    $action = (string) ((Request::json() ?? [])['action'] ?? '');
    $dest = (string) ((Request::json() ?? [])['dest'] ?? '');
    $what = isset(MessageButton::DESTS[$dest]) ? $dest : (in_array($action, ['challenge', 'profile'], true) ? $action : 'other');
    try { Welcome::tapped($user['id'], $what); } catch (\Throwable) {}
    Response::json(['ok' => true]);
});

// POST /api/v1/welcome/done {dest} - the button's action was done after a tap (a photo posted, a profile photo set).
$router->add('POST', '/api/v1/welcome/done', function () {
    $user = AuthService::requireAuth();
    $dest = (string) ((Request::json() ?? [])['dest'] ?? '');
    try { Welcome::done($user['id'], isset(MessageButton::DESTS[$dest]) ? $dest : 'other'); } catch (\Throwable) {}
    Response::json(['ok' => true]);
});

// POST /api/v1/daily/winner/opened {id, from} - the form was opened (the first time counts; Admin › Proposals).
$router->add('POST', '/api/v1/daily/winner/opened', function () {
    $user = AuthService::requireAuth();
    $b = Request::json() ?? [];
    WinnerChallenge::formOpened($user['id'], (string) ($b['id'] ?? ''), (string) ($b['from'] ?? 'other'));
    Response::json(['ok' => true]);
});

// POST /api/v1/daily/winner/challenge {id, theme, text} - send my challenge (one sentence, 60 characters).
$router->add('POST', '/api/v1/daily/winner/challenge', function () {
    $user = AuthService::requireAuth('proposal');
    if (BanRepository::isBanned($user['guest_id'] ?? null, Request::ip())) {
        Response::json(['error' => 'You can no longer post here.', 'code' => 'banned'], 403);
    }
    if (!DbRateLimiter::allow('winner_challenge|' . $user['id'], 10, 3600)) {
        Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
    }
    try {
        $state = WinnerChallenge::send($user, Request::json() ?? []);
    } catch (InvalidArgumentException $e) {
        $code = $e->getMessage();
        $status = ['not_found' => 404, 'not_editable' => 409][$code] ?? 422;
        Response::json(['error' => 'Could not send it.', 'code' => $code], $status);
    }
    apiLog('daily', 'winner challenge sent', ['user' => $user['id']]);
    Response::json($state, 201);
});

// GET /api/v1/daily/places/nearby?lat=&lng= - the proof's place step (V3-02):
// Hilads places within Places::NEARBY_RADIUS_M, nearest first (approved spots,
// plus my own places in review). Places only, never a person; the position is
// neither stored nor logged.
$router->add('GET', '/api/v1/daily/places/nearby', function () {
    $user = AuthService::requireAuth('proof');
    if (!DbRateLimiter::allow('daily_nearby|' . $user['id'], 60, 600)) {
        Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
    }
    [$in, $err] = Places::parseProofInput(['position' => ['lat' => $_GET['lat'] ?? null, 'lng' => $_GET['lng'] ?? null]]);
    $err ??= $in['lat'] === null ? 'invalid_position' : null;
    if ($err !== null) {
        Response::json(['error' => DAILY_PLACE_ERRORS[$err][1], 'code' => $err], 422);
    }
    Response::json([
        'items'   => Places::nearby($in['lat'], $in['lng'], $user['id']),
        'radiusM' => Places::NEARBY_RADIUS_M,
    ]);
});

// ── Spots and the map (V3-03) ────────────────────────────────────────────────
// Read-only and open to guests, rate-limited per IP. Spots carry the place's
// position; proofs their challenge date, never a time of day (SPEC 9.4).

/** Per-IP limit shared by the spot and map reads; answers 429 itself. */
function spotsRateLimit(): void
{
    if (!DbRateLimiter::allow('spots|' . Request::ip(), 300, 600)) {
        Response::json(['error' => 'Too many requests - slow down.', 'code' => 'rate_limited'], 429);
    }
}

/** The spot scope of a request: ?bbox= wins over ?cityId=. Answers 400 when neither is valid. */
function spotsScope(?string $cityId): array
{
    if (isset($_GET['bbox'])) {
        $bbox = Spots::parseBbox((string) $_GET['bbox']);
        if ($bbox === null) {
            Response::json(['error' => 'bbox must be minLng,minLat,maxLng,maxLat', 'code' => 'invalid_bbox'], 400);
        }
        return ['bbox' => $bbox];
    }
    if ($cityId === null) {
        Response::json(['error' => 'Give a cityId or a bbox', 'code' => 'invalid_scope'], 400);
    }
    return ['cityId' => $cityId];
}

/** ?theme= as a theme key, null when absent; answers 400 when unknown. */
function spotsTheme(): ?string
{
    if (!isset($_GET['theme']) || $_GET['theme'] === '' || $_GET['theme'] === 'all') {
        return null;
    }
    // "special": the spots of special-day photos (the event's map filter, Halloween first).
    $theme = DailyThemes::normalizeAny((string) $_GET['theme']);
    if ($theme === null) {
        Response::json(['error' => 'Unknown theme', 'code' => 'invalid_theme'], 400);
    }
    return $theme;
}

// GET /api/v1/map?cityId=|bbox=minLng,minLat,maxLng,maxLat&theme= - spots (most
// voted first, at most Spots::PIN_LIMIT) and, with a cityId, its Hi plans as
// dated pins. Clustering is done by the app.
$router->add('GET', '/api/v1/map', function () {
    spotsRateLimit();
    $cityId = isset($_GET['cityId']) ? dailyCityParam(null) : null;
    $scope  = spotsScope($cityId);
    $theme  = spotsTheme();
    $spots  = Spots::find($scope + ($theme !== null ? ['theme' => $theme] : []));
    $plans  = $cityId !== null ? Spots::plans((int) substr($cityId, 5)) : [];
    if (isset($scope['bbox'])) {
        [$minLng, $minLat, $maxLng, $maxLat] = $scope['bbox'];
        $plans = array_values(array_filter($plans, static fn(array $p): bool =>
            $p['lat'] >= $minLat && $p['lat'] <= $maxLat && $p['lng'] >= $minLng && $p['lng'] <= $maxLng));
    }
    $city = $cityId !== null ? CityRepository::findById((int) substr($cityId, 5)) : null;
    Response::json([
        'spots'     => array_slice($spots, 0, Spots::PIN_LIMIT),
        'truncated' => count($spots) > Spots::PIN_LIMIT,
        // Photos posted "around my neighborhood": one soft area per ~400 m cell, never a person's spot.
        'areas'     => Spots::areas($scope + ($theme !== null ? ['theme' => $theme] : [])),
        'plans'     => $plans,
        // V3-07: where to centre the map for the city.
        'city'      => $city !== null
            ? ['id' => (int) $city['id'], 'name' => $city['name'], 'lat' => (float) $city['lat'], 'lng' => (float) $city['lng']]
            : null,
    ]);
});

// GET /api/v1/map/cities?theme= - the World map's city bubbles: each city with
// spots (in the theme), its centre and spot count, most spots first.
$router->add('GET', '/api/v1/map/cities', function () {
    spotsRateLimit();
    Response::json(['items' => Spots::cities(spotsTheme())]);
});

// GET /api/v1/me/spots - the spots where I have an approved proof (Passport's
// "My spots", V3-10), most voted first. Signed in.
$router->add('GET', '/api/v1/me/spots', function () {
    $user = AuthService::requireAuth();
    $stmt = Database::pdo()->prepare("
        SELECT DISTINCT place_id FROM daily_proofs
        WHERE user_id = ? AND moderation_status = 'approved' AND place_id IS NOT NULL
    ");
    $stmt->execute([$user['id']]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    Response::json(['items' => $ids === [] ? [] : Spots::find(['ids' => $ids])]);
});

// GET /api/v1/me/daily-photos - my Daily Challenge photos (Passport's "My
// photos", V3 polish 6): approved ones, newest first, 60 at most. Signed in.
$router->add('GET', '/api/v1/me/daily-photos', function () {
    $user = AuthService::requireAuth();
    $stmt = Database::pdo()->prepare("
        SELECT id FROM daily_proofs
        WHERE user_id = ? AND moderation_status = 'approved' AND NOT is_seed AND NOT is_demo
        ORDER BY created_at DESC
        LIMIT 60
    ");
    $stmt->execute([$user['id']]);
    $ids  = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $rows = DailyProofRepository::rowsByIds($ids);
    $rows = DailyVotes::annotate(array_values(array_filter(array_map(static fn(string $id) => $rows[$id] ?? null, $ids))), $user['id']);
    Response::json(['items' => array_map(static fn(array $r): array => DailyProofRepository::format($r, $user['id']), $rows)]);
});

// GET /api/v1/spots/search?q=&cityId=|bbox= - spots whose name or dish tags
// match (accent and case insensitive), most voted first.
$router->add('GET', '/api/v1/spots/search', function () {
    spotsRateLimit();
    $q = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2 || mb_strlen($q) > 60) {
        Response::json(['error' => 'Search with 2 to 60 characters', 'code' => 'invalid_query'], 400);
    }
    $scope = spotsScope(isset($_GET['cityId']) ? dailyCityParam(null) : null);
    $hits  = array_values(array_filter(Spots::find($scope), static fn(array $s): bool => Spots::matches($s, $q)));
    Response::json(['items' => array_slice($hits, 0, Spots::SEARCH_LIMIT)]);
});

// GET /api/v1/spots/near?lat=&lng=&cityId= - the nearest spots (Today's "Spots
// near you"). Without a position, the city centre is used. When the city has
// none, the nearest spots anywhere come back with fallback: true.
// center: 'me' around the given position; 'city' around the city's centre
// when the viewer is not in that city (the position is over AWAY_M from it, or
// without one, the signed-in user's current city is another): "Spots in
// <city>"); 'unknown' with no position and nobody signed in to compare with.
$router->add('GET', '/api/v1/spots/near', function () {
    spotsRateLimit();
    $cityId = isset($_GET['cityId']) ? dailyCityParam(null) : null;
    $city   = $cityId !== null ? CityRepository::findById((int) substr($cityId, 5)) : null;
    $center = 'unknown';
    if (isset($_GET['lat']) || isset($_GET['lng'])) {
        [$in, $err] = Places::parseProofInput(['position' => ['lat' => $_GET['lat'] ?? null, 'lng' => $_GET['lng'] ?? null]]);
        if ($err !== null) {
            Response::json(['error' => 'lat and lng must be valid coordinates', 'code' => 'invalid_position'], 400);
        }
        [$lat, $lng] = [$in['lat'], $in['lng']];
        $center = 'me';
        if ($city !== null && Places::distanceM($lat, $lng, (float) $city['lat'], (float) $city['lng']) > Spots::AWAY_M) {
            [$lat, $lng] = [(float) $city['lat'], (float) $city['lng']];
            $center = 'city';
        }
    } elseif ($city !== null) {
        [$lat, $lng] = [(float) $city['lat'], (float) $city['lng']];
        $user = AuthService::currentUser();
        if ($user !== null && ($user['current_city_id'] ?? null) !== null && $user['current_city_id'] !== $cityId) {
            $center = 'city';
        }
    } else {
        Response::json(['error' => 'Give lat and lng, or a cityId', 'code' => 'invalid_scope'], 400);
    }
    // Rounded to about 100 m: enough to order by distance, and it shares the cache.
    $near     = [round($lat, 3), round($lng, 3)];
    $fallback = false;
    $spots    = $cityId !== null ? Spots::find(['cityId' => $cityId, 'near' => $near, 'limit' => Spots::NEAR_LIMIT]) : [];
    if ($spots === []) {
        $spots    = Spots::find(['near' => $near, 'limit' => Spots::NEAR_LIMIT]);
        $fallback = $cityId !== null && $spots !== [];
    }
    foreach ($spots as &$s) {
        $s['distanceM'] = Places::distanceM($lat, $lng, $s['lat'], $s['lng']);
    }
    unset($s);
    Response::json(['items' => $spots, 'fallback' => $fallback, 'center' => $center,
                    'city' => $city !== null ? ['id' => $city['id'], 'name' => $city['name'], 'country' => $city['country']] : null]);
});

// GET /api/v1/spots/{id}?offset= - a spot: stats, tags, its city ranking (top 3,
// week and all time), its photos (approved proofs, most voted first, paged)
// and the latest captions. A merged spot answers with the spot it went into.
$router->add('GET', '/api/v1/spots/{id}', function (array $params) {
    spotsRateLimit();
    $spot = preg_match('/^[a-f0-9]{16}$/', (string) $params['id']) ? Spots::findOne((string) $params['id']) : null;
    if ($spot === null) {
        Response::json(['error' => 'Spot not found', 'code' => 'not_found'], 404);
    }
    $offset  = max(0, (int) ($_GET['offset'] ?? 0));
    $blocked = dailyBlocks(AuthService::currentUser())['user_ids'];
    Response::json([
        'spot'     => $spot,
        'ranking'  => Spots::ranking($spot),
        'photos'   => Spots::photos($spot['id'], $offset, $blocked),
        'captions' => Spots::captions($spot['id'], $blocked),
    ]);
});

// POST /api/v1/daily/proofs - publish my proof for today's challenge.
$router->add('POST', '/api/v1/daily/proofs', function () {
    $user = AuthService::requireAuth('proof');
    if (!DbRateLimiter::allow('daily_proof|' . $user['id'], 10, 3600)) {
        Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
    }
    [$fields, $err] = DailyProofRepository::validateInput(Request::json() ?? [], false, ['user' => $user['id'], 'guest' => GuestIdentity::current()]);
    if ($err !== null) {
        Response::json(['error' => DAILY_ERRORS[$err], 'code' => $err], 422);
    }
    dailyGateProofWrite($user, $fields);
    $challenge = DailyChallengeRepository::findPublishedByDate(DailyClock::currentDate());
    if ($challenge === null) {
        Response::json(['error' => 'There is no active challenge right now.', 'code' => 'no_active_challenge'], 409);
    }
    $fields = dailyPlaceFields($user, $challenge, Request::json() ?? [], $fields);
    $fields += dailyCompareFields($challenge, Request::json() ?? [], true);
    // Checked before a new place is written, so a refused proof leaves no place behind.
    if (DailyProofRepository::findMine($challenge['id'], $user['id']) !== null) {
        Response::json(['error' => 'You already posted a proof for this challenge.', 'code' => 'already_posted'], 409);
    }
    $fields = dailyCommitPlace($user, $fields);
    $proof  = DailyProofRepository::create($user, $challenge, $fields);
    if ($proof === null) {
        Response::json(['error' => 'You already posted a proof for this challenge.', 'code' => 'already_posted'], 409);
    }
    DailyCompare::rememberHomeCity($user['id'], $fields);
    $proof = dailyAfterProofWrite($proof['id']);
    apiLog('daily', 'proof created', ['proof' => $proof['id'], 'user' => $user['id'], 'challenge' => $challenge['id']]);
    // Represent your city (SPEC 9.16): the city's first proof of the day ("You put Saigon on the world map today.").
    $cityFirst = false;
    try {
        $cityFirst = DailyPresence::isFirstOfDay($proof, true);
    } catch (\Throwable $e) {
        error_log('[daily] first of day failed: ' . $e->getMessage());
    }
    // The player has their answer now; the pushes go out after it (they took seconds, in the request).
    Response::jsonAndContinue(['proof' => DailyProofRepository::format($proof, $user['id']), 'cityFirstToday' => $cityFirst], 201);
    PlayerAnalytics::photoPosted($proof);
    // Everyone hears it, every photo, right away: "📸 Linh just played in Saigon!" over the challenge.
    if (($proof['moderation_status'] ?? null) === 'approved') {
        try {
            DailyPushes::sendNewPhoto($proof, new DateTimeImmutable('now'));
        } catch (\Throwable $e) {
            error_log('[daily] new photo push failed: ' . $e->getMessage());
        }
    }
    // My friends hear it (2026-12-23): "[name] just posted today's challenge", their streak line. Never blocks.
    try {
        FriendStreaks::notifyPosted($proof);
        FriendCountries::afterPost($proof);
    } catch (\Throwable $e) {
        error_log('[daily] friend posted push failed: ' . $e->getMessage());
    }
    // The owner's "[Admin] First photo" push (AdminNewPlayers, 2026-12-26): a real player's first photo.
    AdminNewPlayers::firstPhoto($proof);
    // Back office › Photos and the admin's push (the selfie too: it is published with the photo).
    PhotoWatch::published('daily', $proof['id'], (string) $proof['photo_url'], $user, $proof['city_name'] ?? null);
    if (!empty($proof['selfie_url'])) {
        PhotoWatch::published('daily', $proof['id'], (string) $proof['selfie_url'], $user, $proof['city_name'] ?? null);
    }
    exit;
});

// PATCH /api/v1/daily/proofs/{id} - edit my proof while its challenge is active.
// Any edit sends it back to moderation.
$router->add('PATCH', '/api/v1/daily/proofs/{id}', function (array $params) {
    $user  = AuthService::requireAuth('proof');
    $proof = dailyOwnProof($params['id'], $user);
    if ($proof['moderation_status'] === 'removed') {
        Response::json(['error' => 'This proof was removed by a moderator.', 'code' => 'forbidden'], 403);
    }
    if (!DailyClock::isActive((string) $proof['challenge_date'])) {
        Response::json(['error' => 'This challenge is closed.', 'code' => 'challenge_closed'], 409);
    }
    if (!DbRateLimiter::allow('daily_proof|' . $user['id'], 10, 3600)) {
        Response::json(['error' => 'Too many tries - slow down.', 'code' => 'rate_limited'], 429);
    }
    [$fields, $err] = DailyProofRepository::validateInput(Request::json() ?? [], true, ['user' => $user['id'], 'guest' => GuestIdentity::current()],
        array_values(array_filter([$proof['photo_url'] ?? null, $proof['selfie_url'] ?? null])));
    if ($err !== null) {
        Response::json(['error' => DAILY_ERRORS[$err], 'code' => $err], 422);
    }
    dailyGateProofWrite($user, $fields);
    $challenge = DailyChallengeRepository::findPublishedByDate((string) $proof['challenge_date']);
    if ($challenge === null) {
        Response::json(['error' => 'This challenge is closed.', 'code' => 'challenge_closed'], 409);
    }
    $fields += dailyCompareFields($challenge, Request::json() ?? [], false);
    $fields = dailyCommitPlace($user, dailyPlaceFields($user, $challenge, Request::json() ?? [], $fields));
    // The approved card (if any) keeps its last approved content until the
    // edit is approved, then it is updated in place.
    DailyProofRepository::update($proof['id'], $fields);
    DailyCompare::rememberHomeCity($user['id'], $fields);
    if (array_key_exists('place_id', $fields) && $fields['place_id'] !== $proof['place_id']) {
        Places::rejectIfOrphan($proof['place_id']);   // a new place left behind in review
    }
    $updated = dailyAfterProofWrite($proof['id']);
    if (isset($fields['photo_url']) && $fields['photo_url'] !== $proof['photo_url']) {
        dailyDeletePhoto($proof['photo_url'], $user['id']);
        PhotoWatch::published('daily', $proof['id'], (string) $fields['photo_url'], $user, $updated['city_name'] ?? null);
    }
    if (!empty($fields['selfie_url']) && $fields['selfie_url'] !== ($proof['selfie_url'] ?? null)) {
        PhotoWatch::published('daily', $proof['id'], (string) $fields['selfie_url'], $user, $updated['city_name'] ?? null);
    }
    // A replaced or removed selfie (dual photo) goes from storage too.
    if (array_key_exists('selfie_url', $fields) && ($proof['selfie_url'] ?? null) !== null && $fields['selfie_url'] !== $proof['selfie_url']) {
        dailyDeletePhoto($proof['selfie_url'], $user['id']);
    }
    Response::json(['proof' => DailyProofRepository::format($updated, $user['id'])]);
});

// DELETE /api/v1/daily/proofs/{id} - delete my proof, any time. Votes, results
// and points go with it; the photo is deleted from storage.
$router->add('DELETE', '/api/v1/daily/proofs/{id}', function (array $params) {
    $user  = AuthService::requireAuth();
    $proof = dailyOwnProof($params['id'], $user);
    DailyCards::hideProof($proof['id'], $proof['city_id']);
    DailyProofRepository::delete($proof['id']);
    dailyDeletePhoto($proof['photo_url'], $user['id']);
    if (($proof['selfie_url'] ?? null) !== null) {
        dailyDeletePhoto($proof['selfie_url'], $user['id']);
    }
    apiLog('daily', 'proof deleted', ['proof' => $proof['id'], 'user' => $user['id']]);
    Response::json(['ok' => true]);
});

// POST /api/v1/daily/proofs/{id}/report {reasonCode, details?, guestId?}
// Report a visible proof. Guests can report. Three open reports from different
// people send the proof back to review (hidden) until an admin decides.
$router->add('POST', '/api/v1/daily/proofs/{id}/report', function (array $params) {
    $user    = AuthService::currentUser();
    $body    = Request::json() ?? [];
    $guestId = $user === null && isValidGuestId($body['guestId'] ?? null) ? $body['guestId'] : null;
    if ($user === null && $guestId === null) {
        Response::json(['error' => 'Identity required'], 401);
    }
    if (!Reports::allowIp(Request::ip())) {
        Response::json(['error' => 'Too many reports - slow down.', 'code' => 'rate_limited'], 429);
    }
    $proof = preg_match('/^[a-f0-9]{16}$/', $params['id']) ? DailyProofRepository::findById($params['id']) : null;
    if ($proof === null || $proof['moderation_status'] !== 'approved') {
        Response::json(['error' => 'Proof not found', 'code' => 'not_found'], 404);
    }
    if (!DbRateLimiter::allow('daily_report|' . ($user['id'] ?? $guestId), 5, 3600)) {
        Response::json(['error' => 'Too many reports - slow down.', 'code' => 'rate_limited'], 429);
    }
    try {
        $result = DailyModerationService::report(
            $proof, $user['id'] ?? null, $guestId,
            (string) ($body['reasonCode'] ?? ''),
            is_string($body['details'] ?? null) ? $body['details'] : null,
        );
    } catch (InvalidArgumentException $e) {
        $map = [
            'invalid_reason'  => 'reasonCode must be one of: ' . implode(', ', DailyModerationService::REPORT_REASONS),
            'own_proof'       => 'You cannot report your own proof.',
            'invalid_details' => 'Details are limited to 500 characters.',
        ];
        Response::json(['error' => $map[$e->getMessage()] ?? 'Invalid report', 'code' => $e->getMessage()], 422);
    }
    if ($result === 'already_reported') {
        Response::json(['error' => 'You already reported this proof.', 'code' => 'already_reported'], 409);
    }
    apiLog('daily', 'proof reported', ['proof' => $proof['id'], 'result' => $result]);
    // Back office › Photos: at the top with its reports, and the admin hears it.
    $open = Database::pdo()->prepare("SELECT count(*) FROM daily_proof_reports WHERE proof_id = ? AND status = 'open'");
    $open->execute([$proof['id']]);
    PhotoWatch::reported('daily', $proof['id'], (string) $proof['photo_url'],
        ['id' => $proof['user_id'], 'username' => $proof['username'] ?? null, 'display_name' => $proof['display_name'] ?? null],
        $proof['city_name'] ?? null, (string) $body['reasonCode'], (int) $open->fetchColumn(), $result === 'reported_hidden');
    Response::json(['ok' => true], 201);
});

// POST /api/v1/messages/{id}/report {reasonCode, guestId?} - report a chat photo (city, Hi plan,
// Hi now, challenge or World chat; not DMs). Same reasons as a Daily photo. It goes to the top of
// Back office › Photos with an admin push; 3 reports from different people hide it (soft delete:
// the back office keeps the picture and can put it back).
$router->add('POST', '/api/v1/messages/{id}/report', function (array $params) {
    $user    = AuthService::currentUser();
    $body    = Request::json() ?? [];
    $guestId = $user === null && isValidGuestId($body['guestId'] ?? null) ? $body['guestId'] : null;
    if ($user === null && $guestId === null) {
        Response::json(['error' => 'Identity required'], 401);
    }
    if (!Reports::allowIp(Request::ip())) {
        Response::json(['error' => 'Too many reports - slow down.', 'code' => 'rate_limited'], 429);
    }
    $reason = (string) ($body['reasonCode'] ?? '');
    if (!in_array($reason, DailyModerationService::REPORT_REASONS, true)) {
        Response::json(['error' => 'reasonCode must be one of: ' . implode(', ', DailyModerationService::REPORT_REASONS), 'code' => 'invalid_reason'], 422);
    }
    $pdo = Database::pdo();
    $st  = $pdo->prepare("
        SELECT m.id, m.type, m.image_url, m.user_id, m.guest_id, m.nickname, m.deleted_at, c.type AS channel_type, c.name AS channel_name,
               u.username, u.display_name
        FROM messages m
        LEFT JOIN channels c ON c.id = m.channel_id
        LEFT JOIN users u ON u.id = m.user_id
        WHERE m.id = ?
    ");
    $st->execute([(string) $params['id']]);
    $msg = $st->fetch(PDO::FETCH_ASSOC);
    // Photos, and since the Hi chat rebuild (2026-11-23) text messages too.
    $isPhoto = $msg && $msg['type'] === 'image' && $msg['image_url'] !== null;
    if (!$msg || (!$isPhoto && $msg['type'] !== 'text') || $msg['deleted_at'] !== null) {
        Response::json(['error' => 'Message not found', 'code' => 'not_found'], 404);
    }
    if (($user !== null && $msg['user_id'] === $user['id']) || ($guestId !== null && $msg['guest_id'] === $guestId)) {
        Response::json(['error' => 'You cannot report your own photo.', 'code' => 'own_photo'], 422);
    }
    $reporter = $user !== null ? 'u:' . $user['id'] : 'g:' . $guestId;
    if (!DbRateLimiter::allow('photo_report|' . $reporter, 5, 3600)) {
        Response::json(['error' => 'Too many reports - slow down.', 'code' => 'rate_limited'], 429);
    }
    $ins = $pdo->prepare("
        INSERT INTO message_reports (message_id, reporter_key, reporter_user_id, reporter_guest_id, reason_code)
        VALUES (?, ?, ?, ?, ?) ON CONFLICT (message_id, reporter_key) DO NOTHING
    ");
    $ins->execute([$msg['id'], $reporter, $user['id'] ?? null, $guestId, $reason]);
    if ($ins->rowCount() === 0) {
        Response::json(['error' => 'You already reported this photo.', 'code' => 'already_reported'], 409);
    }
    // Only distinct real accounts hide a message automatically, never guests (security audit H5).
    $count  = Reports::countingReporters('message_reports', $msg['id']);
    $hidden = $count >= PhotoWatch::REPORT_HIDE_THRESHOLD;
    if ($hidden) {
        $pdo->prepare("UPDATE messages SET image_url = NULL, deleted_at = now() WHERE id = ? AND deleted_at IS NULL")->execute([$msg['id']]);
    }
    if (!$isPhoto) {
        // A text message: hidden at the same threshold; listed in Admin › Reports via message_reports.
        apiLog('chat', 'message reported', ['message' => $msg['id'], 'count' => $count, 'hidden' => $hidden, 'reason' => $reason]);
        Response::json(['ok' => true, 'hidden' => $hidden], 201);
    }
    $label = ['city' => 'chat', 'event' => 'Hi plan', 'topic' => 'Hi now', 'challenge' => 'challenge', 'world' => 'World chat'][$msg['channel_type'] ?? ''] ?? 'chat';
    $where = ($msg['channel_type'] ?? '') === 'world' ? $label : trim(($msg['channel_name'] ?? '') . ' ' . $label);
    PhotoWatch::reported('chat', $msg['id'], (string) $msg['image_url'],
        ['id' => $msg['user_id'], 'guest_id' => $msg['guest_id'], 'nickname' => $msg['nickname'], 'username' => $msg['username'], 'display_name' => $msg['display_name']],
        // Back office › Photos lists every open report (guests' too) for review; only the hide counts accounts.
        $where, $reason, array_sum(Reports::split('message_reports', $msg['id'])), $hidden);
    apiLog('chat', 'photo reported', ['message' => $msg['id'], 'count' => $count, 'hidden' => $hidden]);
    Response::json(['ok' => true, 'hidden' => $hidden], 201);
});

/**
 * Delete an uploaded photo and its thumbnail from R2 (best effort), only when it is the caller's own file, or a file
 * from before uploads were recorded that nothing else references (security audit H4: a proof pointing at someone
 * else's photo must never delete it).
 */
function dailyDeletePhoto(string $url, string $userId): void
{
    $name = R2Uploader::ownUploadFilename($url);
    if ($name === null || !Uploads::mayDelete($name, $userId, GuestIdentity::current())) {
        return;
    }
    // Every size and map pin too (2026-12-21: the WebP sizes of deleted photos stayed public).
    R2Uploader::deleteAllSizes($name);
}

// POST /api/v1/daily/device {timezone, guestId?, pushToken?} - the device's IANA
// timezone, sent at each launch so Daily pushes land at the user's local time.
// Registered users: users.timezone. Guests have no users row, so theirs lives on
// their push token. Writes only when the value changed.
$router->add('POST', '/api/v1/daily/device', function () {
    $user  = AuthService::currentUser();
    $body  = Request::json() ?? [];
    $tz    = is_string($body['timezone'] ?? null) ? trim($body['timezone']) : '';
    $token = is_string($body['pushToken'] ?? null) ? trim($body['pushToken']) : '';
    if (!DailyRules::isValidTimezone($tz)) {
        Response::json(['error' => 'Unknown timezone', 'code' => 'invalid_timezone'], 422);
    }
    $pdo     = Database::pdo();
    $updated = 0;
    if ($user !== null) {
        $stmt = $pdo->prepare("UPDATE users SET timezone = ? WHERE id = ? AND timezone IS DISTINCT FROM ?");
        $stmt->execute([$tz, $user['id'], $tz]);
        $updated += $stmt->rowCount();
    }
    if (str_starts_with($token, 'ExponentPushToken[')) {
        $stmt = $pdo->prepare("UPDATE mobile_push_tokens SET timezone = ? WHERE token = ? AND timezone IS DISTINCT FROM ?");
        $stmt->execute([$tz, $token, $tz]);
        $updated += $stmt->rowCount();
        // The Android channel the app created for Daily pushes (signature sound).
        $channel = is_string($body['dailyChannel'] ?? null) ? trim($body['dailyChannel']) : '';
        if (preg_match('/^[a-z0-9_]{1,40}$/', $channel)) {
            $stmt = $pdo->prepare("UPDATE mobile_push_tokens SET daily_channel = ? WHERE token = ? AND daily_channel IS DISTINCT FROM ?");
            $stmt->execute([$channel, $token, $channel]);
            $updated += $stmt->rowCount();
        }
    }
    Response::json(['ok' => true, 'updated' => $updated > 0]);
});

// GET /internal/daily-tick?key=MIGRATION_KEY - the Daily Challenge scheduler
// tick, called every 5 minutes by cron-job.org (AUDIT Q6). Runs the drop when
// it is due (once per date) and sends due pushes. Safe to call any time.
$router->add('GET', '/internal/daily-tick', function () {
    $expectedKey = getenv('MIGRATION_KEY') ?: null;
    if ($expectedKey === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    if (!hash_equals($expectedKey, (string) ($_GET['key'] ?? ''))) {
        Response::json(['error' => 'Forbidden'], 403);
    }
    ignore_user_abort(true);
    set_time_limit(120);
    $tick = DailyDrop::tick();
    // @jaclette's welcome message (2026-12-26): here too, because cron-job.org calls this every 5 minutes and no
    // longer calls /internal/run-cron. Idempotent (a row is claimed before sending), off unless switched on.
    try {
        if (class_exists('Welcome')) Welcome::tick();
    } catch (\Throwable $e) {
        error_log('[daily-tick] welcome failed: ' . $e->getMessage());
    }
    // The owner's "[Admin] New player" pushes (AdminNewPlayers, 2026-12-26).
    try {
        AdminNewPlayers::tick();
    } catch (\Throwable $e) {
        error_log('[daily-tick] new players failed: ' . $e->getMessage());
    }
    Response::json($tick);
});

// ── Daily promo (SPEC 10.13) ───────────────────────────────────────────────────
// tools/promo (run on a Mac) reads a day's data, uploads the rendered files to
// R2 with presigned URLs and saves them to the back office. X-Promo-Token =
// the PROMO_TOKEN env var (a header: Apache may drop Authorization).
/** The promo token, and a valid date ($worlds: a Different Worlds day key, "YYYY-MM-DD" or "YYYY-MM-DD.2"). */
function promoGuard(string $date, bool $worlds = false): void
{
    $expected = getenv('PROMO_TOKEN') ?: null;
    if ($expected === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    if (!hash_equals($expected, (string) ($_SERVER['HTTP_X_PROMO_TOKEN'] ?? ''))) {
        Response::json(['error' => 'Forbidden'], 403);
    }
    if ($worlds ? DwStudio::parseDayKey($date) === null : !DailyClock::isValidDate($date)) {
        Response::json(['error' => 'Bad date'], 400);
    }
}

// GET /internal/promo/{date}: yesterday's tour (allowed photos, promo order) and today's challenge.
$router->add('GET', '/internal/promo/{date}', function (array $params) {
    promoGuard($params['date']);
    $data = DailyPromo::data($params['date']);
    if ($data === null) {
        Response::json(['error' => 'No published challenge on this day or the day before'], 404);
    }
    Response::json($data);
});

// POST /internal/promo/{date}/uploads {files: [{name, contentType}]} → {files: [{name, putUrl, url}]}
$router->add('POST', '/internal/promo/{date}/uploads', function (array $params) {
    promoGuard($params['date']);
    $files = Request::json()['files'] ?? null;
    if (!is_array($files) || $files === [] || count($files) > 60) {
        Response::json(['error' => 'files: 1 to 60 entries'], 422);
    }
    $out = [];
    foreach ($files as $f) {
        $type = (string) ($f['contentType'] ?? '');
        if (!in_array($type, ['video/mp4', 'image/jpeg', 'image/png', 'application/zip'], true)) {
            Response::json(['error' => 'Unsupported contentType: ' . $type], 422);
        }
        $out[] = ['name' => (string) ($f['name'] ?? '')] + DailyPromo::uploadUrl($params['date'], (string) ($f['name'] ?? 'file'), $type);
    }
    Response::json(['files' => $out]);
});

// POST /internal/promo/{date}/assets {assets: [{kind, url?, content?}]}: the render, shown in Back office › Daily › Promo.
$router->add('POST', '/internal/promo/{date}/assets', function (array $params) {
    promoGuard($params['date']);
    $assets = Request::json()['assets'] ?? null;
    if (!is_array($assets) || $assets === []) {
        Response::json(['error' => 'assets required'], 422);
    }
    try {
        Response::json(['saved' => DailyPromo::saveAssets($params['date'], $assets)]);
    } catch (InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
});

// ── Teaser videos (tools/promo: npm run teaser) ─────────────────────────────────
// Same token as the Daily promo. The renders are shown in Admin › Growth › Teaser videos.
/** The promo token and a valid teaser name. */
function teaserGuard(string $name): void
{
    $expected = getenv('PROMO_TOKEN') ?: null;
    if ($expected === null) {
        Response::json(['error' => 'Not found'], 404);
    }
    if (!hash_equals($expected, (string) ($_SERVER['HTTP_X_PROMO_TOKEN'] ?? ''))) {
        Response::json(['error' => 'Forbidden'], 403);
    }
    if (!Teasers::validName($name)) {
        Response::json(['error' => 'Bad name: lowercase letters, digits and hyphens, 3 to 60'], 400);
    }
}

// POST /internal/teaser/{name}/uploads {files: [{name, contentType}]} → {files: [{name, putUrl, url}]}
$router->add('POST', '/internal/teaser/{name}/uploads', function (array $params) {
    teaserGuard($params['name']);
    $files = Request::json()['files'] ?? null;
    if (!is_array($files) || $files === [] || count($files) > 30) {
        Response::json(['error' => 'files: 1 to 30 entries'], 422);
    }
    try {
        $out = array_map(fn($f) => ['name' => (string) ($f['name'] ?? '')]
            + Teasers::uploadUrl($params['name'], (string) ($f['name'] ?? 'file'), (string) ($f['contentType'] ?? '')), $files);
    } catch (InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
    Response::json(['files' => $out]);
});

// POST /internal/teaser/{name}/assets {items: [{item, url?, content?, bytes?}]}: the render, each item replacing the earlier one.
$router->add('POST', '/internal/teaser/{name}/assets', function (array $params) {
    teaserGuard($params['name']);
    $items = Request::json()['items'] ?? null;
    if (!is_array($items) || $items === [] || count($items) > 30) {
        Response::json(['error' => 'items: 1 to 30 entries'], 422);
    }
    try {
        Response::json(['saved' => Teasers::save($params['name'], $items)]);
    } catch (InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
});

// ── Different Worlds video (tools/promo: npm run worlds) ───────────────────────
// Same token as the Daily promo. The video is rendered on a Mac from the day's
// latest package and shown on its topic page (Admin › Worlds).

// GET /internal/worlds/{date}: the day's topic, latest package and slides ({date}: a day key, "YYYY-MM-DD.2" = the second video that day).
$router->add('GET', '/internal/worlds/{date}', function (array $params) {
    promoGuard($params['date'], true);
    $data = DwStudio::videoData($params['date']);
    if ($data === null) {
        Response::json(['error' => 'No package on this day: import one in Admin › Worlds first'], 404);
    }
    Response::json($data);
});

// POST /internal/worlds/{date}/upload {version, png?, kind?} → {putUrl, url}: where to PUT the MP4 (png: the reaction screen's PNG; kind clip: its own reaction clip).
$router->add('POST', '/internal/worlds/{date}/upload', function (array $params) {
    promoGuard($params['date'], true);
    try {
        $body = Request::json();
        Response::json(DwStudio::videoUpload($params['date'], (int) ($body['version'] ?? 0), !empty($body['png']) ? 'png' : (string) ($body['kind'] ?? 'video')));
    } catch (InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
});

// POST /internal/worlds/{date}/video {version, url}: saves the uploaded video (or PNG) on its package.
$router->add('POST', '/internal/worlds/{date}/video', function (array $params) {
    promoGuard($params['date'], true);
    $body = Request::json();
    try {
        DwStudio::saveVideo($params['date'], (int) ($body['version'] ?? 0), (string) ($body['url'] ?? ''));
        Response::json(['saved' => true]);
    } catch (InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
});

// POST /internal/worlds/{date}/clip {version, url, credit, ai, position?}: a package's own clip, uploaded with kind clip (a
// reaction package's clip; with position, a slides package's slide: 1 the hook, then the countries, then the outro).
$router->add('POST', '/internal/worlds/{date}/clip', function (array $params) {
    promoGuard($params['date'], true);
    $body = Request::json();
    try {
        Response::json(['clip' => DwStudio::saveUploadedClip($params['date'], (int) ($body['version'] ?? 0), (string) ($body['url'] ?? ''),
            (string) ($body['credit'] ?? ''), !empty($body['ai']), isset($body['position']) ? (int) $body['position'] : null)]);
    } catch (InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
});

// POST /api/v1/me/promo {answer: yes|no|later}: the one-time ask (yes, later) and the setting (yes, no).
$router->add('POST', '/api/v1/me/promo', function () {
    $user   = AuthService::requireAuth();
    $answer = (string) (Request::json()['answer'] ?? '');
    try {
        DailyPromo::answer($user['id'], $answer);
    } catch (InvalidArgumentException $e) {
        Response::json(['error' => $e->getMessage()], 422);
    }
    $fresh = UserRepository::findById($user['id']) ?? $user;
    Response::json(['ok' => true, 'promoConsent' => $fresh['promo_consent'] ?? null, 'promoAsk' => false]);
});

// ── Members & Wave 👋 (2026-11-28, docs/mockups/hilads_members_mockup.html) ─────────────────────
// GET  /api/v1/members/summary?scope=city|world&cityId=N  counts, here now, spotlight, (World) cities
// GET  /api/v1/members?scope=&cityId=&filter=&q=&offset=   a page of members (here, friends, active first)
// POST /api/v1/waves {userId, source}                      wave at someone → {state, back}
// GET  /api/v1/waves/state?ids=a,b                         the wave state with each (profiles, attendees, likes)
// POST /api/v1/me/privacy {allowWaves?, showInMembers?}    the two settings

function membersScope(): ?string
{
    if (($_GET['scope'] ?? 'city') === 'world') {
        $city = (int) ($_GET['cityId'] ?? 0);   // the World filtered to one city (its strip)
        return $city > 0 ? 'city_' . $city : null;
    }
    $city = (int) ($_GET['cityId'] ?? 0);
    if ($city <= 0) Response::json(['error' => 'cityId required'], 422);
    return 'city_' . $city;
}

$router->add('GET', '/api/v1/members/summary', function () {
    $viewer  = AuthService::currentUser();
    $guestId = $_SERVER['HTTP_X_GUEST_ID'] ?? ($_COOKIE['guestId'] ?? null);
    $world   = ($_GET['scope'] ?? 'city') === 'world';
    $city    = $world ? null : membersScope();
    Response::json(Members::summary($city, $viewer['id'] ?? null, $guestId));
});

$router->add('GET', '/api/v1/members', function () {
    $viewer  = AuthService::currentUser();
    $guestId = $_SERVER['HTTP_X_GUEST_ID'] ?? ($_COOKIE['guestId'] ?? null);
    Response::json(Members::page(membersScope(), $viewer['id'] ?? null, $guestId,
        (string) ($_GET['filter'] ?? 'all'), (string) ($_GET['q'] ?? ''),
        (int) ($_GET['offset'] ?? 0), (int) ($_GET['limit'] ?? Members::PAGE)));
});

$router->add('POST', '/api/v1/waves', function () {
    $viewer = AuthService::requireAuth();
    enforceRateLimit('wave', 60, 3600);
    $body = Request::json() ?? [];
    $to   = is_string($body['userId'] ?? null) ? $body['userId'] : '';
    if ($to === '') Response::json(['error' => 'userId required'], 422);
    try {
        $r = Waves::send($viewer, $to, (string) ($body['source'] ?? 'members'));
        Hi::bumpCounts(WorldRepository::identityKey($viewer['id'], null));   // the Hi badge's newcomers count drops at once
        Response::json($r);
    } catch (InvalidArgumentException $e) {
        $code = $e->getMessage();
        Response::json(['error' => $code], match ($code) { 'not_found' => 404, 'limit' => 429, 'already' => 409, default => 422 });
    }
});

$router->add('GET', '/api/v1/waves/state', function () {
    $viewer = AuthService::requireAuth();
    $ids = array_slice(array_filter(explode(',', (string) ($_GET['ids'] ?? ''))), 0, 100);
    Response::json(['states' => (object) Waves::states($viewer['id'], $ids)]);
});

$router->add('POST', '/api/v1/me/privacy', function () {
    $user = AuthService::requireAuth();
    $body = Request::json() ?? [];
    $cols = ['allowWaves' => 'allow_waves', 'showInMembers' => 'show_in_members'] + (ProfileViews::ready() ? ['showProfileViews' => 'show_profile_views'] : []);
    foreach ($cols as $key => $col) {
        if (array_key_exists($key, $body)) {
            Database::pdo()->prepare("UPDATE users SET {$col} = ? WHERE id = ?")->execute([$body[$key] ? 1 : 0, $user['id']]);
        }
    }
    // Browsing privately: my past visits leave everyone's lists, and their "checked your profile" rows go too.
    if (array_key_exists('showProfileViews', $body) && !$body['showProfileViews'] && ProfileViews::ready()) {
        ProfileViews::forgetViewer($user['id']);
        try {
            Database::pdo()->prepare("DELETE FROM notifications WHERE type = 'profile_view' AND data->>'viewerId' = ?")->execute([$user['id']]);
        } catch (\Throwable $e) {
            error_log('[profile_views] notifications: ' . $e->getMessage());
        }
    }
    Cache::forget('members_line_world');
    $fresh = UserRepository::findById($user['id']) ?? $user;
    Response::json(['allowWaves' => DailyProofRepository::bool($fresh['allow_waves'] ?? true),
                    'showInMembers' => DailyProofRepository::bool($fresh['show_in_members'] ?? true),
                    'showProfileViews' => ProfileViews::shows($fresh)]);
});

// GET /api/v1/me/profile-visitors?offset= → {hidden, week, items, nextOffset} (2026-12-20, ProfileViews::page)
$router->add('GET', '/api/v1/me/profile-visitors', function () {
    $user = AuthService::requireAuth();
    Response::json(ProfileViews::page($user, (int) ($_GET['offset'] ?? 0), (int) ($_GET['limit'] ?? ProfileViews::PAGE)));
});
