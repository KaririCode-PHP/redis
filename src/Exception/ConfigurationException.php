<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * Raised while a client is being configured: a DSN that does not follow the
 * grammar, an option out of range, options that cannot be combined, or a
 * feature the server lacks for a call that requires it. Nothing has been
 * sent; the deployment or the code has to change (ADR-016).
 *
 * Preconditions: built only through the named constructors; messages never
 * contain a DSN, a password or a token.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         new ParserLimits(depth: 0);
 *     } catch (ConfigurationException $e) {
 *         $e->errorCode === RedisCode::OptionInvalid;
 *     }
 *
 * References: ADR-007; ADR-016; SPEC-001 §9.1, §10.
 *
 * @api
 */
final class ConfigurationException extends ConfigurationFailure implements RedisException
{
    public static function invalidOption(string $option, string $requirement): self
    {
        return new self(
            errorCode: RedisCode::OptionInvalid,
            message: "The option {$option} is out of range: it must be {$requirement}.",
        );
    }
}
