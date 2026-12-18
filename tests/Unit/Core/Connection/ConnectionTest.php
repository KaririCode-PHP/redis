<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Connection;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ParserLimits;
use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\ClosedByPeerException;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\ClusterRedirectUnexpectedException;
use KaririCode\Redis\Exception\CommandRejectedException;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ConnectionResetException;
use KaririCode\Redis\Exception\ConnectTimedOutException;
use KaririCode\Redis\Exception\CrossSlotException;
use KaririCode\Redis\Exception\GroupExistsException;
use KaririCode\Redis\Exception\GroupNotFoundException;
use KaririCode\Redis\Exception\HostUnresolvedException;
use KaririCode\Redis\Exception\IllegalConnectionStateException;
use KaririCode\Redis\Exception\KeyExistsException;
use KaririCode\Redis\Exception\MalformedFrameException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\MaxClientsReachedException;
use KaririCode\Redis\Exception\NoPermissionException;
use KaririCode\Redis\Exception\NotAuthenticatedException;
use KaririCode\Redis\Exception\NotEnoughReplicasException;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\Exception\PersistenceFailedException;
use KaririCode\Redis\Exception\ProtectedModeException;
use KaririCode\Redis\Exception\ProtocolUnsupportedException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\ReadTimedOutException;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\Exception\ReplyLimitExceededException;
use KaririCode\Redis\Exception\ScriptBusyException;
use KaririCode\Redis\Exception\ScriptNotFoundException;
use KaririCode\Redis\Exception\ServerErrorException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\ServerOutOfMemoryException;
use KaririCode\Redis\Exception\TlsHandshakeFailedException;
use KaririCode\Redis\Exception\TransactionDiscardedException;
use KaririCode\Redis\Exception\TryAgainException;
use KaririCode\Redis\Exception\WriteTimedOutException;
use KaririCode\Redis\Exception\WrongCredentialsException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\IoFailure;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Push;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The connection over recorded traffic (ADR-003, ADR-008): batches written
 * whole and answered in order, pushes set aside, and every failure of an
 * exchange turned into the exception of its code with the diagnostics of
 * SPEC-001 §9.3, the connection discarded on any doubt.
 */
#[CoversClass(Connection::class)]
final class ConnectionTest extends TestCase
{
    #[Test]
    public function writesTheBatchWholeAndReadsTheRepliesInOrder(): void
    {
        $transport = new RecordedTransport(incoming: ["+PONG\r\n:1", "\r\n$3\r\nabc\r\n"]);
        $connection = self::connection($transport);
        $commands = [Command::of('PING'), Command::of('INCR', 'hits'), Command::of('GET', 'k')];

        $replies = $connection->exchange($commands, Deadline::in(5_000));

        self::assertSame(['PONG', 1, 'abc'], array_map(static fn(Frame $reply): mixed => $reply->value, $replies));
        self::assertSame(self::bytes(...$commands), $transport->written);
        self::assertSame(ConnectionState::Ready, $connection->state());
        self::assertTrue($transport->isOpen());
    }

    #[Test]
    public function opensOnTheFirstExchangeAndKeepsTheConnection(): void
    {
        $refused = new IoFailure(fault: IoFault::Refused);
        $transport = new RecordedTransport(incoming: ["+PONG\r\n", "+PONG\r\n"], opens: [null, $refused]);
        $connection = self::connection($transport);
        self::assertSame(ConnectionState::Closed, $connection->state());

        $connection->exchange([Command::of('PING')], Deadline::in(5_000));
        $second = $connection->exchange([Command::of('PING')], Deadline::in(5_000));

        self::assertSame('PONG', $second[0]->value, 'the second exchange did not open again');
    }

    #[Test]
    public function handsPushesToTheListenerAndReadsOnToTheReply(): void
    {
        $push = ">2\r\n$10\r\ninvalidate\r\n*1\r\n$1\r\nk\r\n";
        $received = [];
        $listened = self::connection(new RecordedTransport(incoming: [$push . "+OK\r\n"]), static function (Frame $frame) use (&$received): void {
            $received[] = $frame;
        });
        $silent = self::connection(new RecordedTransport(incoming: [$push, "+OK\r\n"]));

        self::assertSame('OK', $listened->exchange([Command::of('SET', 'k', 'v')], Deadline::in(5_000))[0]->value);
        self::assertSame('OK', $silent->exchange([Command::of('SET', 'k', 'v')], Deadline::in(5_000))[0]->value, 'without a listener the push is dropped');
        self::assertCount(1, $received);
        self::assertInstanceOf(Push::class, $received[0]->value);
        self::assertSame('invalidate', $received[0]->value->kind);
    }

