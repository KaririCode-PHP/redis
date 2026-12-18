<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\Enum\ConnectionEvent;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\ClosedByPeerException;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ConnectionResetException;
use KaririCode\Redis\Exception\ConnectTimedOutException;
use KaririCode\Redis\Exception\HostUnresolvedException;
use KaririCode\Redis\Exception\IllegalConnectionStateException;
use KaririCode\Redis\Exception\MalformedFrameException;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\Exception\ReadTimedOutException;
use KaririCode\Redis\Exception\ReplyLimitExceededException;
use KaririCode\Redis\Exception\TlsHandshakeFailedException;
use KaririCode\Redis\Exception\WriteTimedOutException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\IoFailure;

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
 * A process ID other than the one that opened the socket means `fork()`:
 * the inherited socket belongs to the parent, so the connection lets go of
 * it without a byte written or read and opens its own (ADR-008).
 *
 * Preconditions: each exchange has at least one command; pushes go to the
 * listener given, and are dropped without one, until the modules of M5
 * take them (ADR-018).
 *
 * Thread-safety: one per caller; it holds the socket and the bytes read
 * ahead of the next reply.
 *
 * Side effects: network I/O through the transport.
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
 * $transport = new RecordedTransport(incoming: ["+PONG\r\n:1\r\n"]);
 * $connection = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn() => $transport);
 *
 * [$pong, $one] = $connection->exchange([Command::of('PING'), Command::of('INCR', 'hits')], Deadline::in(5_000));
 * assert($pong->value === 'PONG' && $one->value === 1);
 * ```
 *
 * References: ADR-003; ADR-005; ADR-008; ADR-009; SPEC-001 §6, §8.5, §9.1,
 * §9.3.
 *
 * @internal
 */
final class Connection
{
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

    /** Bytes the exchange in progress has written, for its diagnostics. */
    private int $written = 0;

    /** Bytes the exchange in progress has read, for its diagnostics. */
    private int $received = 0;

    /**
     * @param Closure(): Transport $transports makes the transport of each socket the connection opens
     * @param (Closure(): (int|false))|null $processId reads the current process ID; getmypid() by default
     * @param (Closure(Frame): void)|null $pushes takes each RESP3 push that arrives between replies
     */
    public function __construct(
        private readonly ClientConfig $config,
        private readonly Closure $transports,
        ?Closure $processId = null,
        ?Closure $pushes = null,
    ) {
        $this->encoder = new Encoder();
        $this->catalog = new CommandCatalog();
        $this->processId = $processId ?? static fn(): int|false => getmypid();
        $this->pushes = $pushes ?? static function (Frame $push): void {};
        $this->lifecycle = Lifecycle::closed();
        $this->transport = ($transports)();
        $this->parser = new Parser($config->limits);
    }

    /** Where the connection stands in the table of SPEC-001 §6.1. */
    public function state(): ConnectionState
    {
        return $this->lifecycle->state;
    }

    /**
     * Opens the socket, and TLS when configured, within the connect budget
     * and the operation's deadline.
     *
     * @throws ConnectionRefusedException|HostUnresolvedException|ConnectTimedOutException|TlsHandshakeFailedException|OperationDeadlineExceededException
     * @throws IllegalConnectionStateException when the connection is not closed
     */
    public function open(Deadline $operation): void
    {
        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Open);
        $this->owner = ($this->processId)();
        $this->parser = new Parser($this->config->limits);
        $connect = Deadline::in($this->config->timeouts->connectMs)->earliest($operation);

        $failure = $this->transport->open(endpoint: $this->config->endpoint, tls: $this->config->tls, deadline: $connect);
        if ($failure !== null) {
            $this->lifecycle = $this->lifecycle->after(ConnectionEvent::ConnectFailed);
            $diagnostics = new Diagnostics(
                node: $this->config->endpoint->label(),
                phase: Phase::Connect,
                execution: Execution::NotSent,
                elapsedMs: $connect->elapsedMs(hrtime(true)),
                limitMs: $connect->limitMs,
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

        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::SocketReady)->after(ConnectionEvent::HandshakeDone);
    }

    /**
     * Writes the commands as one batch and reads a reply for each, opening
     * the connection first when it is closed.
     *
     * @param non-empty-list<Command> $commands
     *
     * @return list<Frame> the replies, in the order of the commands; an error reply is a frame too
     *
     * @throws ConnectionRefusedException|HostUnresolvedException|ConnectTimedOutException|TlsHandshakeFailedException when opening fails
     * @throws WriteTimedOutException|ReadTimedOutException|ClosedByPeerException|ConnectionResetException|OperationDeadlineExceededException
     * @throws MalformedFrameException|ReplyLimitExceededException when a reply breaks the grammar or a limit
     */
    public function exchange(array $commands, Deadline $operation): array
    {
        $this->letGoAfterFork();
        if ($this->lifecycle->state === ConnectionState::Closed) {
            $this->open($operation);
        }

        $this->written = 0;
        $this->received = 0;
        $this->write($commands, $operation);

        try {
            $replies = [];
            foreach ($commands as $command) {
                $replies[] = $this->reply($command, $operation);
                $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Replied);
            }

            return $replies;
        } catch (MalformedFrameException|ReplyLimitExceededException $broken) {
            $this->poison();

            throw $broken;
        }
    }

    /** Closes the socket; the next exchange opens a new one. */
    public function close(): void
    {
        $this->letGoAfterFork();
        $this->transport->close();
        $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Close);
    }

    /**
     * Writes the commands whole, within the read budget and the operation's
     * deadline; each command written is one reply due.
     *
     * @param non-empty-list<Command> $commands
     */
    private function write(array $commands, Deadline $operation): void
    {
        $frames = array_map($this->encoder->encode(...), $commands);
        $bytes = implode('', $frames);
        $deadline = Deadline::in($this->config->timeouts->readMs)->earliest($operation);

        while ($this->written < strlen($bytes)) {
            $sent = $this->transport->send(substr($bytes, $this->written), $deadline);
            if ($sent instanceof IoFailure) {
                $this->poison();
                $index = self::inFlight($frames, $this->written);
                $diagnostics = new Diagnostics(
                    node: $this->config->endpoint->label(),
                    phase: Phase::Write,
                    execution: $index === 0 ? Execution::NotSent : Execution::Unknown,
                    elapsedMs: $deadline->elapsedMs(hrtime(true)),
                    limitMs: $deadline->limitMs,
                    command: $this->name($commands[$index]),
                    bytesWritten: $this->written,
                    systemError: $sent->detail,
                );

                throw match (true) {
                    $sent->fault !== IoFault::TimedOut => ConnectionResetException::whileExchanging($diagnostics),
                    $deadline === $operation => OperationDeadlineExceededException::beforeItEnded($diagnostics),
                    default => WriteTimedOutException::withinBudget($diagnostics),
                };
            }

            $this->written += $sent;
        }

        foreach ($commands as $command) {
            $this->lifecycle = $this->lifecycle->after(ConnectionEvent::Sent);
        }
    }

    /**
     * The reply to $command, within the read budget and the operation's
     * deadline; pushes that arrive first go to the listener.
     */
    private function reply(Command $command, Deadline $operation): Frame
    {
        $deadline = Deadline::in($this->config->timeouts->readMs)->earliest($operation);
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

        $this->poison();
        $diagnostics = new Diagnostics(
            node: $this->config->endpoint->label(),
            phase: Phase::Read,
            execution: Execution::Unknown,
            elapsedMs: $deadline->elapsedMs(hrtime(true)),
            limitMs: $deadline->limitMs,
            command: $this->name($command),
            bytesWritten: $this->written,
            bytesRead: $this->received,
            systemError: $bytes->detail,
        );

        throw match (true) {
            $bytes->fault === IoFault::Reset => ConnectionResetException::whileExchanging($diagnostics),
            $bytes->fault !== IoFault::TimedOut => ClosedByPeerException::whileReplyDue($diagnostics),
            $deadline === $operation => OperationDeadlineExceededException::beforeItEnded($diagnostics),
            default => ReadTimedOutException::withinBudget($diagnostics),
        };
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
        return $this->catalog->resolve($command->words())->name ?? $command->name;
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
