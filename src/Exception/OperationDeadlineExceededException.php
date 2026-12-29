<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\DeadlineExceededException as DeadlineFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4629: the operation's deadline came before its own step's budget
 * did, while connecting, writing or reading (SPEC-001 §6.3, ADR-009):
 * the whole call, its connections, handshake, redirects and retries
 * included, has one deadline. A connection with a reply due is poisoned
 * and closed.
 *
 * A time budget ran out: the DeadlineExceeded family (ADR-027).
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
 * use KaririCode\Redis\Exception\OperationDeadlineExceededException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Unknown, command: 'GET', elapsedMs: 5000, limitMs: 5000);
 * $error = OperationDeadlineExceededException::beforeItEnded($observed);
 * assert($error->errorCode === RedisCode::OperationDeadlineExceeded);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Unknown);
 * assert($error->diagnostics->phase === Phase::Read);
 * ```
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class OperationDeadlineExceededException extends DeadlineFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::OperationDeadlineExceeded, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function beforeItEnded(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The operation did not finish within its deadline; the connection is discarded.');
    }
}
