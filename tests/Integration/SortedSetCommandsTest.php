<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\Limit;
use KaririCode\Redis\Command\ScoreCondition;
use KaririCode\Redis\Command\ScoreRange;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\SortedSetMethods;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Enum\Order;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ScoreEnd;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\ScoredMember;
use KaririCode\Redis\ValueObject\SortedSetPop;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The sorted-set commands against the real servers, in RESP3, where
 * scores come as doubles in pairs, and in RESP2, where they come as
 * strings in flat lists (ADR-026): every call reads the same PHP value in
 * both, under a key prefix that comes off the key a pop names (ADR-015).
 */
#[CoversClass(Client::class)]
#[CoversTrait(SortedSetMethods::class)]
final class SortedSetCommandsTest extends ServerTestCase
{
    private const array EXPECTED = [
        'ZADD' => [4, 0, 0, 1],
        'ZSCORE and ZMSCORE' => [98.5, null, [98.5, null, 3.0]],
        'ZINCRBY' => 4.5,
        'ZCARD and ZCOUNT' => [5, 2, 4],
        'ZRANK and ZREVRANK' => [0, 0, null],
        'ZRANGE' => [['cid', '7', 'bia', 'ana'], ['ana', 'eva']],
        'ZRANGE WITHSCORES' => [['eva', 100.0], ['ana', 98.5]],
        'ZRANGE BYSCORE' => [['bia', 'ana', 'eva'], ['eva', 'ana']],
        'ZRANGE BYSCORE WITHSCORES' => [['7', 4.5], ['bia', 91.0]],
        'ZRANDMEMBER' => [true, 3, 7, null],
        'ZSCAN' => [['7', 4.5], ['ana', 98.5], ['bia', 91.0], ['cid', -1.0], ['eva', 100.0]],
        'ZPOPMIN and ZPOPMAX' => [['cid', -1.0], ['eva', 100.0], null],
        'ZPOPMIN and ZPOPMAX with a count' => [[['7', 4.5]], [['ana', 98.5]], []],
        'BZPOPMIN, BZPOPMAX' => [['tasks', [['t1', 1.0]]], ['tasks', [['t3', 3.0]]]],
        'BZPOPMIN, the wait ended' => null,
        'ZMPOP' => [['more', [['m1', 1.0], ['m2', 2.0]]], null],
        'BZMPOP' => ['more', [['m3', 3.0]]],
        'ZREMRANGEBYRANK and ZREMRANGEBYSCORE' => [1, 1, 0],
        'ZREM' => 1,
    ];

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function readsTheSameValuesInBothProtocols(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $prefix = 'kariricode:zsets:' . bin2hex(random_bytes(4)) . ':';
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol, prefix: $prefix));

            self::assertSame(self::EXPECTED, self::calls($client), $protocol->name);
            $client->del('board', 'tasks', 'more', 'gone');
            $client->close();
        }
    }

    /** @return array<string, mixed> */
    private static function calls(Client $client): array
    {
        $scored = static fn(ScoredMember ...$members): array => array_map(static fn(ScoredMember $m): array => [$m->member, $m->score], $members);
        $one = static fn(?ScoredMember $m): mixed => $m === null ? null : [$m->member, $m->score];
        $pop = static fn(?SortedSetPop $pop): mixed => $pop === null ? null : [$pop->key, $scored(...$pop->members)];
        $wait = Block::seconds(0.05);
        $calls = [
            'ZADD' => [
                $client->zadd('board', ['ana' => 98.5, 'bia' => 91, 7 => 3, 'cid' => -1]),
                $client->zadd('board', ['ana' => 99], ScoreCondition::ifAbsent()),
                $client->zadd('board', ['ana' => 50, 'new' => 1], ScoreCondition::ifPresentAndGreater()),
                $client->zadd('board', ['eva' => 100], ScoreCondition::ifGreater()),
            ],
            'ZSCORE and ZMSCORE' => [$client->zscore('board', 'ana'), $client->zscore('board', 'new'), $client->zmscore('board', 'ana', 'new', '7')],
            'ZINCRBY' => $client->zincrBy('board', 1.5, '7'),
            'ZCARD and ZCOUNT' => [$client->zcard('board'), $client->zcount('board', ScoreRange::between(91, 100)->excludingMin()), $client->zcount('board', ScoreRange::atLeast(4.5))],
            'ZRANK and ZREVRANK' => [$client->zrank('board', 'cid'), $client->zrevRank('board', 'eva'), $client->zrank('board', 'new')],
            'ZRANGE' => [$client->zrange('board', 0, 3), $client->zrange('board', 1, 4, Order::Descending)[0] === 'ana' ? ['ana', 'eva'] : []],
            'ZRANGE WITHSCORES' => $scored(...$client->zrangeWithScores('board', 0, 1, Order::Descending)),
            'ZRANGE BYSCORE' => [$client->zrangeByScore('board', ScoreRange::atLeast(91)), $client->zrangeByScore('board', ScoreRange::all(), Order::Descending, Limit::of(0, 2))],
            'ZRANGE BYSCORE WITHSCORES' => $scored(...$client->zrangeByScoreWithScores('board', ScoreRange::between(0, 98), Order::Ascending, Limit::of(0, -1))),
            'ZRANDMEMBER' => [
                in_array($client->zrandMember('board'), ['ana', 'bia', 'cid', 'eva', '7'], true),
                count(array_unique($client->zrandMembers('board', 3))),
                count($client->zrandMembers('board', 7, Distinct::No)),
                $client->zrandMember('gone'),
            ],
        ];
        $found = [];
        foreach ($client->zscan('board', count: 2) as $member => $score) {
            $found[$member] = [$member, $score];
        }

        ksort($found, SORT_STRING);
        $calls['ZSCAN'] = array_values($found);
        $calls['ZPOPMIN and ZPOPMAX'] = [$one($client->zpopMin('board')), $one($client->zpopMax('board')), $one($client->zpopMin('gone'))];
        $calls['ZPOPMIN and ZPOPMAX with a count'] = [$scored(...$client->zpopMinCount('board', 1)), $scored(...$client->zpopMaxCount('board', 1)), $scored(...$client->zpopMinCount('gone', 2))];
        $client->zadd('tasks', ['t1' => 1, 't2' => 2, 't3' => 3]);
        $calls['BZPOPMIN, BZPOPMAX'] = [$pop($client->bzpopMin($wait, 'gone', 'tasks')), $pop($client->bzpopMax(Block::forever(), 'tasks'))];
        $calls['BZPOPMIN, the wait ended'] = $pop($client->bzpopMin($wait, 'gone'));
        $client->zadd('more', ['m1' => 1, 'm2' => 2, 'm3' => 3]);
        $calls['ZMPOP'] = [$pop($client->zmpop(['gone', 'more'], ScoreEnd::Lowest, 2)), $pop($client->zmpop(['gone'], ScoreEnd::Highest))];
        $calls['BZMPOP'] = $pop($client->bzmpop($wait, ['more'], ScoreEnd::Highest, 5));
        $calls['ZREMRANGEBYRANK and ZREMRANGEBYSCORE'] = [
            $client->zremRangeByRank('tasks', 0, 0),
            $client->zremRangeByScore('board', ScoreRange::atMost(91)),
            $client->zremRangeByScore('board', ScoreRange::atMost(91)),
        ];
        $client->zadd('tasks', ['t9' => 9]);
        $calls['ZREM'] = $client->zrem('tasks', 't9', 'gone');

        return $calls;
    }
}
