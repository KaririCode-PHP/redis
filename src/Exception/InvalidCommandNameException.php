<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4761: a command name that the protocol would not read as one word of
 * a command. Nothing was sent. The rejected name is never repeated (E-047).
 *
 * A mistake of the calling code: the Configuration family, as the
 * ecosystem's misuse exceptions (ADR-027), so an edge answers it with its
 * generic text.
 *
 * Preconditions: built only through the named constructor, at the line that
 * checked the name.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\InvalidCommandNameException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\ValueObject\Command;
 *
 * try {
 *     Command::of('');
 *     assert(false);
 * } catch (InvalidCommandNameException $error) {
 *     assert($error->errorCode === RedisCode::CommandNameInvalid);
 * }
 * ```
 *
 * References: ADR-005; ADR-007; ADR-027; SPEC-001 §4.1, §9.1.
 *
 * @api
 */
final class InvalidCommandNameException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::CommandNameInvalid, message: $rule);
    }

    public static function notAName(): self
    {
        return new self('A command name starts with a letter and holds only letters, digits, dots, underscores and hyphens.');
    }
}
