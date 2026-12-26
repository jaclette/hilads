<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PhotoReactionsTest extends TestCase
{
    public function testOnlyTheThreeButtonEmojisAloneConvert(): void
    {
        $this->assertTrue(PhotoReactions::isButtonComment('🔥', false));
        $this->assertTrue(PhotoReactions::isButtonComment(' 😂 ', false));
        $this->assertFalse(PhotoReactions::isButtonComment('🔥🔥', false));       // typed by hand: stays a comment
        $this->assertFalse(PhotoReactions::isButtonComment('😍 wow', false));
        $this->assertFalse(PhotoReactions::isButtonComment('🙌', false));
        $this->assertFalse(PhotoReactions::isButtonComment('🔥', true));         // a reply stays a comment
    }
}
