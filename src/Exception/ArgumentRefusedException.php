<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4760: an argument refused before the command was sent, because the
 * server could not read it or would read it as something else. The rejected
 * value is never repeated (E-047).
 *
 * A mistake of the calling code, which only a change of that code fixes:
 * the Configuration family, as the ecosystem's misuse exceptions (ADR-027).
 * An edge answers it with its generic text, so the command's name never
 * reaches the application's caller.
 *
 * Preconditions: built only through the named constructors, at the line that
 * checked the argument. The command name in the text is the canonical name
 * `Command` validated.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\ArgumentRefusedException;
 * use KaririCode\Redis\Exception\RedisCode;
 *
 * $error = ArgumentRefusedException::notANumber('INCRBYFLOAT');
 * assert($error->errorCode === RedisCode::ArgumentInvalid);
 * assert(str_contains($error->getMessage(), 'INCRBYFLOAT'));
 * ```
 *
 * References: ADR-007; ADR-009; ADR-026; ADR-027; SPEC-001 §4.1, §6.3, §8.1, §9.1.
 *
 * @api
 */
final class ArgumentRefusedException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::ArgumentInvalid, message: $rule);
    }

    public static function notANumber(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: one of its arguments is NaN, which Redis does not take as a number.');
    }

    public static function blocksWithoutDeadline(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: a block time of 0 waits without end, which needs Deadline::none() as the deadline of the call (ADR-009).');
    }

    public static function notAClusterCursor(): self
    {
        return new self('"SCAN" was not sent: in a cluster, its cursor is "0" or one the client returned, such as "5461-0".');
    }

    public static function blockNotPositive(): self
    {
        return new self('A block time is more than 0 seconds and finite; Block::forever() waits without end.');
    }

    public static function scoreIsNaN(): self
    {
        return new self('A score is a number or an infinity; NaN is not one.');
    }

    public static function noParameterToWrite(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it takes at least one parameter and value.');
    }

    public static function noMemberToWrite(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it takes at least one member and score.');
    }

    public static function expiryNotPositive(): self
    {
        return new self('An expiry is a positive number of seconds or milliseconds, or a Unix time after 1970.');
    }

    public static function expiryOfAnotherCommand(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: the expiry belongs to other commands: KEEPTTL to SET and HSETEX, PERSIST to GETEX and HGETEX.');
    }

    public static function notFinite(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: a number is infinite, which the server refuses there.');
    }

    public static function nothingToWrite(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it takes at least one key and value.');
    }

    public static function noKey(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it takes at least one key.');
    }

    public static function rankZero(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: a rank is not 0; 1 is the first match and -1 the last.');
    }

    public static function noField(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it takes at least one field.');
    }

    public static function noFieldToWrite(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it takes at least one field and value.');
    }

    public static function negativeOffset(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: an offset into a string is 0 or more.');
    }

    public static function countBelowOne(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: a count is 1 or more.');
    }

    public static function databaseBelowZero(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: a database number is 0 or more.');
    }
}
