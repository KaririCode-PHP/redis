<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4603: an option out of its range. Nothing was sent; the code that
 * builds the configuration has to change (ADR-016), so the family is
 * Configuration (ADR-027). Each named constructor is one rule and states
 * it; the rejected value is never repeated (E-047), and where one rule
 * covers several options, the option is named.
 *
 * Preconditions: built only through the named constructors, at the line that
 * checked the option. An option name is an identifier of this package or a
 * parameter name of SPEC-001 §10.3, never text taken from the DSN.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\InvalidOptionException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Configuration\ParserLimits;
 *
 * try {
 *     new ParserLimits(depth: 0);
 *     assert(false);
 * } catch (InvalidOptionException $error) {
 *     assert($error->errorCode === RedisCode::OptionInvalid);
 * }
 * ```
 *
 * References: ADR-007; ADR-009; ADR-012; ADR-013; ADR-016; ADR-027;
 * SPEC-001 §6.3, §8.5, §9.1, §10.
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

    public static function budgetOutOfRange(string $budget): self
    {
        return new self('The time budget ' . self::quote($budget) . ' is a whole number of milliseconds from 1 to 86400000.');
    }

    public static function deadlineOutOfRange(): self
    {
        return new self('A deadline is a whole number of milliseconds from 0 to 1000000000000; Deadline::none() waits without one.');
    }

    public static function notMilliseconds(string $parameter): self
    {
        return new self('The DSN parameter ' . self::quote($parameter) . ' is a whole number of milliseconds from 1 to 86400000.');
    }

    public static function notAChoice(string $parameter): self
    {
        return new self('The DSN parameter ' . self::quote($parameter) . ' takes one of the values SPEC-001 §10.3 lists for it.');
    }

    public static function databaseBelowZero(): self
    {
        return new self('A database number is at least 0.');
    }

    public static function clientNameNotPrintable(): self
    {
        return new self('A client name has 1 to 128 printable ASCII characters and no space.');
    }

    public static function tlsVerificationRequired(): self
    {
        return new self('TLS peer and host name verification cannot be disabled.');
    }

    public static function tlsVersionUnknown(): self
    {
        return new self('The minimum TLS version is "1.2" or "1.3".');
    }

    public static function usernameEmpty(): self
    {
        return new self('Credentials need a user name that is not empty; the server\'s own is "default".');
    }

    public static function hostInvalid(): self
    {
        return new self('An endpoint host is an IP address or a host name.');
    }

    public static function portOutOfRange(): self
    {
        return new self('An endpoint port is from 1 to 65535.');
    }

    public static function socketPathInvalid(): self
    {
        return new self('A Unix socket path is absolute and holds no control character.');
    }

    public static function serviceNameInvalid(): self
    {
        return new self('A Sentinel service name is not empty and holds no control character.');
    }

    public static function noSentinel(): self
    {
        return new self('A Sentinel service names at least one Sentinel to ask for its primary.');
    }

    public static function noSeed(): self
    {
        return new self('A cluster is named by at least one of its nodes, a seed.');
    }

    public static function zoneInvalid(): self
    {
        return new self('An availability zone holds no control character.');
    }

    public static function nodeZoneInvalid(): self
    {
        return new self('The zones of the nodes are a list from a node\'s "host:port" to its zone, which is not empty and holds no control character.');
    }

    public static function endpointNotANode(): self
    {
        return new self('A connection reaches one node: the client asks the Sentinels for the node of a Sentinel service before it connects.');
    }

    public static function attemptsOutOfRange(): self
    {
        return new self('A retry policy makes from 1 to 100 attempts, the first one included.');
    }

    public static function backOffOutOfRange(): self
    {
        return new self('A back-off delay is a whole number of milliseconds from 0 to 86400000, and the first delay is not longer than the longest.');
    }
}
