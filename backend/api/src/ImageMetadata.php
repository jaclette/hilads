<?php

declare(strict_types=1);

/**
 * Whether an image file still carries metadata (security audit 2026-11-30, M6: EXIF can hold the GPS position where a
 * photo was taken). Uploads are re-encoded since 2026-10-15 (ImageProcessor::stripMetadata); older files may not be.
 * Looks for: JPEG APP1 Exif / XMP segments, PNG eXIf / tEXt / iTXt / zTXt chunks, WebP EXIF / XMP chunks. Pure.
 */
final class ImageMetadata
{
    public static function has(string $bytes): bool
    {
        if (str_starts_with($bytes, "\xFF\xD8")) return self::jpeg($bytes);
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) return self::png($bytes);
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') return self::webp($bytes);
        return false;
    }

    private static function jpeg(string $b): bool
    {
        $i = 2;
        $n = strlen($b);
        while ($i + 4 <= $n && $b[$i] === "\xFF") {
            $marker = ord($b[$i + 1]);
            if ($marker === 0xDA || $marker === 0xD9) break;          // start of scan / end: no more metadata segments
            $len = unpack('n', substr($b, $i + 2, 2))[1];
            if ($marker === 0xE1) {
                $head = substr($b, $i + 4, 29);
                if (str_starts_with($head, "Exif\0\0") || str_starts_with($head, 'http://ns.adobe.com/xap/1.0/')) return true;
            }
            $i += 2 + $len;
        }
        return false;
    }

    private static function png(string $b): bool
    {
        $i = 8;
        $n = strlen($b);
        while ($i + 8 <= $n) {
            $len = unpack('N', substr($b, $i, 4))[1];
            $type = substr($b, $i + 4, 4);
            if (in_array($type, ['eXIf', 'tEXt', 'iTXt', 'zTXt'], true)) return true;
            if ($type === 'IEND') break;
            $i += 12 + $len;
        }
        return false;
    }

    private static function webp(string $b): bool
    {
        $i = 12;
        $n = strlen($b);
        while ($i + 8 <= $n) {
            $type = substr($b, $i, 4);
            $len = unpack('V', substr($b, $i + 4, 4))[1];
            if ($type === 'EXIF' || $type === 'XMP ') return true;
            $i += 8 + $len + ($len % 2);
        }
        return false;
    }
}
