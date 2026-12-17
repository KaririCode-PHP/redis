<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Protocol;

/**
 * An aggregate the parser has opened and is still filling: its type byte,
 * how many elements are still due, or whether it is streamed and ends with
 * `.`, the elements read so far, and the text of a streamed string.
 *
 * Preconditions: owned by one parser; never shared.
 *
 * Thread-safety: a Collecting Parameter (Spec §8.2), mutable only through
 * its methods and confined to the parser that created it (§12).
 *
 * Side effects: none.
 *
 * Example: `OpenAggregate::counted('*', 3)` after the header `*3`.
 *
 * References: ADR-005.
 *
 * @internal
 */
final class OpenAggregate
{
    /** The type of a streamed string (`$?`), filled by `;` chunks. */
    public const string STREAMED_STRING = '$?';

    /** @var list<mixed> */
    public private(set) array $items = [];

    /** The chunks of a streamed string read so far. */
    public private(set) string $text = '';

    private function __construct(
        public readonly string $type,
        public readonly bool $isStreamed,
        private int $remaining,
    ) {}

    /** An aggregate whose header announced how many elements follow. */
    public static function counted(string $type, int $elements): self
    {
        return new self(type: $type, isStreamed: false, remaining: $elements);
    }

    /** An aggregate whose header was `?`: it ends with `.`, or with `;0` for a string. */
    public static function streamed(string $type): self
    {
        return new self(type: $type, isStreamed: true, remaining: 0);
    }

    /** Adds an element and reports whether the aggregate is now complete. */
    public function add(mixed $value): bool
    {
        $this->items[] = $value;
        if ($this->isStreamed) {
            return false;
        }

        --$this->remaining;

        return $this->remaining === 0;
    }

    /** Adds a chunk of a streamed string and returns the total length so far. */
    public function addChunk(string $chunk): int
    {
        $this->text .= $chunk;

        return strlen($this->text);
    }
}
