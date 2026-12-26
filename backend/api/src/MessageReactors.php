<?php

declare(strict_types=1);

/**
 * Who reacted to a chat message (owner, 2026-12-23): Hi World, city chats, question-of-the-day answers (messages +
 * message_reactions) and private chats (conversation_messages + conversation_message_reactions).
 *
 * One list for every emoji: one row per person, newest reaction first, with every emoji they used. The summary
 * (each emoji and its count) and the total are the counts the chat shows, everyone included; the rows leave out
 * accounts blocked either way, deleted accounts and banned accounts or devices. A guest's row has their chat
 * nickname and no profile (their device id is never sent).
 */
final class MessageReactors
{
    /** The emojis in the order the chat draws its pills. */
    private const ORDER = ['❤️', '👍', '😂', '😮', '🔥'];

    /**
     * @param 'chat'|'dm' $kind
     * @return array{total:int, summary:list<array{emoji:string,count:int}>, items:list<array<string,mixed>>}|null null: no such message
     */
    public static function list(string $kind, string $messageId, ?string $viewerId, ?string $viewerGuestId, array $blocks): ?array
    {
        $pdo = Database::pdo();
        if ($kind === 'photo') {
            // A Daily photo's quick reactions (PhotoReactions, 2026-12-26): anyone who can see the photo.
            $st = $pdo->prepare("SELECT 1 FROM daily_proofs WHERE id = ? AND moderation_status = 'approved'");
            $st->execute([$messageId]);
            if ($st->fetchColumn() === false || !PhotoReactions::exists()) {
                return null;
            }
            $st = $pdo->prepare("SELECT user_id, NULL AS guest_id, emoji, created_at FROM photo_reactions WHERE photo_id = ? ORDER BY created_at DESC LIMIT 2000");
        } elseif ($kind === 'dm') {
            $st = $pdo->prepare("SELECT conversation_id FROM conversation_messages WHERE id = ? AND deleted_at IS NULL");
            $st->execute([$messageId]);
            $conv = $st->fetchColumn();
            if ($conv === false || $viewerId === null || !ConversationRepository::isParticipant((string) $conv, $viewerId)) {
                return null;
            }
            $st = $pdo->prepare("SELECT user_id, NULL AS guest_id, emoji, created_at FROM conversation_message_reactions WHERE message_id = ? ORDER BY created_at DESC");
        } else {
            $st = $pdo->prepare("SELECT 1 FROM messages WHERE id = ? AND deleted_at IS NULL");
            $st->execute([$messageId]);
            if ($st->fetchColumn() === false) {
                return null;
            }
            $st = $pdo->prepare("SELECT user_id, guest_id, emoji, created_at FROM message_reactions WHERE message_id = ? ORDER BY created_at DESC LIMIT 2000");
        }
        $st->execute([$messageId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        // The counts as the chat shows them: everyone.
        $counts = [];
        foreach ($rows as $r) {
            $counts[$r['emoji']] = ($counts[$r['emoji']] ?? 0) + 1;
        }
        $summary = [];
        foreach (self::sortEmojis(array_keys($counts)) as $e) {
            $summary[] = ['emoji' => $e, 'count' => $counts[$e]];
        }

        // One row per person, in the order of their newest reaction.
        $people = [];
        foreach ($rows as $r) {
            $key = $r['user_id'] !== null ? 'u:' . $r['user_id'] : 'g:' . $r['guest_id'];
            if (!isset($people[$key])) {
                $people[$key] = ['userId' => $r['user_id'], 'guestId' => $r['guest_id'], 'emojis' => [], 'at' => $r['created_at']];
            }
            $people[$key]['emojis'][$r['emoji']] = true;
        }

        $userIds  = array_values(array_unique(array_filter(array_column($people, 'userId'))));
        $guestIds = array_values(array_unique(array_filter(array_map(static fn($p) => $p['userId'] === null ? $p['guestId'] : null, $people))));
        $users = self::users($userIds);
        $banned = self::banned($userIds, $guestIds, $users);
        $nicks = self::guestNicknames($guestIds);
        $blockedUsers  = array_flip(array_map('strval', $blocks['user_ids'] ?? []));
        $blockedGuests = array_flip(array_map('strval', $blocks['guest_ids'] ?? []));

        $items = [];
        foreach ($people as $p) {
            $emojis = self::sortEmojis(array_keys($p['emojis']));
            $at = DailyProofRepository::ts($p['at']);
            if ($p['userId'] !== null) {
                $id = (string) $p['userId'];
                $u = $users[$id] ?? null;
                if ($u === null || isset($blockedUsers[$id]) || isset($banned['u:' . $id])) {
                    continue;   // deleted, blocked either way, banned
                }
                $cityNum = preg_match('/^city_(\d+)$/', (string) $u['city_id'], $m) ? (int) $m[1] : null;
                $items[] = [
                    'id'          => $id,
                    'guest'       => false,
                    'username'    => $u['username'],
                    'displayName' => $u['display_name'],
                    'photoUrl'    => R2Uploader::thumbProxy($u['profile_photo_url']),
                    'city'        => $cityNum !== null ? (CityRepository::findById($cityNum)['name'] ?? null) : null,
                    'country'     => $cityNum !== null ? CityRepository::countryOf($cityNum) : null,
                    'isMe'        => $viewerId !== null && $id === $viewerId,
                    'emojis'      => $emojis,
                    'at'          => $at,
                ];
            } else {
                $gid = (string) $p['guestId'];
                if (isset($blockedGuests[$gid]) || isset($banned['g:' . $gid])) {
                    continue;
                }
                $items[] = [
                    'id'          => null,
                    'guest'       => true,
                    'username'    => null,
                    'displayName' => $nicks[$gid] ?? null,
                    'photoUrl'    => null,
                    'city'        => null,
                    'country'     => null,
                    'isMe'        => $viewerId === null && $viewerGuestId !== null && $gid === $viewerGuestId,
                    'emojis'      => $emojis,
                    'at'          => $at,
                ];
            }
        }
        return ['total' => count($rows), 'summary' => $summary, 'items' => $items];
    }

    /** @param list<string> $emojis @return list<string> the chat's pill order, others after */
    public static function sortEmojis(array $emojis): array
    {
        usort($emojis, static function (string $a, string $b): int {
            $ia = array_search($a, self::ORDER, true);
            $ib = array_search($b, self::ORDER, true);
            return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib) ?: strcmp($a, $b);
        });
        return $emojis;
    }

    /** id => row of the accounts still there (deleted ones left out). */
    private static function users(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $st = Database::pdo()->prepare("
            SELECT id, username, display_name, profile_photo_url, guest_id,
                   coalesce(current_city_id, last_seen_city_id, home_city_id) AS city_id
            FROM users WHERE id = ANY (string_to_array(?, ',')) AND deleted_at IS NULL
        ");
        $st->execute([implode(',', $ids)]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['id']] = $r;
        }
        return $out;
    }

    /** 'u:id' / 'g:guestId' => true for live bans (an account is banned by its id or its device). */
    private static function banned(array $userIds, array $guestIds, array $users): array
    {
        $devices = array_values(array_filter(array_map(static fn($u) => $u['guest_id'] ?? null, $users)));
        $all = array_values(array_unique(array_merge($guestIds, $devices)));
        if ($userIds === [] && $all === []) {
            return [];
        }
        try {
            $st = Database::pdo()->prepare("
                SELECT user_id, guest_id FROM bans
                WHERE (expires_at IS NULL OR expires_at > now())
                  AND (user_id = ANY (string_to_array(?, ',')) OR guest_id = ANY (string_to_array(?, ',')))
            ");
            $st->execute([implode(',', $userIds), implode(',', $all)]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
        $byDevice = [];
        foreach ($users as $id => $u) {
            if (!empty($u['guest_id'])) $byDevice[(string) $u['guest_id']][] = (string) $id;
        }
        $out = [];
        foreach ($rows as $b) {
            if (!empty($b['user_id'])) $out['u:' . $b['user_id']] = true;
            if (!empty($b['guest_id'])) {
                $out['g:' . $b['guest_id']] = true;
                foreach ($byDevice[(string) $b['guest_id']] ?? [] as $uid) $out['u:' . $uid] = true;
            }
        }
        return $out;
    }

    /** A guest's latest chat nickname. */
    private static function guestNicknames(array $guestIds): array
    {
        if ($guestIds === []) {
            return [];
        }
        $st = Database::pdo()->prepare("
            SELECT DISTINCT ON (guest_id) guest_id, nickname FROM messages
            WHERE guest_id = ANY (string_to_array(?, ',')) AND nickname <> ''
            ORDER BY guest_id, created_at DESC
        ");
        $st->execute([implode(',', $guestIds)]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}
