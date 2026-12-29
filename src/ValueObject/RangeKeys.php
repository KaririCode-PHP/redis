<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Contract\FindKeys;

/**
 * Keys up to an index relative to the first key (`lastKey` ≥ 0), or relative
 * to the end of the arguments (`lastKey` < 0), every `step` arguments; with a
 * negative `lastKey` and a `limit` above 0, only the first `1/limit` of the
 * remaining arguments are keys, as in `XREAD ... STREAMS k1 k2 id1 id2`.
 *
 * Preconditions: `step` is at least 1; `limit` is 0 (no limit) or more.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\RangeKeys;
 *
 * $range = new RangeKeys(-1, 2, 0);
 * assert($range->bounds(['MSET', 'a', '1', 'b', '2'], 1)?->positions() === [1, 3]);
 * ```
 *
 * References: redis.io "Command key specifications" (range); redis/redis
 * `src/db.c` (`getKeysUsingKeySpecs`); ADR-006.
 *
 * @api
 */
final readonly class RangeKeys implements FindKeys
{
    public function __construct(
        public int $lastKey,
        public int $step,
        public int $limit,
    ) {}

    #[\Override]
    public function bounds(array $argv, int $first): KeyBounds
    {
        $count = count($argv);
        $last = match (true) {
            $this->lastKey >= 0 => $first + $this->lastKey,
            $this->limit === 0 => $count + $this->lastKey,
            default => $first + intdiv($count - $first, $this->limit) + $this->lastKey,
        };

        return new KeyBounds(first: $first, last: $last, step: $this->step);
    }

    #[\Override]
    public function isKnown(): bool
    {
        return true;
    }
}
