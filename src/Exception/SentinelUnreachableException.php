<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4730: no Sentinel of the list answered `SENTINEL
 * get-master-addr-by-name` (SPEC-001 §7.2): every one refused the
 * connection, timed out or closed it, so the client cannot find the
 * primary.
 *
 * The Sentinels may answer a later call, and nothing was sent to the
 * primary: the Runtime family (ADR-027), which the retries of §8.5 may
 * repeat.
 *
 * Preconditions: built only through the named constructor, after the
 * last Sentinel failed; the diagnostics name every Sentinel tried and
 * carry the system's words of the last failure.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\SentinelUnreachableException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Connect, execution: Execution::NotSent, command: '', elapsedMs: 250, limitMs: 250);
 * $error = SentinelUnreachableException::noneAnswered($observed);
 * assert($error->errorCode === RedisCode::SentinelUnreachable);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::NotSent);
 * assert($error->diagnostics->phase === Phase::Connect);
 * ```
 *
 * References: ADR-010; ADR-027; SPEC-001 §7.2, §9.1; redis.io "Sentinel
 * client spec", error reporting.
 *
 * @api
 */
final class SentinelUnreachableException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the last Sentinel it tried. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::SentinelUnreachable, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function noneAnswered(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'No Sentinel answered: Redis Sentinel is unreachable.');
    }
}
