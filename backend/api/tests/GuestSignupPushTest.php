<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class GuestSignupPushTest extends TestCase
{
    public function testLanguageFromTokenLocale(): void
    {
        $this->assertSame('en', GuestSignupPush::lang(null));
        $this->assertSame('fr', GuestSignupPush::lang('fr-FR'));
        $this->assertSame('pt-br', GuestSignupPush::lang('pt-BR'));
        $this->assertSame('pt-pt', GuestSignupPush::lang('pt_PT'));
        $this->assertSame('zh-hant', GuestSignupPush::lang('zh-TW'));
        $this->assertSame('zh-hans', GuestSignupPush::lang('zh-Hans-CN'));
        $this->assertSame('fil', GuestSignupPush::lang('tl'));
        $this->assertSame('en', GuestSignupPush::lang('xx'));
    }

    public function testTextNamesTheDeadlineAndPoints(): void
    {
        [$t, $b] = GuestSignupPush::text('en');
        $this->assertSame('Your guess is waiting', $t);
        $this->assertSame('Create your account before January 1 and start with 10 points.', $b);
        [, $fr] = GuestSignupPush::text('fr');
        $this->assertStringContainsString('10 points', $fr);
    }

    public function testClosesJanuaryFirst1400Utc(): void
    {
        $this->assertTrue(GuestSignupPush::open((int) strtotime('2027-01-01T13:59:59Z')));
        $this->assertFalse(GuestSignupPush::open((int) strtotime('2027-01-01T14:00:00Z')));
    }
}
