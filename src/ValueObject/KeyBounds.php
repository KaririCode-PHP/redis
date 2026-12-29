<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * The span of argument indexes a key specification points at: from `first`
 * to `last` inclusive, every `step` arguments.
 *
 * Preconditions: `step` is at least 1. A span the arguments cannot hold
 * (`last` before `first`, or either past the end) makes the specification
 * invalid for the call, as `getKeysUsingKeySpecs()` in the server decides
 * before it reads a key: check `fits()` before `positions()`.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `(new KeyBounds(first: 1, last: 3, step: 2))->positions() === [1, 3]`.
 *
 * References: redis/redis `src/db.c` (`getKeysUsingKeySpecs`); ADR-006.
 *
 * @internal
 */
final readonly class KeyBounds
{
    public function __construct(
        public int $first,
        public int $last,
        public int $step,
    ) {}

    /** True when every index of the span is an argument of a call with this many words. */
    public function fits(int $argumentCount): bool
    {
        return $this->first >= 0
            && $this->first <= $this->last
            && $this->last < $argumentCount;
    }

    /**
     * The indexes of the span, in order: `last` is one only when a whole
     * number of steps reaches it. In `MSET key value` the span holds two
     * arguments, its step is 2, and the one key is `first`.
     *
     * @return list<int>
     */
    public function positions(): array
    {
        if ($this->last < $this->first) {
            return [];
        }

        $step = max(1, $this->step);
        $steps = intdiv($this->last - $this->first, $step);

        return range(start: $this->first, end: $this->first + $steps * $step, step: $step);
    }
}
