<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use Countable;
use Generator;
use IteratorAggregate;

/**
 * A hash's fields and their values in the server's order (`HGETALL`), each
 * field's name a string. A PHP array keeps the field `"7"` as the integer
 * key 7, and `array_merge()` renumbers such keys, so the names come back
 * here as the strings the server sent (ADR-004).
 *
 * Preconditions: built from alternating names and values, as a reply holds
 * them; the names are unique, as in a hash, and a trailing name without a
 * value is dropped (the reply reader refuses such a reply first).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\HashFields;
 *
 * $fields = HashFields::fromPairs(['name', 'ana', '7', 'seven']);
 * assert($fields->get('7') === 'seven' && $fields->names() === ['name', '7']);
 * assert(count($fields) === 2 && !$fields->has('07'));
 * ```
 *
 * References: redis.io "HGETALL", "HSCAN"; ADR-004; ADR-026; SPEC-001
 * §8.1.
 *
 * @api
 *
 * @implements IteratorAggregate<string, string>
 */
final readonly class HashFields implements IteratorAggregate, Countable
{
    /** @param array<array-key, string> $values each value by its name, as a PHP key */
    private function __construct(
        private array $values,
    ) {}

    /** @param list<string> $flat name, value, name, value, ... */
    public static function fromPairs(array $flat): self
    {
        $values = [];
        $count = count($flat);
        for ($position = 0; $position + 1 < $count; $position += 2) {
            $values[$flat[$position]] = $flat[$position + 1];
        }

        return new self($values);
    }

    #[\Override]
    public function count(): int
    {
        return count($this->values);
    }

    /**
     * Yields each field's name, as a string, and its value.
     *
     * @return Generator<string, string>
     */
    #[\Override]
    public function getIterator(): Generator
    {
        foreach ($this->values as $name => $value) {
            yield (string) $name => $value;
        }
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    /** The field's value, or null when the hash has no such field. */
    public function get(string $name): ?string
    {
        return $this->values[$name] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn(int|string $name): string => (string) $name, array_keys($this->values));
    }

    /** @return list<string> */
    public function values(): array
    {
        return array_values($this->values);
    }
}
