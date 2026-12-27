<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * Where the keys of one call are: the argument indexes that are keys, those
 * that only count for the hash slot (`NOT_KEY`, such as a sharded channel),
 * those that name keys through a pattern (`SORT ... BY weight_*`), and
 * whether the server guarantees the list is complete.
 *
 * Preconditions: indexes refer to the call's words, the command name at 0;
 * each list is sorted and holds no duplicate.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\KeyPositions;
 *
 * $positions = KeyPositions::of([2, 1, 2]);
 * assert($positions->keys === [1, 2]);
 * assert($positions->names(['MGET', 'a', 'b']) === ['a', 'b']);
 * assert($positions->isComplete && !$positions->isEmpty());
 * ```
 *
 * References: redis.io "Command key specifications" (not_key, incomplete);
 * ADR-006; ADR-015; SPEC-001 §5.3.
 *
 * @api
 */
final readonly class KeyPositions
{
    /**
     * @param list<int> $keys
     * @param list<int> $slotOnly
     * @param list<int> $patterns
     */
    public function __construct(
        public array $keys,
        public array $slotOnly,
        public array $patterns,
        public bool $isComplete,
    ) {}

    /** A call without keys, such as `PING`, complete by definition. */
    public static function none(): self
    {
        return new self(keys: [], slotOnly: [], patterns: [], isComplete: true);
    }

    /**
     * Builds a value from positions in any order, with duplicates removed.
     *
     * @param list<int> $keys
     * @param list<int> $slotOnly
     * @param list<int> $patterns
     */
    public static function of(array $keys, array $slotOnly = [], array $patterns = [], bool $isComplete = true): self
    {
        return new self(
            keys: self::normalize($keys),
            slotOnly: self::normalize($slotOnly),
            patterns: self::normalize($patterns),
            isComplete: $isComplete,
        );
    }

    public function isEmpty(): bool
    {
        return $this->keys === [] && $this->slotOnly === [];
    }

    /**
     * The key names at the key positions.
     *
     * @param list<string> $argv
     * @return list<string>
     */
    public function names(array $argv): array
    {
        return array_map(static fn(int $index): string => $argv[$index], $this->keys);
    }

    /**
     * The words that decide the hash slot: the keys and the slot-only
     * arguments.
     *
     * @param list<string> $argv
     * @return list<string>
     */
    public function slotWords(array $argv): array
    {
        return array_map(
            static fn(int $index): string => $argv[$index],
            self::normalize([...$this->keys, ...$this->slotOnly]),
        );
    }

    /**
     * @param list<int> $positions
     * @return list<int>
     */
    private static function normalize(array $positions): array
    {
        $unique = array_unique($positions);
        sort($unique);

        return $unique;
    }
}
