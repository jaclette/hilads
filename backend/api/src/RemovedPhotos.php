<?php

declare(strict_types=1);

/**
 * Removed photos are hidden, never deleted (owner, 2026-12-21). When a moderator removes a photo
 * (Back office › Photos, Daily › Today), its file leaves public storage: the original, every size and
 * map pin are deleted from the public bucket, and a copy is kept here, in the database (removed_photos:
 * the photo and a small thumbnail), with the reason, when, who, and the caption and answer that went
 * with it. Only the back office reads it, through a short-lived signed link (/admin/photo-file).
 *
 * Restore puts the file back at its old address with its sizes, and the photo back where it was
 * (a Daily photo with its points, and its player is told). Delete for good erases the copy. Copies
 * are erased automatically after keepDays() days (Admin setting removed_photo_days, 90 by default),
 * and with the player's account.
 *
 * States: pending (to move: the Daily tick catches up on any left behind), kept (copy here, nothing
 * public), missing (no file left anywhere when it was removed), external (not one of our uploads),
 * erased, restored.
 */
final class RemovedPhotos
{
    public const DEFAULT_DAYS = 90;
    public const SETTING      = 'removed_photo_days';
    public const URL_TTL      = 600;   // a signed link works 10 minutes

    /** The public keys to try, best first, when the original is already gone (a size can still be there). */
    private const FALLBACK_SIZES = [['medium', true], ['c1000', true], ['medium', false], ['c1000', false], ['c800', true], ['c600', true], ['thumb', true], ['thumb', false]];

    public static function keepDays(): int
    {
        $v = (int) (AppConfig::settings()[self::SETTING] ?? self::DEFAULT_DAYS);
        return $v >= 1 && $v <= 3650 ? $v : self::DEFAULT_DAYS;
    }

    /** The upload name (<32hex>.<ext>) of one of our photo URLs, or null. */
    public static function uploadName(?string $url): ?string
    {
        $base = basename((string) (parse_url((string) $url, PHP_URL_PATH) ?? ''));
        return preg_match('/^[a-f0-9]{32}\.(jpe?g|png|webp)$/i', $base) ? $base : null;
    }

    /** "12 MXN", "No es lo que parece", "15 min": what the player answered with a Daily photo. */
    public static function answerOf(array $proof): ?string
    {
        $parts = [];
        if (($proof['answer_text'] ?? null) !== null && trim((string) $proof['answer_text']) !== '') $parts[] = trim((string) $proof['answer_text']);
        if (($proof['answer_number'] ?? null) !== null) $parts[] = (string) (0 + $proof['answer_number']);
        if (($proof['answer_minutes'] ?? null) !== null) $parts[] = (int) $proof['answer_minutes'] . ' min';
        if (($proof['price_amount'] ?? null) !== null) $parts[] = trim((0 + $proof['price_amount']) . ' ' . ($proof['price_currency'] ?? ''));
        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * A photo was just removed: note what went with it, then take its file off public storage.
     * $watch is its photo_watch row. Never throws (the removal itself is done).
     */
    public static function onRemoved(array $watch, ?string $reasonKey, ?string $by, ?string $caption = null, ?string $answer = null): void
    {
        try {
            Database::pdo()->prepare("
                INSERT INTO removed_photos (watch_id, source, ref_id, user_id, url, reason_key, caption, answer, removed_by, state)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
                ON CONFLICT (watch_id) DO UPDATE SET reason_key = EXCLUDED.reason_key, caption = coalesce(EXCLUDED.caption, removed_photos.caption),
                    answer = coalesce(EXCLUDED.answer, removed_photos.answer), removed_by = EXCLUDED.removed_by, removed_at = now(),
                    state = CASE WHEN removed_photos.state IN ('restored', 'pending') THEN 'pending' ELSE removed_photos.state END
            ")->execute([(int) $watch['id'], $watch['source'], $watch['ref_id'], $watch['user_id'] ?? null, $watch['url'],
                         $reasonKey, $caption, $answer, $by]);
            self::move((int) $watch['id']);
        } catch (\Throwable $e) {
            error_log('[removed-photos] keep ' . ($watch['id'] ?? '?') . ' failed: ' . $e->getMessage());
        }
    }

