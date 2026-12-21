<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class RemovedPhotosTest extends TestCase
{
    public function testUploadName(): void
    {
        $this->assertSame('66374cc8ba554e9ae2d09a5fcd245b51.jpg', RemovedPhotos::uploadName('https://pub-x.r2.dev/66374cc8ba554e9ae2d09a5fcd245b51.jpg'));
        $this->assertNull(RemovedPhotos::uploadName('https://example.com/photo.jpg'));
        $this->assertNull(RemovedPhotos::uploadName(null));
    }

    public function testAllSizeKeysCoverEverySizeAndPin(): void
    {
        $keys = R2Uploader::allSizeKeys('66374cc8ba554e9ae2d09a5fcd245b51.jpg');
        $b = '66374cc8ba554e9ae2d09a5fcd245b51';
        foreach (["$b.jpg", "thumb_$b.jpg", "thumb_$b.webp", "thumb_w1080_$b.webp", "thumb_c1000_$b.jpg", "pin_v1_$b.png", "pin_v2_$b.png", "pin_v3_$b.webp"] as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertSame(1 + 2 * count(ImageProcessor::VARIANTS) + 3, count($keys));
    }

    public function testAnswerOf(): void
    {
        $this->assertSame('No es lo que parece', RemovedPhotos::answerOf(['answer_text' => 'No es lo que parece', 'price_currency' => 'MXN']));
        $this->assertSame('12 MXN', RemovedPhotos::answerOf(['price_amount' => '12.00', 'price_currency' => 'MXN']));
        $this->assertSame('15 min', RemovedPhotos::answerOf(['answer_minutes' => 15]));
        $this->assertNull(RemovedPhotos::answerOf(['caption' => 'x']));
    }

    public function testSignedLinksExpireAndCannotBeForged(): void
    {
        $now = 1_800_000_000;
        $url = RemovedPhotos::signedUrl(246, 'full', $now);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertTrue(RemovedPhotos::validSignature(246, 'full', (int) $q['exp'], (string) $q['sig'], $now));
        $this->assertFalse(RemovedPhotos::validSignature(247, 'full', (int) $q['exp'], (string) $q['sig'], $now), 'another photo');
        $this->assertFalse(RemovedPhotos::validSignature(246, 'thumb', (int) $q['exp'], (string) $q['sig'], $now), 'another variant');
        $this->assertFalse(RemovedPhotos::validSignature(246, 'full', (int) $q['exp'], (string) $q['sig'], $now + RemovedPhotos::URL_TTL + 1), 'expired');
        $this->assertFalse(RemovedPhotos::validSignature(246, 'full', (int) $q['exp'] + 3600, (string) $q['sig'], $now), 'exp changed');
    }

    public function testRestoredTextInEveryLanguageOfTheRemoval(): void
    {
        $this->assertSame(array_keys(PhotoRemovedNotify::catalog()), array_keys(PhotoRemovedNotify::restoredCatalog()));
        foreach (PhotoRemovedNotify::restoredCatalog() as $loc => [$title, $body]) {
            $this->assertNotSame('', $title, $loc);
            $this->assertNotSame('', $body, $loc);
        }
        $this->assertSame(['Your photo is back', "We looked again: it's back in the game, with its points."], PhotoRemovedNotify::restoredText('xx'));
    }
}
