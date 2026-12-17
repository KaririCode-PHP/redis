<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4603: an option out of its range. Nothing was sent; the code that
 * builds the configuration has to change (ADR-016). The rejected value is
 * never repeated (E-047); the option is named.
 *
 * Preconditions: built only through the named constructors, at the line that
 * checked the option. An option name is an identifier of this package.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     new ParserLimits(depth: 0); // throws InvalidOptionException
 *
 * References: ADR-007; ADR-016; ADR-027; SPEC-001 §9.1, §10.
 *
 * @api
 */
final class InvalidOptionException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::OptionInvalid, message: $rule);
    }

    public static function limitBelowOne(string $limit): self
    {
        return new self('The parser limit ' . self::quote($limit) . ' must be at least 1.');
    }
}