    /**
     * Move one pending photo: copy its file here (the original, else its largest size left), make a
     * thumbnail, delete every public copy, check none still answers. Returns the new state.
     */
    public static function move(int $watchId): string
    {
        $row = self::find($watchId);
        if ($row === null || $row['state'] !== 'pending') {
            return $row['state'] ?? 'none';
        }
        $pdo  = Database::pdo();
        $name = self::uploadName($row['url']);
        if ($name === null) {
            $pdo->prepare("UPDATE removed_photos SET state = 'external', moved_at = now() WHERE watch_id = ?")->execute([$watchId]);
            return 'external';
        }
        $base  = strtolower(pathinfo($name, PATHINFO_FILENAME));
        $found = R2Uploader::get($name);
        $from  = $name;
        if ($found === null) {
            foreach (self::FALLBACK_SIZES as [$key, $webp]) {
                $k = ImageProcessor::variantName($key, $base, $webp);
                if (($found = R2Uploader::get($k)) !== null) { $from = $k; break; }
            }
        }
        if ($found === null) {
            R2Uploader::deleteAllSizes($name);
            $left = self::publicLeft($name);
            $pdo->prepare("UPDATE removed_photos SET state = 'missing', moved_at = now(), public_left = ? WHERE watch_id = ?")->execute([$left, $watchId]);
            return 'missing';
        }
        $tmp = tempnam(sys_get_temp_dir(), 'rmph');
        file_put_contents($tmp, $found['bytes']);
        $mime  = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: ($found['type'] ?: 'image/jpeg');
        $thumb = null;
        if (($t = ImageProcessor::variant($tmp, $mime, 'thumb', true)) !== null) {
            $thumb = (string) file_get_contents($t);
            @unlink($t);
        }
        @unlink($tmp);
        $st = $pdo->prepare("UPDATE removed_photos SET photo = :p, photo_type = :pt, thumb = :t, from_key = :k, bytes = :b WHERE watch_id = :id");
        $st->bindValue(':p', $found['bytes'], PDO::PARAM_LOB);
        $st->bindValue(':pt', $mime);
        $st->bindValue(':t', $thumb, $thumb === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
        $st->bindValue(':k', $from);
        $st->bindValue(':b', strlen($found['bytes']), PDO::PARAM_INT);
        $st->bindValue(':id', $watchId, PDO::PARAM_INT);
        $st->execute();
        // Kept safely: now nothing may stay public.
        R2Uploader::deleteAllSizes($name);
        $left = self::publicLeft($name);
        if ($left > 0) {
            R2Uploader::deleteAllSizes($name);
            $left = self::publicLeft($name);
        }
        $pdo->prepare("UPDATE removed_photos SET state = 'kept', moved_at = now(), public_left = ? WHERE watch_id = ?")->execute([$left, $watchId]);
        return 'kept';
    }

    /** How many public addresses of the upload still answer (the bucket's public URL, each size and pin). */
    public static function publicLeft(string $name): int
    {
        $base = rtrim((string) getenv('R2_PUBLIC_URL'), '/');
        if ($base === '' || !function_exists('curl_multi_init')) return 0;
        $mh = curl_multi_init();
        $hs = [];
        foreach (R2Uploader::allSizeKeys($name) as $k) {
            $h = curl_init($base . '/' . $k);
            curl_setopt_array($h, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
                                   CURLOPT_HTTPHEADER => ['Cache-Control: no-cache']]);
            curl_multi_add_handle($mh, $h);
            $hs[] = $h;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running && $status === CURLM_OK);
        $left = 0;
        foreach ($hs as $h) {
            if ((int) curl_getinfo($h, CURLINFO_HTTP_CODE) === 200) $left++;
            curl_multi_remove_handle($mh, $h);
            curl_close($h);
        }
        curl_multi_close($mh);
        return $left;
    }

