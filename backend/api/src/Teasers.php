<?php

declare(strict_types=1);

/**
 * Teaser videos (Reels, TikTok, Shorts) rendered on a Mac by tools/promo (npm run teaser) and shown in
 * Admin › Growth › Teaser videos with a download each. A teaser is the config's `name` (e.g. teaser-2026-12-11);
 * its items are the files it uploaded (the videos, the contact sheet) and two texts (captions, readme).
 * Files go to R2 under teaser/<name>/ with presigned URLs, as the Daily promo does; a rerun replaces each item.
 */
final class Teasers
{
    private const NAME = '/^[a-z0-9][a-z0-9-]{2,59}$/';
    private const ITEM = '/^[a-z0-9][a-z0-9._-]{0,99}$/';
    public const TYPES = ['video/mp4', 'image/jpeg', 'image/png'];

    /** A teaser's name as the config gives it: lowercase letters, digits and hyphens, 3 to 60. Pure. */
    public static function validName(string $name): bool
    {
        return (bool) preg_match(self::NAME, $name);
    }

    /** An item's name: a file name or "captions" / "readme". Pure. */
    public static function validItem(string $item): bool
    {
        return (bool) preg_match(self::ITEM, $item);
    }

    /** Is $url one of this teaser's uploads on $base (R2_PUBLIC_URL)? Pure. */
    public static function ownUpload(string $name, string $url, string $base): bool
    {
        $prefix = rtrim($base, '/') . '/teaser/' . $name . '/';
        return $base !== '' && str_starts_with($url, $prefix) && !str_contains(substr($url, strlen($prefix)), '/');
    }

    /** A presigned upload for one file: {key, putUrl, url}. The name gets a random part (public bucket). */
    public static function uploadUrl(string $name, string $file, string $contentType): array
    {
        if (!in_array($contentType, self::TYPES, true)) {
            throw new InvalidArgumentException('Unsupported contentType: ' . $contentType);
        }
        $safe = preg_replace('/[^a-z0-9._-]+/', '-', strtolower($file));
        $key  = 'teaser/' . $name . '/' . bin2hex(random_bytes(6)) . '-' . $safe;
        return ['key' => $key, 'putUrl' => R2Uploader::presignPut($key, $contentType), 'url' => R2Uploader::publicUrl($key)];
    }

    /** Save a render's items ([{item, url?, content?, bytes?}]), each replacing the teaser's earlier one of that name. */
    public static function save(string $name, array $items): int
    {
        $base = (string) getenv('R2_PUBLIC_URL');
        $rows = [];
        foreach ($items as $a) {
            $item = (string) ($a['item'] ?? '');
            if (!self::validItem($item)) {
                throw new InvalidArgumentException('Bad item name: ' . $item);
            }
            $url = isset($a['url']) ? (string) $a['url'] : null;
            if ($url !== null && !self::ownUpload($name, $url, $base)) {
                throw new InvalidArgumentException('Not an upload of ' . $name . ': ' . $url);
            }
            $content = isset($a['content']) ? (string) $a['content'] : null;
            if ($url === null && $content === null) {
                throw new InvalidArgumentException('Item ' . $item . ' has neither a url nor a content');
            }
            if ($content !== null && strlen($content) > 100000) {
                throw new InvalidArgumentException('Item ' . $item . ': content over 100 KB');
            }
            $rows[] = [$name, $item, $url, $content, isset($a['bytes']) ? max(0, (int) $a['bytes']) : null];
        }
        $stmt = Database::pdo()->prepare("
            INSERT INTO teaser_assets (name, item, url, content, bytes, rendered_at) VALUES (?, ?, ?, ?, ?, now())
            ON CONFLICT (name, item) DO UPDATE SET url = EXCLUDED.url, content = EXCLUDED.content, bytes = EXCLUDED.bytes, rendered_at = now()
        ");
        foreach ($rows as $r) {
            $stmt->execute($r);
        }
        return count($rows);
    }

    /** Every teaser, newest render first: [{name, rendered_at, items: item => {url, content, bytes, rendered_at}}]. */
    public static function all(): array
    {
        $rows = Database::pdo()->query("SELECT name, item, url, content, bytes, rendered_at FROM teaser_assets ORDER BY name, item")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $t = &$out[$r['name']];
            $t['name'] = $r['name'];
            $t['items'][$r['item']] = $r;
            $t['rendered_at'] = max($t['rendered_at'] ?? '', (string) $r['rendered_at']);
            unset($t);
        }
        usort($out, fn($a, $b) => strcmp($b['rendered_at'], $a['rendered_at']));
        return $out;
    }
}
