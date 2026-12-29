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
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Exception\WrongTypeException;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 * use KaririCode\Redis\ValueObject\PipelineResult;
 *
 * // Two recorded replies through the real client, without a server.
 * $transport = new RecordedTransport(incoming: [
 *     "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n",
 *     ":1\r\n-WRONGTYPE wrong kind of value\r\n",
 * ]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * $result = $client->pipeline(Command::of('INCR', 'hits'), Command::of('LPOP', 'hits'));
 * assert($result instanceof PipelineResult && count($result) === 2);
 * assert($result->values()[0] === 1 && !$result->isError(0));
 * assert($result->isError(1) && array_keys($result->errors()) === [1]);
 * try {
 *     $result->throwFirstError();
 *     assert(false, 'The rejected command must raise its coded error.');
 * } catch (WrongTypeException $error) {
 *     assert($error->errorCode === RedisCode::WrongType);
 * } finally {
 *     $client->close();
 * }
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
