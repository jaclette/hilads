<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit H5: three made-up guest reports hid any photo, comment or message. Only distinct, established
 * accounts (Reports) now hide something automatically; reports are limited per IP too. Local stack only (E2E.php);
 * every row it changes is put back.
 */
final class ReportsAttackTest extends TestCase
{
    private ?string $proofId = null;

    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
        // The limiter's keys are hashed, and the local API sees every test from the same IP: start each test fresh
        // (the local stack's own table).
        E2E::db("DELETE FROM rate_limit_buckets");
    }

    protected function tearDown(): void
    {
        if ($this->proofId !== null) {
            E2E::db("DELETE FROM daily_proof_reports WHERE proof_id = '{$this->proofId}'");
            E2E::db("UPDATE daily_proofs SET moderation_status = 'approved', approved_at = coalesce(approved_at, now()) WHERE id = '{$this->proofId}'");
        }
        E2E::db("DELETE FROM rate_limit_buckets");
    }

    /** An established member (created 4 days ago): [token, user]. */
    private function established(): array
    {
        [$token, $user] = E2E::member();
        E2E::db("UPDATE users SET created_at = extract(epoch from now())::bigint - 4 * 86400 WHERE id = '{$user['id']}'");
        return [$token, $user];
    }

    private function approvedProof(): string
    {
        $this->proofId = E2E::db("SELECT id FROM daily_proofs WHERE moderation_status = 'approved' AND id ~ '^[a-f0-9]{16}$' ORDER BY created_at DESC LIMIT 1");
        $this->assertNotEmpty($this->proofId, 'the local stack needs one approved Daily photo');
        return $this->proofId;
    }

    public function testThreeGuestReportsNoLongerHideAPhoto(): void
    {
        $id = $this->approvedProof();
        for ($i = 0; $i < 3; $i++) {
            [$s] = E2E::call('POST', "/api/v1/daily/proofs/{$id}/report", ['guestId' => E2E::hex(), 'reasonCode' => 'spam']);
            $this->assertSame(201, $s, 'the report is still recorded');
        }
        $this->assertSame('approved', E2E::db("SELECT moderation_status FROM daily_proofs WHERE id = '{$id}'"), 'three guests no longer hide a photo');
    }

    public function testThreeNewAccountsDontHideItEither(): void
    {
        $id = $this->approvedProof();
        for ($i = 0; $i < 3; $i++) {
            [$token] = E2E::member();
            E2E::call('POST', "/api/v1/daily/proofs/{$id}/report", ['reasonCode' => 'spam'], $token);
        }
        $this->assertSame('approved', E2E::db("SELECT moderation_status FROM daily_proofs WHERE id = '{$id}'"), 'accounts made minutes ago don\'t count');
    }

    public function testThreeEstablishedAccountsStillHideIt(): void
    {
        $id = $this->approvedProof();
        for ($i = 0; $i < 3; $i++) {
            [$token] = $this->established();
            E2E::call('POST', "/api/v1/daily/proofs/{$id}/report", ['reasonCode' => 'spam'], $token);
        }
        $this->assertSame('pending', E2E::db("SELECT moderation_status FROM daily_proofs WHERE id = '{$id}'"), 'real reports still work');
    }

    public function testGuestReportsDontDeleteAChatMessage(): void
    {
        $h = E2E::hex();
        $text = 'sec-report-' . E2E::hex(3);
        E2E::call('POST', '/api/v1/channels/1/messages', ['guestId' => E2E::hex(), 'nickname' => 'SecTest', 'content' => $text,
            'sessionId' => substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12)]);
        $msgId = E2E::db("SELECT id FROM messages WHERE content = '{$text}'");
        for ($i = 0; $i < 3; $i++) {
            E2E::call('POST', "/api/v1/messages/{$msgId}/report", ['guestId' => E2E::hex(), 'reasonCode' => 'spam']);
        }
        $this->assertSame('', E2E::db("SELECT coalesce(deleted_at::text, '') FROM messages WHERE id = '{$msgId}'"), 'three guests no longer delete a message');
        for ($i = 0; $i < 3; $i++) {
            [$token] = $this->established();
            E2E::call('POST', "/api/v1/messages/{$msgId}/report", ['reasonCode' => 'spam'], $token);
        }
        $this->assertNotSame('', E2E::db("SELECT coalesce(deleted_at::text, '') FROM messages WHERE id = '{$msgId}'"), 'three established accounts still hide it');
    }

    public function testReportsAreLimitedPerIp(): void
    {
        $id = $this->approvedProof();
        $statuses = [];
        for ($i = 0; $i < 22; $i++) {
            [$statuses[]] = E2E::call('POST', "/api/v1/daily/proofs/{$id}/report", ['guestId' => E2E::hex(), 'reasonCode' => 'spam']);
        }
        $this->assertContains(429, $statuses, 'a script changing its guest id each time is stopped by the IP limit');
    }
}
