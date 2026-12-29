<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Contract\BeginSearch;

/**
 * Keys that begin after a keyword, searched forwards from `startFrom`, or
 * backwards from `count + startFrom` when it is negative, as the server's
 * own key extraction does: `XREAD ... STREAMS k1 k2 id1 id2` searches
 * `STREAMS` from index 1; `MIGRATE ... KEYS k1 k2` searches `KEYS` backwards
 * from the penultimate argument.
 *
 * Preconditions: the keyword is compared case-insensitively. As
 * `getKeysUsingKeySpecs()` in the server does, the search excludes its end:
 * a forward search never treats the last argument as the keyword, and a
 * backward search stops before index 1.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\KeywordSearch;
 *
 * $search = new KeywordSearch('STREAMS', 1);
 * assert($search->start(['XREAD', 'streams', 'orders', '0']) === 2);
 * assert($search->start(['XREAD', 'COUNT', '1']) === null);
 * ```
 *
 * References: redis.io "Command key specifications" (keyword); redis/redis
 * `src/db.c` (`getKeysUsingKeySpecs`); ADR-006.
 *
 * @api
 */
final readonly class KeywordSearch implements BeginSearch
{
    public function __construct(
        public string $keyword,
        public int $startFrom,
    ) {}

    #[\Override]
    public function start(array $argv): ?int
    {
        $count = count($argv);
        [$from, $to, $direction] = $this->startFrom > 0
            ? [$this->startFrom, $count - 1, 1]
            : [$count + $this->startFrom, 1, -1];

        for ($index = $from; $index !== $to; $index += $direction) {
            if ($index < 1 || $index >= $count) {
                return null;
            }
            if (strcasecmp($argv[$index], $this->keyword) === 0) {
                return $index + 1;
            }
        }

        return null;
    }

    #[\Override]
    public function isKnown(): bool
    {
        return true;
    }
}
