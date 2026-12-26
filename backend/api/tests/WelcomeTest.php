<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class WelcomeTest extends TestCase
{
    public function testTemplateFromWhatThePlayerDid(): void
    {
        $this->assertSame('nophoto', Welcome::template(false, false));
        $this->assertSame('nophoto', Welcome::template(false, true));
        $this->assertSame('posted', Welcome::template(true, false));
        $this->assertSame('posted_face', Welcome::template(true, true));
    }

    public function testButtons(): void
    {
        $this->assertSame(['challenge', 'btn_challenge'], Welcome::button('nophoto'));
        $this->assertSame(['profile', 'btn_profile'], Welcome::button('posted'));
        $this->assertNull(Welcome::button('posted_face'));   // already has a face: nothing to add
    }

    public function testRenderWithAndWithoutCity(): void
    {
        $t = Welcome::DEFAULTS['nophoto'];
        $this->assertSame("Hey Sam, welcome! I'm Jacques, I made Hilads to discover how people live around the world. Today's challenge is \"Your table\". I'd love to see how it looks in Lisbon. One photo and you're in.",
            Welcome::render($t, 'Sam', 'Your table', 'Lisbon'));
        $this->assertSame("Hey Sam, welcome! I'm Jacques, I made Hilads to discover how people live around the world. Today's challenge is \"Your table\". I'd love to see how it looks. One photo and you're in.",
            Welcome::render($t, 'Sam', 'Your table', ''));
        $this->assertStringEndsWith('so people know who is saying hi.', Welcome::render(Welcome::DEFAULTS['posted'], 'Sam', '', ''));
        $this->assertStringEndsWith('who is saying hi from Hanoi.', Welcome::render(Welcome::DEFAULTS['posted'], 'Sam', '', 'Hanoi'));
        $this->assertSame("J'ai hâte de voir à quoi ça ressemble.", Welcome::render("J'ai hâte de voir à quoi ça ressemble[ à {city}].", 'Sam', '', ''));
        $this->assertSame('Salut Sam, bienvenue !', Welcome::render('Salut {name}, bienvenue !', 'Sam', '', ''));   // French spacing kept
    }

    public function testTranslationKeepsPlaceholders(): void
    {
        $en = Welcome::DEFAULTS['nophoto'];
        $this->assertTrue(Welcome::validTranslation($en, 'Salut {name} ! Le défi : « {challenge} ». À voir[ à {city}].'));
        $this->assertFalse(Welcome::validTranslation($en, 'Salut {name} ! Le défi : « {challenge} ». À voir à {city}.'));   // brackets lost
        $this->assertFalse(Welcome::validTranslation($en, 'Salut ! Le défi : « {challenge} ». À voir[ à {city}].'));        // {name} lost
        $this->assertTrue(Welcome::validTranslation(Welcome::DEFAULTS['btn_profile'], 'Modifier mon profil'));
        $this->assertFalse(Welcome::validTranslation(Welcome::DEFAULTS['btn_profile'], '  '));
    }

    public function testTiming(): void
    {
        $c = 1_000_000;
        $this->assertSame('wait', Welcome::timing($c + 19 * 60, $c, null, false));          // before 20 minutes
        $this->assertSame('send', Welcome::timing($c + 20 * 60, $c, null, false));
        $this->assertSame('send', Welcome::timing($c + 21 * 60, $c, $c + 21 * 60, true));   // in the app, photo done
        $this->assertSame('wait', Welcome::timing($c + 21 * 60, $c, $c + 20 * 60, false));  // in the app, no photo yet
        $this->assertSame('send', Welcome::timing($c + 24 * 60, $c, $c + 20 * 60, false));  // 4 quiet minutes
        $this->assertSame('late', Welcome::timing($c + 80 * 60, $c, $c + 79 * 60, false));  // at the latest
    }

    public function testGroup(): void
    {
        $this->assertSame('send', Welcome::group(100, 200, 1));
        $this->assertSame('hold', Welcome::group(100, 200, 0));
        $this->assertSame('send', Welcome::group(300, 200, 0));   // the test is over
        $this->assertSame('send', Welcome::group(300, null, 0));
    }

    public function testRateFrom20(): void
    {
        $this->assertNull(Welcome::rate(5, 19)[2]);
        $this->assertSame(0.25, Welcome::rate(5, 20)[2]);
    }
}
