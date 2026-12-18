<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\Timeouts;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\StreamTransport;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\HostUnresolvedException;
use KaririCode\Redis\Exception\ReadTimedOutException;
use KaririCode\Redis\Tests\Support\AbandonedExchange;
use KaririCode\Redis\Tests\Support\Fork;
use KaririCode\Redis\Tests\Support\LocalServer;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Frame;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The connection over the stream transport, against the real servers and a
 * local listener (ADR-008, SPEC-001 §6): batches answered in order, the
 * failures of §15 with their codes and diagnostics, and a socket inherited
 * across `fork()` left to the process that opened it.
 */
#[CoversClass(Connection::class)]
final class ConnectionTest extends ServerTestCase
{
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function answersABatchInOrder(ServerFamily $family): void
    {
        $connection = self::connection(self::endpoint($family));
        $key = 'kariricode:connection:' . bin2hex(random_bytes(6));

        $replies = $connection->exchange([
            Command::of('SET', $key, "a\r\nb"),
            Command::of('GET', $key),
            Command::of('DEL', $key),
        ], Deadline::in(5_000));

        self::assertSame(['OK', "a\r\nb", 1], array_map(static fn(Frame $reply): mixed => $reply->value, $replies));
        self::assertSame(ConnectionState::Ready, $connection->state());
        $connection->close();
    }

    /** Scenario S01: a reply that takes longer than the read budget fails at the budget, and the connection is discarded. */
    #[Test]
    public function failsAReadThatOutlastsItsBudget(): void
    {
        $connection = self::connection(self::endpoint(ServerFamily::Redis), readMs: 150);
        $connection->open(Deadline::in(5_000));
        $start = hrtime(true);

        try {
            $connection->exchange([Command::of('DEBUG', 'SLEEP', '0.4')], Deadline::in(5_000));
            self::fail('the read did not time out');
        } catch (ReadTimedOutException $e) {
            self::assertSame([Phase::Read, Execution::Unknown, 'DEBUG', 150], [$e->diagnostics->phase, $e->diagnostics->execution, $e->diagnostics->command, $e->diagnostics->limitMs]);
            self::assertGreaterThanOrEqual(150, $e->diagnostics->elapsedMs);
            self::assertLessThan(400, intdiv(hrtime(true) - $start, 1_000_000), 'the budget, not the reply, ended the wait');
        }

        self::assertSame(ConnectionState::Closed, $connection->state());
        usleep(300_000);
        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value, 'a new connection, and the late reply is never read');
    }

    #[Test]
    public function failsAHandshakeThatGetsNoReplyWithTheCommandNotSent(): void
    {
        $server = LocalServer::listen();
        $connection = self::connection($server->endpoint, readMs: 150);

        try {
            $connection->exchange([Command::of('INCR', 'k')], Deadline::in(5_000));
            self::fail('the handshake did not time out');
        } catch (ReadTimedOutException $e) {
            self::assertSame([Phase::Handshake, Execution::NotSent, 'HELLO', 150], [$e->diagnostics->phase, $e->diagnostics->execution, $e->diagnostics->command, $e->diagnostics->limitMs]);
        }

        self::assertSame(ConnectionState::Closed, $connection->state());
        $server->close();
    }

    /** Scenario S03: a refused connection and a host that does not resolve fail with nothing sent. */
    #[Test]
    public function failsARefusedOrUnresolvedConnectWithNothingSent(): void
    {
        $refused = self::connection(LocalServer::closedPort());
        $unresolved = self::connection(Endpoint::tcp('kariricode-redis.invalid'));

        try {
            $refused->exchange([Command::of('PING')], Deadline::in(5_000));
            self::fail('the connect was not refused');
        } catch (ConnectionRefusedException $e) {
            self::assertSame([Phase::Connect, Execution::NotSent], [$e->diagnostics->phase, $e->diagnostics->execution]);
            self::assertStringContainsString('Connection refused', $e->diagnostics->systemError);
        }

        try {
            $unresolved->exchange([Command::of('PING')], Deadline::in(5_000));
            self::fail('the host resolved');
        } catch (HostUnresolvedException $e) {
            self::assertSame([Phase::Connect, Execution::NotSent], [$e->diagnostics->phase, $e->diagnostics->execution]);
        }
    }

    /** Scenario S08: after fork(), the child opens a connection of its own and the parent's keeps working. */
    #[Test]
    public function leavesTheSocketToTheProcessThatOpenedIt(): void
    {
        Fork::requireExtensions();
        $connection = self::connection(self::endpoint(ServerFamily::Redis));
        $id = self::clientId($connection);

        $childs = Fork::run(static fn(): string => (string) self::clientId($connection));

        self::assertMatchesRegularExpression('/\A\d+\z/', $childs, $childs);
        self::assertNotSame((string) $id, $childs, 'the child spoke on a connection of its own');
        self::assertSame($id, self::clientId($connection), 'the parent kept its connection');
        $connection->close();
    }

    /**
     * A fatal error skips destructors, so the shutdown function alone closes
     * a persistent socket left in the middle of an exchange, which the next
     * request would otherwise take with a reply still due; an idle one is
     * kept for it (ADR-008).
     */
    #[Test]
    public function closesAtShutdownAPersistentSocketThatAFatalErrorLeftMidExchange(): void
    {
        self::assertSame('closed', self::dieOfAFatalError(busy: true));
        self::assertSame('', self::dieOfAFatalError(busy: false), 'an idle socket is kept');
    }

    /** Runs AbandonedExchange in a PHP of its own and returns what its transport wrote to the marker. */
    private static function dieOfAFatalError(bool $busy): string
    {
        $marker = tempnam(sys_get_temp_dir(), 'kariricode-redis-');
        self::assertIsString($marker);
        $code = sprintf('require %s; %s::run($argv[1], $argv[2] === "1");', var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true), AbandonedExchange::class);
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=stderr', '-r', $code, '--', $marker, $busy ? '1' : '0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        try {
            self::assertStringContainsString('Allowed memory size', $output, 'the process died of a fatal error');

            return (string) file_get_contents($marker);
        } finally {
            unlink($marker);
        }
    }

    private static function connection(Endpoint $endpoint, int $readMs = 2_000): Connection
    {
        return new Connection(
            new ClientConfig(endpoint: $endpoint, timeouts: new Timeouts(readMs: $readMs)),
            static fn(): StreamTransport => new StreamTransport(),
        );
    }

    private static function clientId(Connection $connection): int
    {
        $id = $connection->exchange([Command::of('CLIENT', 'ID')], Deadline::in(5_000))[0]->value;
        self::assertIsInt($id);

        return $id;
    }
}
