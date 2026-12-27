<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use Generator;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\Limit;
use KaririCode\Redis\Command\ScoreCondition;
use KaririCode\Redis\Command\ScoreRange;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Enum\Order;
use KaririCode\Redis\Enum\ScoreEnd;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\ScoredMember;
use KaririCode\Redis\ValueObject\SortedSetPop;

/**
 * The typed commands of sorted sets (ADR-026): scoring members, ranking
 * them, reading ranges by rank or by score, and popping the lowest or
 * highest, the blocking pops included. A score reads as a float, RESP3's
 * double and RESP2's string alike; members with scores come as
 * `ScoredMember`, the member kept as the string the server sent. The set
 * operations (`ZUNION`, `ZINTER`, `ZDIFF` and their `STORE` forms) and the
 * lexical ranges go through `execute()` for now.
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
 * use KaririCode\Redis\Contract\SortedSetCommands;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "*1\r\n$3\r\nana\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client instanceof SortedSetCommands && $client->zrange('board', 0, 0) === ['ana']);
 * $expected = new Encoder()->encode(Command::of('ZRANGE', 'board', '0', '0'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "Sorted set" commands; ADR-004; ADR-009; ADR-014;
 * ADR-015; ADR-026; SPEC-001 §6.3, §8.1.
 *
 * @api
 */
interface SortedSetCommands
{
    /**
     * `ZADD`: writes each member's score as $condition allows; the number
     * of members added, not counting those whose score changed.
     *
     * @param array<array-key, float|int> $scores the scores by member; a member PHP holds as an integer is sent as its decimal
     *
     * @throws RedisException ArgumentRefusedException when $scores is empty or a score is NaN
     *
     * @phpstan-impure
     */
    public function zadd(string $key, array $scores, ?ScoreCondition $condition = null): int;

    /**
     * `ZREM`: removes each member; the number removed.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zrem(string $key, string $member, string ...$members): int;

    /**
     * `ZSCORE`: the member's score, null when the member or the set is
     * missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zscore(string $key, string $member): ?float;

    /**
     * `ZMSCORE`: the score of each member, null for each missing one, in
     * the order asked (Redis 6.2).
     *
     * @return list<?float>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zmscore(string $key, string $member, string ...$members): array;

    /**
     * `ZINCRBY`: adds to the member's score, from 0 when missing; the new
     * score.
     *
     * @throws RedisException ArgumentRefusedException for a NaN increment
     *
     * @phpstan-impure
     */
    public function zincrBy(string $key, float $increment, string $member): float;

    /**
     * `ZCARD`: the number of members, 0 when the set is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zcard(string $key): int;

    /**
     * `ZCOUNT`: the number of members whose score is in the range.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zcount(string $key, ScoreRange $range): int;

    /**
     * `ZRANK`: the member's rank from the lowest score, 0 first; null when
     * the member or the set is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zrank(string $key, string $member): ?int;

    /**
     * `ZREVRANK`: the member's rank from the highest score, 0 first.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zrevRank(string $key, string $member): ?int;

    /**
     * `ZRANGE`: the members from rank $start to $stop, both included, in
     * the order asked; -1 is the last.
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zrange(string $key, int $start, int $stop, Order $order = Order::Ascending): array;

    /**
     * `ZRANGE ... WITHSCORES`: as `zrange()`, each member with its score.
     *
     * @return list<ScoredMember>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zrangeWithScores(string $key, int $start, int $stop, Order $order = Order::Ascending): array;

    /**
     * `ZRANGE ... BYSCORE`: the members whose score is in the range, in the
     * order asked, the part $limit says (Redis 6.2).
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zrangeByScore(string $key, ScoreRange $range, Order $order = Order::Ascending, ?Limit $limit = null): array;

    /**
     * `ZRANGE ... BYSCORE WITHSCORES`: as `zrangeByScore()`, each member
     * with its score.
     *
     * @return list<ScoredMember>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zrangeByScoreWithScores(string $key, ScoreRange $range, Order $order = Order::Ascending, ?Limit $limit = null): array;

    /**
     * `ZREMRANGEBYRANK`: removes the members from rank $start to $stop;
     * the number removed.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zremRangeByRank(string $key, int $start, int $stop): int;

    /**
     * `ZREMRANGEBYSCORE`: removes the members whose score is in the range;
     * the number removed.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zremRangeByScore(string $key, ScoreRange $range): int;

    /**
     * `ZPOPMIN`: takes the member with the lowest score, null when the set
     * is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zpopMin(string $key): ?ScoredMember;

    /**
     * `ZPOPMAX`: takes the member with the highest score.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zpopMax(string $key): ?ScoredMember;

    /**
     * `ZPOPMIN` with a count: takes up to $count members, lowest first.
     *
     * @return list<ScoredMember>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function zpopMinCount(string $key, int $count): array;

    /**
     * `ZPOPMAX` with a count: takes up to $count members, highest first.
     *
     * @return list<ScoredMember>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function zpopMaxCount(string $key, int $count): array;

    /**
     * `BZPOPMIN`: takes the lowest of the first set that has a member,
     * waiting as $block says; null when the wait ends first.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function bzpopMin(Block $block, string $key, string ...$keys): ?SortedSetPop;

    /**
     * `BZPOPMAX`: as `bzpopMin()`, the highest.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function bzpopMax(Block $block, string $key, string ...$keys): ?SortedSetPop;

    /**
     * `ZMPOP`: takes up to $count members from one end of the first set
     * that has any; null when none has (Redis 7.0, Valkey 7.2).
     *
     * @param array<array-key, string> $keys the sets, in the order tried; the array's keys are not read
     *
     * @throws RedisException ArgumentRefusedException when $keys is empty or for a count below 1
     *
     * @phpstan-impure
     */
    public function zmpop(array $keys, ScoreEnd $from, int $count = 1): ?SortedSetPop;

    /**
     * `BZMPOP`: as `zmpop()`, waiting as $block says; null when the wait
     * ends first.
     *
     * @param array<array-key, string> $keys the sets, in the order tried; the array's keys are not read
     *
     * @throws RedisException ArgumentRefusedException when $keys is empty or for a count below 1
     *
     * @phpstan-impure
     */
    public function bzmpop(Block $block, array $keys, ScoreEnd $from, int $count = 1): ?SortedSetPop;

    /**
     * `ZRANDMEMBER`: a member at random, null when the set is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function zrandMember(string $key): ?string;

    /**
     * `ZRANDMEMBER` with a count: up to $count distinct members, or exactly
     * $count picks that may repeat one with `Distinct::No`.
     *
     * @return list<string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function zrandMembers(string $key, int $count, Distinct $distinct = Distinct::Yes): array;

    /**
     * `ZSCAN`, every page: each member that matches and its score, at
     * least once (a member may come twice while the set changes), page by
     * page as the loop asks; each member a string.
     *
     * @param string|null $match a glob-style pattern on members
     * @param int|null $count how much work each page does, a hint; the server's default when null
     *
     * @return Generator<string, float>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1, at the call
     *
     * @phpstan-impure
     */
    public function zscan(string $key, ?string $match = null, ?int $count = null): Generator;
}
