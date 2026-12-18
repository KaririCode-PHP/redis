<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;

/**
 * A transport that replays a script instead of a network (ADR-003): the
 * tests of the connection, and of everything above it, run against it, a
 * double only at the I/O boundary (KaririCode Spec §19.2). Each `receive()`
 * returns the script's next step, bytes or a failure, so "a timeout after
 * eight bytes of a reply" is two steps, and an exhausted script is a silent
 * server, whose next read times out. Each `open()` returns the next
 * scripted outcome, and opens once they run out, and `$reuseKeys` keeps
 * the reuse key each one asked for. `send()` keeps every byte in
 * `$written`; with a send failure set, it takes bytes until
 * `$failAfterBytes` of them are written, then returns that failure. No
 * deadline is waited for: time is part of the script.
 *
 * Preconditions: scripted strings are not empty; `$failAfterBytes` counts
 * every byte written since the transport was made.
 *
 * Thread-safety: one per test; it holds the script and what was written.
 *
 * Side effects: none outside the object.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\TlsOptions;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Enum\IoFault;
 * use KaririCode\Redis\ValueObject\Deadline;
 * use KaririCode\Redis\ValueObject\Endpoint;
 * use KaririCode\Redis\ValueObject\IoFailure;
 *
 * $transport = new RecordedTransport(incoming: ["$5\r\nhel", new IoFailure(fault: IoFault::TimedOut)]);
 * $deadline = Deadline::in(1_000);
 *
 * assert($transport->open(Endpoint::tcp('127.0.0.1'), new TlsOptions(), $deadline) === null);
 * assert($transport->send("*2\r\n$3\r\nGET\r\n$1\r\nk\r\n", $deadline) === 20);
 * assert($transport->receive($deadline) === "$5\r\nhel");
 * $failure = $transport->receive($deadline);
 * assert($failure instanceof IoFailure && $failure->fault === IoFault::TimedOut);
 * ```
 *
 * References: ADR-003; ADR-008; SPEC-001 §15, §16.
 *
 * @api
 */
final class RecordedTransport implements Transport
{
    /** Every byte the client wrote, in order, across its connections. */
    public private(set) string $written = '';

    /** @var list<string|null> the reuse key of each open(), in order; null for a socket of its own */
    public private(set) array $reuseKeys = [];

    private bool $open = false;

    private bool $closedByPeer = false;

    /**
     * @param list<string|IoFailure> $incoming what each receive() returns, in order
     * @param list<IoFailure|null> $opens what each open() returns, in order; null opens
     * @param IoFailure|null $sendFailure what send() returns once $failAfterBytes bytes are written; null for none
     * @param int $failAfterBytes the bytes written before $sendFailure; by default, every byte
     */
    public function __construct(
        private array $incoming = [],
        private array $opens = [],
        private readonly ?IoFailure $sendFailure = null,
        private readonly int $failAfterBytes = PHP_INT_MAX,
    ) {}

    #[\Override]
    public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure
    {
        $this->reuseKeys[] = $reuseKey;
        $outcome = array_shift($this->opens);
        $this->open = $outcome === null;
        $this->closedByPeer = false;

        return $outcome;
    }

    #[\Override]
    public function send(string $bytes, Deadline $deadline): int|IoFailure
    {
        if (!$this->open) {
            return new IoFailure(fault: IoFault::Closed);
        }

        if ($this->sendFailure !== null) {
            $room = $this->failAfterBytes - strlen($this->written);
            if ($room <= 0) {
                return $this->sendFailure;
            }

            $bytes = substr(string: $bytes, offset: 0, length: $room);
        }

        $this->written .= $bytes;

        return strlen($bytes);
    }

    #[\Override]
    public function receive(Deadline $deadline): string|IoFailure
    {
        if (!$this->open) {
            return new IoFailure(fault: IoFault::Closed);
        }

        return array_shift($this->incoming) ?? new IoFailure(fault: IoFault::TimedOut);
    }

    #[\Override]
    public function close(): void
    {
        $this->open = false;
    }

    /** True between an `open()` that succeeded and `close()`. */
    public function isOpen(): bool
    {
        return $this->open;
    }

    /** True once closeByPeer() ended the open connection, until the next open(). */
    #[\Override]
    public function isClosedByPeer(): bool
    {
        return $this->open && $this->closedByPeer;
    }

    /** The peer closes the open connection while it is idle, as a server that kills its clients does. */
    public function closeByPeer(): void
    {
        $this->closedByPeer = true;
    }
}
