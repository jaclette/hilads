<?php

declare(strict_types=1);

/**
 * The three quick reactions on a Daily photo (owner, 2026-12-26): 🔥 😍 😂, one of each per player per photo; tapping
 * again removes it. They were comments before (every tap posted one, so a photo could show 9 comments for 2 real
 * ones); now they are counters under the photo with the list of who reacted (MessageReactors 'photo', the same sheet
 * as the likes). Never a comment, never on my own photo, never points.
 */
final class PhotoReactions
{
    public const EMOJIS = ['🔥', '😍', '😂'];

    /** Toggle my reaction. Returns the photo's reactions, or an error code: not_found | own_photo | invalid_emoji. */
    public static function toggle(string $photoId, string $userId, string $emoji): array|string
    {
        if (!in_array($emoji, self::EMOJIS, true)) return 'invalid_emoji';
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT user_id, moderation_status FROM daily_proofs WHERE id = ?");
        $st->execute([$photoId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p || $p['moderation_status'] !== 'approved') return 'not_found';
        if ((string) $p['user_id'] === $userId) return 'own_photo';
        $del = $pdo->prepare("DELETE FROM photo_reactions WHERE photo_id = ? AND user_id = ? AND emoji = ?");
        $del->execute([$photoId, $userId, $emoji]);
        $on = $del->rowCount() === 0;
        if ($on) {
            $pdo->prepare("INSERT INTO photo_reactions (photo_id, user_id, emoji) VALUES (?, ?, ?) ON CONFLICT DO NOTHING")
                ->execute([$photoId, $userId, $emoji]);
        }
        if (class_exists('AnalyticsService')) AnalyticsService::capture('photo_reaction', $userId, ['emoji' => $emoji, 'on' => $on]);
        return self::summary([$photoId], $userId)[$photoId];
    }

    /** [photo id => {counts: {emoji: n}, mine: [emoji]}] for every listed photo (zeros included). */
    public static function summary(array $photoIds, ?string $viewerId): array
    {
        $out = [];
        foreach ($photoIds as $id) $out[(string) $id] = ['counts' => array_fill_keys(self::EMOJIS, 0), 'mine' => []];
        if ($photoIds === [] || !self::exists()) return $out;
        $st = Database::pdo()->prepare("SELECT photo_id, emoji, count(*) AS n, bool_or(user_id = ?) AS mine
                                          FROM photo_reactions WHERE photo_id = ANY (string_to_array(?, ',')) GROUP BY 1, 2");
        $st->execute([(string) $viewerId, implode(',', array_map('strval', $photoIds))]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($out[$r['photo_id']]['counts'][$r['emoji']])) continue;
            $out[$r['photo_id']]['counts'][$r['emoji']] = (int) $r['n'];
            if ($r['mine'] === true || $r['mine'] === 't') $out[$r['photo_id']]['mine'][] = $r['emoji'];
        }
        return $out;
    }

    /** The table exists (migrate 2026-12-26): until then every photo has none. */
    public static function exists(): bool
    {
        static $has = null;
        return $has ??= (bool) Database::pdo()->query("SELECT to_regclass('public.photo_reactions') IS NOT NULL")->fetchColumn();
    }

    /** A comment the quick buttons made: exactly one of the three emojis, not a reply. Pure (the conversion). */
    public static function isButtonComment(string $body, bool $isReply): bool
    {
        return !$isReply && in_array(trim($body), self::EMOJIS, true);
    }
}
