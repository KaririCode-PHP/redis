<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4704: a command whose keys the client cannot find, refused before it
 * was sent, where it needs them: under a key prefix, which must reach every
 * key (ADR-015), and, from M4, in a cluster, which routes by them (ADR-011).
 * The catalog does not know the command (a module's, or a newer server's)
 * and no argument is marked with `Key`.
 *
 * Only a change of the calling code fixes it, marking the keys: the
 * Configuration family (ADR-027).
 *
 * Preconditions: built only through the named constructor, at the line
 * that looked for the keys. The command name in the text is the canonical
 * name `Command` validated.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\KeysUnknownException;
 * use KaririCode\Redis\Exception\RedisCode;
 *
 * // The caller must mark keys for a module command under a key prefix.
 * $error = KeysUnknownException::withoutMarks('MYMODULE.GET');
 * assert($error->errorCode === RedisCode::KeysUnknown);
 * assert(str_contains($error->getMessage(), 'mark them with Key'));
 * ```
 *
 * References: ADR-006; ADR-011; ADR-015; ADR-027; SPEC-001 §5.3, §9.1, §13.6.
 *
 * @api
 */
final class KeysUnknownException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::KeysUnknown, message: $rule);
    }

    public static function inACluster(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: the catalog does not know its keys and no argument is marked as one; mark them with Key, so the cluster can route it.');
    }

    public static function withoutMarks(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: the catalog does not know its keys and no argument is marked as one; mark them with Key, so the key prefix reaches them.');
    }
}
