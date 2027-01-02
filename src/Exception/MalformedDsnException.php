<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4600: a DSN that breaks the grammar of SPEC-001 §10.2. Each named
 * constructor is one rule of the grammar and states it. The DSN never
 * reaches the message: it may hold a password (ADR-016, errata E-047).
 *
 * Only a change of the configuration that wrote the DSN fixes it: the
 * Configuration family (ADR-027), so an edge answers it with its generic
 * text.
 *
 * Preconditions: built only through the named constructors, at the line
 * that found the fault.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\MalformedDsnException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Configuration\Dsn;
 *
 * try {
 *     Dsn::parse('cache.internal:6379');
 *     assert(false);
 * } catch (MalformedDsnException $error) {
 *     assert($error->errorCode === RedisCode::DsnMalformed);
 * }
 * ```
 *
 * References: ADR-016; ADR-027; SPEC-001 §9.1, §10.2.
 *
 * @api
 */
final class MalformedDsnException extends ConfigurationFailure implements RedisException
{
    private const string GRAMMAR = ' SPEC-001 §10.2 gives the grammar.';

    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::DsnMalformed, message: $rule . self::GRAMMAR);
    }

    public static function withoutScheme(): self
    {
        return new self('A DSN starts with a scheme followed by "://" and has no fragment.');
    }

    public static function databaseParameterOnNode(): self
    {
        return new self('A node or Sentinel DSN takes the database from its path, not from the "db" parameter.');
    }

    public static function nodeAddress(): self
    {
        return new self('A node DSN names one host, an optional port and an optional database number as its path.');
    }

    public static function sentinelAddress(): self
    {
        return new self('A Sentinel DSN names its Sentinels, separated by commas, then the service and an optional database number as its path.');
    }

    public static function clusterAddress(): self
    {
        return new self('A cluster DSN names its seeds, separated by commas, and no path: a cluster serves database 0.');
    }

    public static function sentinelCredentialsOutsideSentinel(): self
    {
        return new self('The "sentinel_username" and "sentinel_password" parameters belong to a Sentinel DSN.');
    }

    public static function databaseNotANumber(): self
    {
        return new self('The "db" parameter of a unix DSN is a database number.');
    }

    public static function parameterRepeatedOrEmpty(): self
    {
        return new self('Each DSN parameter appears once and has a value.');
    }
}
