<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Command;

use Generator;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\Limit;
use KaririCode\Redis\Command\ScoreCondition;
use KaririCode\Redis\Command\ScoreRange;
use KaririCode\Redis\Contract\SortedSetCommands;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Enum\Order;
use KaririCode\Redis\Enum\ScoreEnd;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\ScoredMember;
use KaririCode\Redis\ValueObject\SortedSetPop;

/**
 * The sorted-set family of `SortedSetCommands`, as `Client` runs it: each
 * method builds its command, runs it through `execute()`, with the
 * deadline its `Block` asks for when it blocks, and reads the reply's one
 * documented shape with `ReplyShape`; `zscan()` runs one `ZSCAN` per page
 * the loop asks for.
 *
 * Preconditions: the using class runs commands through its `execute()`
 * and reads replies with its `ReplyShape` `$shape`.
 *
 * Thread-safety: as the using client's.
 *
 * Side effects: network I/O; a blocking command holds the connection
 * while it waits.
 *
 * Example:
 *     $client->zadd('board', ['ana' => 98.5]);   // 1
 *     $client->zpopMax('board')?->member;        // 'ana'
 *
 * References: ADR-009; ADR-014; ADR-015; ADR-026; SPEC-001 §6.3, §8.1;
 * SortedSetCommands.
 *
 * @internal
 *
 * @phpstan-require-implements SortedSetCommands
 */
trait SortedSetMethods
{
    /** @param array<array-key, float|int> $scores */
    #[\Override]
    public function zadd(string $key, array $scores, ?ScoreCondition $condition = null): int
    {
        $words = [];
        foreach ($scores as $member => $score) {
            array_push($words, (float) $score, (string) $member);
        }

        if ($words === []) {
            throw ArgumentRefusedException::noMemberToWrite('ZADD');
        }

        return $this->scored(Command::of('ZADD', $key, ...[...$condition?->words() ?? [], ...$words]));
    }

    #[\Override]
    public function zrem(string $key, string $member, string ...$members): int
    {
        return $this->scored(Command::of('ZREM', $key, $member, ...$members));
    }

    #[\Override]
    public function zscore(string $key, string $member): ?float
    {
        $zscore = Command::of('ZSCORE', $key, $member);

        return $this->shape->nullableNumber($zscore, $this->execute($zscore));
    }

    /** @return list<?float> */
    #[\Override]
    public function zmscore(string $key, string $member, string ...$members): array
    {
        $zmscore = Command::of('ZMSCORE', $key, $member, ...$members);

        return $this->shape->nullableNumbers($zmscore, $this->execute($zmscore));
    }

    #[\Override]
    public function zincrBy(string $key, float $increment, string $member): float
    {
        $zincrBy = Command::of('ZINCRBY', $key, $increment, $member);

        return $this->shape->number($zincrBy, $this->execute($zincrBy));
    }

    #[\Override]
    public function zcard(string $key): int
    {
        return $this->scored(Command::of('ZCARD', $key));
    }

    #[\Override]
    public function zcount(string $key, ScoreRange $range): int
    {
        return $this->scored(Command::of('ZCOUNT', $key, ...$range->words()));
    }

    #[\Override]
    public function zrank(string $key, string $member): ?int
    {
        $zrank = Command::of('ZRANK', $key, $member);

        return $this->shape->nullableInteger($zrank, $this->execute($zrank));
    }

    #[\Override]
    public function zrevRank(string $key, string $member): ?int
    {
        $zrevRank = Command::of('ZREVRANK', $key, $member);

        return $this->shape->nullableInteger($zrevRank, $this->execute($zrevRank));
    }

    /** @return list<string> */
    #[\Override]
    public function zrange(string $key, int $start, int $stop, Order $order = Order::Ascending): array
    {
        $zrange = Command::of('ZRANGE', $key, $start, $stop, ...self::reversed($order));

        return $this->shape->texts($zrange, $this->execute($zrange));
    }

    /** @return list<ScoredMember> */
    #[\Override]
    public function zrangeWithScores(string $key, int $start, int $stop, Order $order = Order::Ascending): array
    {
        $zrange = Command::of('ZRANGE', $key, $start, $stop, ...[...self::reversed($order), 'WITHSCORES']);

        return $this->shape->scoredMembers($zrange, $this->execute($zrange));
    }

    /** @return list<string> */
    #[\Override]
    public function zrangeByScore(string $key, ScoreRange $range, Order $order = Order::Ascending, ?Limit $limit = null): array
    {
        $zrange = Command::of('ZRANGE', $key, ...self::byScore(range: $range, order: $order, limit: $limit));

        return $this->shape->texts($zrange, $this->execute($zrange));
    }

    /** @return list<ScoredMember> */
    #[\Override]
    public function zrangeByScoreWithScores(string $key, ScoreRange $range, Order $order = Order::Ascending, ?Limit $limit = null): array
    {
        $zrange = Command::of('ZRANGE', $key, ...[...self::byScore(range: $range, order: $order, limit: $limit), 'WITHSCORES']);

        return $this->shape->scoredMembers($zrange, $this->execute($zrange));
    }

    #[\Override]
    public function zremRangeByRank(string $key, int $start, int $stop): int
    {
        return $this->scored(Command::of('ZREMRANGEBYRANK', $key, $start, $stop));
    }

    #[\Override]
    public function zremRangeByScore(string $key, ScoreRange $range): int
    {
        return $this->scored(Command::of('ZREMRANGEBYSCORE', $key, ...$range->words()));
    }

    #[\Override]
    public function zpopMin(string $key): ?ScoredMember
    {
        $zpopMin = Command::of('ZPOPMIN', $key);

        return $this->shape->scoredMembers($zpopMin, $this->execute($zpopMin))[0] ?? null;
    }

