<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\ReplicaReads;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\Enum\ConnectionEvent;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Enum\NodeRole;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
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
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\Exception\RoleMismatchException;
use KaririCode\Redis\Exception\ReplyLimitExceededException;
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
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\IoFailure;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\ServerInfo;

/**
 * One connection to one node (SPEC-001 §6, ADR-008): it opens a socket
 * through its transport, writes a batch of commands whole, reads one reply
 * for each, and keeps the state machine of §6.1 in step with what happened.
 * Every wait is bounded twice, by its own budget (connect, or read for each
 * write and each reply) and by the operation's deadline, and a failure
 * names the one that ran out. On any doubt (a timeout, an end of file, a
 * reset, bytes that break the grammar) the connection is poisoned: its
 * socket is closed and never read again, and the next exchange opens a new
 * one, so a late reply is never taken for another command's.
 *
 * A connection to a replica (`inRole()`) refuses, before it sends anything,
 * a command that a replica may not answer: the server may take the write
 * and lose it (`replica-read-only no`), so the rule does not rest on the
 * router that chose the node (ADR-013).
 *
 * A process ID other than the one that opened the socket means `fork()`:
 * the inherited socket belongs to the parent, so the connection lets go of
 * it without a byte written or read and opens its own (ADR-008).
 *
 * A persistent socket (§6.2) is the process's socket of the configuration's
 * reuse key and process ID, which an earlier request may have used: its
 * handshake starts with `RESET`, whose reply must be `RESET`, so bytes an
 * earlier exchange left are never read as a reply. The socket is kept only
 * idle: a shutdown function closes it when the process ends in the middle
 * of an exchange, after a fatal error too (`ShutdownGuard`), and the next
 * exchange closes it when something outside the connection broke the last
 * one off.
 *
 * Preconditions: each exchange has at least one command; pushes go to the
 * listener given, and are dropped without one, until the modules of M5
 * take them (ADR-018).
 *
 * Thread-safety: one per caller; it holds the socket and the bytes read
 * ahead of the next reply.
 *
 * Side effects: network I/O through the transport; with a persistent
 * socket, a shutdown function, which PHP keeps until the process ends.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\Connection;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Deadline;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // the handshake's replies (HELLO's map, OK twice), then the batch's
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "+PONG\r\n:1\r\n"]);
 * $connection = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn() => $transport);
 *
 * [$pong, $one] = $connection->exchange([Command::of('PING'), Command::of('INCR', 'hits')], Deadline::in(5_000));
 * assert($pong->value === 'PONG' && $one->value === 1 && $connection->server()?->protocol === 3);
 * ```
 *
 * References: ADR-003; ADR-005; ADR-008; ADR-009; ADR-013; SPEC-001 §4.5,
 * §6, §8.5, §9.1, §9.3; PHP manual, register_shutdown_function() (it runs
 * after a fatal error, which skips destructors).
 *
 * @internal
 */
final class Connection
{
    /** The node the connection talks to: the configuration's endpoint. */
    private readonly Endpoint $endpoint;

    private readonly Encoder $encoder;

    private readonly CommandCatalog $catalog;

    /** @var Closure(): (int|false) */
    private readonly Closure $processId;

    /** @var Closure(Frame): void */
    private readonly Closure $pushes;

    private Lifecycle $lifecycle;

    private Transport $transport;

    private Parser $parser;

    /** The process that opened the socket: no other one may use it. */
    private int|false $owner = false;

    /** What the server said about itself in the handshake. */
    private ?ServerInfo $server = null;

    /** False after a server refused `RESET` (before 6.2): its socket is then closed after each exchange (ADR-008). */
    private bool $reusable = true;

    /** How many sockets this connection has opened: a transaction's `WATCH` lives on one (SPEC-001 §8.3). */
    private int $opens = 0;

    /** Holds the connection during each exchange on a persistent socket, for the shutdown function. */
    private readonly ?ShutdownGuard $guard;

    /** What each handshake checks of the node, or tells it (SPEC-001 §4.5). */
    private NodeRole $role = NodeRole::Any;

    /** Bytes the exchange in progress has written, for its diagnostics. */
    private int $written = 0;

