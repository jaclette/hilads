<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The review, demo and test accounts never reach a real player (owner, 2026-12-26). */
final class HiddenAccountsTest extends TestCase
{
    protected function tearDown(): void
    {
        HiddenAccounts::setForTest(null);
    }

    public function testVisibility(): void
    {
        HiddenAccounts::setForTest(['aa11', 'bb22']);
        $this->assertTrue(HiddenAccounts::is('aa11'));
        $this->assertFalse(HiddenAccounts::is('cc33'));
        $this->assertFalse(HiddenAccounts::is(null));
        // A real player never sees a hidden account; the hidden account sees itself and the other hidden ones.
        $this->assertFalse(HiddenAccounts::visibleTo('aa11', 'cc33'));
        $this->assertFalse(HiddenAccounts::visibleTo('aa11', null));
        $this->assertTrue(HiddenAccounts::visibleTo('aa11', 'aa11'));
        $this->assertTrue(HiddenAccounts::visibleTo('aa11', 'bb22'));
        $this->assertTrue(HiddenAccounts::visibleTo('cc33', 'cc33'));
    }

    public function testActorAndSql(): void
    {
        HiddenAccounts::setForTest(['aa11']);
        $this->assertSame('aa11', HiddenAccounts::actorOf(['viewerId' => 'aa11', 'viewerName' => 'x']));
        $this->assertSame('aa11', HiddenAccounts::actorOf(['senderUserId' => 'aa11']));
        $this->assertNull(HiddenAccounts::actorOf(['date' => '2026-12-26']));
        $this->assertSame(" AND NOT coalesce(u.id = ANY('{\"aa11\"}'::text[]), false)", HiddenAccounts::sqlNot('u.id', 'cc33'));
        $this->assertSame('', HiddenAccounts::sqlNot('u.id', 'aa11'));
        $this->assertSame(['x', 'aa11'], HiddenAccounts::withHidden(['x'], 'cc33'));
        $this->assertSame(['x'], HiddenAccounts::withHidden(['x'], 'aa11'));
        HiddenAccounts::setForTest([]);
        $this->assertSame('', HiddenAccounts::sqlNot('u.id', 'cc33'));
    }

    public function testNoNotificationFromAHiddenActorToARealPlayer(): void
    {
        HiddenAccounts::setForTest(['aa11']);
        $this->assertSame([], NotificationRepository::createUnchecked('cc33', 'profile_view', 'aa11 checked your profile', null,
            ['viewerId' => 'aa11', 'senderUserId' => 'aa11']));
    }
}
