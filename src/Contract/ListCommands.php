<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\ListMove;
use KaririCode\Redis\Enum\ListEnd;
use KaririCode\Redis\Enum\Placement;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\ListPop;

/**
 * The typed commands of lists (ADR-026): pushing, popping, reading,
 * editing and moving elements, the blocking pops included. A blocking
 * method waits as its `Block` says: some seconds, added to the call's
 * default deadline, or without end and without a deadline (SPEC-001 §6.3).
 * Positions count from 0 at the head and from -1 at the tail. Each method
 * reads one shape in RESP2 and RESP3 (ADR-015).
 *
 * Preconditions: as each method states; a key prefix applies to every key
 * and comes off the key a pop names (ADR-015).
 *
 * Thread-safety: as the implementing client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Contract\ListCommands;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", ":1\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client instanceof ListCommands && $client->rpush('jobs', 'job:7') === 1);
 * $expected = new Encoder()->encode(Command::of('RPUSH', 'jobs', 'job:7'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "List" commands; ADR-009; ADR-014; ADR-015;
 * ADR-026; SPEC-001 §6.3, §8.1.
 *
 * @api
 */
interface ListCommands
{
    /**
     * `LPUSH`: puts each element at the head, in turn; the list's length.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function lpush(string $key, string $element, string ...$elements): int;

    /**
     * `RPUSH`: puts each element at the tail, in turn; the list's length.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function rpush(string $key, string $element, string ...$elements): int;

    /**
     * `LPUSHX`: as `lpush()`, only when the list exists; 0 when it does not.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function lpushX(string $key, string $element, string ...$elements): int;

    /**
     * `RPUSHX`: as `rpush()`, only when the list exists; 0 when it does not.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function rpushX(string $key, string $element, string ...$elements): int;

    /**
     * `LPOP`: takes the head, null when the list is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function lpop(string $key): ?string;

    /**
     * `RPOP`: takes the tail, null when the list is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function rpop(string $key): ?string;

    /**
     * `LPOP` with a count: takes up to $count elements from the head, none
     * when the list is missing.
     *
     * @return list<string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function lpopCount(string $key, int $count): array;

    /**
     * `RPOP` with a count: takes up to $count elements from the tail.
     *
     * @return list<string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function rpopCount(string $key, int $count): array;

    /**
     * `LLEN`: the list's length, 0 when it is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function llen(string $key): int;

    /**
     * `LRANGE`: the elements from $start to $stop, both included.
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function lrange(string $key, int $start, int $stop): array;

    /**
     * `LINDEX`: the element at $index, null when there is none.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function lindex(string $key, int $index): ?string;

    /**
     * `LSET`: replaces the element at $index.
     *
     * @throws RedisException the server's error when $index is out of range or the list is missing
     */
    public function lset(string $key, int $index, string $element): void;

    /**
     * `LINSERT`: puts the element before or after the first $pivot; the
     * list's length, 0 when the list is missing, null when the pivot is
     * not in it (ADR-014).
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function linsert(string $key, Placement $placement, string $pivot, string $element): ?int;

    /**
     * `LREM`: removes every element equal to $element, or the first $count
     * from the end given; the number removed.
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function lrem(string $key, string $element, ?int $count = null, ListEnd $from = ListEnd::Left): int;

    /**
     * `LTRIM`: keeps the elements from $start to $stop, both included.
     *
     * @throws RedisException
     */
    public function ltrim(string $key, int $start, int $stop): void;

    /**
     * `LPOS`: the position of the $rank-th match, counted from the tail
     * when negative; null when there is none.
     *
     * @throws RedisException ArgumentRefusedException for a rank of 0
     *
     * @phpstan-impure
     */
    public function lpos(string $key, string $element, int $rank = 1): ?int;

    /**
     * `LPOS` with `COUNT 0`: the positions of every match from the $rank-th,
     * in the order found.
     *
     * @return list<int>
     *
     * @throws RedisException ArgumentRefusedException for a rank of 0
     *
     * @phpstan-impure
     */
    public function lposAll(string $key, string $element, int $rank = 1): array;

    /**
     * `LMOVE`: takes an element from one end of $source and puts it at an
     * end of $destination; the element, null when $source is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function lmove(string $source, string $destination, ListMove $move): ?string;

    /**
     * `BLMOVE`: as `lmove()`, waiting as $block says for $source to have
     * an element; null when the wait ends first.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function blmove(string $source, string $destination, ListMove $move, Block $block): ?string;

    /**
     * `LMPOP`: takes up to $count elements from one end of the first of
     * the lists that has any; null when none has (Redis 7.0, Valkey 7.2).
     *
     * @param array<array-key, string> $keys the lists, in the order tried; the array's keys are not read
     *
     * @throws RedisException ArgumentRefusedException when $keys is empty or for a count below 1
     *
     * @phpstan-impure
     */
    public function lmpop(array $keys, ListEnd $from, int $count = 1): ?ListPop;

    /**
     * `BLMPOP`: as `lmpop()`, waiting as $block says; null when the wait
     * ends first.
     *
     * @param array<array-key, string> $keys the lists, in the order tried; the array's keys are not read
     *
     * @throws RedisException ArgumentRefusedException when $keys is empty or for a count below 1
     *
     * @phpstan-impure
     */
    public function blmpop(Block $block, array $keys, ListEnd $from, int $count = 1): ?ListPop;

    /**
     * `BLPOP`: takes the head of the first of the lists that has an
     * element, waiting as $block says; null when the wait ends first.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function blpop(Block $block, string $key, string ...$keys): ?ListPop;

    /**
     * `BRPOP`: as `blpop()`, from the tail.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function brpop(Block $block, string $key, string ...$keys): ?ListPop;
}
