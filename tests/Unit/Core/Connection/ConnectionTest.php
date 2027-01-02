<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Connection;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ParserLimits;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\Handshake;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Enum\NodeRole;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Exception\ClosedByPeerException;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\ClusterRedirectUnexpectedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\CommandRejectedException;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ConnectionResetException;
use KaririCode\Redis\Exception\ConnectTimedOutException;
use KaririCode\Redis\Exception\CrossSlotException;
use KaririCode\Redis\Exception\GroupExistsException;
use KaririCode\Redis\Exception\GroupNotFoundException;
use KaririCode\Redis\Exception\HostUnresolvedException;
use KaririCode\Redis\Exception\IllegalConnectionStateException;
use KaririCode\Redis\Exception\InvalidOptionException;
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
use KaririCode\Redis\Exception\RoleMismatchException;
use KaririCode\Redis\Exception\Resp3UnavailableException;
use KaririCode\Redis\Exception\ScriptBusyException;
use KaririCode\Redis\Exception\ScriptNotFoundException;
use KaririCode\Redis\Exception\ServerErrorException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\ServerOutOfMemoryException;
use KaririCode\Redis\Exception\TlsHandshakeFailedException;
use KaririCode\Redis\Exception\TransactionDiscardedException;
use KaririCode\Redis\Exception\TryAgainException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\Exception\WriteTimedOutException;
use KaririCode\Redis\Exception\WrongCredentialsException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\IoFailure;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Push;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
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
    /** The replies to a default handshake: HELLO's map, then OK for the two CLIENT SETINFO. */
    private const string HANDSHAKE = "%3\r\n+server\r\n+redis\r\n+version\r\n+8.12.2\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    #[Test]
    public function writesTheBatchWholeAndReadsTheRepliesInOrder(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n:1", "\r\n$3\r\nabc\r\n"]);
        $connection = self::connection($transport);
        $commands = [Command::of('PING'), Command::of('INCR', 'hits'), Command::of('GET', 'k')];

        $replies = $connection->exchange($commands, Deadline::in(5_000));

        self::assertSame(['PONG', 1, 'abc'], array_map(static fn(Frame $reply): mixed => $reply->value, $replies));
        self::assertSame(self::handshake() . self::bytes(...$commands), $transport->written);
        self::assertSame(ConnectionState::Ready, $connection->state());
        self::assertTrue($transport->isOpen());
        self::assertSame([null], $transport->reuseKeys, 'a socket of its own, which no other request reuses');
    }

    #[Test]
    public function opensOnTheFirstExchangeAndKeepsTheConnection(): void
    {
        $refused = new IoFailure(fault: IoFault::Refused);
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n", "+PONG\r\n"], opens: [null, $refused]);
        $connection = self::connection($transport);
        self::assertSame(ConnectionState::Closed, $connection->state());

        $connection->exchange([Command::of('PING')], Deadline::in(5_000));
        $second = $connection->exchange([Command::of('PING')], Deadline::in(5_000));

        self::assertSame('PONG', $second[0]->value, 'the second exchange did not open again');
    }

    /**
     * A socket the server closed while it was idle, as a Sentinel closes
     * the clients of a node it reconfigures, is found before the next
     * command leaves, so the command goes whole on a new socket (SPEC-001
     * §6.6, §7.2).
     */
    #[Test]
    public function opensANewSocketBeforeSendingWhenTheServerClosedTheIdleOne(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n", self::HANDSHAKE, ":1\r\n"]);
        $connection = self::connection($transport);
        $connection->exchange([Command::of('PING')], Deadline::in(5_000));
        $transport->closeByPeer();

        self::assertSame(ConnectionState::Closed, $connection->tidy());
        self::assertSame(1, $connection->exchange([Command::of('INCR', 'hits')], Deadline::in(5_000))[0]->value);
        self::assertSame(self::handshake() . self::bytes(Command::of('PING')) . self::handshake() . self::bytes(Command::of('INCR', 'hits')), $transport->written, 'nothing went to the closed socket');
        self::assertSame(2, $connection->session(), 'the second socket');
        self::assertSame(ConnectionState::Ready, $connection->tidy(), 'an idle socket the server keeps stays');
    }

    /** SPEC-001 §7.2: a primary a Sentinel named answers ROLE in the handshake's round trip. */
    #[Test]
    public function checksTheNodesRoleInTheHandshake(): void
    {
        $role = "*3\r\n$6\r\nmaster\r\n:0\r\n*0\r\n";
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE . $role, "+PONG\r\n"]);
        $connection = Connection::inRole(role: NodeRole::Primary, config: new ClientConfig(Endpoint::tcp('10.0.0.5', 6381)), transports: static fn(): RecordedTransport => $transport);

        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value);
        self::assertTrue(str_ends_with($transport->written, self::bytes(Command::of('ROLE'), Command::of('PING'))), 'ROLE ends the handshake');
        self::assertSame('10.0.0.5:6381', $connection->node());

        $brief = new RecordedTransport(incoming: [self::HANDSHAKE . "*1\r\n$6\r\nmaster\r\n", "+PONG\r\n"]);
        $named = Connection::inRole(role: NodeRole::Primary, config: new ClientConfig(Endpoint::tcp('10.0.0.5', 6381)), transports: static fn(): RecordedTransport => $brief);
        self::assertSame('PONG', $named->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value, 'the role is the first element, whatever follows');
    }

    /** Scenario S12: a node that answers ROLE as a replica fails the handshake with nothing sent, and its socket closes. */
    #[Test]
    #[Group('fail-closed')]
    public function failsTheHandshakeOfANodeOfAnotherRole(): void
    {
        $replica = "*5\r\n$5\r\nslave\r\n$8\r\n10.0.0.6\r\n:6381\r\n$9\r\nconnected\r\n:42\r\n";
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE . $replica]);
        $connection = Connection::inRole(role: NodeRole::Primary, config: new ClientConfig(Endpoint::tcp('10.0.0.5', 6381)), transports: static fn(): RecordedTransport => $transport);

        $failure = self::failure(static fn(): array => $connection->exchange([Command::of('SET', 'k', 'v')], Deadline::in(5_000)), RoleMismatchException::class);

        self::assertSame(['10.0.0.5:6381', Phase::Handshake, Execution::NotSent, 'ROLE', 'slave connected'], [$failure->diagnostics->node, $failure->diagnostics->phase, $failure->diagnostics->execution, $failure->diagnostics->command, $failure->diagnostics->serverError]);
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen());
        self::assertStringNotContainsString(self::bytes(Command::of('SET', 'k', 'v')), $transport->written);

        $odd = new RecordedTransport(incoming: [self::HANDSHAKE . "+master\r\n"]);
        $unread = Connection::inRole(role: NodeRole::Primary, config: new ClientConfig(Endpoint::tcp('10.0.0.5', 6381)), transports: static fn(): RecordedTransport => $odd);
        $failure = self::failure(static fn(): array => $unread->exchange([Command::of('PING')], Deadline::in(5_000)), RoleMismatchException::class);
        self::assertSame('', $failure->diagnostics->serverError, 'a reply that is not ROLE\'s array names no role');
    }

    /** SPEC-001 §7.2, §7.3: a Sentinel's replica proves its role, a cluster's is told to answer reads. */
    #[Test]
    #[TestWith([NodeRole::Replica, 'ROLE', "*5\r\n$5\r\nslave\r\n$8\r\n10.0.0.6\r\n:6381\r\n$9\r\nconnected\r\n:42\r\n"])]
    #[TestWith([NodeRole::ClusterReplica, 'READONLY', "+OK\r\n"])]
    public function readsFromAReplica(NodeRole $role, string $last, string $answer): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE . $answer, "$1\r\nv\r\n*1\r\n$1\r\nw\r\n"]);
        $connection = Connection::inRole(role: $role, config: new ClientConfig(Endpoint::tcp('10.0.0.6', 6381)), transports: static fn(): RecordedTransport => $transport);
        $reads = [Command::of('GET', 'k'), Command::of('HMGET', 'h', 'f')];

        self::assertSame(['v', ['w']], array_map(static fn(Frame $reply): mixed => $reply->value, $connection->exchange($reads, Deadline::in(5_000))));
        self::assertTrue(str_ends_with($transport->written, self::bytes(Command::of($last), ...$reads)), 'the handshake ends with ' . $last);
    }

    /**
     * ADR-013: a write that reaches a replica would be lost, so the
     * connection refuses one before it opens a socket, whatever path led
     * the command there, and refuses the batch that holds one whole.
     */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([NodeRole::Replica])]
    #[TestWith([NodeRole::ClusterReplica])]
    public function sendsNothingButReadsToAReplica(NodeRole $role): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE]);
        $connection = Connection::inRole(role: $role, config: new ClientConfig(Endpoint::tcp('10.0.0.6', 6381)), transports: static fn(): RecordedTransport => $transport);
        $refused = [
            'SET' => [Command::of('SET', 'k', 'v')],
            'DEL' => [Command::of('GET', 'k'), Command::of('DEL', 'k')],
            'BLPOP' => [Command::of('BLPOP', 'jobs', 1)],
            'MULTI' => [Command::of('MULTI')],
            'WATCH' => [Command::of('WATCH', 'k')],
            'EVAL' => [Command::of('EVAL', 'return 1', 0)],
            'ASKING' => [Command::of('ASKING'), Command::of('GET', 'k')],
            'XREAD' => [Command::of('XREAD', 'STREAMS', 's', '0')],
            'NOSUCHCOMMAND' => [Command::of('NOSUCHCOMMAND')],
        ];

        foreach ($refused as $name => $commands) {
            try {
                $connection->send($commands, Deadline::in(5_000));
                self::fail('sent ' . $name);
            } catch (CommandNotAllowedException $error) {
                self::assertStringStartsWith('[RD_4762] "' . $name . '" was not sent to a replica: ', $error->getMessage());
            }
        }

        self::assertSame(['', ConnectionState::Closed], [$transport->written, $connection->state()]);
    }

    /** The path of a transaction that watches keys refuses as send() does, and leaves the socket as it was (ADR-013). */
    #[Test]
    #[Group('fail-closed')]
    public function sendsNothingButReadsToAReplicaOnTheSameSocketAsWell(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE . "+OK\r\n", "$1\r\nv\r\n"]);
        $connection = Connection::inRole(role: NodeRole::ClusterReplica, config: new ClientConfig(Endpoint::tcp('10.0.0.6', 6381)), transports: static fn(): RecordedTransport => $transport);
        $connection->ready(Deadline::in(5_000));
        $session = $connection->session();
        self::assertNotNull($session);
        $handshake = $transport->written;

        try {
            $connection->exchangeOn(session: $session, commands: [Command::of('GET', 'k'), Command::of('SET', 'k', 'v')], operation: Deadline::in(5_000));
            self::fail('sent SET');
        } catch (CommandNotAllowedException $error) {
            self::assertStringStartsWith('[RD_4762] "SET" was not sent to a replica: ', $error->getMessage());
        }

        self::assertSame($handshake, $transport->written);
        self::assertSame('v', ($connection->exchangeOn(session: $session, commands: [Command::of('GET', 'k')], operation: Deadline::in(5_000)) ?? [])[0]->value ?? null);
    }

    /** A replica still making its copy, or a node that is no replica, fails the handshake: the router reads elsewhere. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith(["*5\r\n$5\r\nslave\r\n$8\r\n10.0.0.6\r\n:6381\r\n$4\r\nsync\r\n:-1\r\n", 'slave sync'])]
    #[TestWith(["*3\r\n$6\r\nmaster\r\n:0\r\n*0\r\n", 'master'])]
    public function failsTheHandshakeOfANodeThatIsNoReplica(string $answer, string $role): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE . $answer]);
        $connection = Connection::inRole(role: NodeRole::Replica, config: new ClientConfig(Endpoint::tcp('10.0.0.6', 6381)), transports: static fn(): RecordedTransport => $transport);

        $failure = self::failure(static fn(): array => $connection->exchange([Command::of('GET', 'k')], Deadline::in(5_000)), RoleMismatchException::class);

        self::assertSame(['ROLE', $role, Execution::NotSent], [$failure->diagnostics->command, $failure->diagnostics->serverError, $failure->diagnostics->execution]);
        self::assertSame('[RD_4732] The node the Sentinels named as a replica did not answer ROLE as one that holds a whole copy of its primary\'s data.', $failure->getMessage());
        self::assertFalse($transport->isOpen());
    }

    /** A connection reaches one node; a Sentinel service is resolved by the client's router first (SPEC-001 §7.2). */
    #[Test]
    public function refusesAConfigurationThatNamesASentinelService(): void
    {
        $config = new ClientConfig(new SentinelService('cache', [Endpoint::tcp('10.0.0.1', 26379)]));

        foreach ([
            static fn(): Connection => new Connection($config, static fn(): RecordedTransport => new RecordedTransport()),
            static fn(): Connection => Connection::inRole(role: NodeRole::Primary, config: $config, transports: static fn(): RecordedTransport => new RecordedTransport()),
        ] as $build) {
            try {
                $build();
                self::fail('a service is not a node');
            } catch (InvalidOptionException $refused) {
                self::assertSame('[RD_4603] A connection reaches one node: the client asks the Sentinels for the node of a Sentinel service before it connects.', $refused->getMessage());
            }
        }
    }

    /** A router opens a node itself, before any exchange: the diagnostics count the attempt it serves. */
    #[Test]
    public function recordsTheAttemptAnOpeningServes(): void
    {
        $refused = new RecordedTransport(opens: [new IoFailure(fault: IoFault::Refused)]);
        $connection = new Connection(new ClientConfig(Endpoint::tcp('10.0.0.5')), static fn(): RecordedTransport => $refused);

        try {
            $connection->open(Deadline::in(1_000), new Attempt(number: 3, idempotent: true));
            self::fail('the node refused');
        } catch (ConnectionRefusedException $failure) {
            self::assertSame([3, true], [$failure->diagnostics->attempt, $failure->diagnostics->idempotent]);
        }
    }

    #[Test]
    public function handsPushesToTheListenerAndReadsOnToTheReply(): void
    {
        $push = ">2\r\n$10\r\ninvalidate\r\n*1\r\n$1\r\nk\r\n";
        $received = [];
        $listened = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE . $push . "+OK\r\n"]), static function (Frame $frame) use (&$received): void {
            $received[] = $frame;
        });
        $silent = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE, $push, "+OK\r\n"]));

        self::assertSame('OK', $listened->exchange([Command::of('SET', 'k', 'v')], Deadline::in(5_000))[0]->value);
        self::assertSame('OK', $silent->exchange([Command::of('SET', 'k', 'v')], Deadline::in(5_000))[0]->value, 'without a listener the push is dropped');
        self::assertCount(1, $received);
        self::assertInstanceOf(Push::class, $received[0]->value);
        self::assertSame('invalidate', $received[0]->value->kind);
    }

    /** Scenario S01: a read timeout names the node, the command, the time, the limit and the bytes read, and poisons the connection. */
    #[Test]
    #[Group('fail-closed')]
    public function failsAReadThatTimesOutAndNeverReadsItsBytesAgain(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "$5\r\nhel", new IoFailure(fault: IoFault::TimedOut), self::HANDSHAKE, "+OK\r\n"]);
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
    #[Group('fail-closed')]
    public function failsWhenTheNodeClosesTheConnectionMidReply(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "$10\r\nabc", new IoFailure(fault: IoFault::Closed, detail: 'end of file')]);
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
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n"], opens: [new IoFailure(fault: $fault, detail: 'the system says why')]);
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
        $writing = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE], sendFailure: $timeout, failAfterBytes: strlen(self::handshake())));
        $reading = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE, $timeout]));

        foreach ([[$connecting, Phase::Connect], [$writing, Phase::Write], [$reading, Phase::Read]] as [$connection, $phase]) {
            $failure = self::failure(static fn() => $connection->exchange([Command::of('PING')], $operation), OperationDeadlineExceededException::class);
            self::assertSame([$phase, 50], [$failure->diagnostics->phase, $failure->diagnostics->limitMs], $phase->name);
        }
    }

    #[Test]
    public function failsAWriteCutShortWithTheCommandNotSent(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE], sendFailure: new IoFailure(fault: IoFault::Reset, detail: 'Broken pipe'), failAfterBytes: strlen(self::handshake()) + 5);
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
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE], sendFailure: new IoFailure(fault: IoFault::TimedOut), failAfterBytes: strlen(self::handshake() . self::bytes($ping)));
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
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE], sendFailure: new IoFailure(fault: IoFault::Reset), failAfterBytes: strlen(self::handshake() . self::bytes($ping, $get)));
        $connection = self::connection($transport);

        $failure = self::failure(static fn() => $connection->exchange([$ping, $get, Command::of('DEL', 'k')], Deadline::in(5_000)), ConnectionResetException::class);

        self::assertDiagnostics($failure, Phase::Write, Execution::Unknown, 'DEL', 2_000);
    }

    #[Test]
    public function writesWhatTheSocketTakesUntilTheBatchIsWhole(): void
    {
        $recorded = new RecordedTransport(incoming: [self::HANDSHAKE, "+OK\r\n+OK\r\n"]);
        $commands = [Command::of('SET', 'k', 'a value long enough to need several writes'), Command::of('DEL', 'k')];
        $connection = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): Transport => new class ($recorded) implements Transport {
            public function __construct(private readonly RecordedTransport $recorded) {}

            #[\Override]
            public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure
            {
                return $this->recorded->open($endpoint, $tls, $deadline, $reuseKey);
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

            #[\Override]
            public function isClosedByPeer(): bool
            {
                return $this->recorded->isClosedByPeer();
            }
        });

        $connection->exchange($commands, Deadline::in(5_000));

        self::assertSame(self::handshake() . self::bytes(...$commands), $recorded->written);
    }

    #[Test]
    public function countsEveryByteReadBeforeTheFailure(): void
    {
        $connection = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE, "$10\r\n", 'abc', new IoFailure(fault: IoFault::TimedOut)]));

        $failure = self::failure(static fn() => $connection->exchange([Command::of('GET', 'k')], Deadline::in(5_000)), ReadTimedOutException::class);

        self::assertSame(8, self::diagnostics($failure)->bytesRead);
    }

    #[Test]
    #[Group('fail-closed')]
    public function discardsTheConnectionWhenAReplyPassesALimit(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "$10\r\n0123456789\r\n"]);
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
        $connection = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE, new IoFailure(fault: IoFault::Reset)]));

        $failure = self::failure(static fn() => $connection->exchange([Command::of('PING')], Deadline::in(5_000)), ConnectionResetException::class);

        self::assertDiagnostics($failure, Phase::Read, Execution::Unknown, 'PING', 2_000);
    }

    #[Test]
    #[Group('fail-closed')]
    public function discardsTheConnectionWhenAReplyBreaksTheGrammar(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "?\r\n"]);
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
            $connection = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE, $timeout]));
            $failure = self::failure(static fn() => $connection->exchange([$command], Deadline::in(5_000)), ReadTimedOutException::class);
            self::assertSame($name, $failure->diagnostics->command);
        }
    }

    #[Test]
    public function letsGoOfAnInheritedSocketWithoutTouchingIt(): void
    {
        $pid = 100;
        $parents = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n", "+PONG\r\n"]);
        $childs = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n"]);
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
        self::assertSame(self::handshake() . self::bytes($ping), $parents->written, 'and nothing more is written to it');
        self::assertSame(self::handshake() . self::bytes($ping), $childs->written);

        $pid = 102;
        $connection->close();
        self::assertTrue($childs->isOpen(), 'closing in yet another process does not touch the socket either');
        self::assertSame(ConnectionState::Closed, $connection->state());
    }

    #[Test]
    public function closesTheSocketAndOpensAnotherOnTheNextExchange(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n", self::HANDSHAKE, "+PONG\r\n"]);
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
        $connection = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n-ERR inside\r\n:1\r\n"]));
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
        $connection = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE, '-' . $error . "\r\n"]));
        $reply = $connection->exchange([$command], Deadline::in(5_000))[0];

        $failure = self::failure(static fn() => $connection->valueOf($command, $reply), $class);

        self::assertDiagnostics($failure, Phase::Read, Execution::Rejected, 'GET', null);
        self::assertSame(ErrorReply::parse($error)->withoutArguments(), self::diagnostics($failure)->serverError);
        self::assertStringNotContainsString('secret', self::diagnostics($failure)->serverError);
        self::assertSame(ConnectionState::Ready, $connection->state(), 'an error reply leaves the connection in step');
    }

    #[Test]
    public function keepsWhatTheServerSaidAboutItselfInTheHandshake(): void
    {
        $connection = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE]));
        self::assertNull($connection->server());

        $connection->open(Deadline::in(5_000));

        $server = $connection->server();
        self::assertNotNull($server);
        self::assertSame(['redis', '8.12.2', 3], [$server->name, $server->version, $server->protocol]);
        self::assertSame(ConnectionState::Ready, $connection->state());
    }

    /** @return iterable<string, array{string}> */
    public static function serversThatCannotSwitch(): iterable
    {
        yield 'NOPROTO' => ['NOPROTO unsupported protocol version'];
        yield 'HELLO unknown, before 6.0' => ["ERR unknown command 'HELLO', with args beginning with: '3' "];
    }

    #[Test]
    #[DataProvider('serversThatCannotSwitch')]
    public function fallsBackToResp2InASecondRoundTrip(string $refusal): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), credentials: new Credentials(secret: 's3cr3t'));
        $transport = new RecordedTransport(incoming: ['-' . $refusal . "\r\n-NOAUTH Authentication required.\r\n-NOAUTH Authentication required.\r\n", "+OK\r\n+OK\r\n+OK\r\n", "+PONG\r\n"]);
        $connection = new Connection($config, static fn(): RecordedTransport => $transport);
        $plan = new Handshake($config);

        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value);
        self::assertSame(2, $connection->server()?->protocol);
        self::assertSame(self::bytes(...$plan->commands(), ...$plan->fallback(), ...[Command::of('PING')]), $transport->written);
    }

    #[Test]
    public function refusesAServerThatCannotSwitchWhenResp3IsRequired(): void
    {
        $transport = new RecordedTransport(incoming: ["-NOPROTO unsupported protocol version\r\n+OK\r\n+OK\r\n"]);
        $connection = new Connection(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), protocol: Protocol::Resp3), static fn(): RecordedTransport => $transport);

        $failure = self::failure(static fn() => $connection->open(Deadline::in(5_000)), Resp3UnavailableException::class);

        self::assertDiagnostics($failure, Phase::Handshake, Execution::Rejected, 'HELLO', null);
        self::assertSame('NOPROTO unsupported protocol version', $failure->diagnostics->serverError);
        self::assertSame(self::handshake(), $transport->written, 'no second round trip');
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen());
    }

    /** Scenario S05: wrong credentials fail the handshake with RD_4664 and never fall back to RESP2. */
    #[Test]
    #[Group('fail-closed')]
    public function failsWrongCredentialsWithoutFallingBack(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), credentials: new Credentials('app', 'wrong'));
        $transport = new RecordedTransport(incoming: ["-WRONGPASS invalid username-password pair or user is disabled.\r\n+OK\r\n+OK\r\n"]);
        $connection = new Connection($config, static fn(): RecordedTransport => $transport);

        $failure = self::failure(static fn() => $connection->exchange([Command::of('GET', 'k')], Deadline::in(5_000)), WrongCredentialsException::class);

        self::assertDiagnostics($failure, Phase::Handshake, Execution::Rejected, 'HELLO', null);
        self::assertSame(self::bytes(...(new Handshake($config))->commands()), $transport->written, 'neither a fallback nor the command');
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen());
    }

    /** Scenario S04: a server in protected mode answers DENIED, RD_4630 with the server's advice. */
    #[Test]
    #[Group('fail-closed')]
    public function failsAServerInProtectedMode(): void
    {
        $denied = 'DENIED Redis is running in protected mode because protected mode is enabled and no password is set for the default user.';
        $connection = self::connection(new RecordedTransport(incoming: ['-' . $denied . "\r\n-DENIED x\r\n-DENIED x\r\n"]));

        $failure = self::failure(static fn() => $connection->open(Deadline::in(5_000)), ProtectedModeException::class);

        self::assertDiagnostics($failure, Phase::Handshake, Execution::Rejected, 'HELLO', null);
        self::assertSame($denied, $failure->diagnostics->serverError);
        self::assertStringContainsString('Set a password', $failure->getMessage());
    }

    #[Test]
    public function ignoresTheErrorsOfClientSetinfoFromOldServers(): void
    {
        $unknown = "-ERR unknown subcommand 'SETINFO'. Try CLIENT HELP.\r\n";
        $connection = self::connection(new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n" . $unknown . $unknown]));

        $connection->open(Deadline::in(5_000));

        self::assertSame(ConnectionState::Ready, $connection->state());
    }

    #[Test]
    #[Group('fail-closed')]
    public function failsADatabaseTheServerDoesNotHave(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE . "-ERR DB index is out of range\r\n"]);
        $connection = new Connection(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), database: 99), static fn(): RecordedTransport => $transport);

        $failure = self::failure(static fn() => $connection->open(Deadline::in(5_000)), CommandRejectedException::class);

        self::assertDiagnostics($failure, Phase::Handshake, Execution::Rejected, 'SELECT', null);
        self::assertFalse($transport->isOpen());
    }

    #[Test]
    #[Group('fail-closed')]
    public function failsAnExchangeThatTheHandshakeCouldNotFinishWithTheCommandNotSent(): void
    {
        $reading = self::connection(new RecordedTransport(incoming: [new IoFailure(fault: IoFault::TimedOut)]));
        $writing = self::connection(new RecordedTransport(sendFailure: new IoFailure(fault: IoFault::Reset), failAfterBytes: 5));

        $read = self::failure(static fn() => $reading->exchange([Command::of('INCR', 'k')], Deadline::in(5_000)), ReadTimedOutException::class);
        $written = self::failure(static fn() => $writing->exchange([Command::of('INCR', 'k')], Deadline::in(5_000)), ConnectionResetException::class);

        self::assertDiagnostics($read, Phase::Handshake, Execution::NotSent, 'HELLO', 2_000);
        self::assertDiagnostics($written, Phase::Handshake, Execution::NotSent, 'HELLO', 2_000);
    }

    #[Test]
    public function speaksResp2WhenPinned(): void
    {
        $transport = new RecordedTransport(incoming: ["+OK\r\n+OK\r\n", "+PONG\r\n"]);
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), protocol: Protocol::Resp2);
        $connection = new Connection($config, static fn(): RecordedTransport => $transport);

        $connection->exchange([Command::of('PING')], Deadline::in(5_000));

        self::assertSame(2, $connection->server()?->protocol);
        self::assertStringNotContainsString('HELLO', $transport->written);
    }

    #[Test]
    public function namesSubcommandsByTheCatalogOfTheServersFamily(): void
    {
        $valkey = "%2\r\n+server\r\n+valkey\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";
        $timeout = new IoFailure(fault: IoFault::TimedOut);
        $onValkey = self::connection(new RecordedTransport(incoming: [$valkey, $timeout]));
        $onRedis = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE, $timeout]));
        $configInfo = Command::of('CONFIG', 'INFO', 'maxmemory');

        $valkeys = self::failure(static fn() => $onValkey->exchange([$configInfo], Deadline::in(5_000)), ReadTimedOutException::class);
        $rediss = self::failure(static fn() => $onRedis->exchange([$configInfo], Deadline::in(5_000)), ReadTimedOutException::class);

        self::assertSame('CONFIG INFO', $valkeys->diagnostics->command, 'Valkey 9.2 has CONFIG INFO');
        self::assertSame('CONFIG', $rediss->diagnostics->command, 'Redis 8.12 does not');
    }

    /** @return iterable<string, array{Closure(): RecordedTransport, Protocol, class-string<\Throwable>}> */
    public static function failuresOfAnAttempt(): iterable
    {
        yield 'a connect' => [static fn(): RecordedTransport => new RecordedTransport(opens: [new IoFailure(fault: IoFault::Refused)]), Protocol::Auto, ConnectionRefusedException::class];
        yield 'a handshake that cannot switch' => [static fn(): RecordedTransport => new RecordedTransport(incoming: ["-NOPROTO unsupported protocol version\r\n+OK\r\n+OK\r\n"]), Protocol::Resp3, Resp3UnavailableException::class];
        yield 'a write' => [static fn(): RecordedTransport => new RecordedTransport(incoming: [self::HANDSHAKE], sendFailure: new IoFailure(fault: IoFault::Reset), failAfterBytes: strlen(self::handshake())), Protocol::Auto, ConnectionResetException::class];
        yield 'a read' => [static fn(): RecordedTransport => new RecordedTransport(incoming: [self::HANDSHAKE, new IoFailure(fault: IoFault::Closed)]), Protocol::Auto, ClosedByPeerException::class];
        yield 'an error reply' => [static fn(): RecordedTransport => new RecordedTransport(incoming: [self::HANDSHAKE, "-LOADING Redis is loading the dataset in memory\r\n"]), Protocol::Auto, ServerLoadingException::class];
    }

    /**
     * The attempt an exchange belongs to, in the diagnostics of each
     * failure, where a retry policy reads it (ADR-012).
     *
     * @param Closure(): RecordedTransport $transport
     * @param class-string<\Throwable> $class
     */
    #[Test]
    #[DataProvider('failuresOfAnAttempt')]
    public function recordsTheAttemptInTheDiagnosticsOfEveryFailure(Closure $transport, Protocol $protocol, string $class): void
    {
        $connection = new Connection(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), protocol: $protocol), $transport);
        $command = Command::of('GET', 'k');

        $failure = self::failure(static function () use ($connection, $command): mixed {
            $reply = $connection->exchange([$command], Deadline::in(5_000), attempt: new Attempt(number: 2, idempotent: true))[0];

            return $connection->valueOf($command, $reply);
        }, $class);

        self::assertSame([2, true], [self::diagnostics($failure)->attempt, self::diagnostics($failure)->idempotent]);
    }

    /**
     * Scenario S06: a persistent socket may be one an earlier request used,
     * so its handshake starts with RESET, in the same round trip, and asks
     * the transport for the socket of the configuration's key and process.
     */
    #[Test]
    public function startsAPersistentSocketsHandshakeWithResetUnderItsKey(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true);
        $transport = new RecordedTransport(incoming: ["+RESET\r\n" . self::HANDSHAKE, "+PONG\r\n"]);
        $connection = new Connection($config, static fn(): RecordedTransport => $transport, static fn(): int => 4_242);

        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value);
        self::assertSame(self::bytes(...(new Handshake($config))->commands()) . self::bytes(Command::of('PING')), $transport->written, 'one round trip');
        self::assertStringStartsWith("*1\r\n$5\r\nRESET\r\n*2\r\n$5\r\nHELLO\r\n$1\r\n3\r\n", $transport->written, 'RESET first, then HELLO');
        self::assertSame(['kariricode-redis-' . $config->reuseKey() . '-4242'], $transport->reuseKeys);
        self::assertSame('8.12.2', $connection->server()?->version, 'HELLO is read after RESET');
        self::assertTrue($transport->isOpen(), 'kept for the next exchange');

        $nameless = new RecordedTransport(incoming: ["+RESET\r\n" . self::HANDSHAKE]);
        new Connection($config, static fn(): RecordedTransport => $nameless, static fn(): false => false)->open(Deadline::in(5_000));
        self::assertSame(['kariricode-redis-' . $config->reuseKey() . '-0'], $nameless->reuseKeys, 'a process ID PHP could not read');
    }

    /** One node may be a primary and a replica of the same client within a minute, and `READONLY` belongs to a socket. */
    #[Test]
    public function keepsAPersistentSocketForEachRole(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true);
        $keys = [];
        foreach (NodeRole::cases() as $role) {
            $transport = new RecordedTransport(opens: [new IoFailure(fault: IoFault::Refused)]);
            self::failure(static function () use ($role, $config, $transport): void {
                Connection::inRole(role: $role, config: $config, transports: static fn(): RecordedTransport => $transport)->open(Deadline::in(1_000));
            }, ConnectionRefusedException::class);
            $keys[] = $transport->reuseKeys[0] ?? '';
        }

        self::assertCount(4, array_unique($keys));
        self::assertSame('kariricode-redis-' . $config->reuseKey() . '-' . getmypid(), $keys[0], 'a node of any role keeps the plain key');
        self::assertSame('kariricode-redis-' . $config->reuseKey() . '-ClusterReplica-' . getmypid(), $keys[3]);
    }

    /**
     * After RESET, each reply of the handshake is read for its own command:
     * the errors an old server gives `CLIENT SETINFO` are still ignored, and
     * wrong credentials still name `HELLO`.
     */
    #[Test]
    public function readsEachReplyAfterResetForItsOwnCommand(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), credentials: new Credentials('app', 'wrong'), persistent: true);
        $unknown = "-ERR unknown subcommand 'SETINFO'. Try CLIENT HELP.\r\n";
        $old = new Connection($config, static fn(): RecordedTransport => new RecordedTransport(incoming: ["+RESET\r\n%1\r\n+proto\r\n:3\r\n" . $unknown . $unknown]));

        $old->open(Deadline::in(5_000));
        self::assertSame(ConnectionState::Ready, $old->state());

        $refused = new Connection($config, static fn(): RecordedTransport => new RecordedTransport(incoming: ["+RESET\r\n-WRONGPASS invalid username-password pair or user is disabled.\r\n+OK\r\n+OK\r\n"]));
        $failure = self::failure(static fn() => $refused->open(Deadline::in(5_000)), WrongCredentialsException::class);
        self::assertDiagnostics($failure, Phase::Handshake, Execution::Rejected, 'HELLO', null);
    }

    /** Scenario S06: a reused socket that answers RESET with anything else held bytes of an earlier exchange; it is discarded unread. */
    #[Test]
    public function discardsAReusedSocketThatAnswersResetWithAnotherReply(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true);
        $transport = new RecordedTransport(incoming: ["+OK\r\n+RESET\r\n" . self::HANDSHAKE]);
        $connection = new Connection($config, static fn(): RecordedTransport => $transport);

        $failure = self::failure(static fn() => $connection->exchange([Command::of('GET', 'k')], Deadline::in(5_000)), UnexpectedReplyException::class);

        self::assertDiagnostics($failure, Phase::Handshake, Execution::NotSent, 'RESET', null);
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen());
        self::assertStringNotContainsString(self::bytes(Command::of('GET', 'k')), $transport->written, 'the command was never sent');
    }

    /** @return iterable<string, array{string}> */
    public static function refusalsOfReset(): iterable
    {
        yield 'Redis 7.0 and later' => ["-ERR unknown command 'RESET', with args beginning with: \r\n"];
        yield 'before, in backticks' => ["-ERR unknown command `RESET`, with args beginning with: \r\n"];
    }

    /** A server before 6.2 does not know RESET: its socket closes after each exchange and is never reused (ADR-008). */
    #[Test]
    #[DataProvider('refusalsOfReset')]
    public function closesTheSocketOfAServerThatCannotResetAfterEachExchange(string $refusal): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true);
        $transport = new RecordedTransport(incoming: [$refusal . self::HANDSHAKE, "+PONG\r\n", $refusal . self::HANDSHAKE, "+PONG\r\n"]);
        $connection = new Connection($config, static fn(): RecordedTransport => $transport);

        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value);
        self::assertFalse($transport->isOpen(), 'closed after the exchange');
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value, 'a new socket for the next');
        self::assertCount(2, $transport->reuseKeys);
    }

    #[Test]
    public function refusesAnotherErrorToResetAsBytesOfAnEarlierExchange(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true);
        $transport = new RecordedTransport(incoming: ["-ERR unknown command 'FLUSHEVERYTHING', with args beginning with: \r\n+RESET\r\n" . self::HANDSHAKE]);
        $connection = new Connection($config, static fn(): RecordedTransport => $transport);

        self::failure(static fn() => $connection->exchange([Command::of('PING')], Deadline::in(5_000)), UnexpectedReplyException::class);
        self::assertFalse($transport->isOpen());
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesAHelloReplyThatIsNeitherItsMapNorAnError(): void
    {
        $transport = new RecordedTransport(incoming: ["+OK\r\n+OK\r\n+OK\r\n"]);
        $connection = self::connection($transport);

        $failure = self::failure(static fn() => $connection->exchange([Command::of('PING')], Deadline::in(5_000)), UnexpectedReplyException::class);

        self::assertDiagnostics($failure, Phase::Handshake, Execution::NotSent, 'HELLO', null);
        self::assertSame(ConnectionState::Closed, $connection->state());
        self::assertFalse($transport->isOpen());
    }

    /**
     * An exchange that something outside the connection broke off (here a
     * listener that throws) leaves a reply due: the next exchange closes the
     * socket instead of reading it as its own.
     */
    #[Test]
    public function discardsAnExchangeThatSomethingOutsideBrokeOff(): void
    {
        $push = ">2\r\n+message\r\n+news\r\n";
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE . $push . "+LATE\r\n", self::HANDSHAKE, "+PONG\r\n"]);
        $connection = self::connection($transport, static function (Frame $frame): void {
            throw new \RuntimeException('the listener failed');
        });

        try {
            $connection->exchange([Command::of('PING')], Deadline::in(5_000));
            self::fail('the listener did not throw');
        } catch (\RuntimeException) {
            self::assertSame(ConnectionState::Busy, $connection->state(), 'a reply is still due');
        }

        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value, 'never the late reply');
        self::assertSame(2, substr_count($transport->written, 'HELLO'), 'on a new socket');
    }

    /**
     * The shutdown function of a persistent connection holds it during an
     * exchange, so a fatal error cannot free it with a reply due, and lets
     * it go after, so an idle one is never kept alive (ADR-008).
     */
    #[Test]
    public function holdsAPersistentConnectionForTheShutdownOnlyWhileAnExchangeIsUnderWay(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true);
        $idle = new Connection($config, static fn(): RecordedTransport => new RecordedTransport(incoming: ["+RESET\r\n" . self::HANDSHAKE, "+PONG\r\n"]));
        $idle->exchange([Command::of('PING')], Deadline::in(5_000));
        $released = \WeakReference::create($idle);
        unset($idle);
        gc_collect_cycles();

        self::assertNull($released->get(), 'an idle connection is not kept alive');

        $listener = static function (Frame $frame): void {
            throw new \RuntimeException('the listener failed');
        };
        $busy = new Connection($config, static fn(): RecordedTransport => new RecordedTransport(incoming: ["+RESET\r\n" . self::HANDSHAKE . ">2\r\n+message\r\n+news\r\n"]), pushes: $listener);
        try {
            $busy->exchange([Command::of('PING')], Deadline::in(5_000));
        } catch (\RuntimeException) {
        }
        $held = \WeakReference::create($busy);
        unset($busy);
        gc_collect_cycles();

        self::assertNotNull($held->get(), 'held for the shutdown function, which closes its socket');
        $held->get()->closeUnlessIdle();

        $own = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => new RecordedTransport(incoming: [self::HANDSHAKE . ">2\r\n+message\r\n+news\r\n"]), pushes: $listener);
        try {
            $own->exchange([Command::of('PING')], Deadline::in(5_000));
        } catch (\RuntimeException) {
        }
        $freed = \WeakReference::create($own);
        unset($own);
        gc_collect_cycles();

        self::assertNull($freed->get(), 'a socket of its own closes with the connection');
    }

    /** A router opens a node to know whether it answers, before it chooses it: once, and again after the server closed it. */
    #[Test]
    public function getsReadyWithoutACommandAndOnlyWhenItIsNot(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, self::HANDSHAKE, "+PONG\r\n"]);
        $connection = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $connection->ready(Deadline::in(5_000));
        $connection->ready(Deadline::in(5_000));
        self::assertSame([ConnectionState::Ready, 1], [$connection->state(), substr_count($transport->written, 'HELLO')]);

        $transport->closeByPeer();
        $connection->ready(Deadline::in(5_000), new Attempt(number: 2));
        self::assertSame([ConnectionState::Ready, 2], [$connection->state(), substr_count($transport->written, 'HELLO')]);
        self::assertSame('PONG', $connection->exchange([Command::of('PING')], Deadline::in(5_000))[0]->value);
        self::assertSame(2, substr_count($transport->written, 'HELLO'), 'the exchange takes the socket that is ready');
    }

    /** The replies of a handshake that a fatal error broke off would be read by the next request, as an exchange's would. */
    #[Test]
    public function holdsAPersistentConnectionForTheShutdownWhileItGetsReady(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true);
        $busy = new Connection($config, static fn(): RecordedTransport => new RecordedTransport(incoming: ["+RESET\r\n>2\r\n+message\r\n+news\r\n"]), pushes: static function (Frame $frame): void {
            throw new \RuntimeException('the listener failed');
        });
        try {
            $busy->ready(Deadline::in(5_000));
        } catch (\RuntimeException) {
        }
        $held = \WeakReference::create($busy);
        unset($busy);
        gc_collect_cycles();

        self::assertSame(ConnectionState::Handshaking, $held->get()?->state(), 'held for the shutdown function, which closes its socket');
        $held->get()->closeUnlessIdle();

        $idle = new Connection($config, static fn(): RecordedTransport => new RecordedTransport(incoming: ["+RESET\r\n" . self::HANDSHAKE]));
        $idle->ready(Deadline::in(5_000));
        $released = \WeakReference::create($idle);
        unset($idle);
        gc_collect_cycles();

        self::assertNull($released->get(), 'an idle connection is not kept alive');
    }

    #[Test]
    public function holdsItForTheShutdownDuringAnExchangeOnTheSameSocketAsWell(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true);
        $transport = new RecordedTransport(incoming: ["+RESET\r\n" . self::HANDSHAKE, "+OK\r\n", ">2\r\n+message\r\n+news\r\n"]);
        $busy = new Connection($config, static fn(): RecordedTransport => $transport, pushes: static function (Frame $frame): void {
            throw new \RuntimeException('the listener failed');
        });
        $busy->exchange([Command::of('WATCH', 'a')], Deadline::in(5_000));
        $session = $busy->session();
        self::assertNotNull($session);
        try {
            $busy->exchangeOn(session: $session, commands: [Command::of('EXEC')], operation: Deadline::in(5_000));
            self::fail('the listener did not throw');
        } catch (\RuntimeException) {
        }
        $held = \WeakReference::create($busy);
        unset($busy);
        gc_collect_cycles();

        self::assertNotNull($held->get(), 'held for the shutdown function, which closes its socket');
        $held->get()->closeUnlessIdle();
        self::assertFalse($transport->isOpen());
    }

    #[Test]
    public function closesOnlyASocketThatIsNotIdleAndOnlyInItsOwnProcess(): void
    {
        $pid = 7;
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n"]);
        $connection = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport, static function () use (&$pid): int {
            return $pid;
        });
        $connection->exchange([Command::of('PING')], Deadline::in(5_000));

        $connection->closeUnlessIdle();
        self::assertTrue($transport->isOpen(), 'idle');

        $broken = new RecordedTransport(incoming: [self::HANDSHAKE . ">2\r\n+message\r\n+news\r\n"]);
        $busy = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $broken, static function () use (&$pid): int {
            return $pid;
        }, static function (Frame $frame): void {
            throw new \RuntimeException('the listener failed');
        });
        try {
            $busy->exchange([Command::of('PING')], Deadline::in(5_000));
        } catch (\RuntimeException) {
        }

        $pid = 8;
        $busy->closeUnlessIdle();
        self::assertTrue($broken->isOpen(), 'a child of fork() lets the parent\'s socket be');

        $pid = 7;
        $busy->closeUnlessIdle();
        self::assertFalse($broken->isOpen());
        self::assertSame(ConnectionState::Closed, $busy->state());
    }

    #[Test]
    public function refusesToOpenWhatIsAlreadyOpen(): void
    {
        $connection = self::connection(new RecordedTransport(incoming: [self::HANDSHAKE]));
        $connection->open(Deadline::in(1_000));

        $this->expectException(IllegalConnectionStateException::class);

        $connection->open(Deadline::in(1_000));
    }

    #[Test]
    public function numbersEachSocketItOpens(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "+PONG\r\n", self::HANDSHAKE, "+PONG\r\n"]);
        $connection = self::connection($transport);

        self::assertNull($connection->session(), 'no socket before the first exchange');
        $connection->exchange([Command::of('PING')], Deadline::in(1_000));
        self::assertSame(1, $connection->session());
        $connection->close();
        self::assertNull($connection->session(), 'none while closed');
        $connection->exchange([Command::of('PING')], Deadline::in(1_000));
        self::assertSame(2, $connection->session(), 'the second socket');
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

    /** The bytes of a default handshake: HELLO 3 and the library's name and version. */
    private static function handshake(): string
    {
        return self::bytes(...(new Handshake(new ClientConfig(Endpoint::tcp('127.0.0.1'))))->commands());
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
