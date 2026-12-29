<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;

/**
 * The only port that moves bytes (ADR-003): it opens one connection, writes
 * and reads within deadlines, and closes. It reports a failure as an
 * `IoFailure` instead of throwing, so the connection decides what the
 * failure means. `StreamTransport` is the blocking implementation over PHP
 * streams; `RecordedTransport` replays a script in tests; a non-blocking
 * one belongs to `kariricode/redis-async` (ADR-018).
 *
 * A reuse key asks for the process's persistent socket of that key, kept
 * across requests (ADR-008): the same key finds the same socket, opened
 * once and left open when the transport goes away, and `close()` ends it.
 * The connection, not the transport, makes such a socket fit for its new
 * caller (`RESET` and the handshake, SPEC-001 §6.2).
 *
 * Preconditions: one connection at a time; `send()` takes at least one
 * byte; `send()` and `receive()` run only after an `open()` that returned
 * null and before `close()`.
 *
 * Thread-safety: an implementation belongs to the one connection that owns
 * it; a persistent socket belongs to the process, which shares it among
 * the transports that ask for its key.
 *
 * Side effects: network I/O, bounded by each call's deadline.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Contract\Transport;
 * use KaririCode\Redis\Configuration\TlsOptions;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\ValueObject\Deadline;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $transport = new RecordedTransport(incoming: ["+PONG\r\n"]);
 * assert($transport instanceof Transport);
 * $deadline = Deadline::in(1000);
 * assert($transport->open(Endpoint::tcp('127.0.0.1'), new TlsOptions(), $deadline) === null);
 * $bytes = "*1\r\n$4\r\nPING\r\n";
 * assert($transport->send($bytes, $deadline) === strlen($bytes));
 * assert($transport->written === $bytes && $transport->receive($deadline) === "+PONG\r\n");
 * $transport->close();
 * ```
 *
 * References: ADR-003; ADR-008; ADR-009; SPEC-001 §3.1, §6.2, §6.4.
 *
 * @api
 */
interface Transport
{
    /**
     * Opens the connection, with TLS when the options enable it, within the
     * deadline; any connection still open is closed first. With a reuse
     * key, the process's persistent socket of that key, if it is still
     * alive, comes back instead of a new one.
     *
     * @param string|null $reuseKey the key of a persistent socket, or null for one of this transport's own
     *
     * @return IoFailure|null null once the connection is open
     */
    public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure;

    /**
     * Writes as much of $bytes as the connection takes before the deadline.
     *
     * @return int|IoFailure the bytes written, at least 1, or why none were
     */
    public function send(string $bytes, Deadline $deadline): int|IoFailure;

    /**
     * The bytes that arrive next, waiting no later than the deadline.
     *
     * @return string|IoFailure at least one byte, or why none came
     */
    public function receive(Deadline $deadline): string|IoFailure;

    /** Closes the connection, if one is open; nothing is read or written after. */
    public function close(): void;

    /**
     * Whether the peer closed the connection while it was idle, as a
     * server does when it restarts, times an idle client out or, after a
     * failover, kills its clients (SPEC-001 §6.6, §7.2): the socket reads
     * as ended, and no byte is consumed. False when nothing is open or
     * bytes wait to be read.
     */
    public function isClosedByPeer(): bool;
}
