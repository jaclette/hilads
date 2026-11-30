<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Invites.php';
require_once __DIR__ . '/../src/UserSignups.php';

/** A PDO that counts the statements it prepares (what reaches the database). */
final class CountingPdo extends PDO
{
    public int $statements = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements++;
        return parent::prepare($query, $options);
    }
}

/**
 * GET /auth/me's two writes: the device (Invites::recordDevice) and "last seen" (UserSignups::touch).
 * A device seen for the first time is recorded on that same request (the invite rules and the contest's
 * fraud signals read it at once); a known one is refreshed at most once a day; "last seen" sends nothing
 * when the session row says it was noted less than 5 minutes ago.
 */
final class AuthMeWritesTest extends TestCase
{
    private CountingPdo $pdo;
    private string $user;

    protected function setUp(): void
    {
        $this->pdo = new CountingPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                                                                       PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->pdo->exec("CREATE TABLE user_devices (user_id TEXT NOT NULL, install_id TEXT NOT NULL DEFAULT '', ip_hash TEXT NOT NULL DEFAULT '',
                          platform TEXT, first_seen TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, last_seen TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                          PRIMARY KEY (user_id, install_id, ip_hash))");
        $this->pdo->sqliteCreateFunction('now', static fn() => gmdate('Y-m-d H:i:s.u'), 0);
        Database::setInstance($this->pdo);
        $this->user = 'u' . bin2hex(random_bytes(15));
        $_SERVER['HTTP_X_INSTALL_ID'] = 'install-phone-1';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $_SERVER['HTTP_X_PLATFORM'] = 'ios';
    }

    protected function tearDown(): void
    {
        Database::reset();
        unset($_SERVER['HTTP_X_INSTALL_ID'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_PLATFORM']);
    }

    private function rows(): array
    {
        return $this->pdo->query("SELECT install_id, ip_hash FROM user_devices WHERE user_id = '{$this->user}' ORDER BY install_id, ip_hash")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testANewDeviceIsRecordedOnThatSameRequest(): void
    {
        $this->assertSame([], $this->rows());
        Invites::recordDevice($this->user);
        $this->assertCount(1, $this->rows(), 'written at once: the invite and fraud checks of this same session see it');
        $this->assertSame('install-phone-1', $this->rows()[0]['install_id']);
    }

    public function testAKnownDeviceIsNotWrittenAgainTheSameDay(): void
    {
        Invites::recordDevice($this->user);
        $before = $this->pdo->statements;
        Invites::recordDevice($this->user);
        Invites::recordDevice($this->user);
        $this->assertSame($before, $this->pdo->statements, 'no query for a device written in the last 24 h');
        $this->assertCount(1, $this->rows());
    }

    public function testAnotherInstallOnTheSameAccountIsRecordedAtOnce(): void
    {
        Invites::recordDevice($this->user);
        $_SERVER['HTTP_X_INSTALL_ID'] = 'install-tablet-2';           // a second phone, the same day
        Invites::recordDevice($this->user);
        $this->assertSame(['install-phone-1', 'install-tablet-2'], array_column($this->rows(), 'install_id'));
    }

    public function testTheSameDeviceOnANewNetworkIsRecordedAtOnce(): void
    {
        Invites::recordDevice($this->user);
        $_SERVER['REMOTE_ADDR'] = '198.51.100.9';                     // same phone, another network (same_network signal)
        Invites::recordDevice($this->user);
        $this->assertCount(2, $this->rows());
        $this->assertNotSame($this->rows()[0]['ip_hash'], $this->rows()[1]['ip_hash']);
    }

    public function testAKnownDeviceIsRefreshedOnceItsDayIsOver(): void
    {
        Invites::recordDevice($this->user);
        $key = 'user_device_seen_v1:' . hash('sha256', $this->user . '|install-phone-1|' . Invites::ipHash());
        Cache::forget($key);                                           // as after DEVICE_REFRESH_SECONDS
        $before = $this->pdo->statements;
        Invites::recordDevice($this->user);
        $this->assertSame($before + 1, $this->pdo->statements, 'one refresh of last_seen');
        $this->assertCount(1, $this->rows());
    }

    public function testLastSeenSendsNothingWhenTheSessionRowIsFresh(): void
    {
        $before = $this->pdo->statements;
        UserSignups::touch($this->user, null, ['id' => $this->user, 'last_seen_at' => gmdate('Y-m-d H:i:sP', time() - 60)]);
        $this->assertSame($before, $this->pdo->statements, 'noted 1 min ago: no query');
    }

    public function testLastSeenIsWrittenWhenOlderThanFiveMinutesOrWithACity(): void
    {
        $this->pdo->exec("CREATE TABLE users (id TEXT PRIMARY KEY, last_seen_at TEXT, last_seen_platform TEXT, last_seen_app_version TEXT,
                          last_seen_country TEXT, last_seen_city_id TEXT, current_city_id TEXT)");
        $log = ini_set('error_log', '/dev/null');   // SQLite can't run the Postgres casts: we only count what is sent
        $before = $this->pdo->statements;
        UserSignups::touch($this->user, null, ['id' => $this->user, 'last_seen_at' => gmdate('Y-m-d H:i:sP', time() - 400)]);
        $this->assertSame($before + 1, $this->pdo->statements, 'noted 6 min ago: the update is sent');
        UserSignups::touch($this->user, 'city_20', ['id' => $this->user, 'last_seen_at' => gmdate('Y-m-d H:i:sP', time() - 10)]);
        $this->assertSame($before + 2, $this->pdo->statements, 'a city change is always sent');
        UserSignups::touch($this->user, null, ['id' => 'someone-else', 'last_seen_at' => gmdate('Y-m-d H:i:sP')]);
        $this->assertSame($before + 3, $this->pdo->statements, "another user's row is never trusted");
        UserSignups::touch($this->user);
        $this->assertSame($before + 4, $this->pdo->statements, 'no row: as before');
        ini_set('error_log', (string) $log);
    }
}
