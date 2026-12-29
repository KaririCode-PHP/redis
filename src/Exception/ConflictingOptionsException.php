<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4604: options that each hold, and cannot hold together. Each named
 * constructor is one pair and says how to settle it.
 *
 * Only a change of the configuration fixes it: the Configuration family
 * (ADR-027).
 *
 * Preconditions: built only through the named constructors, at the line that
 * found the conflict.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\ConflictingOptionsException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Configuration\TlsOptions;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * try {
 *     new ClientConfig(endpoint: Endpoint::unix('/run/redis.sock'), tls: new TlsOptions(enabled: true));
 *     assert(false);
 * } catch (ConflictingOptionsException $error) {
 *     assert($error->errorCode === RedisCode::OptionsConflict);
 * }
 * ```
 *
 * References: ADR-013; ADR-016; ADR-027; SPEC-001 §9.1, §10.
 *
 * @api
 */
final class ConflictingOptionsException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::OptionsConflict, message: $rule);
    }

    public static function tlsOverUnixSocket(): self
    {
        return new self('A Unix socket does not use TLS: turn TLS off or connect over TCP.');
    }

    public static function keyWithoutCertificate(): self
    {
        return new self('A TLS client key needs the certificate it belongs to: set the certificate file too.');
    }

    public static function tlsFilesWhileOff(): self
    {
        return new self('TLS files or a server name are set while TLS is off: enable TLS or remove them.');
    }

    public static function preferenceWithoutZone(): self
    {
        return new self('A read preference by zone compares each node\'s zone with the client\'s: set the option zone too.');
    }

    public static function replicasOfOneNode(): self
    {
        return new self('A client of one node has no replicas to find: name a Sentinel service or a cluster, or prefer replicas instead of requiring them.');
    }
}