    #[\Override]
    public function zpopMax(string $key): ?ScoredMember
    {
        $zpopMax = Command::of('ZPOPMAX', $key);

        return $this->shape->scoredMembers($zpopMax, $this->execute($zpopMax))[0] ?? null;
    }

    /** @return list<ScoredMember> */
    #[\Override]
    public function zpopMinCount(string $key, int $count): array
    {
        $zpopMin = Command::of('ZPOPMIN', $key, self::oneOrMore(command: 'ZPOPMIN', count: $count));

        return $this->shape->scoredMembers($zpopMin, $this->execute($zpopMin));
    }

    /** @return list<ScoredMember> */
    #[\Override]
    public function zpopMaxCount(string $key, int $count): array
    {
        $zpopMax = Command::of('ZPOPMAX', $key, self::oneOrMore(command: 'ZPOPMAX', count: $count));

        return $this->shape->scoredMembers($zpopMax, $this->execute($zpopMax));
    }

    #[\Override]
    public function bzpopMin(Block $block, string $key, string ...$keys): ?SortedSetPop
    {
        $bzpopMin = Command::of('BZPOPMIN', $key, ...[...$keys, $block->word()]);

        return $this->shape->sortedSetPop($bzpopMin, $this->execute($bzpopMin, $block->deadline()));
    }

    #[\Override]
    public function bzpopMax(Block $block, string $key, string ...$keys): ?SortedSetPop
    {
        $bzpopMax = Command::of('BZPOPMAX', $key, ...[...$keys, $block->word()]);

        return $this->shape->sortedSetPop($bzpopMax, $this->execute($bzpopMax, $block->deadline()));
    }

    /** @param array<array-key, string> $keys */
    #[\Override]
    public function zmpop(array $keys, ScoreEnd $from, int $count = 1): ?SortedSetPop
    {
        $zmpop = Command::of('ZMPOP', ...self::multiScorePop(command: 'ZMPOP', keys: $keys, from: $from, count: $count));

        return $this->shape->sortedSetPop($zmpop, $this->execute($zmpop));
    }

    /** @param array<array-key, string> $keys */
    #[\Override]
    public function bzmpop(Block $block, array $keys, ScoreEnd $from, int $count = 1): ?SortedSetPop
    {
        $bzmpop = Command::of('BZMPOP', $block->word(), ...self::multiScorePop(command: 'BZMPOP', keys: $keys, from: $from, count: $count));

        return $this->shape->sortedSetPop($bzmpop, $this->execute($bzmpop, $block->deadline()));
    }

    #[\Override]
    public function zrandMember(string $key): ?string
    {
        $zrandMember = Command::of('ZRANDMEMBER', $key);

        return $this->shape->nullableText($zrandMember, $this->execute($zrandMember));
    }

    /** @return list<string> */
    #[\Override]
    public function zrandMembers(string $key, int $count, Distinct $distinct = Distinct::Yes): array
    {
        $picks = self::oneOrMore(command: 'ZRANDMEMBER', count: $count);
        $zrandMember = Command::of('ZRANDMEMBER', $key, $distinct === Distinct::Yes ? $picks : -$picks);

        return $this->shape->texts($zrandMember, $this->execute($zrandMember));
    }

    /**
     * The arguments are checked here, at the call, before the first page
     * is asked for.
     *
     * @return Generator<string, float>
     */
    #[\Override]
    public function zscan(string $key, ?string $match = null, ?int $count = null): Generator
    {
        if ($count !== null && $count < 1) {
            throw ArgumentRefusedException::countBelowOne('ZSCAN');
        }

        return $this->zscanned($key, [
            ...$match === null ? [] : ['MATCH', $match],
            ...$count === null ? [] : ['COUNT', $count],
        ]);
    }

    /** A count the command replies with. */
    private function scored(Command $command): int
    {
        return $this->shape->integer($command, $this->execute($command));
    }

    /**
     * One `ZSCAN` per page, from cursor 0 until the server returns 0.
     *
     * @param list<string|int> $options
     *
     * @return Generator<string, float>
     */
    private function zscanned(string $key, array $options): Generator
    {
        $cursor = '0';
        do {
            $zscan = Command::of('ZSCAN', $key, $cursor, ...$options);
            [$cursor, $members] = $this->shape->scoredPage($zscan, $this->execute($zscan));
            foreach ($members as $scored) {
                yield $scored->member => $scored->score;
            }
        } while ($cursor !== '0');
    }

    /** @return list<string> */
    private static function reversed(Order $order): array
    {
        return $order === Order::Descending ? ['REV'] : [];
    }

    /**
     * The words of `ZRANGE ... BYSCORE` after the key.
     *
     * @return list<string|int>
     */
    private static function byScore(ScoreRange $range, Order $order, ?Limit $limit): array
    {
        return [...$range->words($order), 'BYSCORE', ...self::reversed($order), ...$limit?->words() ?? []];
    }

    /**
     * The words of a `ZMPOP` after its block time: the keys, the end and
     * the count.
     *
     * @param array<array-key, string> $keys
     *
     * @return list<string|int>
     *
     * @throws ArgumentRefusedException when $keys is empty or $count below 1
     */
    private static function multiScorePop(string $command, array $keys, ScoreEnd $from, int $count): array
    {
        if ($keys === []) {
            throw ArgumentRefusedException::noKey($command);
        }

        return [count($keys), ...array_values($keys), $from === ScoreEnd::Lowest ? 'MIN' : 'MAX', 'COUNT', self::oneOrMore(command: $command, count: $count)];
    }

    /** @throws ArgumentRefusedException for a count below 1 */
    private static function oneOrMore(string $command, int $count): int
    {
        return $count < 1 ? throw ArgumentRefusedException::countBelowOne($command) : $count;
    }
}
