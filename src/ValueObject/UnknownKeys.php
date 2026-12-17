<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Contract\FindKeys;

/**
 * A rule for the remaining keys that the server does not describe; keys
 * come from a native extractor or from `COMMAND GETKEYS` instead.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `(new UnknownKeys())->bounds(['SORT', 'k'], 1) === null`.
 *
 * References: redis.io "Command key specifications" (unknown); ADR-006.
 *
 * @api
 */
final readonly class UnknownKeys implements FindKeys
{
    #[\Override]
    public function bounds(array $argv, int $first): ?KeyBounds
    {
        return null;
    }

    #[\Override]
    public function isKnown(): bool
    {
        return false;
    }
}
