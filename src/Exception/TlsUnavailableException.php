<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4605: TLS was asked for and this PHP cannot speak it. The client never
 * falls back to plain TCP on its own (ADR-016).
 *
 * Only a change of the installation or of the configuration fixes it: the
 * Configuration family (ADR-027).
 *
 * Preconditions: built only through the named constructor, at the line that
 * checked the extension.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\TlsUnavailableException;
 * use KaririCode\Redis\Exception\RedisCode;
 *
 * // The reported condition is missing OpenSSL, not a TLS server rejection.
 * $error = TlsUnavailableException::opensslMissing();
 * assert($error->errorCode === RedisCode::TlsUnavailable);
 * assert(str_contains($error->getMessage(), 'openssl'));
 * ```
 *
 * References: ADR-016; ADR-027; SPEC-001 §9.1, §11.
 *
 * @api
 */
final class TlsUnavailableException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::TlsUnavailable, message: $rule);
    }

    public static function opensslMissing(): self
    {
        return new self('TLS was asked for (rediss or the TLS options) and the openssl extension is not loaded. Enable ext-openssl or connect without TLS.');
    }
}
