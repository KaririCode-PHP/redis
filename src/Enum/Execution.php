<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Whether the server ran a command that a failure interrupted, as far as
 * the client can tell (SPEC-001 §8.5, §9.3): what a retry policy must know
 * before it sends the command again. `NotSent`: no complete command left
 * the client. `Rejected`: the server answered with an error and did not run
 * it. `Unknown`: the command was sent and no reply came, so it may have
 * run. `Executed`: the server replied.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\Exception\ReadTimedOutException;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * $policy = new DefaultRetryPolicy();
 * $failure = ReadTimedOutException::withinBudget(new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Unknown, command: 'INCR'));
 * assert(!$policy->shouldRetry($failure, attempt: 1));
 * $read = ReadTimedOutException::withinBudget(new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Unknown, idempotent: true, command: 'GET'));
 * assert($policy->shouldRetry($read, attempt: 1));
 * ```
 *
 * References: ADR-012; SPEC-001 §8.5, §9.3.
 *
 * @api
 */
enum Execution
{
    case NotSent;
    case Rejected;
    case Unknown;
    case Executed;
}
