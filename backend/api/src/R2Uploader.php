<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use Aws\Exception\AwsException;

class R2Uploader
{
    private static ?S3Client $client = null;

    private static function client(): S3Client
    {
        if (self::$client !== null) {
            return self::$client;
        }

        $accountId = getenv('R2_ACCOUNT_ID');

        self::$client = new S3Client([
            'version'                 => 'latest',
            'region'                  => 'auto',
            'endpoint'                => 'https://' . $accountId . '.r2.cloudflarestorage.com',
            'credentials'             => [
                'key'    => getenv('R2_ACCESS_KEY_ID'),
                'secret' => getenv('R2_SECRET_ACCESS_KEY'),
            ],
            'use_path_style_endpoint' => true,
        ]);

        return self::$client;
    }

    /**
     * Upload a local file to R2 and return its public URL.
     *
     * @throws RuntimeException on upload failure
     */
    public static function put(string $tmpPath, string $filename, string $mimeType): string
    {
        try {
            self::client()->putObject([
                'Bucket'      => getenv('R2_BUCKET'),
                'Key'         => $filename,
                'SourceFile'  => $tmpPath,
                'ContentType' => $mimeType,
                // Every key is a random or content name, never rewritten in place
                // (images_backfill keeps the picture): browsers and the CDN keep it.
                'CacheControl' => 'public, max-age=31536000, immutable',
            ]);
        } catch (AwsException $e) {
            error_log('[hilads] R2 upload failed: ' . ($e->getAwsErrorMessage() ?: $e->getMessage()));
            throw new RuntimeException('Upload failed');
        }

        return rtrim(getenv('R2_PUBLIC_URL'), '/') . '/' . $filename;
    }

    /**
     * Store sizes of a just-uploaded image next to it (ImageProcessor::VARIANTS
     * keys, as WebP), so its first view needs no resize. Best effort: a size that
     * fails is made by GET /api/v1/img-thumb on its first request instead.
     */
    public static function putVariants(string $srcPath, string $mime, string $filename, array $keys): void
    {
        $base = pathinfo($filename, PATHINFO_FILENAME);
        foreach ($keys as $key) {
            $tmp = ImageProcessor::variant($srcPath, $mime, $key, true);
            if ($tmp === null) {
                continue;
            }
            try {
                self::put($tmp, ImageProcessor::variantName($key, $base, true), 'image/webp');
            } catch (\Throwable) {
                // Made on the first view instead.
            } finally {
                @unlink($tmp);
            }
        }
    }

    /**
     * Every object in the bucket as key => size in bytes (paged 1000 at a time),
     * optionally under a prefix. For maintenance scripts, never a request.
     *
     * @return array<string,int>
     */
    public static function listKeys(string $prefix = ''): array
    {
        $out = [];
        $pages = self::client()->getPaginator('ListObjectsV2', ['Bucket' => getenv('R2_BUCKET'), 'Prefix' => $prefix]);
        foreach ($pages as $page) {
            foreach ($page['Contents'] ?? [] as $o) {
                $out[(string) $o['Key']] = (int) $o['Size'];
            }
        }
        return $out;
    }

    /** Copy one object to another key in the bucket (a backup before replacing it). @throws RuntimeException */
    public static function copy(string $fromKey, string $toKey): void
    {
        try {
            self::client()->copyObject([
                'Bucket'     => getenv('R2_BUCKET'),
                'Key'        => $toKey,
                'CopySource' => getenv('R2_BUCKET') . '/' . rawurlencode($fromKey),
            ]);
        } catch (AwsException $e) {
            throw new RuntimeException('Copy failed: ' . ($e->getAwsErrorMessage() ?: $e->getMessage()));
        }
    }

