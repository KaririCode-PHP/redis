<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Tests\Support\ServerConnection;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use PHPUnit\Framework\TestCase;

/**
 * Runs a suite against the server REDIS_ENDPOINT or VALKEY_ENDPOINT names
 * (`tcp://127.0.0.1:6379`, `unix:///tmp/redis.sock`), and skips, naming
 * the variable, when it is not set. The server answers what the
 * specification only describes: it is the final source of truth
 * (ADR-001, ADR-025).
 */
abstract class ServerTestCase extends TestCase
{
    /** @var list<ServerConnection> */
    private array $connections = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];
    }

    /** The variable that names the server of a family. */
    final protected static function endpointVariable(ServerFamily $family): string
    {
        return $family === ServerFamily::Valkey ? 'VALKEY_ENDPOINT' : 'REDIS_ENDPOINT';
    }

    /** A connection speaking RESP2 or RESP3, or a skipped test when the family has no server. */
    final protected function connect(ServerFamily $family, int $protocol = 3): ServerConnection
    {
        $endpoint = getenv(self::endpointVariable($family));
        if (!is_string($endpoint) || $endpoint === '') {
            self::markTestSkipped(self::endpointVariable($family) . ' names no ' . $family->name . ' server.');
        }

        $connection = ServerConnection::open($endpoint);
        $this->connections[] = $connection;
        $hello = $connection->call('HELLO', $protocol);
        self::assertNotInstanceOf(ErrorReply::class, $hello, 'HELLO is answered');
        $server = match (true) {
            $hello instanceof Map => $hello->get('server'),
            is_array($hello) => $hello[1] ?? null,
            default => null,
        };
        self::assertIsString($server);
        if (ServerFamily::fromHello($server) !== $family) {
            self::fail(sprintf('%s names a %s server.', self::endpointVariable($family), $server));
        }

        return $connection;
    }

    /** The server version, from the `HELLO` reply. */
    final protected static function version(ServerConnection $connection): string
    {
        $hello = $connection->call('HELLO', 3);
        self::assertInstanceOf(Map::class, $hello);
        $version = $hello->get('version');
        self::assertIsString($version);

        return $version;
    }
}
