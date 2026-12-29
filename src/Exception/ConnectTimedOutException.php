<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\DeadlineExceededException as DeadlineFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4622: the name lookup, the TCP connection and the TLS handshake did
 * not finish within the connect budget (SPEC-001 §6.3). Nothing was
 * sent.
 *
 * A time budget ran out: the DeadlineExceeded family (ADR-027), a kind
 * of Runtime.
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
 * use KaririCode\Redis\Exception\ConnectTimedOutException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Connect, execution: Execution::NotSent, command: '', elapsedMs: 1000, limitMs: 1000);
 * $error = ConnectTimedOutException::withinBudget($observed);
 * assert($error->errorCode === RedisCode::ConnectTimedOut);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::NotSent);
 * assert($error->diagnostics->phase === Phase::Connect);
 * ```
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class ConnectTimedOutException extends DeadlineFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ConnectTimedOut, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function withinBudget(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The connection was not established within the connect budget; nothing was sent.');
    }
}
