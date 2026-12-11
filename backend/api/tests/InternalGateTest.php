<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/InternalGate.php';

/** Security audit M3: /internal/* secrets in a header, never the URL; a separate scheduler secret; cleanup off. */
final class InternalGateTest extends TestCase
{
    private const MK = 'migration-key-1234';
    private const CT = 'cron-token-5678';

    public function testTheKeyInTheUrlNoLongerWorks(): void
    {
        $this->assertSame([403, 'Forbidden'], InternalGate::decide('/internal/run-migrations', [], ['key' => self::MK], self::MK, self::CT));
        $this->assertNull(InternalGate::decide('/internal/run-migrations', ['HTTP_X_INTERNAL_KEY' => self::MK], [], self::MK, self::CT));
        $this->assertSame([403, 'Forbidden'], InternalGate::decide('/internal/run-migrations', ['HTTP_X_INTERNAL_KEY' => 'wrong'], [], self::MK, self::CT));
    }

    public function testTheSchedulerHasItsOwnSecret(): void
    {
        $this->assertNull(InternalGate::decide('/internal/run-cron', ['HTTP_X_CRON_TOKEN' => self::CT], [], self::MK, self::CT));
        $this->assertNull(InternalGate::decide('/internal/daily-tick', ['HTTP_X_CRON_TOKEN' => self::CT], [], self::MK, self::CT));
        $this->assertSame([403, 'Forbidden'], InternalGate::decide('/internal/run-cron', [], ['key' => self::MK], self::MK, self::CT),
            'once CRON_TOKEN is set, the old URL key is refused');
        $this->assertSame([403, 'Forbidden'], InternalGate::decide('/internal/run-migrations', ['HTTP_X_CRON_TOKEN' => self::CT], [], self::MK, self::CT),
            'the scheduler\'s secret opens nothing else');
    }

    public function testTheSwitchOverWhileCronTokenIsNotSet(): void
    {
        $this->assertNull(InternalGate::decide('/internal/run-cron', [], ['key' => self::MK], self::MK, ''), 'the scheduler keeps running until it is moved to the header');
        $this->assertSame([403, 'Forbidden'], InternalGate::decide('/internal/backfill-thumbs', [], ['key' => self::MK], self::MK, ''), 'only the scheduler\'s routes');
    }

    public function testCleanupIsOffAndNothingWithoutSecrets(): void
    {
        $this->assertSame([410, 'Gone'], InternalGate::decide('/internal/cleanup', ['HTTP_X_INTERNAL_KEY' => self::MK], [], self::MK, self::CT));
        $this->assertSame([404, 'Not found'], InternalGate::decide('/internal/run-cron', [], [], '', ''));
        $this->assertFalse(InternalGate::concerns('/internal/promo/2026-11-30'));
        $this->assertFalse(InternalGate::concerns('/internal/worlds/2026-11-30.2'));
        $this->assertFalse(InternalGate::concerns('/internal/teaser/teaser-2026-12-11/assets'));
        $this->assertTrue(InternalGate::concerns('/internal/run-migrations'));
    }
}
