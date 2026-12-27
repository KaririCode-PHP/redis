<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\DeadlineExceededException as DeadlineFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4624: the node did not take the bytes of the commands within the
 * read budget, which bounds each write (SPEC-001 §6.3). The connection
 * is poisoned and closed (ADR-008); the commands written whole before it
 * may have run.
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
 * use KaririCode\Redis\Exception\WriteTimedOutException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Write, execution: Execution::Unknown, command: 'SET', bytesWritten: 12, elapsedMs: 2000, limitMs: 2000);
 * $error = WriteTimedOutException::withinBudget($observed);
 * assert($error->errorCode === RedisCode::WriteTimedOut);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Unknown);
 * assert($error->diagnostics->phase === Phase::Write);
 * ```
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class WriteTimedOutException extends DeadlineFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::WriteTimedOut, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function withinBudget(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The node did not take the commands\' bytes within the read budget; the connection is discarded.');
    }
}