    /** Scenario S01: a read timeout names the node, the command, the time, the limit and the bytes read, and poisons the connection. */
    #[Test]
    public function failsAReadThatTimesOutAndNeverReadsItsBytesAgain(): void
    {
        $transport = new RecordedTransport(incoming: ["$5\r\nhel", new IoFailure(fault: IoFault::TimedOut), "+OK\r\n"]);
        $connection = self::connection($transport);
        $get = Command::of('GET', 'k');

        $failure = self::failure(static fn() => $connection->exchange([$get], Deadline::in(5_000)), ReadTimedOutException::class);

        self::assertDiagnostics($failure, Phase::Read, Execution::Unknown, 'GET', 2_000);
        self::assertSame([strlen(self::bytes($get)), 7], [$failure->diagnostics->bytesWritten, $failure->diagnostics->bytesRead]);
        self::assertLessThan(1_000, $failure->diagnostics->elapsedMs);
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen(), 'the socket is closed');
        self::assertSame('OK', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value, 'a new socket, and the cut reply is not read again');
    }

    /** Scenario S02: the server closes the socket in the middle of a reply; the command may have run. */
    #[Test]
    public function failsWhenTheNodeClosesTheConnectionMidReply(): void
    {
        $transport = new RecordedTransport(incoming: ["$10\r\nabc", new IoFailure(fault: IoFault::Closed, detail: 'end of file')]);
        $connection = self::connection($transport);

        $failure = self::failure(static fn() => $connection->exchange([Command::of('GET', 'k')], Deadline::in(5_000)), ClosedByPeerException::class);

        self::assertDiagnostics($failure, Phase::Read, Execution::Unknown, 'GET', 2_000);
        self::assertSame([8, 'end of file'], [$failure->diagnostics->bytesRead, $failure->diagnostics->systemError]);
        self::assertFalse($transport->isOpen());
    }

    /** @return iterable<string, array{IoFault, class-string<RedisException>}> */
    public static function connectFailures(): iterable
    {
        yield 'refused' => [IoFault::Refused, ConnectionRefusedException::class];
        yield 'unresolved' => [IoFault::Unresolved, HostUnresolvedException::class];
        yield 'timed out' => [IoFault::TimedOut, ConnectTimedOutException::class];
        yield 'TLS refused' => [IoFault::TlsFailed, TlsHandshakeFailedException::class];
    }

    /**
     * Scenario S03: a refused or unresolved connection fails with nothing sent, so a retry may send anything.
     *
     * @param class-string<RedisException> $class
     */
    #[Test]
    #[DataProvider('connectFailures')]
    public function failsAConnectWithNothingSent(IoFault $fault, string $class): void
    {
        $transport = new RecordedTransport(incoming: ["+PONG\r\n"], opens: [new IoFailure(fault: $fault, detail: 'the system says why')]);
        $connection = self::connection($transport);

        $failure = self::failure(static fn() => $connection->exchange([Command::of('PING')], Deadline::in(5_000)), $class);

        self::assertDiagnostics($failure, Phase::Connect, Execution::NotSent, '', 1_000);
        self::assertSame('the system says why', self::diagnostics($failure)->systemError);
        self::assertSame('', $transport->written);
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value, 'the next exchange opens again');
    }

    #[Test]
    public function namesTheOperationDeadlineWhenItCameFirst(): void
    {
        $operation = Deadline::in(50);
        $timeout = new IoFailure(fault: IoFault::TimedOut);
        $connecting = self::connection(new RecordedTransport(opens: [$timeout]));
        $writing = self::connection(new RecordedTransport(sendFailure: $timeout, failAfterBytes: 0));
        $reading = self::connection(new RecordedTransport(incoming: [$timeout]));

        foreach ([[$connecting, Phase::Connect], [$writing, Phase::Write], [$reading, Phase::Read]] as [$connection, $phase]) {
            $failure = self::failure(static fn() => $connection->exchange([Command::of('PING')], $operation), OperationDeadlineExceededException::class);
            self::assertSame([$phase, 50], [$failure->diagnostics->phase, $failure->diagnostics->limitMs], $phase->name);
        }
    }

    #[Test]
    public function failsAWriteCutShortWithTheCommandNotSent(): void
    {
        $transport = new RecordedTransport(sendFailure: new IoFailure(fault: IoFault::Reset, detail: 'Broken pipe'), failAfterBytes: 5);
        $connection = self::connection($transport);

        $failure = self::failure(static fn() => $connection->exchange([Command::of('PING'), Command::of('GET', 'k')], Deadline::in(5_000)), ConnectionResetException::class);

        self::assertDiagnostics($failure, Phase::Write, Execution::NotSent, 'PING', 2_000);
        self::assertSame([5, 'Broken pipe'], [$failure->diagnostics->bytesWritten, $failure->diagnostics->systemError]);
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen());
    }

    #[Test]
    public function failsAWriteAfterAWholeCommandWithItsExecutionUnknown(): void
    {
        $ping = Command::of('PING');
        $transport = new RecordedTransport(sendFailure: new IoFailure(fault: IoFault::TimedOut), failAfterBytes: strlen(self::bytes($ping)));
        $connection = self::connection($transport);

        $failure = self::failure(static fn() => $connection->exchange([$ping, Command::of('GET', 'k')], Deadline::in(5_000)), WriteTimedOutException::class);

        self::assertDiagnostics($failure, Phase::Write, Execution::Unknown, 'GET', 2_000);
        self::assertSame(strlen(self::bytes($ping)), $failure->diagnostics->bytesWritten);
    }

    #[Test]
    public function namesTheCommandInFlightDeepInABatch(): void
    {
        $ping = Command::of('PING');
        $get = Command::of('GET', 'k');
        $transport = new RecordedTransport(sendFailure: new IoFailure(fault: IoFault::Reset), failAfterBytes: strlen(self::bytes($ping, $get)));
        $connection = self::connection($transport);

        $failure = self::failure(static fn() => $connection->exchange([$ping, $get, Command::of('DEL', 'k')], Deadline::in(5_000)), ConnectionResetException::class);

        self::assertDiagnostics($failure, Phase::Write, Execution::Unknown, 'DEL', 2_000);
    }

    #[Test]
    public function writesWhatTheSocketTakesUntilTheBatchIsWhole(): void
    {
        $recorded = new RecordedTransport(incoming: ["+OK\r\n+OK\r\n"]);
        $commands = [Command::of('SET', 'k', 'a value long enough to need several writes'), Command::of('DEL', 'k')];
        $connection = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): Transport => new class ($recorded) implements Transport {
            public function __construct(private readonly RecordedTransport $recorded) {}

            #[\Override]
            public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline): ?IoFailure
            {
                return $this->recorded->open($endpoint, $tls, $deadline);
            }

            /** Takes three bytes at most per write, as a busy socket may. */
            #[\Override]
            public function send(string $bytes, Deadline $deadline): int|IoFailure
            {
                return $this->recorded->send(substr($bytes, 0, 3), $deadline);
            }

            #[\Override]
            public function receive(Deadline $deadline): string|IoFailure
            {
                return $this->recorded->receive($deadline);
            }

            #[\Override]
            public function close(): void
            {
                $this->recorded->close();
            }
        });

        $connection->exchange($commands, Deadline::in(5_000));

        self::assertSame(self::bytes(...$commands), $recorded->written);
    }

    #[Test]
    public function countsEveryByteReadBeforeTheFailure(): void
    {
        $connection = self::connection(new RecordedTransport(incoming: ["$10\r\n", 'abc', new IoFailure(fault: IoFault::TimedOut)]));

        $failure = self::failure(static fn() => $connection->exchange([Command::of('GET', 'k')], Deadline::in(5_000)), ReadTimedOutException::class);

        self::assertSame(8, self::diagnostics($failure)->bytesRead);
    }

    #[Test]
    public function discardsTheConnectionWhenAReplyPassesALimit(): void
    {
        $transport = new RecordedTransport(incoming: ["$10\r\n0123456789\r\n"]);
        $connection = new Connection(
            new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), limits: new ParserLimits(bulkBytes: 4)),
            static fn(): RecordedTransport => $transport,
        );

        self::failure(static fn() => $connection->exchange([Command::of('GET', 'k')], Deadline::in(5_000)), ReplyLimitExceededException::class);

        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen());
    }

    #[Test]
    public function failsAResetWhileReading(): void
    {
        $connection = self::connection(new RecordedTransport(incoming: [new IoFailure(fault: IoFault::Reset)]));

        $failure = self::failure(static fn() => $connection->exchange([Command::of('PING')], Deadline::in(5_000)), ConnectionResetException::class);

        self::assertDiagnostics($failure, Phase::Read, Execution::Unknown, 'PING', 2_000);
    }

    #[Test]
    public function discardsTheConnectionWhenAReplyBreaksTheGrammar(): void
    {
        $transport = new RecordedTransport(incoming: ["?\r\n"]);
        $connection = self::connection($transport);

        self::failure(static fn() => $connection->exchange([Command::of('PING')], Deadline::in(5_000)), MalformedFrameException::class);

        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen());
    }

    #[Test]
    public function namesTheCommandAndItsSubcommandButNeverAnArgument(): void
    {
        $timeout = new IoFailure(fault: IoFault::TimedOut);
        $calls = [
            'CLIENT SETINFO' => Command::of('client', 'setinfo', 'lib-name', 'secret-value'),
            'CONFIG' => Command::of('CONFIG', 'secret-subcommand'),
            'MODULE.CALL' => Command::of('module.call', 'secret-value'),
            'GET' => Command::of('GET', 'secret-key'),
        ];

        foreach ($calls as $name => $command) {
            $connection = self::connection(new RecordedTransport(incoming: [$timeout]));
            $failure = self::failure(static fn() => $connection->exchange([$command], Deadline::in(5_000)), ReadTimedOutException::class);
            self::assertSame($name, $failure->diagnostics->command);
        }
    }

    #[Test]
    public function letsGoOfAnInheritedSocketWithoutTouchingIt(): void
    {
        $pid = 100;
        $parents = new RecordedTransport(incoming: ["+PONG\r\n", "+PONG\r\n"]);
        $childs = new RecordedTransport(incoming: ["+PONG\r\n"]);
        $spare = new RecordedTransport();
        $transports = [$parents, $childs, $spare];
        $connection = new Connection(
            new ClientConfig(Endpoint::tcp('127.0.0.1')),
            static function () use (&$transports): RecordedTransport {
                return array_shift($transports) ?? new RecordedTransport();
            },
            static function () use (&$pid): int {
                return $pid;
            },
        );
        $ping = Command::of('PING');
        $connection->exchange([$ping], Deadline::in(5_000));

        $pid = 101;
        $reply = $connection->exchange([$ping], Deadline::in(5_000));

        self::assertSame('PONG', $reply[0]->value);
        self::assertTrue($parents->isOpen(), 'the parent\'s socket is not closed by the child');
        self::assertSame(self::bytes($ping), $parents->written, 'and nothing more is written to it');
        self::assertSame(self::bytes($ping), $childs->written);

        $pid = 102;
        $connection->close();
        self::assertTrue($childs->isOpen(), 'closing in yet another process does not touch the socket either');
        self::assertSame(ConnectionState::Closed, $connection->state());
    }

    #[Test]
    public function closesTheSocketAndOpensAnotherOnTheNextExchange(): void
    {
        $transport = new RecordedTransport(incoming: ["+PONG\r\n", "+PONG\r\n"]);
        $connection = self::connection($transport);
        $connection->exchange([Command::of('PING')], Deadline::in(5_000));

        $connection->close();

        self::assertFalse($transport->isOpen());
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value);
    }

    #[Test]
    public function returnsTheValueOfAReplyThatIsNoError(): void
    {
        $connection = self::connection(new RecordedTransport(incoming: ["*2\r\n-ERR inside\r\n:1\r\n"]));
        $command = Command::of('EXEC');

        $value = $connection->valueOf($command, $connection->exchange([$command], Deadline::in(5_000))[0]);

        self::assertIsArray($value);
        self::assertInstanceOf(ErrorReply::class, $value[0], 'an error inside an aggregate stays a value');
        self::assertSame(1, $value[1]);
    }

    /** @return iterable<string, array{string, class-string<RedisException>}> */
    public static function errorReplies(): iterable
    {
        yield 'ServerError' => ['WHATEVER something new', ServerErrorException::class];
        yield 'CommandRejected' => ['ERR unknown command \'X\', with args beginning with: \'secret\'', CommandRejectedException::class];
        yield 'WrongType' => ['WRONGTYPE Operation against a key holding the wrong kind of value', WrongTypeException::class];
        yield 'NotAuthenticated' => ['NOAUTH Authentication required.', NotAuthenticatedException::class];
        yield 'WrongCredentials' => ['WRONGPASS invalid username-password pair or user is disabled.', WrongCredentialsException::class];
        yield 'PermissionDenied' => ['NOPERM User default has no permissions to run the \'get\' command', NoPermissionException::class];
        yield 'OutOfMemory' => ['OOM command not allowed when used memory > \'maxmemory\'.', ServerOutOfMemoryException::class];
        yield 'MaxClientsReached' => ['ERR max number of clients reached', MaxClientsReachedException::class];
        yield 'ServerLoading' => ['LOADING Redis is loading the dataset in memory', ServerLoadingException::class];
        yield 'ScriptBusy' => ['BUSY Redis is busy running a script.', ScriptBusyException::class];
        yield 'ReadOnlyReplica' => ['READONLY You can\'t write against a read only replica.', ReadOnlyReplicaException::class];
        yield 'MasterDown' => ['MASTERDOWN Link with MASTER is down and replica-serve-stale-data is set to no.', MasterDownException::class];
        yield 'ClusterDown' => ['CLUSTERDOWN The cluster is down', ClusterDownException::class];
        yield 'TryAgain' => ['TRYAGAIN Multiple keys request during rehashing of slot', TryAgainException::class];
        yield 'CrossSlot' => ['CROSSSLOT Keys in request don\'t hash to the same slot', CrossSlotException::class];
        yield 'PersistenceFailed' => ['MISCONF Redis is configured to save RDB snapshots, but it is currently not able to persist on disk.', PersistenceFailedException::class];
        yield 'NotEnoughReplicas' => ['NOREPLICAS Not enough good replicas to write.', NotEnoughReplicasException::class];
        yield 'ScriptNotFound' => ['NOSCRIPT No matching script. Please use EVAL.', ScriptNotFoundException::class];
        yield 'TransactionDiscarded' => ['EXECABORT Transaction discarded because of previous errors.', TransactionDiscardedException::class];
        yield 'GroupExists' => ['BUSYGROUP Consumer Group name already exists', GroupExistsException::class];
        yield 'GroupNotFound' => ['NOGROUP No such key \'mystream\' or consumer group \'mygroup\'', GroupNotFoundException::class];
        yield 'KeyExists' => ['BUSYKEY Target key name already exists.', KeyExistsException::class];
        yield 'ProtocolUnsupported' => ['NOPROTO unsupported protocol version', ProtocolUnsupportedException::class];
        yield 'ProtectedMode' => ['DENIED Redis is running in protected mode because protected mode is enabled', ProtectedModeException::class];
        yield 'ClusterRedirectUnexpected' => ['MOVED 3999 127.0.0.1:6381', ClusterRedirectUnexpectedException::class];
    }

    /** @param class-string<RedisException> $class */
    #[Test]
    #[DataProvider('errorReplies')]
    public function throwsTheExceptionOfTheCodeOfAWholeErrorReply(string $error, string $class): void
    {
        $command = Command::of('GET', 'k');
        $connection = self::connection(new RecordedTransport(incoming: ['-' . $error . "\r\n"]));
        $reply = $connection->exchange([$command], Deadline::in(5_000))[0];

        $failure = self::failure(static fn() => $connection->valueOf($command, $reply), $class);

        self::assertDiagnostics($failure, Phase::Read, Execution::Rejected, 'GET', null);
        self::assertSame(ErrorReply::parse($error)->withoutArguments(), self::diagnostics($failure)->serverError);
        self::assertStringNotContainsString('secret', self::diagnostics($failure)->serverError);
        self::assertSame(ConnectionState::Ready, $connection->state(), 'an error reply leaves the connection in step');
    }

    #[Test]
    public function refusesToOpenWhatIsAlreadyOpen(): void
    {
        $connection = self::connection(new RecordedTransport());
        $connection->open(Deadline::in(1_000));

        $this->expectException(IllegalConnectionStateException::class);

        $connection->open(Deadline::in(1_000));
    }

    /** @param (Closure(Frame): void)|null $pushes */
    private static function connection(RecordedTransport $transport, ?Closure $pushes = null): Connection
    {
        return new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport, pushes: $pushes);
    }

    private static function bytes(Command ...$commands): string
    {
        return (new Encoder())->encodeAll(...$commands);
    }

    /**
     * Runs $exchange and returns the exception it threw, of $class.
     *
     * @template T of \Throwable
     *
     * @param Closure(): mixed $exchange
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function failure(Closure $exchange, string $class): \Throwable
    {
        try {
            $exchange();
        } catch (\Throwable $thrown) {
            self::assertInstanceOf($class, $thrown);

            return $thrown;
        }

        self::fail('the exchange did not fail with ' . $class);
    }

    private static function assertDiagnostics(\Throwable $failure, Phase $phase, Execution $execution, string $command, ?int $limitMs): void
    {
        $diagnostics = self::diagnostics($failure);
        self::assertSame('127.0.0.1:6379', $diagnostics->node);
        self::assertSame([$phase, $execution, $command, $limitMs], [$diagnostics->phase, $diagnostics->execution, $diagnostics->command, $diagnostics->limitMs]);
    }

    /** The diagnostics every failure of an exchange carries. */
    private static function diagnostics(\Throwable $failure): Diagnostics
    {
        $diagnostics = (new \ReflectionProperty($failure, 'diagnostics'))->getValue($failure);
        self::assertInstanceOf(Diagnostics::class, $diagnostics);

        return $diagnostics;
    }
}
