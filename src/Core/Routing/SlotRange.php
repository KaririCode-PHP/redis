<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\ValueObject\Endpoint;

/**
 * A run of hash slots one primary serves, with the replicas that copy it
 * (SPEC-001 §7.3).
 *
 * Preconditions: 0 ≤ start ≤ end < 16384; the replicas were online when the
 * map was read.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Routing\SlotRange;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $range = new SlotRange(start: 0, end: 5460, primary: Endpoint::tcp('10.0.0.1', 7000));
 * assert($range->holds(5460) && !$range->holds(5461));
 * assert($range->replicas === []);
 * ```
 *
 * References: ADR-011; SPEC-001 §7.3.
 *
 * @internal
 */
final readonly class SlotRange
{
    /** @param list<Endpoint> $replicas */
    public function __construct(
        public int $start,
        public int $end,
        public Endpoint $primary,
        public array $replicas = [],
    ) {}

    public function holds(int $slot): bool
    {
        return $slot >= $this->start && $slot <= $this->end;
    }
}
