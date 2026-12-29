<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4731: every Sentinel that answered knows no primary of the service
 * the configuration names (SPEC-001 §7.2): `SENTINEL
 * get-master-addr-by-name` answered null.
 *
 * The service name, or the Sentinels listed, must change: the
 * Configuration family (ADR-027), which is never retried.
 *
 * Preconditions: built only through the named constructor, after the
 * last Sentinel answered.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\SentinelMasterUnknownException;
 * use KaririCode\Redis\Exception\RedisCode;
 *
 * // Every Sentinel that responded returned no primary for the service.
 * $error = SentinelMasterUnknownException::byEverySentinel();
 * assert($error->errorCode === RedisCode::SentinelMasterUnknown);
 * assert(str_contains($error->getMessage(), 'knows no primary'));
 * ```
 *
 * References: ADR-010; ADR-027; SPEC-001 §7.2, §9.1; redis.io "Sentinel
 * client spec", error reporting.
 *
 * @api
 */
final class SentinelMasterUnknownException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::SentinelMasterUnknown, message: $rule);
    }

    public static function byEverySentinel(): self
    {
        return new self('Every Sentinel that answered knows no primary of the configured service.');
    }
}
