<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ErrorCode;
use Throwable;

/**
 * Lets one catch block take every failure of the package, whatever its
 * kariricode/contract family: each concrete exception implements it and
 * carries a RedisCode.
 *
 * Preconditions: none.
 *
 * Thread-safety: implementations are exceptions, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $client->get('session:42');
 *     } catch (RedisException $e) {
 *         $code = $e->errorCode; // a RedisCode case
 *     }
 *
 * References: ADR-007; kariricode/contract ADR-005 (exception families).
 *
 * @api
 */
interface RedisException extends Throwable
{
    public ErrorCode $errorCode { get; }
}
