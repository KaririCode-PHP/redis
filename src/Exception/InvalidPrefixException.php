<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4606: a key prefix the client refuses, because a key built from it
 * could not be read back as the same key (ADR-015). The prefix is not
 * repeated: it may name a tenant (errata E-047).
 *
 * Only a change of the configuration fixes it: the Configuration family
 * (ADR-027).
 *
 * Preconditions: built only through the named constructors, at the line that
 * checked the prefix.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\InvalidPrefixException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * try {
 *     new ClientConfig(endpoint: Endpoint::tcp('localhost'), prefix: str_repeat('a', 257));
 *     assert(false);
 * } catch (InvalidPrefixException $error) {
 *     assert($error->errorCode === RedisCode::PrefixInvalid);
 * }
 * ```
 *
 * References: ADR-015; ADR-027; SPEC-001 §9.1, §10.
 *
 * @api
 */
final class InvalidPrefixException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::PrefixInvalid, message: $rule);
    }

    public static function tooLong(): self
    {
        return new self('A key prefix has at most 256 bytes.');
    }

    public static function notPrintable(): self
    {
        return new self('A key prefix holds no whitespace and no control character.');
    }
}
