<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * Lets a retry policy, a log or a test read what the client knew of a
 * failed exchange with a node, whatever the cause: connecting, shaking
 * hands, writing, reading, or the node's error reply. Every failure of a
 * connection (RD_4620 to RD_4629) and every exception of an error reply
 * implements it; failures of the configuration and of the protocol do not,
 * since they name an option, an offset or a limit instead (SPEC-001 §9).
 *
 * Preconditions: none.
 *
 * Thread-safety: implementations are exceptions, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\ExchangeFailure;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 * use KaririCode\Redis\Exception\ReadTimedOutException;
 *
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Unknown, command: 'INCR', bytesWritten: 24);
 * $error = ReadTimedOutException::withinBudget($observed);
 * assert($error instanceof ExchangeFailure && $error->diagnostics->execution === Execution::Unknown);
 * assert($error->diagnostics->command === 'INCR');
 * ```
 *
 * References: ADR-007; ADR-012; SPEC-001 §8.5, §9.3.
 *
 * @api
 */
interface ExchangeFailure extends RedisException
{
    public Diagnostics $diagnostics { get; }
}
