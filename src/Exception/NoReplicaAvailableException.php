<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4705: no node that the read preference allows is available for a
 * read, even after the client asked for the topology again (ADR-013). The
 * primary may be, but `Replica` and `SameZoneOnly` ask for another answer
 * than its own; `PreferReplica` and `PreferSameZone` go to it instead of
 * failing.
 *
 * The replicas are down, are still making their first copy or are away for
 * the moment: the Runtime family (ADR-027).
 *
 * Preconditions: built only through the named constructors, after the
 * topology was asked for again.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\Exception\NoReplicaAvailableException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; the node names the primary whose replicas were asked for.
 * $observed = new Diagnostics(node: '10.0.0.1:7000', phase: Phase::Connect, execution: Execution::NotSent);
 * $error = NoReplicaAvailableException::ofThePrimary($observed);
 * assert($error->errorCode === RedisCode::NoReplicaAvailable);
 * assert($error->diagnostics->execution === Execution::NotSent);
 * ```
 *
 * References: ADR-013; ADR-027; SPEC-001 §7.2, §7.3, §9.1.
 *
 * @api
 */
final class NoReplicaAvailableException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew when it gave up: the primary or the Sentinel service, the attempt, and how the last node failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::NoReplicaAvailable, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function ofThePrimary(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The read preference Replica has no replica that is available: none is healthy, or none answered.');
    }

    public static function inTheZone(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, "The read preference SameZoneOnly has no node available in the client's zone: none is healthy there, or none answered.");
    }
}
