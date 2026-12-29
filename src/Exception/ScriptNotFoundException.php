<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4677: the server has no script with the SHA1 that `EVALSHA` named
 * (`NOSCRIPT`); `Script` sends `EVAL` on its own when this happens
 * (SPEC-001 §8.6).
 *
 * The calling code ran a script by hand: the Configuration family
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
 * use KaririCode\Redis\Exception\ScriptNotFoundException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Read, execution: Execution::Rejected, command: 'EVALSHA', serverError: 'NOSCRIPT');
 * $error = ScriptNotFoundException::byServer($observed);
 * assert($error->errorCode === RedisCode::ScriptNotFound);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Rejected);
 * assert($error->diagnostics->serverError === 'NOSCRIPT');
 * ```
 *
 * References: ADR-007; ADR-027; SPEC-001 §9.1, §9.2, §9.3; redis.io
 * "Redis error handling".
 *
 * @api
 */
final class ScriptNotFoundException extends ConfigurationFailure implements ExchangeFailure
{
    /** What the client knew of the exchange the server refused. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ScriptNotFound, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function byServer(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The server has no script with this SHA1; run it through Script, which loads it.');
    }
}
