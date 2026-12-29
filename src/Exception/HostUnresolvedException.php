<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4621: the system resolver found no address for the node's host
 * name, or could not ask for one. Nothing was sent; the system's words
 * in the diagnostics tell a name that does not exist from a resolver
 * that did not answer.
 *
 * The Runtime family (ADR-027): a later lookup may succeed, and a name
 * that never resolves shows itself as the same failure on every call.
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
 * use KaririCode\Redis\Exception\HostUnresolvedException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Connect, execution: Execution::NotSent, command: '', systemError: 'Name not resolved');
 * $error = HostUnresolvedException::byResolver($observed);
 * assert($error->errorCode === RedisCode::HostUnresolved);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::NotSent);
 * assert($error->diagnostics->phase === Phase::Connect);
 * ```
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class HostUnresolvedException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::HostUnresolved, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function byResolver(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The node\'s host name did not resolve to an address; nothing was sent.');
    }
}
