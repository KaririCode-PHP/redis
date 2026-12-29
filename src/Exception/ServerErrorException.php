<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4660: the server answered with an error that the mapping of
 * SPEC-001 §9.2 does not list. The server's words, any repeated argument
 * cut, are in the diagnostics.
 *
 * The Runtime family (ADR-027): an answer this client does not know is
 * the dependency's.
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
 * use KaririCode\Redis\Exception\ServerErrorException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Rejected, command: 'GET', serverError: 'ERR');
 * $error = ServerErrorException::byServer($observed);
 * assert($error->errorCode === RedisCode::ServerError);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Rejected);
 * assert($error->diagnostics->serverError === 'ERR');
 * ```
 *
 * References: ADR-007; ADR-027; SPEC-001 §9.1, §9.2, §9.3; redis.io
 * "Redis error handling".
 *
 * @api
 */
final class ServerErrorException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the exchange the server refused. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ServerError, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function byServer(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The server answered with an error that SPEC-001 §9.2 does not map; its words are in the diagnostics.');
    }
}
