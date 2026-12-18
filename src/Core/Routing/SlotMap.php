<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\ValueObject\Endpoint;

/**
 * Which node serves each hash slot of a cluster (SPEC-001 §7.3): ranges of
 * slots sorted by their first slot, found by binary search. `MOVED` gives a
 * slot to another node at once, in a range of its own, until the next read
 * of the whole map.
 *
 * Preconditions: the ranges do not overlap.
 *
 * Thread-safety: immutable; each change returns a new map.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Routing\SlotMap;
 * use KaririCode\Redis\Core\Routing\SlotRange;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $map = SlotMap::of([new SlotRange(8192, 16383, Endpoint::tcp('10.0.0.2', 7000)), new SlotRange(0, 8191, Endpoint::tcp('10.0.0.1', 7000))]);
 * assert($map->rangeOf(9000)?->primary->label() === '10.0.0.2:7000');
 * assert($map->withOwner(9000, Endpoint::tcp('10.0.0.3', 7000))->rangeOf(9000)?->primary->label() === '10.0.0.3:7000');
 * ```
 *
 * References: ADR-011; SPEC-001 §7.3; redis.io "Redis cluster
 * specification", `MOVED` redirection.
 *
 * @internal
 */
final readonly class SlotMap
{
    /** @param list<SlotRange> $ranges sorted by their first slot */
    private function __construct(
        private array $ranges,
    ) {}

    public static function empty(): self
    {
        return new self([]);
    }

    /** @param list<SlotRange> $ranges in any order, none overlapping another */
    public static function of(array $ranges): self
    {
        usort($ranges, static fn(SlotRange $one, SlotRange $other): int => $one->start <=> $other->start);

        return new self($ranges);
    }

    public function isEmpty(): bool
    {
        return $this->ranges === [];
    }

    /** The range that holds $slot; null for a slot no node serves. */
    public function rangeOf(int $slot): ?SlotRange
    {
        $low = 0;
        $high = count($this->ranges) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $range = $this->ranges[$middle];
            if ($slot < $range->start) {
                $high = $middle - 1;
            } elseif ($slot > $range->end) {
                $low = $middle + 1;
            } else {
                return $range;
            }
        }

        return null;
    }

    /** This map after `MOVED`: $slot belongs to $node, in a range of its own that no replica serves yet. */
    public function withOwner(int $slot, Endpoint $node): self
    {
        $ranges = [new SlotRange(start: $slot, end: $slot, primary: $node)];
        foreach ($this->ranges as $range) {
            if (!$range->holds($slot)) {
                $ranges[] = $range;

                continue;
            }

            if ($range->start < $slot) {
                $ranges[] = new SlotRange(start: $range->start, end: $slot - 1, primary: $range->primary, replicas: $range->replicas);
            }

            if ($slot < $range->end) {
                $ranges[] = new SlotRange(start: $slot + 1, end: $range->end, primary: $range->primary, replicas: $range->replicas);
            }
        }

        return self::of($ranges);
    }

    /**
     * Every node the map names, each once: the primaries in the order of
     * their first slots, then the replicas.
     *
     * @return list<Endpoint>
     */
    public function nodes(): array
    {
        $primaries = [];
        $replicas = [];
        foreach ($this->ranges as $range) {
            $primaries[$range->primary->label()] = $range->primary;
            foreach ($range->replicas as $replica) {
                $replicas[$replica->label()] = $replica;
            }
        }

        return array_values($primaries + $replicas);
    }

    /**
     * The primaries, each once, in the order of their first slots.
     *
     * @return list<Endpoint>
     */
    public function primaries(): array
    {
        $primaries = [];
        foreach ($this->ranges as $range) {
            $primaries[$range->primary->label()] = $range->primary;
        }

        return array_values($primaries);
    }

    /**
     * The first slot of each primary, in order: what names a primary in
     * the cursor of a scan across the cluster.
     *
     * @return list<int>
     */
    public function firstSlots(): array
    {
        $firsts = [];
        foreach ($this->ranges as $range) {
            $firsts[$range->primary->label()] ??= $range->start;
        }

        return array_values($firsts);
    }
}
