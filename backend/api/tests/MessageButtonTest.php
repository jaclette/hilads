<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MessageButtonTest extends TestCase
{
    public function testMakeKeepsOnlyKnownDestinations(): void
    {
        $this->assertSame(['dest' => 'today'], MessageButton::make('today'));
        $this->assertNull(MessageButton::make('https://evil.example'));
        $this->assertNull(MessageButton::make('photo_view'));                    // a photo needs its id
        $this->assertSame(['dest' => 'photo_view', 'proofId' => 'abc123def'], MessageButton::make('photo_view', 'abc123def'));
        $this->assertNull(MessageButton::make('photo_view', '"><script>'));
        $this->assertSame(['dest' => 'winner_form', 'rightId' => 'r1'], MessageButton::make('winner_form', null, 'r1'));
    }

    public function testWelcomeDefaultButtons(): void
    {
        $s = ['buttons' => []];
        $this->assertSame('today', Welcome::buttonDest($s, 'nophoto'));
        $this->assertSame('profile_photo', Welcome::buttonDest($s, 'posted'));
        $this->assertSame('reply', Welcome::buttonDest($s, 'posted_face'));
        $this->assertSame('', Welcome::buttonDest(['buttons' => ['posted_face' => '']], 'posted_face'));
        $this->assertSame('', Welcome::buttonDest(['buttons' => ['nophoto' => 'nope']], 'nophoto'));
    }

    public function testOptionsListEveryDestination(): void
    {
        $h = MessageButton::options(MessageButton::HILADS_DESTS, 'trip');
        $this->assertStringContainsString('value="trip" selected', $h);
        $this->assertStringNotContainsString('value="reply"', $h);
    }
}
