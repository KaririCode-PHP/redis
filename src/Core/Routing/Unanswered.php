<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\MaxClientsReachedException;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\Exception\ServerLoadingException;

/**
 * The rule both routers apply to a node they ask about the topology (a
 * Sentinel, a cluster node): a failure that means it did not answer lets
 * the router ask the next one; an error reply, a reply of another shape or
 * the end of the operation's deadline ends the search (SPEC-001 §7.2,
 * §7.3). In the search for a node to read from (ADR-013), a refusal for
 * the node's own state lets the router go on too.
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
 * use KaririCode\Redis\Exception\ServerLoadingException;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * $node = new Diagnostics(node: '10.0.0.1:7000', phase: Phase::Connect, execution: Execution::NotSent);
 * assert(Unanswered::is(ConnectionRefusedException::byNode($node)));
 * assert(!Unanswered::is(OperationDeadlineExceededException::beforeItEnded($node)));
 *
 * $loading = ServerLoadingException::byServer(new Diagnostics(node: '10.0.0.2:7000', phase: Phase::Read, execution: Execution::Rejected));
 * assert(Unanswered::orNotReady($loading) && !Unanswered::is($loading));
 * ```
 *
 * References: ADR-010; ADR-013; SPEC-001 §7.2, §7.3.
 *
 * @internal
 */
final readonly class Unanswered
{
    /** Refusals for what the node can do now, not for the command or the caller. */
    private const array NOT_READY = [ServerLoadingException::class, MasterDownException::class, ClusterDownException::class, MaxClientsReachedException::class];

    /** Whether $failure means the node did not answer: refused, timed out, reset, or a reply that broke the protocol. */
    public static function is(ExchangeFailure $failure): bool
    {
        $execution = $failure->diagnostics->execution;

        return !$failure instanceof OperationDeadlineExceededException && $execution !== Execution::Rejected && $execution !== Execution::Executed;
    }

    /** Whether $failure means that the node did not answer, or that it refused for its own state: loading, without its primary, full. */
    public static function orNotReady(ExchangeFailure $failure): bool
    {
        return self::is($failure) || in_array(needle: $failure::class, haystack: self::NOT_READY, strict: true);
    }
}
