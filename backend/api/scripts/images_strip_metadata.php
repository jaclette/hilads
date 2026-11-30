<?php
/**
 * Security audit M6: photos uploaded before 2026-10-15 were stored as sent, so some may still carry EXIF (the GPS
 * position where they were taken); scripts/images_backfill.php also copied originals to backup/originals/ in the same
 * public bucket. This finds them and re-encodes them in place (ImageProcessor::stripMetadata: the same re-encode every
 * upload gets since then). Thumbnails and WebP sizes were always re-encoded: not concerned.
 *
 *   php scripts/images_strip_metadata.php                    # dry run: how many still carry metadata (downloads each)
 *   php scripts/images_strip_metadata.php --apply            # re-encode those in place (originals and backups)
 *   php scripts/images_strip_metadata.php --apply --delete-backups   # and delete backup/originals/* instead
 *   ... --limit=200                                          # the first N files only
 */
declare(strict_types=1);

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$deleteBackups = in_array('--delete-backups', $args, true);
$limit = PHP_INT_MAX;
foreach ($args as $a) if (preg_match('/^--limit=(\d+)$/', $a, $m)) $limit = (int) $m[1];

$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $vars = @parse_ini_file($envFile);
    if (is_array($vars)) foreach ($vars as $key => $value) putenv("$key=$value");
}
require_once __DIR__ . '/../vendor/autoload.php';
foreach (['R2Uploader', 'ImageProcessor', 'ImageMetadata'] as $c) require_once __DIR__ . '/../src/' . $c . '.php';

$base = rtrim((string) getenv('R2_PUBLIC_URL'), '/');
if ($base === '') { fwrite(STDERR, "R2_PUBLIC_URL is not set.\n"); exit(1); }
$mimes = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

echo ($apply ? 'APPLY' . ($deleteBackups ? ' (backups deleted)' : '') : 'DRY RUN (nothing changed; --apply to re-encode)') . "\n";
$seen = $dirty = $fixed = $deleted = $failed = 0;
foreach (R2Uploader::listKeys() as $key => $size) {
    $backup = str_starts_with($key, 'backup/originals/');
    if (!preg_match('#^(backup/originals/)?[a-f0-9]{32}\.(jpg|png|webp)$#', $key, $m)) continue;
    if ($seen++ >= $limit) break;
    $bytes = @file_get_contents($base . '/' . $key);
    if ($bytes === false) { $failed++; continue; }
    if (!ImageMetadata::has($bytes)) continue;
    $dirty++;
    if (!$apply) continue;
    if ($backup && $deleteBackups) { R2Uploader::delete($key); $deleted++; continue; }
    $tmp = tempnam(sys_get_temp_dir(), 'strip');
    file_put_contents($tmp, $bytes);
    $clean = ImageProcessor::stripMetadata($tmp, $mimes[$m[2]]);
    @unlink($tmp);
    if ($clean === null) { $failed++; fwrite(STDERR, "  could not re-encode {$key}: " . ImageProcessor::$lastError . "\n"); continue; }
    try {
        R2Uploader::put($clean, $key, $mimes[$m[2]]);
        $fixed++;
    } catch (\Throwable $e) {
        $failed++;
        fwrite(STDERR, "  could not upload {$key}: " . $e->getMessage() . "\n");
    }
    @unlink($clean);
}
printf("\n%d files checked, %d with metadata%s, %d failed.\n", $seen, $dirty,
    $apply ? sprintf(' (%d re-encoded, %d backups deleted)', $fixed, $deleted) : '', $failed);
