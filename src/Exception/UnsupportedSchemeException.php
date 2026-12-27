<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4601: a DSN whose scheme this version does not read. The scheme is
 * part of the DSN, so it is not repeated (errata E-047).
 *
 * Only a change of the configuration fixes it: the Configuration family
 * (ADR-027).
 *
 * Preconditions: built only through the named constructor, at the line that
 * read the scheme.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\UnsupportedSchemeException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Configuration\Dsn;
 *
 * try {
 *     Dsn::parse('memcached://cache');
 *     assert(false);
 * } catch (UnsupportedSchemeException $error) {
 *     assert($error->errorCode === RedisCode::DsnSchemeUnsupported);
 * }
 * ```
 *
 * References: ADR-016; ADR-027; SPEC-001 §9.1, §10.2, §18.
 *
 * @api
 */
final class UnsupportedSchemeException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::DsnSchemeUnsupported, message: $rule);
    }

    public static function notSupported(): self
    {
        return new self('A DSN scheme is "redis", "rediss", "redis+sentinel", "rediss+sentinel" or "unix"; the cluster forms arrive with their milestone (SPEC-001 §18).');
    }
}
