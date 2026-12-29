<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\DeadlineExceededException as DeadlineFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4625: no complete reply arrived within the read budget of the
 * command it answers (SPEC-001 §6.3). The server may still be working on
 * the command and may answer later, so the connection is poisoned and
 * closed, never read again (ADR-008): a late reply can never be taken
 * for the next command's.
 *
 * A time budget ran out: the DeadlineExceeded family (ADR-027). The
 * command may have run (`Execution::Unknown`).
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
 * use KaririCode\Redis\Exception\ReadTimedOutException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Unknown, command: 'SET', bytesWritten: 24, elapsedMs: 2000, limitMs: 2000);
 * $error = ReadTimedOutException::withinBudget($observed);
 * assert($error->errorCode === RedisCode::ReadTimedOut);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Unknown);
 * assert($error->diagnostics->phase === Phase::Read);
 * ```
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class ReadTimedOutException extends DeadlineFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ReadTimedOut, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function withinBudget(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'No complete reply arrived within the read budget; the connection is discarded.');
    }
}
