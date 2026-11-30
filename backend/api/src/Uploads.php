<?php

declare(strict_types=1);

/**
 * Who each uploaded file belongs to (security audit 2026-11-30, H4). POST /uploads records the uploader (the session's
 * account, else the guest's public id); a post (Daily photo or selfie, avatar, chat or DM image) may reference a file
 * only if it is the caller's. A file uploaded without an identity (an older app's guest sends none) belongs to the
 * first post that uses it: its random name is known only to its uploader until then. A file from before this table
 * (no row) can't be referenced again. A file is deleted from storage only by its owner, or, from before this table,
 * when nothing else references it.
 */
final class Uploads
{
    /** Columns that may hold an uploaded file's URL (checked before deleting a file that has no owner row). */
    public const REFERENCES = [
        'daily_proofs' => ['photo_url', 'selfie_url'],
        'messages' => ['image_url'],
        'conversation_messages' => ['image_url'],
        'channel_events' => ['image_url'],
        'users' => ['profile_photo_url'],
    ];

    public static function record(string $filename, ?string $userId, ?string $guestId): void
    {
        Database::pdo()->prepare("INSERT INTO uploads (filename, owner_user_id, owner_guest_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING")
            ->execute([$filename, $userId, $guestId]);
    }

    /**
     * Whether the caller may reference this uploaded file in a post (claiming it when it has no owner yet). The caller
     * is an account and / or a guest's public id; with neither, nothing.
     */
    public static function useBy(string $filename, ?string $userId, ?string $guestId): bool
    {
        if (($userId === null || $userId === '') && ($guestId === null || $guestId === '')) {
            return false;
        }
        $stmt = Database::pdo()->prepare("
            UPDATE uploads
               SET owner_user_id  = COALESCE(owner_user_id, :u),
                   owner_guest_id = COALESCE(owner_guest_id, :g),
                   used_at        = COALESCE(used_at, now())
             WHERE filename = :f
               AND ((owner_user_id IS NULL AND owner_guest_id IS NULL)
                    OR (:u::text IS NOT NULL AND owner_user_id = :u)
                    OR (:g::text IS NOT NULL AND owner_guest_id = :g))
            RETURNING filename
        ");
        $stmt->execute(['f' => $filename, 'u' => $userId ?: null, 'g' => $guestId ?: null]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Whether the caller may delete this file from storage: its owner, or, for a file from before this table (no row),
     * only while no other row references it (the caller's own proof is $except, already gone or being replaced).
     */
    public static function mayDelete(string $filename, ?string $userId, ?string $guestId, ?string $exceptProofId = null): bool
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare("SELECT owner_user_id, owner_guest_id FROM uploads WHERE filename = ?");
        $stmt->execute([$filename]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return ($userId !== null && $userId !== '' && $row['owner_user_id'] === $userId)
                || ($guestId !== null && $guestId !== '' && $row['owner_guest_id'] === $guestId);
        }
        return self::references($filename, $exceptProofId) === 0;
    }

    /** How many rows reference this file (outside one Daily proof). */
    public static function references(string $filename, ?string $exceptProofId = null): int
    {
        $pdo = Database::pdo();
        $like = '%/' . $filename;
        $n = 0;
        foreach (self::REFERENCES as $table => $cols) {
            $where = implode(' OR ', array_map(static fn($c) => "{$c} LIKE :f", $cols));
            $extra = $table === 'daily_proofs' && $exceptProofId !== null ? ' AND id <> :x' : '';
            $stmt = $pdo->prepare("SELECT count(*) FROM {$table} WHERE ({$where}){$extra}");
            $stmt->execute(['f' => $like] + ($extra !== '' ? ['x' => $exceptProofId] : []));
            $n += (int) $stmt->fetchColumn();
        }
        return $n;
    }

    /** An upload no post used after this many days is deleted (storage, and abuse of the media domain). */
    public const ORPHAN_DAYS = 7;

    /** Uploads never posted, older than ORPHAN_DAYS: their files (every size) and rows deleted. Returns how many. */
    public static function purgeOrphans(int $max = 500): int
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT filename FROM uploads WHERE used_at IS NULL AND created_at < now() - interval '" . self::ORPHAN_DAYS . " days'
                             ORDER BY created_at LIMIT " . (int) $max)->fetchAll(PDO::FETCH_COLUMN);
        $del = $pdo->prepare("DELETE FROM uploads WHERE filename = ? AND used_at IS NULL");
        $n = 0;
        foreach ($rows as $name) {
            if (self::references((string) $name) > 0) continue;   // used by a path that doesn't mark used_at: kept
            R2Uploader::delete((string) $name);
            $base = pathinfo((string) $name, PATHINFO_FILENAME);
            R2Uploader::delete('thumb_' . $base . '.jpg');
            foreach (array_keys(ImageProcessor::VARIANTS) as $key) {
                R2Uploader::delete(ImageProcessor::variantName($key, $base, true));
            }
            $del->execute([$name]);
            $n++;
        }
        return $n;
    }
}
