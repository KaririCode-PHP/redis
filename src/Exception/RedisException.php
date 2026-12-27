<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ErrorCode;
use Throwable;

/**
 * Lets one catch block take every failure of the package, whatever its
 * kariricode/contract family: each concrete exception implements it and
 * carries a RedisCode. None of them is a fault of the application's
 * caller: each is Runtime, DeadlineExceeded or Configuration (ADR-027).
 *
 * Preconditions: none.
 *
 * Thread-safety: implementations are exceptions, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\RedisException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Configuration\Dsn;
 *
 * try {
 *     Dsn::parse('memcached://cache');
 *     assert(false);
 * } catch (RedisException $error) {
 *     assert($error->errorCode === RedisCode::DsnSchemeUnsupported);
 * }
 * ```
 *
 * References: ADR-007; ADR-027; kariricode/contract ADR-005 and ADR-011
 * (exception families).
 *
 * @api
 */
interface RedisException extends Throwable
{
    public ErrorCode $errorCode { get; }
}
