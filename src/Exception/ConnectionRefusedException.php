<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4620: the node did not take the connection: TCP refused it, its
 * host or network could not be reached, or no Unix socket exists at its
 * path. Nothing was sent, so a retry may send any command again
 * (SPEC-001 §8.5); the system's words are in the diagnostics.
 *
 * A fault of the dependency or of the network between, never of the
 * application's caller: the Runtime family (ADR-027), which a circuit
 * breaker counts.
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
 * use KaririCode\Redis\Exception\ConnectionRefusedException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Connect, execution: Execution::NotSent, command: '', systemError: 'Connection refused');
 * $error = ConnectionRefusedException::byNode($observed);
 * assert($error->errorCode === RedisCode::ConnectionRefused);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::NotSent);
 * assert($error->diagnostics->phase === Phase::Connect);
 * ```
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class ConnectionRefusedException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ConnectionRefused, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function byNode(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The node refused the connection, or no socket exists at its path; nothing was sent.');
    }
}
