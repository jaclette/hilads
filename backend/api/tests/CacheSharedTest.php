<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Cache.php';

/**
 * Cache::rememberShared: one rebuild at a time per key, the stale copy served meanwhile; set() replaces
 * the file in one step (no half-written file for a reader).
 */
final class CacheSharedTest extends TestCase
{
    private string $key;

    protected function setUp(): void
    {
        $this->key = 'cache_shared_test_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        Cache::forget($this->key);
        @unlink($this->file() . '.lock');
    }

    private function file(): string
    {
        return sys_get_temp_dir() . '/hilads_cache_' . md5($this->key);
    }

    /** Store a copy that expired $ago seconds ago. */
    private function stale(array $value, int $ago = 5): void
    {
        file_put_contents($this->file(), serialize(['e' => time() - $ago, 'v' => $value]));
    }

    public function testAFreshCopyIsServedWithoutRebuilding(): void
    {
        Cache::set($this->key, ['v' => 1], 60);
        $calls = 0;
        $this->assertSame(['v' => 1], Cache::rememberShared($this->key, 60, function () use (&$calls) { $calls++; return ['v' => 2]; }));
        $this->assertSame(0, $calls);
    }

    public function testAnExpiredCopyIsRebuiltByTheRequestThatGetsTheLock(): void
    {
        $this->stale(['v' => 'old']);
        $calls = 0;
        $this->assertSame(['v' => 'new'], Cache::rememberShared($this->key, 60, function () use (&$calls) { $calls++; return ['v' => 'new']; }));
        $this->assertSame(1, $calls);
        $this->assertSame(['v' => 'new'], Cache::get($this->key), 'stored for the next requests');
    }

    public function testWhileAnotherRequestRebuildsTheStaleCopyIsServed(): void
    {
        $this->stale(['v' => 'old']);
        $other = fopen($this->file() . '.lock', 'c');           // another request holds the rebuild lock
        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));
        try {
            $calls = 0;
            $got = Cache::rememberShared($this->key, 60, function () use (&$calls) { $calls++; return ['v' => 'new']; });
            $this->assertSame(['v' => 'old'], $got, 'the stale copy, no second rebuild');
            $this->assertSame(0, $calls);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
    }

    public function testNothingCachedRunsTheProducerOnceAndStoresIt(): void
    {
        $calls = 0;
        $this->assertSame(['v' => 1], Cache::rememberShared($this->key, 60, function () use (&$calls) { $calls++; return ['v' => 1]; }));
        $this->assertSame(['v' => 1], Cache::rememberShared($this->key, 60, function () use (&$calls) { $calls++; return ['v' => 2]; }));
        $this->assertSame(1, $calls);
    }

    public function testANullResultIsNotCached(): void
    {
        $this->assertNull(Cache::rememberShared($this->key, 60, fn() => null));
        $this->assertNull(Cache::get($this->key));
    }

    public function testAFailedRebuildReleasesTheLockAndKeepsTheStaleCopy(): void
    {
        $this->stale(['v' => 'old']);
        try {
            Cache::rememberShared($this->key, 60, function () { throw new RuntimeException('db down'); });
            $this->fail('the error reaches the caller');
        } catch (RuntimeException) {
        }
        $probe = fopen($this->file() . '.lock', 'c');
        $this->assertTrue(flock($probe, LOCK_EX | LOCK_NB), 'the lock was released');
        flock($probe, LOCK_UN);
        fclose($probe);
        $this->assertSame(['v' => 'ok'], Cache::rememberShared($this->key, 60, fn() => ['v' => 'ok']), 'the next request rebuilds');
    }

    public function testSetLeavesNoTemporaryFileBehind(): void
    {
        Cache::set($this->key, ['v' => 1], 60);
        Cache::set($this->key, ['v' => 2], 60);
        $this->assertSame(['v' => 2], Cache::get($this->key));
        $this->assertSame([], glob($this->file() . '.*.*') ?: []);
    }
}
