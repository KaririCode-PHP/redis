<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4602: a DSN parameter outside the closed list of SPEC-001 §10.3, or one
 * whose feature arrives in a later milestone. A misspelled parameter is an
 * error, never a silent default. The parameter is part of the DSN, so it is
 * not repeated (errata E-047).
 *
 * Only a change of the configuration fixes it: the Configuration family
 * (ADR-027).
 *
 * Preconditions: built only through the named constructors, at the line that
 * read the parameter.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\UnknownParameterException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Configuration\Dsn;
 *
 * try {
 *     Dsn::parse('redis://localhost?read_timout=500');
 *     assert(false);
 * } catch (UnknownParameterException $error) {
 *     assert($error->errorCode === RedisCode::DsnParameterUnknown);
 * }
 * ```
 *
 * References: ADR-016; ADR-027; SPEC-001 §9.1, §10.3, §18.
 *
 * @api
 */
final class UnknownParameterException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::DsnParameterUnknown, message: $rule);
    }

    public static function notInGrammar(): self
    {
        return new self('A DSN parameter is not in the closed list of SPEC-001 §10.3.');
    }

    public static function notYetSupported(): self
    {
        return new self('A DSN parameter belongs to a feature of a later milestone (SPEC-001 §18), which this version does not have yet.');
    }
}
