<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Who reacted to a chat message (2026-12-23): the emoji order of the summary and of each row. */
final class MessageReactorsTest extends TestCase
{
    public function testEmojisFollowThePillOrder(): void
    {
        $this->assertSame(['❤️', '👍', '😂', '😮', '🔥'], MessageReactors::sortEmojis(['🔥', '😂', '❤️', '😮', '👍']));
    }

    public function testUnknownEmojisComeLast(): void
    {
        $this->assertSame(['❤️', '🔥', '🎉'], MessageReactors::sortEmojis(['🎉', '🔥', '❤️']));
    }

    public function testRouteIsRegisteredAndRateLimited(): void
    {
        $routes = (string) file_get_contents(__DIR__ . '/../routes/api.php');
        $this->assertStringContainsString("'/api/v1/reactions/{kind}/{messageId}'", $routes);
        $at = strpos($routes, "'/api/v1/reactions/{kind}/{messageId}'");
        $this->assertStringContainsString("enforceRateLimit('message_reactors'", substr($routes, $at, 800));
    }
}
