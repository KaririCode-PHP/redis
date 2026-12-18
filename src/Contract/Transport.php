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
 * Preconditions: one connection at a time; `send()` takes at least one
 * byte; `send()` and `receive()` run only after an `open()` that returned
 * null and before `close()`.
 *
 * Thread-safety: an implementation belongs to the one connection that owns
 * it.
 *
 * Side effects: network I/O, bounded by each call's deadline.
 *
 * Example:
 *     $failure = $transport->open($endpoint, $tls, Deadline::in(1_000));
 *     $written = $transport->send("*1\r\n$4\r\nPING\r\n", Deadline::in(2_000));
 *     $bytes = $transport->receive(Deadline::in(2_000)); // "+PONG\r\n", or an IoFailure
 *
 * References: ADR-003; ADR-008; ADR-009; SPEC-001 §3.1, §6.
 *
 * @api
 */
interface Transport
{
    /**
     * Opens the connection, with TLS when the options enable it, within the
     * deadline; any connection still open is closed first.
     *
     * @return IoFailure|null null once the connection is open
     */
    public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline): ?IoFailure;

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
}
