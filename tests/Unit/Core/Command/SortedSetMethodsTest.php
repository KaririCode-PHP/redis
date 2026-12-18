<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use Closure;
use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\Limit;
use KaririCode\Redis\Command\ScoreCondition;
use KaririCode\Redis\Command\ScoreRange;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Core\Command\SortedSetMethods;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Enum\Order;
use KaririCode\Redis\Enum\ScoreEnd;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\ScoredMember;
use KaririCode\Redis\ValueObject\SortedSetPop;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The sorted-set commands as the client sends them and reads their
 * replies, in the shapes RESP3 and RESP2 give (ADR-026, S32): RESP3's
 * pairs with doubles and RESP2's flat strings read alike.
 */
#[CoversClass(Client::class)]
#[CoversClass(ReplyShape::class)]
#[CoversClass(ScoreRange::class)]
#[CoversClass(Limit::class)]
#[CoversClass(ScoreCondition::class)]
#[CoversClass(ScoredMember::class)]
#[CoversClass(SortedSetPop::class)]
#[CoversTrait(SortedSetMethods::class)]
final class SortedSetMethodsTest extends TestCase
{
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    /** @return iterable<string, array{Closure(Client): mixed, non-empty-list<string>, string, mixed}> */
    public static function calls(): iterable
    {
        $scored = static fn(ScoredMember ...$members): array => array_map(static fn(ScoredMember $m): array => [$m->member, $m->score], $members);
        $one = static fn(?ScoredMember $m): mixed => $m === null ? null : [$m->member, $m->score];
        $pop = static fn(?SortedSetPop $pop): mixed => $pop === null ? null : [$pop->key, $scored(...$pop->members)];
        $wait = Block::seconds(0.5);

        yield 'ZADD' => [static fn(Client $c): mixed => $c->zadd('z', ['ana' => 98.5, 7 => 3]), ['ZADD', 'z', '98.5', 'ana', '3', '7'], ":2\r\n", 2];
        yield 'ZADD NX' => [static fn(Client $c): mixed => $c->zadd('z', ['ana' => 1], ScoreCondition::ifAbsent()), ['ZADD', 'z', 'NX', '1', 'ana'], ":0\r\n", 0];
        yield 'ZADD XX' => [static fn(Client $c): mixed => $c->zadd('z', ['ana' => 1], ScoreCondition::ifPresent()), ['ZADD', 'z', 'XX', '1', 'ana'], ":0\r\n", 0];
        yield 'ZADD GT' => [static fn(Client $c): mixed => $c->zadd('z', ['ana' => 1], ScoreCondition::ifGreater()), ['ZADD', 'z', 'GT', '1', 'ana'], ":0\r\n", 0];
        yield 'ZADD LT' => [static fn(Client $c): mixed => $c->zadd('z', ['ana' => 1], ScoreCondition::ifLess()), ['ZADD', 'z', 'LT', '1', 'ana'], ":0\r\n", 0];
        yield 'ZADD XX GT' => [static fn(Client $c): mixed => $c->zadd('z', ['ana' => 1], ScoreCondition::ifPresentAndGreater()), ['ZADD', 'z', 'XX', 'GT', '1', 'ana'], ":0\r\n", 0];
        yield 'ZADD XX LT' => [static fn(Client $c): mixed => $c->zadd('z', ['ana' => -INF], ScoreCondition::ifPresentAndLess()), ['ZADD', 'z', 'XX', 'LT', '-inf', 'ana'], ":0\r\n", 0];
        yield 'ZREM' => [static fn(Client $c): mixed => $c->zrem('z', 'a', 'b'), ['ZREM', 'z', 'a', 'b'], ":1\r\n", 1];
        yield 'ZSCORE in RESP3' => [static fn(Client $c): mixed => $c->zscore('z', 'a'), ['ZSCORE', 'z', 'a'], ",2.5\r\n", 2.5];
        yield 'ZSCORE in RESP2' => [static fn(Client $c): mixed => $c->zscore('z', 'a'), ['ZSCORE', 'z', 'a'], "$3\r\n2.5\r\n", 2.5];
        yield 'ZSCORE of a missing member' => [static fn(Client $c): mixed => $c->zscore('z', 'a'), ['ZSCORE', 'z', 'a'], "_\r\n", null];
        yield 'ZMSCORE' => [static fn(Client $c): mixed => $c->zmscore('z', 'a', 'b', 'c'), ['ZMSCORE', 'z', 'a', 'b', 'c'], "*3\r\n,1\r\n_\r\n$3\r\ninf\r\n", [1.0, null, INF]];
        yield 'ZINCRBY' => [static fn(Client $c): mixed => $c->zincrBy('z', -1.5, 'a'), ['ZINCRBY', 'z', '-1.5', 'a'], "$1\r\n1\r\n", 1.0];
        yield 'ZCARD' => [static fn(Client $c): mixed => $c->zcard('z'), ['ZCARD', 'z'], ":3\r\n", 3];
        yield 'ZCOUNT' => [static fn(Client $c): mixed => $c->zcount('z', ScoreRange::between(1, 5)->excludingMax()), ['ZCOUNT', 'z', '1', '(5'], ":2\r\n", 2];
        yield 'ZRANK' => [static fn(Client $c): mixed => $c->zrank('z', 'a'), ['ZRANK', 'z', 'a'], ":0\r\n", 0];
        yield 'ZREVRANK of a missing member' => [static fn(Client $c): mixed => $c->zrevRank('z', 'a'), ['ZREVRANK', 'z', 'a'], "_\r\n", null];
        yield 'ZRANGE' => [static fn(Client $c): mixed => $c->zrange('z', 0, -1), ['ZRANGE', 'z', '0', '-1'], "*2\r\n$1\r\na\r\n$1\r\n7\r\n", ['a', '7']];
        yield 'ZRANGE REV' => [static fn(Client $c): mixed => $c->zrange('z', 0, 1, Order::Descending), ['ZRANGE', 'z', '0', '1', 'REV'], "*1\r\n$1\r\n7\r\n", ['7']];
        yield 'ZRANGE WITHSCORES in RESP3' => [static fn(Client $c): mixed => $scored(...$c->zrangeWithScores('z', 0, -1)), ['ZRANGE', 'z', '0', '-1', 'WITHSCORES'], "*2\r\n*2\r\n$1\r\na\r\n,1\r\n*2\r\n$1\r\n7\r\n,2.5\r\n", [['a', 1.0], ['7', 2.5]]];
        yield 'ZRANGE WITHSCORES in RESP2' => [static fn(Client $c): mixed => $scored(...$c->zrangeWithScores('z', 0, -1)), ['ZRANGE', 'z', '0', '-1', 'WITHSCORES'], "*4\r\n$1\r\na\r\n$1\r\n1\r\n$1\r\n7\r\n$3\r\n2.5\r\n", [['a', 1.0], ['7', 2.5]]];
        yield 'ZRANGE REV WITHSCORES' => [static fn(Client $c): mixed => $scored(...$c->zrangeWithScores('z', 0, 0, Order::Descending)), ['ZRANGE', 'z', '0', '0', 'REV', 'WITHSCORES'], "*1\r\n*2\r\n$1\r\n7\r\n,2.5\r\n", [['7', 2.5]]];
        yield 'ZRANGE WITHSCORES of a missing set' => [static fn(Client $c): mixed => $scored(...$c->zrangeWithScores('z', 0, -1)), ['ZRANGE', 'z', '0', '-1', 'WITHSCORES'], "*0\r\n", []];
        yield 'ZRANGE BYSCORE' => [static fn(Client $c): mixed => $c->zrangeByScore('z', ScoreRange::atLeast(2)), ['ZRANGE', 'z', '2', '+inf', 'BYSCORE'], "*1\r\n$1\r\n7\r\n", ['7']];
        yield 'ZRANGE BYSCORE REV LIMIT' => [static fn(Client $c): mixed => $c->zrangeByScore('z', ScoreRange::all(), Order::Descending, Limit::of(0, 1)), ['ZRANGE', 'z', '+inf', '-inf', 'BYSCORE', 'REV', 'LIMIT', '0', '1'], "*1\r\n$1\r\n7\r\n", ['7']];
        yield 'ZRANGE BYSCORE WITHSCORES' => [static fn(Client $c): mixed => $scored(...$c->zrangeByScoreWithScores('z', ScoreRange::atMost(1)->excludingMin())), ['ZRANGE', 'z', '(-inf', '1', 'BYSCORE', 'WITHSCORES'], "*1\r\n*2\r\n$1\r\na\r\n,1\r\n", [['a', 1.0]]];
        yield 'ZRANGE BYSCORE REV LIMIT WITHSCORES' => [static fn(Client $c): mixed => $scored(...$c->zrangeByScoreWithScores('z', ScoreRange::between(1, 3), Order::Descending, Limit::of(1, -1))), ['ZRANGE', 'z', '3', '1', 'BYSCORE', 'REV', 'LIMIT', '1', '-1', 'WITHSCORES'], "*0\r\n", []];
        yield 'ZREMRANGEBYRANK' => [static fn(Client $c): mixed => $c->zremRangeByRank('z', 0, 1), ['ZREMRANGEBYRANK', 'z', '0', '1'], ":2\r\n", 2];
        yield 'ZREMRANGEBYSCORE' => [static fn(Client $c): mixed => $c->zremRangeByScore('z', ScoreRange::between(-1.5, 0)), ['ZREMRANGEBYSCORE', 'z', '-1.5', '0'], ":0\r\n", 0];
        yield 'ZPOPMIN in RESP3' => [static fn(Client $c): mixed => $one($c->zpopMin('z')), ['ZPOPMIN', 'z'], "*2\r\n$1\r\na\r\n,1\r\n", ['a', 1.0]];
        yield 'ZPOPMAX in RESP2' => [static fn(Client $c): mixed => $one($c->zpopMax('z')), ['ZPOPMAX', 'z'], "*2\r\n$1\r\n7\r\n$3\r\n2.5\r\n", ['7', 2.5]];
        yield 'ZPOPMIN of a missing set' => [static fn(Client $c): mixed => $one($c->zpopMin('z')), ['ZPOPMIN', 'z'], "*0\r\n", null];
        yield 'ZPOPMIN with a count in RESP3' => [static fn(Client $c): mixed => $scored(...$c->zpopMinCount('z', 2)), ['ZPOPMIN', 'z', '2'], "*2\r\n*2\r\n$1\r\na\r\n,1\r\n*2\r\n$1\r\nb\r\n,2\r\n", [['a', 1.0], ['b', 2.0]]];
        yield 'ZPOPMAX with a count in RESP2' => [static fn(Client $c): mixed => $scored(...$c->zpopMaxCount('z', 1)), ['ZPOPMAX', 'z', '1'], "*2\r\n$1\r\n7\r\n$3\r\n2.5\r\n", [['7', 2.5]]];
        yield 'BZPOPMIN' => [static fn(Client $c): mixed => $pop($c->bzpopMin($wait, 'a', 'b', 'c')), ['BZPOPMIN', 'a', 'b', 'c', '0.5'], "*3\r\n$1\r\nb\r\n$1\r\nm\r\n,1\r\n", ['b', [['m', 1.0]]]];
        yield 'BZPOPMAX in RESP2, the wait ended' => [static fn(Client $c): mixed => $pop($c->bzpopMax($wait, 'a', 'b', 'c')), ['BZPOPMAX', 'a', 'b', 'c', '0.5'], "*-1\r\n", null];
        yield 'BZPOPMAX without end' => [static fn(Client $c): mixed => $pop($c->bzpopMax(Block::forever(), 'a')), ['BZPOPMAX', 'a', '0'], "*3\r\n$1\r\na\r\n$1\r\nm\r\n$1\r\n9\r\n", ['a', [['m', 9.0]]]];
        yield 'ZMPOP' => [static fn(Client $c): mixed => $pop($c->zmpop(['a', 'b'], ScoreEnd::Lowest)), ['ZMPOP', '2', 'a', 'b', 'MIN', 'COUNT', '1'], "*2\r\n$1\r\nb\r\n*1\r\n*2\r\n$1\r\nm\r\n,1\r\n", ['b', [['m', 1.0]]]];
        yield 'ZMPOP in RESP2' => [static fn(Client $c): mixed => $pop($c->zmpop(['first' => 'a'], ScoreEnd::Highest, 2)), ['ZMPOP', '1', 'a', 'MAX', 'COUNT', '2'], "*2\r\n$1\r\na\r\n*2\r\n*2\r\n$1\r\nm\r\n$1\r\n9\r\n*2\r\n$1\r\nn\r\n$1\r\n8\r\n", ['a', [['m', 9.0], ['n', 8.0]]]];
        yield 'ZMPOP of nothing' => [static fn(Client $c): mixed => $pop($c->zmpop(['a'], ScoreEnd::Lowest)), ['ZMPOP', '1', 'a', 'MIN', 'COUNT', '1'], "_\r\n", null];
        yield 'BZMPOP' => [static fn(Client $c): mixed => $pop($c->bzmpop($wait, ['a', 'b'], ScoreEnd::Highest)), ['BZMPOP', '0.5', '2', 'a', 'b', 'MAX', 'COUNT', '1'], "*2\r\n$1\r\na\r\n*1\r\n*2\r\n$1\r\nm\r\n,9\r\n", ['a', [['m', 9.0]]]];
        yield 'BZMPOP with a count' => [static fn(Client $c): mixed => $pop($c->bzmpop($wait, ['a'], ScoreEnd::Lowest, 3)), ['BZMPOP', '0.5', '1', 'a', 'MIN', 'COUNT', '3'], "_\r\n", null];
        yield 'ZRANDMEMBER' => [static fn(Client $c): mixed => $c->zrandMember('z'), ['ZRANDMEMBER', 'z'], "$1\r\na\r\n", 'a'];
        yield 'ZRANDMEMBER, distinct' => [static fn(Client $c): mixed => $c->zrandMembers('z', 2), ['ZRANDMEMBER', 'z', '2'], "*2\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'b']];
        yield 'ZRANDMEMBER, one' => [static fn(Client $c): mixed => $c->zrandMembers('z', 1), ['ZRANDMEMBER', 'z', '1'], "*1\r\n$1\r\na\r\n", ['a']];
        yield 'ZRANDMEMBER, repeating' => [static fn(Client $c): mixed => $c->zrandMembers('z', 2, Distinct::No), ['ZRANDMEMBER', 'z', '-2'], "*2\r\n$1\r\na\r\n$1\r\na\r\n", ['a', 'a']];
    }

    /**
     * @param Closure(Client): mixed $call
     * @param non-empty-list<string> $words
     */
    #[Test]
    #[DataProvider('calls')]
    public function sendsTheCommandAndReadsItsShape(Closure $call, array $words, string $reply, mixed $value): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, $reply]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
        $sent = new Encoder()->encode(Command::of($words[0], ...array_slice($words, 1)));