    /** Bytes the exchange in progress has read, for its diagnostics. */
    private int $received = 0;

    /** The attempt the exchange in progress belongs to, for its diagnostics. */
    private Attempt $attempt;

    /** @var list<Command> the commands written whose replies are still to read */
    private array $pending = [];

    /**
     * @param Closure(): Transport $transports makes the transport of each socket the connection opens
     * @param (Closure(): (int|false))|null $processId reads the current process ID; getmypid() by default
     * @param (Closure(Frame): void)|null $pushes takes each RESP3 push that arrives between replies
     *
     * @throws InvalidOptionException when the configuration's endpoint is a Sentinel service, not a node
     */
    public function __construct(
        private readonly ClientConfig $config,
        private readonly Closure $transports,
        ?Closure $processId = null,
        ?Closure $pushes = null,
    ) {
        $this->endpoint = $config->endpoint instanceof Endpoint ? $config->endpoint : throw InvalidOptionException::endpointNotANode();
        $this->encoder = new Encoder();
        $this->catalog = new CommandCatalog();
        $this->processId = $processId ?? static fn(): int|false => getmypid();
        $this->pushes = $pushes ?? static function (Frame $push): void {};
        $this->lifecycle = Lifecycle::closed();
        $this->attempt = new Attempt();
        $this->transport = ($transports)();
        $this->parser = new Parser($config->limits);

        $this->guard = $config->persistent ? new ShutdownGuard() : null;
        if ($this->guard !== null) {
            register_shutdown_function($this->guard->closeAtShutdown(...));
        }
    }

    /**
     * A connection to a node of a role: every handshake checks that a node
     * a Sentinel named answers `ROLE` as one, so no command reaches a node
     * of another role (SPEC-001 §7.2), and tells a cluster's replica to
     * answer reads (§7.3). To a replica it sends only reads.
     *
     * @param Closure(): Transport $transports makes the transport of each socket the connection opens
     *
     * @throws InvalidOptionException when the configuration's endpoint is a Sentinel service, not a node
     */
    public static function inRole(NodeRole $role, ClientConfig $config, Closure $transports): self
    {
        $connection = new self($config, $transports);
        $connection->role = $role;

        return $connection;
    }

    /** Where the connection stands in the table of SPEC-001 §6.1. */
    public function state(): ConnectionState
    {
        return $this->lifecycle->state;
    }

    /**
     * Opens the socket, and TLS when configured, within the connect budget
     * and the operation's deadline, then runs the handshake of SPEC-001
     * §4.5: the protocol, the credentials, the client name, the library's
     * name and version and the database, in one round trip, and a second
     * one in RESP2 when the server cannot switch.
     *
     * @throws ConnectionRefusedException|HostUnresolvedException|ConnectTimedOutException|TlsHandshakeFailedException|OperationDeadlineExceededException
     * @throws RedisException the exception of an error reply to the handshake, such as WrongCredentialsException
     * @param Attempt $attempt the attempt this opening serves, which the diagnostics of a failure record
     *
     * @throws Resp3UnavailableException when RESP3 is required and the server cannot switch
     * @throws RoleMismatchException when the node answers ROLE with another role than the one checked
     * @throws IllegalConnectionStateException when the connection is not closed
     */
    public function open(Deadline $operation, Attempt $attempt = new Attempt()): void
    {
        $this->attempt = $attempt;
        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Open);
        ++$this->opens;
        $this->owner = ($this->processId)();
        $this->parser = new Parser($this->config->limits);
        $connect = Deadline::in($this->config->timeouts->connectMs)->earliest($operation);