    /**
     * One object's bytes and type, or null when it doesn't exist.
     * @throws RuntimeException when R2 can't be read (never mistaken for "gone").
     */
    public static function get(string $key): ?array
    {
        try {
            $r = self::client()->getObject(['Bucket' => getenv('R2_BUCKET'), 'Key' => $key]);
            $body = (string) $r['Body'];
            return $body === '' ? null : ['bytes' => $body, 'type' => (string) ($r['ContentType'] ?? '')];
        } catch (AwsException $e) {
            if (in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true) || $e->getStatusCode() === 404) {
                return null;
            }
            throw new RuntimeException('R2 read failed for ' . $key . ': ' . ($e->getAwsErrorMessage() ?: $e->getMessage()));
        }
    }

    /** Put bytes at $key (same cache headers as put()). @throws RuntimeException */
    public static function putBytes(string $bytes, string $key, string $mimeType): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'r2p');
        file_put_contents($tmp, $bytes);
        try {
            return self::put($tmp, $key, $mimeType);
        } finally {
            @unlink($tmp);
        }
    }

    /** A presigned PUT for one object (a client uploads it without R2 keys, e.g. tools/promo), valid $minutes. */
    public static function presignPut(string $key, string $contentType, int $minutes = 30): string
    {
        $cmd = self::client()->getCommand('PutObject', [
            'Bucket'      => getenv('R2_BUCKET'),
            'Key'         => $key,
            'ContentType' => $contentType,
        ]);
        return (string) self::client()->createPresignedRequest($cmd, '+' . $minutes . ' minutes')->getUri();
    }

    /** The public URL of an object key. */
    public static function publicUrl(string $key): string
    {
        return rtrim((string) getenv('R2_PUBLIC_URL'), '/') . '/' . $key;
    }

    /**
     * Every public object of the upload $name (<32hex>.<ext>): the original, each size in JPEG and WebP
     * (ImageProcessor::VARIANTS) and the map pins (img-pin v1/v2/v3). A photo deleted or removed must lose
     * all of them, not only the original (2026-12-21: the WebP sizes of deleted photos stayed public).
     *
     * @return list<string>
     */
    public static function allSizeKeys(string $name): array
    {
        $base = strtolower(pathinfo($name, PATHINFO_FILENAME));
        $keys = [$name];
        foreach (array_keys(ImageProcessor::VARIANTS) as $key) {
            $keys[] = ImageProcessor::variantName($key, $base, false);
            $keys[] = ImageProcessor::variantName($key, $base, true);
        }
        array_push($keys, 'pin_v1_' . $base . '.png', 'pin_v2_' . $base . '.png', 'pin_v3_' . $base . '.webp');
        return array_values(array_unique($keys));
    }

    /** Delete the upload $name and every size of it (allSizeKeys), in one request. Best effort, like delete(). */
    public static function deleteAllSizes(string $name): void
    {
        self::deleteMany(self::allSizeKeys($name));
    }

    /** Delete several objects in one request (missing ones are fine). Best effort: logged, never thrown. */
    public static function deleteMany(array $keys): void
    {
        if ($keys === []) return;
        try {
            self::client()->deleteObjects([
                'Bucket' => getenv('R2_BUCKET'),
                'Delete' => ['Objects' => array_map(static fn($k) => ['Key' => (string) $k], array_values($keys)), 'Quiet' => true],
            ]);
        } catch (\Throwable $e) {
            error_log('[hilads] R2 delete of ' . count($keys) . ' objects failed: ' . $e->getMessage() . ' - one by one');
            foreach ($keys as $k) self::delete((string) $k);
        }
    }

    /**
     * Delete one object from R2. Best effort: a failure is logged, never thrown,
     * so the caller's own delete still succeeds.
     */
    public static function delete(string $filename): void
    {
        try {
            self::client()->deleteObject([
                'Bucket' => getenv('R2_BUCKET'),
                'Key'    => $filename,
            ]);
        } catch (\Throwable $e) {
            // AwsException for remote errors, but the SDK throws plain
            // exceptions for local ones (e.g. a missing bucket) - catch all.
            $msg = $e instanceof AwsException ? ($e->getAwsErrorMessage() ?: $e->getMessage()) : $e->getMessage();
            error_log('[hilads] R2 delete failed for ' . $filename . ': ' . $msg);
        }
    }

    /**
     * The object name of a URL produced by POST /uploads (R2_PUBLIC_URL +
     * "/<32hex>.<jpg|png|webp>"), or null for anything else - external URLs,
     * thumbnails, other buckets. Lets endpoints accept only our own uploads.
     */
    public static function ownUploadFilename(string $url): ?string
    {
        $base = rtrim((string) getenv('R2_PUBLIC_URL'), '/');
        if ($base === '' || !str_starts_with($url, $base . '/')) {
            return null;
        }
        $name = substr($url, strlen($base) + 1);
        return preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $name) ? $name : null;
    }

    /**
     * Rewrite an uploaded-image URL to point at the on-the-fly thumbnail proxy
     * (`/api/v1/img-thumb?f=…`) so feeds never serve the full original. This is
     * the server-side mirror of the client `thumbUrl()` helper - applying it at
     * the API boundary means EVERY client (web + native, any deploy) gets the
     * ≤400px JPEG, and a newly-added avatar render site can't regress.
     *
     * Only rewrites URLs whose basename is our deterministic `<32hex>.<ext>`
     * upload name (the only form the proxy accepts). Already-small pre-generated
     * `thumb_<base>.jpg` names, external avatars, and nulls pass through
     * unchanged. Returns null/'' unchanged so "no photo → initial" still works.
     */
    /**
     * The scheme the client used: https behind Render's proxy (X-Forwarded-Proto)
     * or with HTTPS on; http only for a plain local host (php -S), where an
     * https link would never load.
     */
    public static function requestScheme(string $host): string
    {
        $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($proto === 'https' || $proto === 'http') {
            return $proto;
        }
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return 'https';
        }
        return preg_match('/^(localhost|127\.0\.0\.1|\[::1\]|10\.|192\.168\.)/', $host) ? 'http' : 'https';
    }

    public static function thumbProxy(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return $url;
        }
        $base = basename((string) (parse_url($url, PHP_URL_PATH) ?? $url));
        if (!preg_match('/^[a-f0-9]{32}\.(jpe?g|png|webp)$/i', $base)) {
            return $url;
        }
        // The JSON is served from the same host that exposes the proxy route, so
        // derive the absolute base from the current request; fall back to the
        // public API host for non-HTTP contexts (cron/CLI).
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $apiBase = $host !== ''
            ? self::requestScheme($host) . '://' . $host
            : rtrim(getenv('API_PUBLIC_URL') ?: 'https://api.hilads.live', '/');
        return $apiBase . '/api/v1/img-thumb?f=' . strtolower($base);
    }

    /** The round map pin of an uploaded image (GET /api/v1/img-pin), or null for any other image. */
    public static function pinProxy(?string $url): ?string
    {
        $thumb = self::thumbProxy($url);
        return $thumb !== null && $thumb !== $url ? str_replace('/api/v1/img-thumb?', '/api/v1/img-pin?', $thumb) : null;
    }
}
