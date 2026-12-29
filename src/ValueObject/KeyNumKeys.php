<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Contract\FindKeys;

/**
 * Keys whose number is an argument of the command, such as `EVAL script
 * numkeys key ...` or `ZUNION numkeys key ...`: the count is read at
 * `keyNumIndex` after the first key's position, and the keys start
 * `firstKey` arguments after that position.
 *
 * Preconditions: the count argument is a canonical non-negative decimal
 * integer that fits the arguments, every `step` arguments from the first key
 * (`MSETEX numkeys key value ...` has a step of 2). Anything else makes the
 * rule invalid for the call, as in the server, which then reports the
 * syntax error itself.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\KeyNumKeys;
 *
 * $rule = new KeyNumKeys(0, 1, 2);
 * assert($rule->bounds(['MSETEX', '2', 'a', '1', 'b', '2'], 1)?->positions() === [2, 4]);
 * assert($rule->bounds(['MSETEX', '3', 'a', '1', 'b', '2'], 1) === null);
 * ```
 *
 * References: redis.io "Command key specifications" (keynum); redis/redis
 * `src/db.c` (`getKeysUsingKeySpecs`); ADR-006.
 *
 * @api
 */
final readonly class KeyNumKeys implements FindKeys
{
    public function __construct(
        public int $keyNumIndex,
        public int $firstKey,
        public int $step,
    ) {}

    #[\Override]
    public function bounds(array $argv, int $first): ?KeyBounds
    {
        $count = count($argv);
        $word = $argv[$first + $this->keyNumIndex] ?? '';
        $keyCount = (int) $word;
        $start = $first + $this->firstKey;
        if ((string) $keyCount !== $word || str_starts_with($word, '-') || $this->step < 1 || $start < 0) {
            return null;
        }

        // The server's guard against overflow: no more keys than the arguments hold.
        if ($keyCount - 1 > intdiv($count - 1 - $start, $this->step)) {
            return null;
        }

        return new KeyBounds(first: $start, last: $start + ($keyCount - 1) * $this->step, step: $this->step);
    }

    #[\Override]
    public function isKnown(): bool
    {
        return true;
    }
}