        $failure = $this->transport->open(endpoint: $this->endpoint, tls: $this->config->tls, deadline: $connect, reuseKey: $this->reuseKey());
        if ($failure !== null) {
            $this->lifecycle = $this->lifecycle->after(ConnectionEvent::ConnectFailed);
            $diagnostics = new Diagnostics(
                node: $this->node(),
                phase: Phase::Connect,
                execution: Execution::NotSent,
                idempotent: $this->attempt->idempotent,
                elapsedMs: $connect->elapsedMs(hrtime(true)),
                limitMs: $connect->limitMs,
                attempt: $this->attempt->number,
                systemError: $failure->detail,
            );

            throw match (true) {
                $failure->fault === IoFault::Unresolved => HostUnresolvedException::byResolver($diagnostics),
                $failure->fault === IoFault::TlsFailed => TlsHandshakeFailedException::withNode($diagnostics),
                $failure->fault !== IoFault::TimedOut => ConnectionRefusedException::byNode($diagnostics),
                $connect === $operation => OperationDeadlineExceededException::beforeItEnded($diagnostics),
                default => ConnectTimedOutException::withinBudget($diagnostics),
            };
        }

        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::SocketReady);
        $this->handshake($operation);
        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::HandshakeDone);
    }

    /**
     * Opens the connection now, when it is not open and idle, as its next
     * exchange would: for a router that must know whether a node answers,
     * and in its role, before it chooses the node (SPEC-001 §7.2).
     *
     * @param Attempt $attempt the attempt this opening serves, which the diagnostics of a failure record
     *
     * @throws RedisException as open()
     */
    public function ready(Deadline $operation, Attempt $attempt = new Attempt()): void
    {
        if ($this->tidy() === ConnectionState::Ready) {
            return;
        }

        $this->guard?->watch($this);
        $this->open($operation, $attempt);
        $this->guard?->release();
    }

    /**
     * Writes the commands as one batch and reads a reply for each, opening
     * the connection first when it is closed.
     *
     * @param non-empty-list<Command> $commands
     * @param array<int, int|null> $readBudgets the read budget of the reply to the command at a position, in
     *                                          milliseconds, or null for none: a blocking command's block time
     *                                          plus the read budget (ADR-009); the configured one elsewhere
     * @param Attempt $attempt the attempt this exchange is, which the diagnostics of a failure record
     *
     * @return list<Frame> the replies, in the order of the commands; an error reply is a frame too
     *
     * @throws CommandNotAllowedException when the node is a replica and one of the commands is not a read
     * @throws ConnectionRefusedException|HostUnresolvedException|ConnectTimedOutException|TlsHandshakeFailedException when opening fails
     * @throws WriteTimedOutException|ReadTimedOutException|ClosedByPeerException|ConnectionResetException|OperationDeadlineExceededException
     * @throws MalformedFrameException|ReplyLimitExceededException when a reply breaks the grammar or a limit
     */
    public function exchange(array $commands, Deadline $operation, array $readBudgets = [], Attempt $attempt = new Attempt()): array
    {
        $this->send(commands: $commands, operation: $operation, attempt: $attempt);

        return $this->collect(operation: $operation, readBudgets: $readBudgets);
    }

    /**
     * The first half of exchange(): writes the commands as one batch,
     * opening the connection first when it is closed; collect() reads
     * their replies. Between the two, the connection is busy, so a client
     * can write to every node of a cluster before it reads any reply
     * (SPEC-001 §8.2); one left busy is closed before its next exchange.
     *
     * @param non-empty-list<Command> $commands
     *
     * @throws CommandNotAllowedException when the node is a replica and one of the commands is not a read
     * @throws ConnectionRefusedException|HostUnresolvedException|ConnectTimedOutException|TlsHandshakeFailedException when opening fails
     * @throws WriteTimedOutException|ClosedByPeerException|ConnectionResetException|OperationDeadlineExceededException
     */
    public function send(array $commands, Deadline $operation, Attempt $attempt = new Attempt()): void
    {
        if ($this->role->isReplica()) {
            $this->refuseAllButReads($commands);
        }

        $this->attempt = $attempt;
        $this->tidy();
        $this->guard?->watch($this);
        if ($this->lifecycle->state === ConnectionState::Closed) {
            $this->open($operation, $attempt);
        }

        $this->begin(commands: $commands, operation: $operation);
    }

    /**
     * The second half of exchange(): reads a reply for each command send()
     * wrote; a reply that breaks the grammar or a limit poisons the
     * connection.
     *
     * @param array<int, int|null> $readBudgets as exchange() takes them
     *
     * @return list<Frame> the replies, in the order of the commands
     *
     * @throws ReadTimedOutException|ClosedByPeerException|ConnectionResetException|OperationDeadlineExceededException
     * @throws MalformedFrameException|ReplyLimitExceededException when a reply breaks the grammar or a limit
     */
    public function collect(Deadline $operation, array $readBudgets = []): array
    {
        $replies = $this->replies(operation: $operation, readBudgets: $readBudgets);
        if (!$this->reusable) {
            $this->close();
        }

        $this->guard?->release();

        return $replies;
    }

    /**
     * As `exchange()`, on the socket session() numbered $session and no
     * other: null, with nothing sent, when that one is gone, one the server
     * closed while it was idle included. What lives on a socket, a `WATCH`,
     * went with it, and a new socket would run the commands without it
     * (SPEC-001 §8.3).
     *
     * @param non-empty-list<Command> $commands
     *
     * @return list<Frame>|null the replies, in the order of the commands; an error reply is a frame too
     *
     * @throws CommandNotAllowedException when the node is a replica and one of the commands is not a read
     * @throws WriteTimedOutException|ReadTimedOutException|ClosedByPeerException|ConnectionResetException|OperationDeadlineExceededException
     * @throws MalformedFrameException|ReplyLimitExceededException when a reply breaks the grammar or a limit
     */
    public function exchangeOn(int $session, array $commands, Deadline $operation): ?array
    {
        if ($this->role->isReplica()) {
            $this->refuseAllButReads($commands);
        }

        $this->attempt = new Attempt();
        $this->tidy();
        if ($this->session() !== $session) {
            return null;
        }

        $this->guard?->watch($this);
        $this->begin(commands: $commands, operation: $operation);

        return $this->collect($operation);
    }

    /**
     * Readies the connection for its next exchange without writing a byte
     * and returns the state that remains: `Ready`, an idle socket of this
     * process that the server has not closed, or `Closed`. It lets go of a
     * socket another process owns (ADR-008), closes one left in the middle
     * of an exchange, and closes one the server closed while it was idle,
     * so the next exchange opens a new one before it sends anything
     * (SPEC-001 §6.6), and a router finds the node again first (§7.2).
     */
    public function tidy(): ConnectionState
    {
        $this->letGoAfterFork();
        $this->closeUnlessIdle();
        if ($this->lifecycle->state === ConnectionState::Ready && $this->transport->isClosedByPeer()) {
            $this->close();
        }

        return $this->lifecycle->state;
    }

    /** The node the connection talks to, as diagnostics name it. */
    public function node(): string
    {
        return $this->endpoint->label();
    }

    /**
     * The socket the connection holds, numbered by the sockets it has
     * opened; null while none is open and idle in this process. A `WATCH`
     * lives on one socket, so it still holds while this stays the same
     * (SPEC-001 §8.3).
     */
    public function session(): ?int
    {
        return $this->lifecycle->state === ConnectionState::Ready && ($this->processId)() === $this->owner ? $this->opens : null;
    }

    /**
     * Throws RD_4678 for a transaction the server discarded at `EXEC`, with
     * the words of the queued command it refused (SPEC-001 §8.3).
     *
     * @throws TransactionDiscardedException always
     */
    public function discarded(Command $refused, ErrorReply $error): never
    {
        throw TransactionDiscardedException::byServer(new Diagnostics(
            node: $this->node(),
            phase: Phase::Read,
            execution: Execution::Rejected,
            idempotent: $this->attempt->idempotent,
            command: $this->name($refused),
            bytesWritten: $this->written,
            bytesRead: $this->received,
            attempt: $this->attempt->number,
            serverError: $error->withoutArguments(),
        ));
    }

    /** What the server said about itself in the handshake; null before the first one. */
    public function server(): ?ServerInfo
    {
        return $this->server;
    }

    /**
     * The value of a reply to $command, or the exception of its code when
     * the whole reply is an error (SPEC-001 §9.2); an error inside an
     * aggregate stays a value at its position (ADR-004). The exception
     * carries the server's words with any repeated argument cut.
     *
     * @throws RedisException the exception of the error's code
     */
    public function valueOf(Command $command, Frame $reply): mixed
    {
        $error = $reply->value;
        if (!$error instanceof ErrorReply) {
            return $error;
        }

        $diagnostics = new Diagnostics(
            node: $this->node(),
            phase: $this->lifecycle->state === ConnectionState::Handshaking ? Phase::Handshake : Phase::Read,
            execution: Execution::Rejected,
            idempotent: $this->attempt->idempotent,
            command: $this->name($command),
            bytesWritten: $this->written,
            bytesRead: $this->received,
            attempt: $this->attempt->number,
            serverError: $error->withoutArguments(),
        );

        throw match ($error->code()) {
            RedisCode::CommandRejected => CommandRejectedException::byServer($diagnostics),
            RedisCode::WrongType => WrongTypeException::byServer($diagnostics),
            RedisCode::NotAuthenticated => NotAuthenticatedException::byServer($diagnostics),
            RedisCode::WrongCredentials => WrongCredentialsException::byServer($diagnostics),
            RedisCode::PermissionDenied => NoPermissionException::byServer($diagnostics),
            RedisCode::OutOfMemory => ServerOutOfMemoryException::byServer($diagnostics),
            RedisCode::MaxClientsReached => MaxClientsReachedException::byServer($diagnostics),
            RedisCode::ServerLoading => ServerLoadingException::byServer($diagnostics),
            RedisCode::ScriptBusy => ScriptBusyException::byServer($diagnostics),
            RedisCode::ReadOnlyReplica => ReadOnlyReplicaException::byServer($diagnostics),
            RedisCode::MasterDown => MasterDownException::byServer($diagnostics),
            RedisCode::ClusterDown => ClusterDownException::byServer($diagnostics),
            RedisCode::TryAgain => TryAgainException::byServer($diagnostics),
            RedisCode::CrossSlot => CrossSlotException::byServer($diagnostics),
            RedisCode::PersistenceFailed => PersistenceFailedException::byServer($diagnostics),
            RedisCode::NotEnoughReplicas => NotEnoughReplicasException::byServer($diagnostics),
            RedisCode::ScriptNotFound => ScriptNotFoundException::byServer($diagnostics),
            RedisCode::TransactionDiscarded => TransactionDiscardedException::byServer($diagnostics),
            RedisCode::GroupExists => GroupExistsException::byServer($diagnostics),
            RedisCode::GroupNotFound => GroupNotFoundException::byServer($diagnostics),
            RedisCode::KeyExists => KeyExistsException::byServer($diagnostics),
            RedisCode::ProtocolUnsupported => ProtocolUnsupportedException::byServer($diagnostics),
            RedisCode::ProtectedMode => ProtectedModeException::byServer($diagnostics),
            RedisCode::ClusterRedirectUnexpected => ClusterRedirectUnexpectedException::byServer($diagnostics),
            default => ServerErrorException::byServer($diagnostics),
        };
    }

    /**
     * Closes the socket, a persistent one too, which then ends; the next
     * exchange opens a new one.
     */
    public function close(): void
    {
        $this->letGoAfterFork();
        $this->transport->close();
        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Close);
    }

    /**
     * Closes the socket when the connection is not idle (opening, shaking
     * hands, or owing replies): an exchange that something outside the
     * connection broke off, such as a fatal error or an exception from a
     * listener, leaves bytes that the next exchange, or the next request on
     * a persistent socket, would read as its own (ADR-008). A process other
     * than the owner lets the socket be.
     */
    public function closeUnlessIdle(): void
    {
        $state = $this->lifecycle->state;
        if ($state === ConnectionState::Ready || $state === ConnectionState::Closed || ($this->processId)() !== $this->owner) {
            return;
        }

        $this->transport->close();
        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Close);
    }

    /**
     * Keeps a command that is not a read off a replica, whatever path led
     * it here (ADR-013).
     *
     * @param non-empty-list<Command> $commands
     *
     * @throws CommandNotAllowedException
     */
    private function refuseAllButReads(array $commands): void
    {
        $reads = new ReplicaReads($this->catalog);
        foreach ($commands as $command) {
            if (!$reads->allows($command)) {
                throw CommandNotAllowedException::reachesAReplica($command->name);
            }
        }
    }

    /**
     * Writes the commands and reads a reply for each, in the handshake.
     *
     * @param non-empty-list<Command> $commands
     *
     * @return list<Frame>
     */
    private function roundTrip(array $commands, Deadline $operation): array
    {
        $this->begin(commands: $commands, operation: $operation);

        return $this->replies($operation);
    }

    /**
     * Writes the commands as one batch and keeps them, whose replies come next.
     *
     * @param non-empty-list<Command> $commands
     */
    private function begin(array $commands, Deadline $operation): void
    {
        $this->written = 0;
        $this->received = 0;
        $this->write($commands, $operation);
        $this->pending = $commands;
    }

    /**
     * Reads a reply for each command written; a reply that breaks the
     * grammar or a limit poisons the connection.
     *
     * @param array<int, int|null> $readBudgets as exchange() takes them
     *
     * @return list<Frame>
     */
    private function replies(Deadline $operation, array $readBudgets = []): array
    {
        $commands = $this->pending;
        $this->pending = [];
        try {
            $replies = [];
            foreach ($commands as $index => $command) {
                $budget = array_key_exists($index, $readBudgets) ? $readBudgets[$index] : $this->config->timeouts->readMs;
                $deadline = ($budget === null ? Deadline::none() : Deadline::in($budget))->earliest($operation);
                $replies[] = $this->reply(command: $command, deadline: $deadline, operation: $operation);
                $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Replied);
            }

            return $replies;
        } catch (MalformedFrameException|ReplyLimitExceededException $broken) {
            $this->poison();

            throw $broken;
        }
    }

    /**
     * The first round trip (SPEC-001 §4.5): `RESET` first on a persistent
     * socket (§6.2), then `HELLO 3` or the RESP2 plan; on a server that
     * cannot switch, the RESP2 plan in a second round trip, unless RESP3 is
     * required. An error reply to a command other than `CLIENT SETINFO`
     * fails the handshake and poisons the connection; wrong credentials
     * never fall back (ADR-004).
     */
    private function handshake(Deadline $operation): void
    {
        $plan = new Handshake($this->config, $this->role);
        $commands = $plan->commands();
        $replies = $this->roundTrip($commands, $operation);
        if ($plan->resets()) {
            $this->reusable = $this->resetBy(plan: $plan, reply: $replies[0]);
            $commands = array_slice(array: $commands, offset: 1);
            $replies = array_slice(array: $replies, offset: 1);
        }

        $switched = $plan->asksForResp3() && !$plan->cannotSwitch($replies[0]);
        if ($plan->asksForResp3() && !$switched) {
            $this->fallBackFrom($replies[0]);
            $commands = $plan->fallback();
            $replies = $this->roundTrip($commands, $operation);
        }

        try {
            foreach ($commands as $index => $command) {
                if ($command->name === 'ROLE') {
                    $this->checkRole($plan, $this->valueOf($command, $replies[$index]));
                } elseif (!$plan->isOptional($command)) {
                    $this->valueOf($command, $replies[$index]);
                }
            }
        } catch (RedisException $refused) {
            $this->poison();

            throw $refused;
        }

        $this->server = $switched ? $this->serverFrom($replies[0]) : new ServerInfo(protocol: 2);
    }

    /**
     * Fails the handshake when the node answered `ROLE` with another role
     * than the one checked: a Sentinel named it with stale information, a
     * failover has not ended, or a replica is still making its copy
     * (SPEC-001 §7.2). The diagnostics name the role, and a replica's link
     * state after it.
     *
     * @throws RoleMismatchException
     */
    private function checkRole(Handshake $plan, mixed $answered): void
    {
        $words = is_array($answered) ? array_map(static fn(mixed $word): string => is_string($word) ? $word : '', $answered) : [];
        $role = $words[0] ?? '';
        $link = $words[3] ?? '';
        if ($plan->isAnsweredBy(role: $role, link: $link)) {
            return;
        }

        $diagnostics = new Diagnostics(
            node: $this->node(),
            phase: Phase::Handshake,
            execution: Execution::NotSent,
            idempotent: $this->attempt->idempotent,
            command: 'ROLE',
            bytesWritten: $this->written,
            bytesRead: $this->received,
            attempt: $this->attempt->number,
            serverError: trim($role . ' ' . $link),
        );

        throw match ($this->role) {
            NodeRole::Replica => RoleMismatchException::notReplica($diagnostics),
            default => RoleMismatchException::notPrimary($diagnostics),
        };
    }

    /**
     * Whether the socket may serve another exchange after the reply to
     * `RESET` (§6.2): yes for `RESET`; no for a server that does not know
     * the command (before 6.2), whose socket then closes after each
     * exchange. Any other reply is a byte of an earlier exchange, which
     * poisons the connection.
     *
     * @throws UnexpectedReplyException
     */
    private function resetBy(Handshake $plan, Frame $reply): bool
    {
        if ($reply->value === 'RESET') {
            return true;
        }

        if ($plan->cannotReset($reply)) {
            return false;
        }

        $diagnostics = new Diagnostics(
            node: $this->node(),
            phase: Phase::Handshake,
            execution: Execution::NotSent,
            idempotent: $this->attempt->idempotent,
            command: 'RESET',
            bytesWritten: $this->written,
            bytesRead: $this->received,
            attempt: $this->attempt->number,
        );
        $this->poison();

        throw UnexpectedReplyException::toReset($diagnostics);
    }

    /**
     * The RESP2 plan follows a server that cannot switch, unless RESP3 is
     * required (RD_4653).
     *
     * @throws Resp3UnavailableException
     */
    private function fallBackFrom(Frame $hello): void
    {
        if ($this->config->protocol !== Protocol::Resp3) {
            return;
        }

        $diagnostics = new Diagnostics(
            node: $this->node(),
            phase: Phase::Handshake,
            execution: Execution::Rejected,
            idempotent: $this->attempt->idempotent,
            command: 'HELLO',
            attempt: $this->attempt->number,
            serverError: $hello->value instanceof ErrorReply ? $hello->value->withoutArguments() : '',
        );
        $this->poison();

        throw Resp3UnavailableException::byServer($diagnostics);
    }

    /**
     * What `HELLO 3` said of the server: its map. Anything else means the
     * replies are out of step with the commands, which poisons the
     * connection.
     *
     * @throws UnexpectedReplyException
     */
    private function serverFrom(Frame $hello): ServerInfo
    {
        if ($hello->value instanceof Map) {
            return ServerInfo::fromHello($hello->value);
        }

        $diagnostics = new Diagnostics(
            node: $this->node(),
            phase: Phase::Handshake,
            execution: Execution::NotSent,
            idempotent: $this->attempt->idempotent,
            command: 'HELLO',
            bytesWritten: $this->written,
            bytesRead: $this->received,
            attempt: $this->attempt->number,
        );
        $this->poison();

        throw UnexpectedReplyException::toHello($diagnostics);
    }

    /**
     * Writes the commands whole, within the read budget and the operation's
     * deadline; each command is one reply due from its first byte.
     *
     * @param non-empty-list<Command> $commands
     */
    private function write(array $commands, Deadline $operation): void
    {
        $frames = array_map($this->encoder->encode(...), $commands);
        $bytes = implode('', $frames);
        $deadline = Deadline::in($this->config->timeouts->readMs)->earliest($operation);
        // A command counts as sent before its first byte goes out: from then on the socket owes its reply or is broken
        foreach ($commands as $command) {
            $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Sent);
        }

        while ($this->written < strlen($bytes)) {
            $sent = $this->transport->send(substr($bytes, $this->written), $deadline);
            if ($sent instanceof IoFailure) {
                $index = self::inFlight($frames, $this->written);
                $diagnostics = new Diagnostics(
                    node: $this->node(),
                    phase: $this->phase(Phase::Write),
                    execution: $index === 0 ? Execution::NotSent : $this->execution(),
                    idempotent: $this->attempt->idempotent,
                    elapsedMs: $deadline->elapsedMs(hrtime(true)),
                    limitMs: $deadline->limitMs,
                    command: $this->name($commands[$index]),
                    bytesWritten: $this->written,
                    attempt: $this->attempt->number,
                    systemError: $sent->detail,
                );
                $this->poison();

                throw match (true) {
                    $sent->fault !== IoFault::TimedOut => ConnectionResetException::whileExchanging($diagnostics),
                    $deadline === $operation => OperationDeadlineExceededException::beforeItEnded($diagnostics),
                    default => WriteTimedOutException::withinBudget($diagnostics),
                };
            }

            $this->written += $sent;
        }
    }

    /**
     * The reply to $command, by $deadline, its read budget capped by the
     * operation's deadline; pushes that arrive first go to the listener.
     */
    private function reply(Command $command, Deadline $deadline, Deadline $operation): Frame
    {
        while (true) {
            $frame = $this->parser->next();
            if ($frame === null) {
                $this->receive(command: $command, deadline: $deadline, operation: $operation);
            } elseif ($frame->isPush()) {
                ($this->pushes)($frame);
            } else {
                return $frame;
            }
        }
    }

    /** Feeds the parser the next bytes of $command's reply, or fails the exchange. */
    private function receive(Command $command, Deadline $deadline, Deadline $operation): void
    {
        $bytes = $this->transport->receive($deadline);
        if (is_string($bytes)) {
            $this->received += strlen($bytes);
            $this->parser->feed($bytes);

            return;
        }

        $diagnostics = new Diagnostics(
            node: $this->node(),
            phase: $this->phase(Phase::Read),
            execution: $this->execution(),
            idempotent: $this->attempt->idempotent,
            elapsedMs: $deadline->elapsedMs(hrtime(true)),
            limitMs: $deadline->limitMs,
            command: $this->name($command),
            bytesWritten: $this->written,
            bytesRead: $this->received,
            attempt: $this->attempt->number,
            systemError: $bytes->detail,
        );
        $this->poison();

        throw match (true) {
            $bytes->fault === IoFault::Reset => ConnectionResetException::whileExchanging($diagnostics),
            $bytes->fault !== IoFault::TimedOut => ClosedByPeerException::whileReplyDue($diagnostics),
            $deadline === $operation => OperationDeadlineExceededException::beforeItEnded($diagnostics),
            default => ReadTimedOutException::withinBudget($diagnostics),
        };
    }

    /**
     * The key of the persistent socket, with the node's role, whose state
     * the socket holds, and the owner's process ID, so a child of `fork()`
     * never takes the parent's (ADR-008); null when the configuration
     * keeps no socket across requests.
     */
    private function reuseKey(): ?string
    {
        $role = $this->role === NodeRole::Any ? '' : '-' . $this->role->name;

        return $this->config->persistent ? 'kariricode-redis-' . $this->config->reuseKey() . $role . '-' . (int) $this->owner : null;
    }

    /** The phase of a failure: the handshake's while the connection shakes hands, else $step. */
    private function phase(Phase $step): Phase
    {
        return $this->lifecycle->state === ConnectionState::Handshaking ? Phase::Handshake : $step;
    }

    /**
     * Whether a command sent before an I/O failure may have run: the
     * caller's command was not sent while the connection shook hands.
     */
    private function execution(): Execution
    {
        return $this->lifecycle->state === ConnectionState::Handshaking ? Execution::NotSent : Execution::Unknown;
    }

    /** Discards the connection on any doubt: its socket is closed and never read again (ADR-008). */
    private function poison(): void
    {
        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Failed);
        $this->transport->close();
        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Close);
    }

    /**
     * After `fork()` the socket belongs to the process that opened it: the
     * connection lets go of it without a byte written or read, and a new
     * transport opens the next socket (ADR-008).
     */
    private function letGoAfterFork(): void
    {
        if ($this->lifecycle->state === ConnectionState::Closed || ($this->processId)() === $this->owner) {
            return;
        }

        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::ProcessChanged)->after(ConnectionEvent::Close);
        $this->transport = ($this->transports)();
    }

    /**
     * The command's name, and its subcommand when the catalog knows the
     * second word as one: never an argument (E-047).
     */
    private function name(Command $command): string
    {
        return $this->catalog->resolve($command->words(), $this->server?->family() ?? ServerFamily::Redis)->name ?? $command->name;
    }

    /**
     * The command whose bytes were being written when $written of them had
     * gone, fewer than the batch holds.
     *
     * @param non-empty-list<string> $frames
     */
    private static function inFlight(array $frames, int $written): int
    {
        $index = 0;
        $end = strlen($frames[0]);
        while ($end <= $written) {
            ++$index;
            $end += strlen($frames[$index]);
        }

        return $index;
    }
}
