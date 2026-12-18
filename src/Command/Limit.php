<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

/**
 * Which part of a range a command returns (`LIMIT offset count`, ADR-026):
 * $count members from the $offset-th, every member from it when $count is
 * negative, as the server reads it.
 *
 * Preconditions: none; a negative offset gives an empty range.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\Limit;
 *
 * assert(Limit::of(20, 10)->words() === ['LIMIT', 20, 10]);
 * ```
 *
 * References: redis.io "ZRANGE" (LIMIT); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class Limit
{
    private function __construct(
        private int $offset,
        private int $count,
    ) {}

    public static function of(int $offset, int $count): self
    {
        return new self($offset, $count);
    }

    /** @return array{string, int, int} */
    public function words(): array
    {
        return ['LIMIT', $this->offset, $this->count];
    }
}
