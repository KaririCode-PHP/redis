<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;

/**
 * The rule both routers apply to a node they ask about the topology (a
 * Sentinel, a cluster node): a failure that means it did not answer lets
 * the router ask the next one; an error reply, a reply of another shape or
 * the end of the operation's deadline ends the search (SPEC-001 §7.2,
 * §7.3).
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Routing\Unanswered;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\Exception\ConnectionRefusedException;
 * use KaririCode\Redis\Exception\OperationDeadlineExceededException;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * $node = new Diagnostics(node: '10.0.0.1:7000', phase: Phase::Connect, execution: Execution::NotSent);
 * assert(Unanswered::is(ConnectionRefusedException::byNode($node)));
 * assert(!Unanswered::is(OperationDeadlineExceededException::beforeItEnded($node)));
 * ```
 *
 * References: ADR-010; SPEC-001 §7.2, §7.3.
 *
 * @internal
 */
final readonly class Unanswered
{
    /** Whether $failure means the node did not answer: refused, timed out, reset, or a reply that broke the protocol. */
    public static function is(ExchangeFailure $failure): bool
    {
        $execution = $failure->diagnostics->execution;

        return !$failure instanceof OperationDeadlineExceededException && $execution !== Execution::Rejected && $execution !== Execution::Executed;
    }
}
