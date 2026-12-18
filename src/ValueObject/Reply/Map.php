<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject\Reply;

use Countable;
use Generator;
use IteratorAggregate;

/**
 * A RESP3 map, kept as ordered pairs so that keys keep their protocol type:
 * the hash field `"7"` stays a string, apart from a key the server sent as
 * the integer 7, where a PHP array would hold both as the integer 7
 * (ADR-004).
 *
 * Preconditions: built by the parser from an even number of elements, key
 * then value. Lookups compare keys by identity (`===`) in the server's
 * order, so the first of repeated keys wins.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Reply\Map;
 *
 * $map = Map::fromPairs(['server', 'redis', 'proto', 3]);
 * assert($map->get('proto') === 3);
 * assert($map->has('007') === false);
 * assert(count($map) === 2);
 * ```
 *
 * References: RESP3 specification ("Map type"); ADR-004.
 *
 * @api
 *
 * @implements IteratorAggregate<mixed, mixed>
 */
final readonly class Map implements IteratorAggregate, Countable
{
    /**
     * @param list<mixed> $keys
     * @param list<mixed> $values
     */
    private function __construct(
        private array $keys,
        private array $values,
    ) {}

    /**
     * Builds a map from alternating keys and values; a trailing key without
     * a value is dropped (the parser refuses such a map before it gets here).
     *
     * @param list<mixed> $flat
     */
    public static function fromPairs(array $flat): self
    {
        $keys = [];
        $values = [];
        $count = count($flat);
        for ($position = 0; $position + 1 < $count; $position += 2) {
            $keys[] = $flat[$position];
            $values[] = $flat[$position + 1];
        }

        return new self($keys, $values);
    }

    #[\Override]
    public function count(): int
    {
        return count($this->keys);
    }

    /** Yields each pair in the server's order, with keys of any type. */
    #[\Override]
    public function getIterator(): Generator
    {
        foreach ($this->keys as $position => $key) {
            yield $key => $this->values[$position];
        }
    }

    public function has(mixed $key): bool
    {
        return in_array(needle: $key, haystack: $this->keys, strict: true);
    }

    /** The value of the first pair whose key is identical, or null. */
    public function get(mixed $key): mixed
    {
        $position = array_search(needle: $key, haystack: $this->keys, strict: true);

        return $position === false ? null : $this->values[$position];
    }

    /** @return list<mixed> */
    public function keys(): array
    {
        return $this->keys;
    }

    /** @return list<mixed> */
    public function values(): array
    {
        return $this->values;
    }
}
