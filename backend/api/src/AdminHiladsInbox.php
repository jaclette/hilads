<?php

declare(strict_types=1);

/**
 * Admin › Messages › @hilads (owner, 2026-12-23): the private chats of the @hilads account (the winner's message from
 * WinnerAnnounce, and anything players write to @hilads), and the owner's answers, sent as @hilads.
 * Unread = a player's messages after @hilads's own last read of that chat (conversation_participants.last_read_at);
 * opening a chat here reads it. The menu badge counts the unread messages.
 */
final class AdminHiladsInbox
{
    public const TEXT_MAX = 1000;

    /** The unread messages to @hilads (the menu badge). */
    public static function unreadCount(): int
    {
        $h = WinnerAnnounce::hiladsId();
        if ($h === null) {
            return 0;
        }
        $st = Database::pdo()->prepare("
            SELECT count(*) FROM conversation_participants me
            JOIN conversation_messages m ON m.conversation_id = me.conversation_id AND m.sender_id <> me.user_id AND m.deleted_at IS NULL
            WHERE me.user_id = ? AND (me.last_read_at IS NULL OR m.created_at > me.last_read_at)
        ");
        $st->execute([$h]);
        return (int) $st->fetchColumn();
    }

    /** Every chat of @hilads, the latest first: {id, user, last, lastAt, lastFromHilads, unread, source}. */
    public static function chats(int $limit = 200): array
    {
        $h = WinnerAnnounce::hiladsId();
        if ($h === null) {
            return [];
        }
        $st = Database::pdo()->prepare("
            SELECT c.id, to_jsonb(c)->>'source' AS source, u.id AS user_id, u.username, u.display_name,
                   lm.content AS last, lm.sender_id = me.user_id AS last_mine, EXTRACT(EPOCH FROM lm.created_at)::bigint AS last_at,
                   (SELECT count(*) FROM conversation_messages x WHERE x.conversation_id = c.id AND x.sender_id <> me.user_id
                      AND x.deleted_at IS NULL AND (me.last_read_at IS NULL OR x.created_at > me.last_read_at)) AS unread,
                   (SELECT count(*) FROM conversation_messages x WHERE x.conversation_id = c.id AND x.sender_id <> me.user_id AND x.deleted_at IS NULL) AS from_them
            FROM conversation_participants me
            JOIN conversations c ON c.id = me.conversation_id
            JOIN conversation_participants other ON other.conversation_id = c.id AND other.user_id <> me.user_id
            JOIN users u ON u.id = other.user_id
            LEFT JOIN LATERAL (SELECT content, sender_id, created_at FROM conversation_messages
                               WHERE conversation_id = c.id AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 1) lm ON true
            WHERE me.user_id = ?
            ORDER BY lm.created_at DESC NULLS LAST LIMIT ?
        ");
        $st->execute([$h, $limit]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** One chat (it must be one of @hilads's): [the player row, messages oldest first]. Reads it for @hilads. */
    public static function thread(string $conversationId): array
    {
        $h = WinnerAnnounce::hiladsId();
        if ($h === null || !ConversationRepository::isParticipant($conversationId, $h)) {
            throw new InvalidArgumentException('Not a chat of @hilads.');
        }
        $st = Database::pdo()->prepare("
            SELECT u.id, u.username, u.display_name FROM conversation_participants p JOIN users u ON u.id = p.user_id
            WHERE p.conversation_id = ? AND p.user_id <> ? LIMIT 1
        ");
        $st->execute([$conversationId, $h]);
        $who = $st->fetch(PDO::FETCH_ASSOC) ?: ['id' => null, 'username' => null, 'display_name' => null];
        $messages = ConversationRepository::listMessages($conversationId, 500);
        ConversationRepository::markRead($conversationId, $h);
        return [$who, $messages];
    }

    /** Answer as @hilads: the message, the player's push ("Hilads sent you a message") and the open chat. */
    public static function reply(string $conversationId, string $text, string $by, ?array $button = null): void
    {
        $h = WinnerAnnounce::hiladsId();
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::TEXT_MAX) {
            throw new InvalidArgumentException('Write a message (' . self::TEXT_MAX . ' characters at most).');
        }
        if ($h === null || !ConversationRepository::isParticipant($conversationId, $h)) {
            throw new InvalidArgumentException('Not a chat of @hilads.');
        }
        $st = Database::pdo()->prepare("SELECT user_id FROM conversation_participants WHERE conversation_id = ? AND user_id <> ? LIMIT 1");
        $st->execute([$conversationId, $h]);
        $other = $st->fetchColumn() ?: null;
        $message = ConversationRepository::addMessage($conversationId, $h, $text);
        if ($button !== null) {
            // One action button under the message (MessageButton, 2026-12-26).
            Database::pdo()->prepare("UPDATE conversation_messages SET payload = ?::jsonb WHERE id = ?")
                ->execute([json_encode(['kind' => 'hilads', 'button' => $button]), $message['id']]);
            $message = ConversationRepository::findMessageById((string) $message['id']) ?? $message;
        }
        ConversationRepository::markRead($conversationId, $h);
        WinnerAnnounce::broadcast($conversationId, $message);
        if ($other !== null) {
            NotificationRepository::create((string) $other, 'dm_message', 'Hilads sent you a message', mb_substr($text, 0, 100),
                                           ['conversationId' => $conversationId, 'senderName' => 'Hilads', 'senderUserId' => $h]);
        }
        DailyAdminService::audit('hilads_inbox.reply', 'conversation', $conversationId, null, ['by' => $by, 'length' => mb_strlen($text), 'button' => $button['dest'] ?? null]);
    }
}
