<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ValidationException;

/**
 * Raised before anything is sent, when a call cannot be a valid command: an
 * argument out of range (NaN, a non-positive expiry, an empty key list), an
 * invalid command name, or a command its context forbids. The caller can fix
 * it; retrying cannot (ADR-007, ADR-012).
 *
 * Preconditions: built only through the named constructors; messages never
 * include argument values.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         Command::of('INCRBYFLOAT', 'k', NAN);
 *     } catch (ArgumentException $e) {
 *         $e->errorCode === RedisCode::ArgumentInvalid;
 *     }
 *
 * References: ADR-005; ADR-007; SPEC-001 §4.1, §9.1.
 *
 * @api
 */
final class ArgumentException extends ValidationException implements RedisException
{
    public static function invalidArgument(string $command, string $reason): self
    {
        return new self(
            errorCode: RedisCode::ArgumentInvalid,
            message: "{$command} was not sent: {$reason}.",
        );
    }

    public static function invalidCommandName(string $name): self
    {
        return new self(
            errorCode: RedisCode::CommandNameInvalid,
            message: 'The command name ' . self::quote($name)
                . ' is not valid: use letters, digits, dots, underscores and hyphens, starting with a letter.',
        );
    }

    public static function notAllowed(string $command, string $reason): self
    {
        return new self(
            errorCode: RedisCode::CommandNotAllowed,
            message: "{$command} is not allowed here: {$reason}.",
        );
    }
}
