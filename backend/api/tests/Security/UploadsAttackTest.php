<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit H4: a post may only reference an upload of its author's own, and a file is deleted from storage only
 * by its owner. Local stack only (E2E.php). No file is sent to storage: the uploads are rows written straight into the
 * local database (what POST /uploads records), the posts only check the URL.
 */
final class UploadsAttackTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    private function upload(?string $userId, ?string $guestPublicId = null): string
    {
        $f = E2E::hex() . '.jpg';
        E2E::db("INSERT INTO uploads (filename, owner_user_id, owner_guest_id) VALUES ('{$f}', "
            . ($userId ? "'{$userId}'" : 'NULL') . ', ' . ($guestPublicId ? "'{$guestPublicId}'" : 'NULL') . ')');
        return $f;
    }

    /** Local stack: R2_PUBLIC_URL is empty, so an upload's URL is "/<name>". */
    private function postImage(string $file, ?string $token = null, ?string $guestKey = null): int
    {
        $h = E2E::hex();
        $session = substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
        [$s] = E2E::call('POST', '/api/v1/channels/1/messages', ['guestId' => $guestKey ?? E2E::hex(), 'nickname' => 'SecTest',
            'type' => 'image', 'imageUrl' => '/' . $file, 'sessionId' => $session], $token);
        return $s;
    }

    public function testCannotPostSomeoneElsesUpload(): void
    {
        [$victimToken, $victim] = E2E::member();
        [$attackerToken] = E2E::member();
        $f = $this->upload($victim['id']);
        $this->assertSame(400, $this->postImage($f, $attackerToken), 'another member\'s photo is refused');
        $this->assertSame(400, $this->postImage($f), 'and so for a guest');
        $this->assertLessThan(300, $this->postImage($f, $victimToken), 'the owner can post it');
    }

    public function testAnOwnerlessUploadBelongsToItsFirstPost(): void
    {
        $f = $this->upload(null);
        $first = E2E::hex();
        $this->assertLessThan(300, $this->postImage($f, null, $first));
        $this->assertSame(400, $this->postImage($f, null, E2E::hex()), 'once used, nobody else can');
        $this->assertLessThan(300, $this->postImage($f, null, $first), 'its first poster still can');
    }

    public function testAFileFromBeforeUploadsWereRecordedCannotBeReused(): void
    {
        [$token] = E2E::member();
        $this->assertSame(400, $this->postImage(E2E::hex() . '.jpg', $token));
    }

    public function testAvatarMustBeTheMembersOwnUpload(): void
    {
        [, $victim] = E2E::member();
        [$token] = E2E::member();
        $f = $this->upload($victim['id']);
        [$s] = E2E::call('PUT', '/api/v1/profile', ['profile_photo_url' => '/' . $f], $token);
        $this->assertSame(422, $s);
        [$s] = E2E::call('PUT', '/api/v1/profile', ['profile_photo_url' => '/' . $this->upload(null)], $token);
        $this->assertLessThan(300, $s, 'a fresh upload of its own is fine');
    }

    /** Daily photos (the delete attack): the PHP code against the local database, with a made-up media URL. */
    public function testDailyProofReferencesAndDeletions(): void
    {
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        putenv('R2_PUBLIC_URL=https://media.test');
        foreach (['R2Uploader', 'Uploads', 'DailyProofRepository'] as $c) {
            require_once __DIR__ . '/../../src/' . $c . '.php';
        }
        [, $victim] = E2E::member();
        [, $attacker] = E2E::member();
        $victimFile = $this->upload($victim['id']);
        $mine = $this->upload($attacker['id']);
        $url = static fn(string $f) => 'https://media.test/' . $f;
        $caller = ['user' => $attacker['id'], 'guest' => null];
        [, $err] = DailyProofRepository::validateInput(['photoUrl' => $url($victimFile)], true, $caller);
        $this->assertSame('invalid_photo', $err, 'a proof can\'t point at someone else\'s photo');
        [, $err] = DailyProofRepository::validateInput(['photoUrl' => $url($mine)], true, $caller);
        $this->assertNull($err);
        [, $err] = DailyProofRepository::validateInput(['photoUrl' => $url($victimFile)], true, $caller, [$url($victimFile)]);
        $this->assertNull($err, 'an edit keeping the proof\'s current photo is fine');
        // Deleting: the owner only; a file from before (no row) only when nothing else uses it.
        $this->assertFalse(Uploads::mayDelete($victimFile, $attacker['id'], null));
        $this->assertTrue(Uploads::mayDelete($victimFile, $victim['id'], null));
        $legacy = E2E::hex() . '.jpg';
        $this->assertTrue(Uploads::mayDelete($legacy, $attacker['id'], null));
        E2E::db("UPDATE users SET profile_photo_url = 'https://media.test/{$legacy}' WHERE id = '{$victim['id']}'");
        $this->assertFalse(Uploads::mayDelete($legacy, $attacker['id'], null), 'still someone\'s avatar: kept');
    }
}
