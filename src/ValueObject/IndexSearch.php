<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Contract\BeginSearch;

/**
 * Keys that begin at a constant index of the arguments, such as `GET key`
 * (index 1) or `XINFO STREAM key` (index 2).
 *
 * Preconditions: the index counts from the command name at 0. An index past
 * the last argument yields no key from this rule, as Valkey's
 * `getKeysUsingKeySpecs()` decides and as Redis reaches through
 * `pfmergeGetKeys()` for the one command where a valid call does it
 * (`PFMERGE destkey` without source keys).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\IndexSearch;
 *
 * $search = new IndexSearch(2);
 * assert($search->start(['XINFO', 'STREAM', 'orders']) === 2);
 * assert($search->start(['XINFO', 'STREAM']) === null);
 * ```
 *
 * References: redis.io "Command key specifications" (index); ADR-006.
 *
 * @api
 */
final readonly class IndexSearch implements BeginSearch
{
    public function __construct(public int $index) {}

    #[\Override]
    public function start(array $argv): ?int
    {
        return $this->index < count($argv) ? $this->index : null;
    }

    #[\Override]
    public function isKnown(): bool
    {
        return true;
    }
}
