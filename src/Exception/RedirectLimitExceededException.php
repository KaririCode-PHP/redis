<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4700: the cluster redirected one operation more than five times
 * (SPEC-001 §7.3): its slots keep moving, so the client stops following.
 *
 * The slots settle once a resharding or a failover ends: the Runtime
 * family (ADR-027).
 *
 * Preconditions: built only through the named constructor, at the sixth
 * redirect of one operation; the diagnostics count the redirects.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\Exception\RedirectLimitExceededException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: '10.0.0.2:7000', phase: Phase::Read, execution: Execution::Rejected, command: 'GET', redirects: 6);
 * $error = RedirectLimitExceededException::afterFive($observed);
 * assert($error->errorCode === RedisCode::RedirectLimitExceeded);
 * assert($error->diagnostics->redirects === 6);
 * ```
 *
 * References: ADR-011; ADR-027; SPEC-001 §7.3, §9.1; redis.io "Redis
 * cluster specification", redirection.
 *
 * @api
 */
final class RedirectLimitExceededException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the node that redirected last. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::RedirectLimitExceeded, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function afterFive(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The cluster redirected one operation more than 5 times: its slots are still moving.');
    }
}
