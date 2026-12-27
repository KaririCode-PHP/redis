<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4630: the server is in protected mode (`DENIED`): the default user
 * has no password, so it answers only its loopback interface.
 *
 * Only the server's configuration fixes it: the Configuration family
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
 * use KaririCode\Redis\Exception\ProtectedModeException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Handshake, execution: Execution::Rejected, command: 'PING', serverError: 'DENIED');
 * $error = ProtectedModeException::byServer($observed);
 * assert($error->errorCode === RedisCode::ProtectedMode);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Rejected);
 * assert($error->diagnostics->serverError === 'DENIED');
 * ```
 *
 * References: ADR-007; ADR-027; SPEC-001 §9.1, §9.2, §9.3; redis.io
 * "Redis error handling".
 *
 * @api
 */
final class ProtectedModeException extends ConfigurationFailure implements ExchangeFailure
{
    /** What the client knew of the exchange the server refused. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ProtectedMode, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function byServer(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The server is in protected mode: it takes connections only from its loopback interface until the default user has a password. Set a password, or open the server to this client\'s network on purpose.');
    }
}
