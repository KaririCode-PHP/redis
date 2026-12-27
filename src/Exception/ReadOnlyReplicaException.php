<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4670: a write reached a read-only replica (`READONLY`), typically
 * right after a failover; the retries of SPEC-001 §8.5 rediscover the
 * primary first.
 *
 * A later call to the new primary may succeed: the Runtime family
 * (ADR-027).
 *
 * Preconditions: built only through the named constructor, where the
 * error reply was read; the diagnostics carry the server's words with any
 * repeated argument cut (errata E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\ReadOnlyReplicaException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Rejected, command: 'SET', serverError: 'READONLY');
 * $error = ReadOnlyReplicaException::byServer($observed);
 * assert($error->errorCode === RedisCode::ReadOnlyReplica);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Rejected);
 * assert($error->diagnostics->serverError === 'READONLY');
 * ```
 *
 * References: ADR-007; ADR-027; SPEC-001 §9.1, §9.2, §9.3; redis.io
 * "Redis error handling".
 *
 * @api
 */
final class ReadOnlyReplicaException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the exchange the server refused. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ReadOnlyReplica, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function byServer(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The node is a read-only replica and refused a write.');
    }
}
