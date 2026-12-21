<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PhotoRemovedNotifyTest extends TestCase
{
    public function testEveryLocaleHasEveryKeyAndReason(): void
    {
        $cat = PhotoRemovedNotify::catalog();
        $this->assertCount(19, $cat);
        foreach ($cat as $loc => $t) {
            foreach (['title', 'body', 'body_closed'] as $k) {
                $this->assertNotSame('', trim((string) ($t[$k] ?? '')), "$loc.$k");
            }
            $this->assertStringContainsString('{reason}', $t['body'], $loc);
            $this->assertStringContainsString('{reason}', $t['body_closed'], $loc);
            $this->assertSame(array_keys(PhotoRemovedNotify::REASONS), array_keys($t['reasons']), $loc);
        }
    }

    public function testText(): void
    {
        [$title, $body] = PhotoRemovedNotify::text('en', 'nudity', true);
        $this->assertSame('Your photo was removed', $title);
        $this->assertSame('Reason: Nudity or sexual content. You can post a new one today.', $body);
        $this->assertSame('Reason: Other.', PhotoRemovedNotify::text('xx', 'other', false)[1]);
        $this->assertTrue(PhotoRemovedNotify::isReason('not_own'));
        $this->assertFalse(PhotoRemovedNotify::isReason('spam'));
    }

    public function testDeepLink(): void
    {
        require_once __DIR__ . '/../src/NotificationCategory.php';
        $this->assertSame('/photo-rules?source=notification', NotificationCategory::deepLink('daily_photo_removed', ['proofId' => 'x']));
    }
}
