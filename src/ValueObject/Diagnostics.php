<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;

/**
 * What the client knew when an exchange with a server failed (SPEC-001
 * §9.3): which node and command, in which phase, how long it took against
 * which budget, how many bytes went each way, and whether the server may
 * have run the command. It names the command, never its arguments, and the
 * server's or the system's own words come with any echo of arguments cut,
 * so it can be logged whole (errata E-047).
 *
 * Preconditions: the package builds it from what it measured. Counts are
 * never negative, the first attempt is 1, and a null limit means that no
 * deadline applied (`Deadline::none()`).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Diagnostics;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 *
 * $observed = new Diagnostics(node: 'cache.internal:6380', phase: Phase::Read, execution: Execution::Unknown, elapsedMs: 2001, limitMs: 2000, command: 'SET', bytesWritten: 24);
 * assert($observed->execution === Execution::Unknown && !$observed->idempotent);
 * assert($observed->elapsedMs > $observed->limitMs && $observed->command === 'SET');
 * ```
 *
 * References: ADR-007; ADR-009; ADR-012; SPEC-001 §8.5, §9.3.
 *
 * @api
 */
final readonly class Diagnostics
{
    /**
     * @param string $node the node as `Endpoint::label()` writes it: `host:port`, `[ipv6]:port` or the socket path
     * @param Phase $phase the step that failed
     * @param Execution $execution whether the server may have run the command
     * @param bool $idempotent whether the call may run twice: its command only reads, or the caller marked it
     *                         `Idempotent::Yes` (ADR-012)
     * @param int $elapsedMs whole milliseconds spent against the budget that applied
     * @param int|null $limitMs that budget, or null when no deadline applied
     * @param string $command the command's name and subcommand, never its arguments; empty before the first command
     * @param int $bytesWritten bytes the failed exchange wrote
     * @param int $bytesRead bytes the failed exchange read
     * @param int $attempt the attempt within the operation, from 1
     * @param int $redirects redirects followed within the operation
     * @param string $serverError the error reply's prefix and message, any echo of arguments cut; empty when none
     * @param string $systemError the operating system's or the TLS library's words for an I/O failure; empty when none
     */
    public function __construct(
        public string $node,
        public Phase $phase,
        public Execution $execution,
        public bool $idempotent = false,
        public int $elapsedMs = 0,
        public ?int $limitMs = null,
        public string $command = '',
        public int $bytesWritten = 0,
        public int $bytesRead = 0,
        public int $attempt = 1,
        public int $redirects = 0,
        public string $serverError = '',
        public string $systemError = '',
    ) {}
}