    public static function find(int $watchId): ?array
    {
        try {
            $st = self::prepareFind();
            $st->execute([$watchId]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '42P01') return null;   // before the migration
            throw $e;
        }
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function prepareFind(): PDOStatement
    {
        return Database::pdo()->prepare("SELECT watch_id, source, ref_id, user_id, url, reason_key, caption, answer, removed_by, removed_at, state,
                                               photo_type, bytes, from_key, public_left, moved_at, erased_at, restored_at, (thumb IS NOT NULL) AS has_thumb
                                        FROM removed_photos WHERE watch_id = ?");
    }

    /** The rows for these photo_watch ids, keyed by id (the Removed tab). */
    public static function forWatchIds(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) return [];
        try {
            $st = Database::pdo()->prepare("SELECT watch_id, reason_key, caption, answer, removed_by, removed_at, state, bytes, public_left,
                                                   (thumb IS NOT NULL) AS has_thumb, EXTRACT(EPOCH FROM removed_at)::BIGINT AS removed_ts
                                            FROM removed_photos WHERE watch_id = ANY (?::bigint[])");
            $st->execute(['{' . implode(',', $ids) . '}']);
        } catch (\PDOException) {
            return [];   // before the migration
        }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['watch_id']] = $r;
        return $out;
    }

    /** [bytes, type] of the kept photo ('full') or its thumbnail ('thumb'), or null. */
    public static function bytes(int $watchId, string $variant): ?array
    {
        $col = $variant === 'thumb' ? 'thumb' : 'photo';
        $st = Database::pdo()->prepare("SELECT {$col} AS b, photo_type FROM removed_photos WHERE watch_id = ? AND state = 'kept'");
        $st->execute([$watchId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['b'] === null) {
            if ($variant === 'thumb') return self::bytes($watchId, 'full');   // no thumbnail made: the photo itself
            return null;
        }
        $b = is_resource($r['b']) ? stream_get_contents($r['b']) : (string) $r['b'];
        return [$b, $variant === 'thumb' ? 'image/webp' : ((string) $r['photo_type'] ?: 'image/jpeg')];
    }

    // ── Signed links (Admin only) ────────────────────────────────────────────

    private static function key(): string
    {
        $secret = (string) (getenv('IP_HASH_SALT') ?: getenv('R2_SECRET_ACCESS_KEY') ?: '');
        return hash_hmac('sha256', 'hilads-removed-photo-v1', $secret, true);
    }

    private static function sig(int $id, string $v, int $exp): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', "{$id}.{$v}.{$exp}", self::key(), true)), '+/', '-_'), '=');
    }

    /** /admin/photo-file?… for one kept photo, valid URL_TTL seconds. */
    public static function signedUrl(int $watchId, string $variant, ?int $now = null): string
    {
        $v   = $variant === 'thumb' ? 'thumb' : 'full';
        $exp = ($now ?? time()) + self::URL_TTL;
        return '/admin/photo-file?' . http_build_query(['id' => $watchId, 'v' => $v, 'exp' => $exp, 'sig' => self::sig($watchId, $v, $exp)]);
    }

    public static function validSignature(int $watchId, string $variant, int $exp, string $sig, ?int $now = null): bool
    {
        return in_array($variant, ['thumb', 'full'], true) && $exp >= ($now ?? time()) && $exp <= ($now ?? time()) + self::URL_TTL
            && hash_equals(self::sig($watchId, $variant, $exp), $sig);
    }

    // ── Restore / erase ──────────────────────────────────────────────────────

    /**
     * Put a removed photo back: its file at its old address (with its sizes), and the photo where it was.
     * A Daily photo comes back with its selfie, its points, and its player is told. Returns a short line
     * for the back office. @throws InvalidArgumentException when it can't come back (the line says why).
     */
    public static function restore(int $watchId, string $by): string
    {
        $row = self::find($watchId);
        if ($row === null) throw new InvalidArgumentException('This photo has no kept copy.');
        if ($row['state'] !== 'kept') throw new InvalidArgumentException(match ($row['state']) {
            'erased'   => 'This photo was deleted for good.',
            'missing'  => 'Its file was already gone when it was removed: nothing to put back.',
            'restored' => 'Already restored.',
            default    => 'Its file is not kept yet. Try again in a minute.',
        });
        $pdo = Database::pdo();
        // A Daily photo comes back whole: the photo and its selfie (each its own row).
        $rows = [$row];
        if ($row['source'] === 'daily') {
            $st = $pdo->prepare("SELECT watch_id FROM removed_photos WHERE source = 'daily' AND ref_id = ? AND watch_id <> ? AND state = 'kept'");
            $st->execute([$row['ref_id'], $watchId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $rows[] = self::find((int) $id);
        }

        $proof = null;
        if ($row['source'] === 'daily') {
            $proof = DailyProofRepository::findById((string) $row['ref_id']);
            if ($proof === null) throw new InvalidArgumentException('The player deleted this photo since: it can\'t come back.');
            if ($proof['moderation_status'] !== 'removed') throw new InvalidArgumentException('This Daily photo is not removed any more.');
            $other = $pdo->prepare("SELECT 1 FROM daily_proofs WHERE challenge_id = ? AND user_id = ? AND id <> ? AND moderation_status <> 'removed'
                                      AND NOT is_seed AND NOT is_suggestion LIMIT 1");
            $other->execute([$proof['challenge_id'], $proof['user_id'], $proof['id']]);
            if ($other->fetchColumn()) throw new InvalidArgumentException('The player posted another photo for this challenge since: restoring would give them two.');
        } elseif ($row['source'] === 'avatar') {
            $cur = $pdo->prepare('SELECT profile_photo_url FROM users WHERE id = ?');
            $cur->execute([$row['ref_id']]);
            if (($c = $cur->fetchColumn()) !== null && $c !== false) throw new InvalidArgumentException('The player has another profile photo since.');
        }

        // The files first: nothing changes for players until they are back.
        $thumbJpg = null;
        foreach ($rows as $r) {
            $name = self::uploadName($r['url']);
            [$bytes, $type] = self::bytes((int) $r['watch_id'], 'full') ?? [null, null];
            if ($name === null || $bytes === null) throw new InvalidArgumentException('A kept file could not be read.');
            R2Uploader::putBytes($bytes, $name, $type);
            $tmp = tempnam(sys_get_temp_dir(), 'rmrs');
            file_put_contents($tmp, $bytes);
            R2Uploader::putVariants($tmp, $type, $name, array_keys(ImageProcessor::VARIANTS));
            if ($r['source'] === 'avatar' && ($t = ImageProcessor::variant($tmp, $type, 'thumb', false)) !== null) {
                $thumbJpg = R2Uploader::put($t, ImageProcessor::variantName('thumb', pathinfo($name, PATHINFO_FILENAME), false), 'image/jpeg');
                @unlink($t);
            }
            @unlink($tmp);
        }

        if ($row['source'] === 'daily') {
            $pdo->prepare("UPDATE daily_proofs SET moderation_status = 'pending', rejection_reason = NULL, updated_at = now() WHERE id = ? AND moderation_status = 'removed'")
                ->execute([$proof['id']]);
            $after = DailyModerationService::approveProof((string) $proof['id']);   // points, cards, rankings, presence
            PhotoRemovedNotify::onRestored($after);
        } elseif ($row['source'] === 'chat') {
            $pdo->prepare("UPDATE messages SET image_url = ?, content = coalesce(?, content), deleted_at = NULL WHERE id = ?")
                ->execute([$row['url'], $row['caption'], $row['ref_id']]);
        } elseif ($row['source'] === 'avatar') {
            $pdo->prepare('UPDATE users SET profile_photo_url = ?, profile_thumb_photo_url = ?, updated_at = ? WHERE id = ? AND profile_photo_url IS NULL')
                ->execute([$row['url'], $thumbJpg, time(), $row['ref_id']]);
        }
        foreach ($rows as $r) {
            $pdo->prepare("UPDATE photo_watch SET removed_at = NULL WHERE id = ?")->execute([(int) $r['watch_id']]);
            $pdo->prepare("UPDATE removed_photos SET state = 'restored', photo = NULL, thumb = NULL, restored_at = now(), restored_by = ? WHERE watch_id = ?")
                ->execute([$by, (int) $r['watch_id']]);
        }
        return match ($row['source']) {
            'daily'  => 'Restored. The photo is back with its points' . (count($rows) > 1 ? ' and its selfie' : '') . ', and the player is told.',
            'chat'   => 'Restored in the chat.',
            default  => 'Restored as their profile photo.',
        };
    }

    /** Erase the kept copy for good (Delete for good, the retention, a deleted account). */
    public static function erase(int $watchId): bool
    {
        $st = Database::pdo()->prepare("UPDATE removed_photos SET state = 'erased', photo = NULL, thumb = NULL, erased_at = now()
                                        WHERE watch_id = ? AND state IN ('kept', 'pending', 'missing', 'external')");
        $st->execute([$watchId]);
        return $st->rowCount() > 0;
    }

    /** Kept copies older than keepDays() erased (the Daily tick). Returns how many. */
    public static function purgeExpired(): int
    {
        try {
            $st = Database::pdo()->prepare("UPDATE removed_photos SET state = 'erased', photo = NULL, thumb = NULL, erased_at = now()
                                            WHERE state IN ('kept', 'pending') AND removed_at < now() - make_interval(days => ?)");
            $st->execute([self::keepDays()]);
            return $st->rowCount();
        } catch (\Throwable $e) {
            error_log('[removed-photos] purge failed: ' . $e->getMessage());
            return 0;
        }
    }

    /** A deleted account: its removed photos are erased with the rest. */
    public static function eraseForUser(string $userId): int
    {
        try {
            $st = Database::pdo()->prepare("UPDATE removed_photos SET state = 'erased', photo = NULL, thumb = NULL, erased_at = now(), caption = NULL, answer = NULL
                                            WHERE user_id = ? AND (state <> 'erased' OR caption IS NOT NULL OR answer IS NOT NULL)");
            $st->execute([$userId]);
            return $st->rowCount();
        } catch (\PDOException $e) {
            if ($e->getCode() === '42P01') return 0;   // before the migration: nothing kept
            throw $e;
        }
    }

    /** Photos removed before this existed, or whose move failed: moved a few at a time (the Daily tick). */
    public static function moveBacklog(int $max = 3): int
    {
        try {
            $ids = Database::pdo()->query("SELECT watch_id FROM removed_photos WHERE state = 'pending' ORDER BY removed_at LIMIT " . (int) $max)
                ->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            return 0;
        }
        $n = 0;
        foreach ($ids as $id) {
            try { self::move((int) $id); $n++; } catch (\Throwable $e) { error_log('[removed-photos] move ' . $id . ' failed: ' . $e->getMessage()); }
        }
        return $n;
    }
}
