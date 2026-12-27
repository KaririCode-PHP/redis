<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use KaririCode\Redis\ValueObject\KeyBounds;

/**
 * How the keys of one key specification continue after their first one: up
 * to an index (`range`), as many as an argument says (`keynum`), or in a way
 * the server does not describe (`unknown`).
 *
 * Preconditions: `$first` is the index `BeginSearch::start()` returned.
 *
 * Thread-safety: implementations are immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Contract\FindKeys;
 * use KaririCode\Redis\ValueObject\RangeKeys;
 *
 * $rule = new RangeKeys(-1, 1, 0);
 * assert($rule instanceof FindKeys && $rule->isKnown());
 * assert($rule->bounds(['MGET', 'a', 'b'], 1)?->positions() === [1, 2]);
 * ```
 *
 * References: redis.io "Command key specifications" (find_keys); ADR-006.
 *
 * @api
 */
interface FindKeys
{
    /**
     * The span of keys, or null when the arguments do not allow one (an
     * invalid key count, an unknown rule).
     *
     * @param list<string> $argv
     */
    public function bounds(array $argv, int $first): ?KeyBounds;

    /** False for an `unknown` rule, which the server leaves undescribed. */
    public function isKnown(): bool;
}
