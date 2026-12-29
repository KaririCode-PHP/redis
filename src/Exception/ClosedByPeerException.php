<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4626: the connection ended while a reply was due: the server closed
 * it (a restart, `CLIENT KILL`, an idle timeout) or something between
 * reset it, which PHP reports as an end of file when reading. The
 * command may have run.
 *
 * A fault of the dependency, never of the application's caller: the
 * Runtime family (ADR-027).
 *
 * Preconditions: built only through the named constructor, at the line
 * that found the fault, with the diagnostics of the exchange: the node, the
 * command's name and the budget, never an argument (errata E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\ClosedByPeerException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Unknown, command: 'SET', bytesWritten: 24);
 * $error = ClosedByPeerException::whileReplyDue($observed);
 * assert($error->errorCode === RedisCode::ClosedByPeer);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Unknown);
 * assert($error->diagnostics->phase === Phase::Read);
 * ```
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class ClosedByPeerException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ClosedByPeer, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function whileReplyDue(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The node closed the connection while a reply was due; the connection is discarded.');
    }
}
