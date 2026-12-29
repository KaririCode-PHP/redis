<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4732: the node a Sentinel named answered `ROLE` with another role
 * than the one the client asked for, every time until the operation's
 * deadline (SPEC-001 §7.2): a Sentinel that still names the old primary,
 * or a failover that has not ended. A replica that fails the check is
 * passed over for another node, so its failure stays inside the client.
 *
 * Once the Sentinels agree, a later call finds the right node: the
 * Runtime family (ADR-027).
 *
 * Preconditions: built only through the named constructors, in the
 * handshake that read the role; the diagnostics carry the role the node
 * answered, and a replica's link state, in the server's words.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\RoleMismatchException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Handshake, execution: Execution::NotSent, command: 'ROLE', bytesRead: 20);
 * $error = RoleMismatchException::notPrimary($observed);
 * assert($error->errorCode === RedisCode::RoleMismatch);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::NotSent);
 * assert($error->diagnostics->phase === Phase::Handshake);
 * ```
 *
 * References: ADR-010; ADR-027; SPEC-001 §7.2, §9.1; redis.io "Sentinel
 * client spec", step 3.
 *
 * @api
 */
final class RoleMismatchException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the handshake that read the role. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::RoleMismatch, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function notPrimary(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The node the Sentinels named did not answer ROLE as a primary before the deadline.');
    }

    public static function notReplica(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The node the Sentinels named as a replica did not answer ROLE as one that holds a whole copy of its primary\'s data.');
    }
}
