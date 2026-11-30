<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/ImageMetadata.php';
require_once __DIR__ . '/../src/ImageProcessor.php';

/** Security audit M6: finding the files that still carry EXIF (GPS), and the re-encode removing it. */
final class ImageMetadataTest extends TestCase
{
    /** A real JPEG from GD, with an APP1 Exif segment holding a GPS IFD inserted after SOI (what a phone writes). */
    private function jpegWithGps(): string
    {
        $img = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = (string) ob_get_clean();
        // TIFF (little endian): IFD0 with one entry, GPSInfo (0x8825) -> GPS IFD with GPSLatitudeRef = "N".
        $tiff = "II*\0" . pack('V', 8)
            . pack('v', 1) . pack('vvVV', 0x8825, 4, 1, 26) . pack('V', 0)
            . pack('v', 1) . pack('vvV', 0x0001, 2, 2) . "N\0\0\0" . pack('V', 0);
        $app1 = "Exif\0\0" . $tiff;
        return "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2);
    }

    public function testFindsExifInAJpeg(): void
    {
        $withGps = $this->jpegWithGps();
        $this->assertTrue(ImageMetadata::has($withGps));
        if (function_exists('exif_read_data')) {
            $path = tempnam(sys_get_temp_dir(), 'exif') . '.jpg';
            file_put_contents($path, $withGps);
            $this->assertSame('N', @exif_read_data($path)['GPSLatitudeRef'] ?? null, 'the fixture really holds a GPS tag');
            @unlink($path);
        }
    }

    public function testACleanGdJpegHasNone(): void
    {
        $img = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($img, null, 90);
        $this->assertFalse(ImageMetadata::has((string) ob_get_clean()));
    }

    public function testTheReEncodeRemovesIt(): void
    {
        $src = tempnam(sys_get_temp_dir(), 'gps') . '.jpg';
        file_put_contents($src, $this->jpegWithGps());
        $clean = ImageProcessor::stripMetadata($src, 'image/jpeg');
        $this->assertNotNull($clean, (string) ImageProcessor::$lastError);
        $this->assertFalse(ImageMetadata::has((string) file_get_contents($clean)), 'what the script writes back has no EXIF');
        @unlink($src);
        @unlink($clean);
    }

    public function testPngAndWebpChunks(): void
    {
        $png = "\x89PNG\r\n\x1A\n" . pack('N', 4) . 'eXIf' . 'abcd' . "\0\0\0\0" . pack('N', 0) . 'IEND' . "\0\0\0\0";
        $this->assertTrue(ImageMetadata::has($png));
        $webp = 'RIFF' . pack('V', 20) . 'WEBP' . 'EXIF' . pack('V', 4) . 'abcd';
        $this->assertTrue(ImageMetadata::has($webp));
        $this->assertFalse(ImageMetadata::has('RIFF' . pack('V', 12) . 'WEBP' . 'VP8 ' . pack('V', 0)));
    }
}
