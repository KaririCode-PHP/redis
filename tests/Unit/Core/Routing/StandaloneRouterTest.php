<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Routing\StandaloneRouter;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The router of one node (SPEC-001 §7.1): every attempt goes to the
 * configured endpoint on the same connection, and no failure points
 * elsewhere, so `READONLY` surfaces (ADR-010).
 */
#[CoversClass(StandaloneRouter::class)]
final class StandaloneRouterTest extends TestCase
{
    private const string HANDSHAKE = "%3\r\n+server\r\n+redis\r\n+version\r\n+8.12.2\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    #[Test]
    public function sendsEveryAttemptToTheConfiguredNode(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n"]);
        $router = new StandaloneRouter(new ClientConfig(Endpoint::tcp('cache.internal', 6380)), static fn(): RecordedTransport => $transport);
        $connection = $router->primary(Deadline::in(1_000), new Attempt());
        self::assertNull($router->server(), 'nothing said before the first exchange');

        $connection->exchange([Command::of('PING')], Deadline::in(1_000));
        $router->failed(ReadOnlyReplicaException::byServer(new Diagnostics(node: 'cache.internal:6380', phase: Phase::Read, execution: Execution::Rejected)));

        self::assertSame($connection, $router->primary(Deadline::in(1_000), new Attempt(number: 2)));
        self::assertSame($connection, $router->reader(Deadline::in(1_000), new Attempt(preference: ReadPreference::PreferReplica)));
        self::assertSame('cache.internal:6380', $connection->node());
        self::assertSame('8.12.2', $router->server()?->version);
        self::assertFalse($router->canFindAnotherPrimary());

        $router->close();
        self::assertSame(ConnectionState::Closed, $connection->state());
    }
}
