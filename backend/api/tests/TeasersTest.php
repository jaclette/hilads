<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Teasers.php';

/** Teaser uploads (tools/promo npm run teaser → Admin › Teaser videos): only well-named teasers and their own R2 files. */
final class TeasersTest extends TestCase
{
    public function testNames(): void
    {
        $this->assertTrue(Teasers::validName('teaser-2026-12-11'));
        $this->assertTrue(Teasers::validName('abc'));
        $this->assertFalse(Teasers::validName('ab'));
        $this->assertFalse(Teasers::validName('Teaser'));
        $this->assertFalse(Teasers::validName('-teaser'));
        $this->assertFalse(Teasers::validName('../promo'));
        $this->assertFalse(Teasers::validName('a/b'));
        $this->assertFalse(Teasers::validName(str_repeat('a', 61)));
    }

    public function testItems(): void
    {
        $this->assertTrue(Teasers::validItem('teaser-2026-12-11-vn-jp-mx-silent.mp4'));
        $this->assertTrue(Teasers::validItem('captions'));
        $this->assertTrue(Teasers::validItem('contact-sheet.jpg'));
        $this->assertFalse(Teasers::validItem('../x.mp4'));
        $this->assertFalse(Teasers::validItem('a/b.mp4'));
        $this->assertFalse(Teasers::validItem(''));
    }

    public function testOnlyItsOwnUploads(): void
    {
        $base = 'https://media.example.com';
        $this->assertTrue(Teasers::ownUpload('teaser-a', 'https://media.example.com/teaser/teaser-a/1a2b-x.mp4', $base));
        $this->assertTrue(Teasers::ownUpload('teaser-a', 'https://media.example.com/teaser/teaser-a/1a2b-x.mp4', $base . '/'));
        $this->assertFalse(Teasers::ownUpload('teaser-a', 'https://media.example.com/teaser/teaser-b/1a2b-x.mp4', $base));
        $this->assertFalse(Teasers::ownUpload('teaser-a', 'https://media.example.com/teaser/teaser-a/sub/x.mp4', $base));
        $this->assertFalse(Teasers::ownUpload('teaser-a', 'https://evil.example.com/teaser/teaser-a/x.mp4', $base));
        $this->assertFalse(Teasers::ownUpload('teaser-a', 'https://media.example.com/promo/2026-12-11/x.mp4', $base));
        $this->assertFalse(Teasers::ownUpload('teaser-a', 'https://media.example.com/teaser/teaser-a/x.mp4', ''));
    }

    public function testOnlyVideoAndPictureUploads(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Teasers::uploadUrl('teaser-a', 'x.html', 'text/html');
    }
}