        self::assertSame($value, $call($client));
        self::assertTrue(str_ends_with($transport->written, $sent), 'the command\'s bytes, last');
    }

    #[Test]
    public function scansASortedSetPageByPageWithMembersAsStrings(): void
    {
        $transport = new RecordedTransport(incoming: [
            self::HANDSHAKE,
            "*2\r\n$1\r\n5\r\n*4\r\n$1\r\n7\r\n$1\r\n1\r\n$1\r\na\r\n$3\r\n2.5\r\n",
            "*2\r\n$1\r\n0\r\n*2\r\n$1\r\nb\r\n$3\r\ninf\r\n",
        ]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $pairs = [];
        foreach ($client->zscan('z', match: '*', count: 5) as $member => $score) {
            $pairs[] = [$member, $score];
        }

        self::assertSame([['7', 1.0], ['a', 2.5], ['b', INF]], $pairs, 'the member "7" stays a string');
        $encoder = new Encoder();
        self::assertStringContainsString($encoder->encode(Command::of('ZSCAN', 'z', '0', 'MATCH', '*', 'COUNT', '5')), $transport->written);
        self::assertTrue(str_ends_with($transport->written, $encoder->encode(Command::of('ZSCAN', 'z', '5', 'MATCH', '*', 'COUNT', '5'))), 'the second page asked from the cursor');

        $plain = new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$1\r\n0\r\n*0\r\n", "*2\r\n$1\r\n0\r\n*0\r\n"]);
        $scanner = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $plain);
        self::assertSame([], iterator_to_array($scanner->zscan('z')));
        self::assertTrue(str_ends_with($plain->written, $encoder->encode(Command::of('ZSCAN', 'z', '0'))), 'no options, no words');
        self::assertSame([], iterator_to_array($scanner->zscan('z', count: 1)));
        self::assertTrue(str_ends_with($plain->written, $encoder->encode(Command::of('ZSCAN', 'z', '0', 'COUNT', '1'))), 'a count of 1 is a count');
    }

    #[Test]
    public function refusesBeforeSendingWhatTheServerWouldRefuse(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        foreach ([
            '"ZADD" was not sent: it takes at least one member and score.' => static fn(): mixed => $client->zadd('z', []),
            '"ZADD" was not sent: one of its arguments is NaN, which Redis does not take as a number.' => static fn(): mixed => $client->zadd('z', ['a' => NAN]),
            '"ZPOPMIN" was not sent: a count is 1 or more.' => static fn(): mixed => $client->zpopMinCount('z', 0),
            '"ZPOPMAX" was not sent: a count is 1 or more.' => static fn(): mixed => $client->zpopMaxCount('z', 0),
            '"ZMPOP" was not sent: it takes at least one key.' => static fn(): mixed => $client->zmpop([], ScoreEnd::Lowest),
            '"ZMPOP" was not sent: a count is 1 or more.' => static fn(): mixed => $client->zmpop(['a'], ScoreEnd::Lowest, 0),
            '"BZMPOP" was not sent: it takes at least one key.' => static fn(): mixed => $client->bzmpop(Block::forever(), [], ScoreEnd::Lowest),
            '"ZRANDMEMBER" was not sent: a count is 1 or more.' => static fn(): mixed => $client->zrandMembers('z', 0),
            '"ZSCAN" was not sent: a count is 1 or more.' => static fn(): mixed => $client->zscan('z', count: 0),
            'A score is a number or an infinity; NaN is not one.' => static fn(): mixed => ScoreRange::between(NAN, 1),
        ] as $rule => $call) {
            try {
                $call();
                self::fail('sent');
            } catch (ArgumentRefusedException $e) {
                self::assertSame('[RD_4760] ' . $rule, $e->getMessage());
            }
        }

        self::assertSame('', $transport->written);
    }

    #[Test]
    public function writesEachRangeAndConditionAsTheServerReadsIt(): void
    {
        self::assertSame(['-inf', '+inf'], ScoreRange::all()->words());
        self::assertSame(['+inf', '-inf'], ScoreRange::all()->words(Order::Descending));
        self::assertSame(['(1', '(2'], ScoreRange::between(1, 2)->excludingMin()->excludingMax()->words());
        self::assertSame(['(2', '(1'], ScoreRange::between(1, 2)->excludingMax()->excludingMin()->words(Order::Descending));
        self::assertSame(['0.1', '+inf'], ScoreRange::atLeast(0.1)->words());
        self::assertSame(['-inf', '-3'], ScoreRange::atMost(-3)->words());
        self::assertSame(['LIMIT', 20, 10], Limit::of(20, 10)->words());
        self::assertSame([['NX'], ['XX'], ['GT'], ['LT'], ['XX', 'GT'], ['XX', 'LT']], [
            ScoreCondition::ifAbsent()->words(), ScoreCondition::ifPresent()->words(), ScoreCondition::ifGreater()->words(),
            ScoreCondition::ifLess()->words(), ScoreCondition::ifPresentAndGreater()->words(), ScoreCondition::ifPresentAndLess()->words(),
        ]);
    }

    /** @return iterable<string, array{Closure(Client): mixed, string}> */
    public static function otherShapes(): iterable
    {
        yield 'WITHSCORES: a member without its score' => [static fn(Client $c): mixed => $c->zrangeWithScores('z', 0, -1), "*3\r\n$1\r\na\r\n$1\r\n1\r\n$1\r\nb\r\n"];
        yield 'WITHSCORES: a pair of three' => [static fn(Client $c): mixed => $c->zrangeWithScores('z', 0, -1), "*1\r\n*3\r\n$1\r\na\r\n,1\r\n,2\r\n"];
        yield 'WITHSCORES: a word for a score' => [static fn(Client $c): mixed => $c->zrangeWithScores('z', 0, -1), "*2\r\n$1\r\na\r\n$3\r\none\r\n"];
        yield 'WITHSCORES: an integer for a member' => [static fn(Client $c): mixed => $c->zrangeWithScores('z', 0, -1), "*1\r\n*2\r\n:1\r\n,1\r\n"];
        yield 'WITHSCORES: a pair, then a member' => [static fn(Client $c): mixed => $c->zrangeWithScores('z', 0, -1), "*2\r\n*2\r\n$1\r\na\r\n,1\r\n$1\r\nb\r\n"];
        yield 'WITHSCORES: a string' => [static fn(Client $c): mixed => $c->zrangeWithScores('z', 0, -1), "$1\r\na\r\n"];
        yield 'a pop: one element' => [static fn(Client $c): mixed => $c->zmpop(['a'], ScoreEnd::Lowest), "*1\r\n$1\r\na\r\n"];
        yield 'a pop: four elements' => [static fn(Client $c): mixed => $c->zmpop(['a'], ScoreEnd::Lowest), "*4\r\n$1\r\na\r\n$1\r\nm\r\n,1\r\n,2\r\n"];
        yield 'a pop: no member popped' => [static fn(Client $c): mixed => $c->zmpop(['a'], ScoreEnd::Lowest), "*2\r\n$1\r\na\r\n*0\r\n"];
        yield 'a pop: an integer for the key' => [static fn(Client $c): mixed => $c->bzpopMin(Block::forever(), 'a'), "*3\r\n:1\r\n$1\r\nm\r\n,1\r\n"];
        yield 'a pop: a word for the score' => [static fn(Client $c): mixed => $c->bzpopMin(Block::forever(), 'a'), "*3\r\n$1\r\na\r\n$1\r\nm\r\n$3\r\none\r\n"];
        yield 'a pop: an integer for the member' => [static fn(Client $c): mixed => $c->bzpopMin(Block::forever(), 'a'), "*3\r\n$1\r\na\r\n:1\r\n,1\r\n"];
        yield 'a pop: a string' => [static fn(Client $c): mixed => $c->bzpopMin(Block::forever(), 'a'), "$1\r\na\r\n"];
        yield 'a scan page: a member without its score' => [static fn(Client $c): mixed => iterator_to_array($c->zscan('z')), "*2\r\n$1\r\n0\r\n*1\r\n$1\r\na\r\n"];
        yield 'ZMSCORE: a word' => [static fn(Client $c): mixed => $c->zmscore('z', 'a'), "*1\r\n$3\r\none\r\n"];
        yield 'ZMSCORE: a number for the list' => [static fn(Client $c): mixed => $c->zmscore('z', 'a'), ",1\r\n"];
    }

    /** @param Closure(Client): mixed $call */
    #[Test]
    #[DataProvider('otherShapes')]
    public function refusesRepliesOfAnotherShape(Closure $call, string $reply): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, $reply]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $this->expectException(UnexpectedReplyException::class);
        $call($client);
    }
}
