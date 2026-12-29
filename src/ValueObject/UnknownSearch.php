<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Contract\BeginSearch;

/**
 * A begin search the server does not describe (`SORT`'s `BY`, `GET` and
 * `STORE` keys, Valkey's conditional `EXEC`); keys come from a native
 * extractor or from `COMMAND GETKEYS` instead.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\UnknownSearch;
 *
 * $rule = new UnknownSearch();
 * assert(!$rule->isKnown());
 * assert($rule->start(['SORT', 'orders']) === null);
 * ```
 *
 * References: redis.io "Command key specifications" (unknown, incomplete);
 * ADR-006.
 *
 * @api
 */
final readonly class UnknownSearch implements BeginSearch
{
    #[\Override]
    public function start(array $argv): ?int
    {
        return null;
    }

    #[\Override]
    public function isKnown(): bool
    {
        return false;
    }
}
