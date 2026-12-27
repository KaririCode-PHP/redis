<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use Generator;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Exception\RedisException;

/**
 * The typed commands of sets (ADR-026): adding, removing and testing
 * members, picking them at random, and combining sets. Members come back
 * as lists in the server's order, which a set does not keep from one call
 * to the next. Each method reads one shape in RESP2 and RESP3, where a
 * RESP3 set reads as a list (ADR-004, ADR-015).
 *
 * Preconditions: as each method states; a key prefix applies to every key
 * (ADR-015).
 *
 * Thread-safety: as the implementing client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Contract\SetCommands;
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
 * assert($client instanceof SetCommands && $client->sismember('members', 'ana'));
 * $expected = new Encoder()->encode(Command::of('SISMEMBER', 'members', 'ana'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "Set" commands; ADR-004; ADR-015; ADR-026;
 * SPEC-001 §8.1.
 *
 * @api
 */
interface SetCommands
{
    /**
     * `SADD`: adds each member; the number added, not counting those the
     * set had.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function sadd(string $key, string $member, string ...$members): int;

    /**
     * `SREM`: removes each member; the number removed.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function srem(string $key, string $member, string ...$members): int;

    /**
     * `SMEMBERS`: every member, none when the set is missing.
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function smembers(string $key): array;

    /**
     * `SISMEMBER`: whether the set has the member.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function sismember(string $key, string $member): bool;

    /**
     * `SMISMEMBER`: whether the set has each member, in the order asked
     * (Redis 6.2).
     *
     * @return list<bool>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function smismember(string $key, string $member, string ...$members): array;

    /**
     * `SCARD`: the number of members, 0 when the set is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function scard(string $key): int;

    /**
     * `SPOP`: removes and returns a member at random, null when the set is
     * missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function spop(string $key): ?string;

    /**
     * `SPOP` with a count: removes and returns up to $count members at
     * random.
     *
     * @return list<string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function spopCount(string $key, int $count): array;

    /**
     * `SRANDMEMBER`: a member at random, null when the set is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function srandMember(string $key): ?string;

    /**
     * `SRANDMEMBER` with a count: up to $count distinct members, or exactly
     * $count picks that may repeat a member with `Distinct::No`.
     *
     * @return list<string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function srandMembers(string $key, int $count, Distinct $distinct = Distinct::Yes): array;

    /**
     * `SMOVE`: moves the member from $source to $destination; whether
     * $source had it.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function smove(string $source, string $destination, string $member): bool;

    /**
     * `SDIFF`: the members of the first set that none of the others has.
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function sdiff(string $key, string ...$keys): array;

    /**
     * `SDIFFSTORE`: writes `sdiff()`'s members to $destination; their
     * number.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function sdiffStore(string $destination, string $key, string ...$keys): int;

    /**
     * `SINTER`: the members every set has.
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function sinter(string $key, string ...$keys): array;

    /**
     * `SINTERCARD`: the number of members every set has, counting up to
     * $limit when it is above 0 (Redis 7.0, Valkey 7.2).
     *
     * @param array<array-key, string> $keys the sets; the array's keys are not read
     *
     * @throws RedisException ArgumentRefusedException when $keys is empty
     *
     * @phpstan-impure
     */
    public function sinterCard(array $keys, int $limit = 0): int;

    /**
     * `SINTERSTORE`: writes `sinter()`'s members to $destination; their
     * number.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function sinterStore(string $destination, string $key, string ...$keys): int;

    /**
     * `SUNION`: the members any set has.
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function sunion(string $key, string ...$keys): array;

    /**
     * `SUNIONSTORE`: writes `sunion()`'s members to $destination; their
     * number.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function sunionStore(string $destination, string $key, string ...$keys): int;

    /**
     * `SSCAN`, every page: each member that matches, at least once (a
     * member may come twice while the set changes), page by page as the
     * loop asks.
     *
     * @param string|null $match a glob-style pattern on members
     * @param int|null $count how much work each page does, a hint; the server's default when null
     *
     * @return Generator<int, string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1, at the call
     *
     * @phpstan-impure
     */
    public function sscan(string $key, ?string $match = null, ?int $count = null): Generator;
}
