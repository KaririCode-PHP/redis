<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use Closure;
use Countable;
use Generator;
use IteratorAggregate;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;

/**
 * The replies of a batch, one per command in the order sent (SPEC-001
 * §8.2, ADR-014): the value of each, as `execute()` returns it, or a
 * `Reply\ErrorReply` where the server refused the command, since one
 * refusal does not stop the others (ADR-007). `throwFirstError()` throws
 * the exception `execute()` would have thrown for the first refusal.
 *
 * Preconditions: built by the client from the batch's replies, with the
 * closure that throws the exception of the error at a position.
 *
 * Thread-safety: immutable; the closure holds the client's connection for
 * `throwFirstError()`.
 *
 * Side effects: none, apart from `throwFirstError()`.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\PipelineResult;
 * use KaririCode\Redis\ValueObject\Reply\ErrorReply;
 *
 * // Two recorded replies, not a new exchange.
 * $reply = ErrorReply::parse('WRONGTYPE wrong kind of value');
 * $result = new PipelineResult([1, $reply], static fn(int $position): mixed => throw new LogicException('Rejected result at ' . $position));
 * assert(count($result) === 2 && $result->values()[0] === 1);
 * assert($result->isError(1) && !$result->isError(0));
 * assert($result->errors() === [1 => $reply]);
 * ```
 *
 * References: ADR-004; ADR-007; ADR-014; SPEC-001 §8.2, §8.3.
 *
 * @api
 *
 * @implements IteratorAggregate<int, mixed>
 */
final readonly class PipelineResult implements IteratorAggregate, Countable
{
    /**
     * @param list<mixed> $replies each command's value, an ErrorReply where the server refused it
     * @param Closure(int): mixed $raise throws the exception of the error at a position
     */
    public function __construct(
        private array $replies,
        private Closure $raise,
    ) {}

    /** The replies of an empty batch. */
    public static function empty(): self
    {
        return new self([], static fn(int $position): mixed => null);
    }

    #[\Override]
    public function count(): int
    {
        return count($this->replies);
    }

    /** @return Generator<int, mixed> */
    #[\Override]
    public function getIterator(): Generator
    {
        yield from $this->replies;
    }

    /**
     * Every reply, in the order the commands were sent.
     *
     * @return list<mixed>
     */
    public function values(): array
    {
        return $this->replies;
    }

    /** Whether the server refused the command at $position. */
    public function isError(int $position): bool
    {
        return ($this->replies[$position] ?? null) instanceof ErrorReply;
    }

    /**
     * The refusals, by position.
     *
     * @return array<int, ErrorReply>
     */
    public function errors(): array
    {
        return array_filter($this->replies, static fn(mixed $reply): bool => $reply instanceof ErrorReply);
    }

    /**
     * Throws the exception of the first refusal, as `execute()` would;
     * nothing when the server refused no command.
     *
     * @throws RedisException
     */
    public function throwFirstError(): void
    {
        $first = array_key_first($this->errors());
        if ($first !== null) {
            ($this->raise)($first);
        }
    }
}
