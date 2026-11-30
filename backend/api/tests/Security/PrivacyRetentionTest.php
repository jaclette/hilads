<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit H7: the privacy policy promised IPs kept 30 days and personal data removed after an account is deleted;
 * the code kept both forever. Local stack only (E2E.php): accounts and messages made through the API, then the PHP
 * retention code run against the local database; nothing reaches storage (no R2 configuration in the test process).
 */
final class PrivacyRetentionTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        $u = parse_url(E2E::localDatabaseUrl());
        Database::setInstance(new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'], ltrim($u['path'], '/')),
            urldecode($u['user']), urldecode($u['pass']), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        foreach (['Cache', 'R2Uploader', 'ImageProcessor', 'Invites', 'AccountPurge', 'PrivacyRetention'] as $c) {
            require_once __DIR__ . '/../../src/' . $c . '.php';
        }
    }

    private function message(string $text, ?string $token = null): string
    {
        $h = E2E::hex();
        E2E::call('POST', '/api/v1/channels/1/messages', ['guestId' => E2E::hex(), 'nickname' => 'SecTest', 'content' => $text,
            'sessionId' => substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12)], $token);
        return (string) E2E::db("SELECT id FROM messages WHERE content = '{$text}'");
    }

    public function testRawIpsOlderThan30DaysBecomeFingerprints(): void
    {
        $old = $this->message('sec-ip-old-' . E2E::hex(3));
        $new = $this->message('sec-ip-new-' . E2E::hex(3));
        E2E::db("UPDATE messages SET ip_address = '198.51.100.23', ip_hash = NULL, created_at = now() - interval '40 days' WHERE id = '{$old}'");
        E2E::db("UPDATE messages SET ip_address = '198.51.100.24' WHERE id = '{$new}'");
        PrivacyRetention::scrubIps();
        $this->assertSame('', E2E::db("SELECT coalesce(ip_address, '') FROM messages WHERE id = '{$old}'"), 'the raw IP is gone after 30 days');
        $this->assertSame(Invites::ipHash('198.51.100.23'), E2E::db("SELECT ip_hash FROM messages WHERE id = '{$old}'"), 'only the salted fingerprint stays');
        $this->assertSame('198.51.100.24', E2E::db("SELECT ip_address FROM messages WHERE id = '{$new}'"), 'a recent one is kept (anti-abuse)');
    }

    public function testADeletedAccountIsReallyRemoved(): void
    {
        [$token, $user] = E2E::member();
        [$friendToken, $friend] = E2E::member();
        $id = $user['id'];
        [, $conv] = E2E::call('POST', '/api/v1/conversations/direct', ['targetUserId' => $friend['id']], $token);
        $convId = $conv['conversation']['id'] ?? $conv['id'] ?? $conv['conversationId'];
        E2E::call('POST', "/api/v1/conversations/{$convId}/messages", ['content' => 'my secret ' . E2E::hex(3)], $token);
        E2E::call('POST', "/api/v1/conversations/{$convId}/messages", ['content' => 'their reply'], $friendToken);
        $public = $this->message('sec-public-' . E2E::hex(3), $token);
        E2E::db("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status)
                 SELECT 'sp" . E2E::hex(7) . "', id, '{$id}', 'https://media.test/x.jpg', 'approved' FROM daily_challenges ORDER BY challenge_date DESC LIMIT 1");

        [$s] = E2E::call('DELETE', '/api/v1/auth/me', null, $token);
        $this->assertSame(200, $s);
        $this->assertSame('0', E2E::db("SELECT count(*) FROM daily_proofs WHERE user_id = '{$id}' AND moderation_status = 'approved'"),
            'its photos leave the app at once');

        // The nightly purge, once the grace period is over.
        E2E::db("UPDATE users SET deleted_at = now() - interval '8 days' WHERE id = '{$id}'");
        $this->assertSame([], AccountPurge::purge($id), 'every step done');
        $this->assertSame('|' . AccountPurge::NAME . '||true', E2E::db("SELECT coalesce(email, '') || '|' || display_name || '|' || coalesce(username, '') || '|' || (purged_at IS NOT NULL)::text FROM users WHERE id = '{$id}'"));
        $this->assertSame('0', E2E::db("SELECT count(*) FROM conversation_messages WHERE sender_id = '{$id}'"), 'its DMs are deleted');
        $this->assertSame('1', E2E::db("SELECT count(*) FROM conversation_messages WHERE conversation_id = '{$convId}'"), 'the other person keeps their own message');
        $this->assertSame(AccountPurge::NAME, E2E::db("SELECT nickname FROM messages WHERE id = '{$public}'"), 'public messages are anonymised');
        foreach (['user_sessions', 'user_devices', 'user_signups', 'user_guest_links', 'notifications'] as $t) {
            $this->assertSame('0', E2E::db("SELECT count(*) FROM {$t} WHERE user_id = '{$id}'"), $t);
        }
        $this->assertSame('0', E2E::db("SELECT count(*) FROM user_friends WHERE user_id = '{$id}' OR friend_id = '{$id}'"));
    }

    public function testFilesAreOnlyTheAccountsOwn(): void
    {
        [, $user] = E2E::member();
        [, $other] = E2E::member();
        $own = E2E::hex() . '.jpg';
        $legacyOwn = E2E::hex() . '.jpg';
        $shared = E2E::hex() . '.jpg';
        E2E::db("INSERT INTO uploads (filename, owner_user_id) VALUES ('{$own}', '{$user['id']}')");
        E2E::db("UPDATE users SET profile_photo_url = 'https://media.test/{$legacyOwn}' WHERE id = '{$user['id']}'");
        E2E::db("INSERT INTO daily_proofs (id, challenge_id, user_id, photo_url, moderation_status)
                 SELECT 'sp" . E2E::hex(7) . "', id, '{$user['id']}', 'https://media.test/{$shared}', 'removed' FROM daily_challenges ORDER BY challenge_date DESC LIMIT 1");
        E2E::db("UPDATE users SET profile_photo_url = 'https://media.test/{$shared}' WHERE id = '{$other['id']}'");
        $files = AccountPurge::ownFiles($user['id']);
        $this->assertContains($own, $files, 'an upload recorded as its own');
        $this->assertContains($legacyOwn, $files, 'an older file only it uses');
        $this->assertNotContains($shared, $files, 'never a file someone else still shows');
    }

    public function testTheNightlyJobIsOffUntilTurnedOn(): void
    {
        $before = PrivacyRetention::enabled();
        PrivacyRetention::setEnabled(false, 'test');
        $this->assertFalse(PrivacyRetention::enabled());
        PrivacyRetention::setEnabled(true, 'test');
        $this->assertTrue(PrivacyRetention::enabled());
        PrivacyRetention::setEnabled($before, 'test');
    }
}
