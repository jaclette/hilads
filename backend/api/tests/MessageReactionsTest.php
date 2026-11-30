<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/MessageRepository.php';

/**
 * MessageRepository::attachReactions: every message of the window gets its own reactions, and
 * "self" is true only where the viewer reacted. The viewer's ? sit in the SELECT (BOOL_OR), before
 * the IN (...) list, so the parameters must follow that order.
 */
final class MessageReactionsTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                                                             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        // Postgres' BOOL_OR, for SQLite.
        $step = static fn($ctx, $row, $value) => (bool) $ctx || (bool) $value;
        $done = static fn($ctx, $rows) => (int) (bool) $ctx;
        if ($this->pdo instanceof \Pdo\Sqlite) {
            $this->pdo->createAggregate('BOOL_OR', $step, $done, 1);
        } else {
            $this->pdo->sqliteCreateAggregate('BOOL_OR', $step, $done, 1);
        }
        foreach (['message_reactions', 'conversation_message_reactions'] as $table) {
            $this->pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, message_id TEXT NOT NULL,
                              guest_id TEXT, user_id TEXT, emoji TEXT NOT NULL, created_at TEXT NOT NULL)");
        }
        Database::setInstance($this->pdo);
    }

    protected function tearDown(): void
    {
        Database::reset();
    }

    private function react(string $messageId, ?string $userId, ?string $guestId, string $emoji, int $at,
                           string $table = 'message_reactions'): void
    {
        $this->pdo->prepare("INSERT INTO {$table} (message_id, user_id, guest_id, emoji, created_at) VALUES (?, ?, ?, ?, ?)")
            ->execute([$messageId, $userId, $guestId, $emoji, sprintf('2026-11-30 10:%02d:00', $at)]);
    }

    /** m1 ❤️ by the viewer and by bob, m2 🔥 by bob, m3 😂 by a guest, m4 nothing. */
    private function seed(string $table = 'message_reactions'): void
    {
        $this->react('m1', 'viewer', null, '❤️', 1, $table);
        $this->react('m1', 'bob', null, '❤️', 2, $table);
        $this->react('m2', 'bob', null, '🔥', 3, $table);
        $this->react('m3', null, 'guest-1', '😂', 4, $table);
    }

    private function window(): array
    {
        return [['id' => 'm1'], ['id' => 'm2'], ['id' => 'm3'], ['id' => 'm4']];
    }

    private static function byId(array $messages): array
    {
        return array_column($messages, 'reactions', 'id');
    }

    public function testARegisteredViewerSeesEveryMessagesReactionsAndOnlyTheirOwnAsSelf(): void
    {
        $this->seed();
        $messages = $this->window();
        MessageRepository::attachReactions($messages, null, 'viewer');

        $this->assertSame([
            'm1' => [['emoji' => '❤️', 'count' => 2, 'self' => true]],
            'm2' => [['emoji' => '🔥', 'count' => 1, 'self' => false]],
            'm3' => [['emoji' => '😂', 'count' => 1, 'self' => false]],
            'm4' => [],
        ], self::byId($messages));
    }

    public function testAGuestViewerIsMatchedOnTheirGuestId(): void
    {
        $this->seed();
        $messages = $this->window();
        MessageRepository::attachReactions($messages, 'guest-1', null);

        $this->assertSame([
            'm1' => [['emoji' => '❤️', 'count' => 2, 'self' => false]],
            'm2' => [['emoji' => '🔥', 'count' => 1, 'self' => false]],
            'm3' => [['emoji' => '😂', 'count' => 1, 'self' => true]],
            'm4' => [],
        ], self::byId($messages));
    }

    /** A member who still carries a guest id: both ids bound, each in its place. */
    public function testAViewerWithBothIds(): void
    {
        $this->seed();
        $messages = $this->window();
        MessageRepository::attachReactions($messages, 'guest-1', 'viewer');

        $this->assertSame([true, false, true], [
            self::byId($messages)['m1'][0]['self'], self::byId($messages)['m2'][0]['self'], self::byId($messages)['m3'][0]['self'],
        ]);
        $this->assertSame([2, 1, 1], [
            self::byId($messages)['m1'][0]['count'], self::byId($messages)['m2'][0]['count'], self::byId($messages)['m3'][0]['count'],
        ]);
    }

    public function testNoViewerSeesTheReactionsWithNoSelf(): void
    {
        $this->seed();
        $messages = $this->window();
        MessageRepository::attachReactions($messages, null, null);

        $this->assertSame([
            'm1' => [['emoji' => '❤️', 'count' => 2, 'self' => false]],
            'm2' => [['emoji' => '🔥', 'count' => 1, 'self' => false]],
            'm3' => [['emoji' => '😂', 'count' => 1, 'self' => false]],
            'm4' => [],
        ], self::byId($messages));
    }

    /** Private messages read the other table, with the same rules. */
    public function testPrivateMessagesUseTheirOwnTable(): void
    {
        $this->seed('conversation_message_reactions');
        $messages = $this->window();
        MessageRepository::attachReactions($messages, null, 'viewer', 'conversation_message_reactions');

        $this->assertSame([
            'm1' => [['emoji' => '❤️', 'count' => 2, 'self' => true]],
            'm2' => [['emoji' => '🔥', 'count' => 1, 'self' => false]],
            'm3' => [['emoji' => '😂', 'count' => 1, 'self' => false]],
            'm4' => [],
        ], self::byId($messages));
    }
}
