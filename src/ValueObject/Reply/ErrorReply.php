<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject\Reply;

/**
 * An error reply the server sent inside a larger reply (an element of
 * `EXEC`, a command of a pipeline), kept as a value at its position instead
 * of being thrown; a whole-reply error is turned into an exception by the
 * connection (ADR-004, ADR-007).
 *
 * Preconditions: `prefix` is the first word of the message (`WRONGTYPE`,
 * `ERR`, `MOVED`), by the protocol's convention.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `ErrorReply::parse('WRONGTYPE Operation against a key')->prefix === 'WRONGTYPE'`.
 *
 * References: RESP3 specification ("Simple error", "Blob error"); ADR-004.
 *
 * @api
 */
final readonly class ErrorReply
{
    public function __construct(
        public string $prefix,
        public string $message,
    ) {}

    /** The error as the server wrote it, its first word taken as the prefix. */
    public static function parse(string $text): self
    {
        $space = strpos($text, ' ');

        return new self($space === false ? $text : substr(string: $text, offset: 0, length: $space), $text);
    }

    /** True when the error's first word is the given prefix, compared exactly. */
    public function is(string $prefix): bool
    {
        return $this->prefix === $prefix;
    }
}
