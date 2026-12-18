<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Tests\Support\ServerConnection;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use PHPUnit\Framework\TestCase;

/**
 * Runs a suite against the server REDIS_ENDPOINT or VALKEY_ENDPOINT names
 * (`tcp://127.0.0.1:6379`, `unix:///tmp/redis.sock`), or the Sentinel
 * group REDIS_SENTINEL_DSN or VALKEY_SENTINEL_DSN names
 * (`redis+sentinel://127.0.0.1:26381,127.0.0.1:26382/redis-group`, which
 * tools/sentinel/group.sh starts), and skips, naming the variable, when it
 * is not set. The server answers what the specification only describes:
 * it is the final source of truth (ADR-001, ADR-025).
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

    /** The endpoint of a family's server, or a skipped test when the family has none. */
    final protected static function endpoint(ServerFamily $family): Endpoint
    {
        return self::endpointNamed(self::endpointVariable($family));
    }

    /**
     * The TLS port REDIS_TLS_ENDPOINT names and the certificate authority
     * REDIS_TLS_CA names (tools/tls/certificates.sh), or a skipped test.
     *
     * @return array{Endpoint, string}
     */
    final protected static function tlsEndpoint(): array
    {
        $authority = getenv('REDIS_TLS_CA');
        if (!is_string($authority) || !is_file($authority)) {
            self::markTestSkipped('REDIS_TLS_CA names no certificate authority file.');
        }

        return [self::endpointNamed('REDIS_TLS_ENDPOINT'), $authority];
    }

    /** `tcp://host:port`, `host:port` or `unix:///path`, read from an environment variable. */
    private static function endpointNamed(string $variable): Endpoint
    {
        $value = getenv($variable);
        if (!is_string($value) || $value === '') {
            self::markTestSkipped($variable . ' names no server.');
        }

        if (str_starts_with($value, 'unix://')) {
            return Endpoint::unix(substr($value, strlen('unix://')));
        }

        if (preg_match('/\A(?:tcp:\/\/)?(\[[^\]]+\]|[^:]+):(\d+)\z/', $value, $parts) !== 1) {
            self::fail($variable . ' is not tcp://host:port or unix:///path.');
        }

        return Endpoint::tcp(trim($parts[1], '[]'), (int) $parts[2]);
    }

    /** The Sentinel DSN of a family's group, or a skipped test when the family has none. */
    final protected static function sentinelDsn(ServerFamily $family): string
    {
        $variable = $family === ServerFamily::Valkey ? 'VALKEY_SENTINEL_DSN' : 'REDIS_SENTINEL_DSN';
        $value = getenv($variable);
        if (!is_string($value) || $value === '') {
            self::markTestSkipped($variable . ' names no Sentinel group.');
        }

        return $value;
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
