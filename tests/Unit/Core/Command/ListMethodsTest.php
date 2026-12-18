<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use Closure;
use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\ListMove;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\ListMethods;
use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\ListEnd;
use KaririCode\Redis\Enum\Placement;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\ListPop;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The list commands as the client sends them and reads their replies, in
 * the shapes RESP3 and RESP2 give (ADR-026, S32).
 */
#[CoversClass(Client::class)]
#[CoversClass(ReplyShape::class)]
#[CoversClass(Block::class)]
#[CoversClass(ListMove::class)]
#[CoversClass(ListPop::class)]
#[CoversTrait(ListMethods::class)]
final class ListMethodsTest extends TestCase
{
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    /** @return iterable<string, array{Closure(Client): mixed, non-empty-list<string>, string, mixed}> */
    public static function calls(): iterable
    {
        $pop = static fn(?ListPop $pop): mixed => $pop === null ? null : [$pop->key, $pop->elements];
        $wait = Block::seconds(1.5);

        yield 'LPUSH' => [static fn(Client $c): mixed => $c->lpush('l', 'a', 'b'), ['LPUSH', 'l', 'a', 'b'], ":2\r\n", 2];
        yield 'RPUSH' => [static fn(Client $c): mixed => $c->rpush('l', 'a'), ['RPUSH', 'l', 'a'], ":3\r\n", 3];
        yield 'LPUSHX' => [static fn(Client $c): mixed => $c->lpushX('l', 'a', 'b', 'c'), ['LPUSHX', 'l', 'a', 'b', 'c'], ":0\r\n", 0];
        yield 'RPUSHX' => [static fn(Client $c): mixed => $c->rpushX('l', 'a'), ['RPUSHX', 'l', 'a'], ":4\r\n", 4];
        yield 'LPOP' => [static fn(Client $c): mixed => $c->lpop('l'), ['LPOP', 'l'], "$1\r\na\r\n", 'a'];
        yield 'RPOP of a missing list' => [static fn(Client $c): mixed => $c->rpop('l'), ['RPOP', 'l'], "_\r\n", null];
        yield 'LPOP with a count' => [static fn(Client $c): mixed => $c->lpopCount('l', 2), ['LPOP', 'l', '2'], "*2\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'b']];
        yield 'LPOP with a count of 1' => [static fn(Client $c): mixed => $c->lpopCount('l', 1), ['LPOP', 'l', '1'], "*1\r\n$1\r\na\r\n", ['a']];
        yield 'RPOP with a count, of a missing list in RESP3' => [static fn(Client $c): mixed => $c->rpopCount('l', 5), ['RPOP', 'l', '5'], "_\r\n", []];
        yield 'RPOP with a count, of a missing list in RESP2' => [static fn(Client $c): mixed => $c->rpopCount('l', 5), ['RPOP', 'l', '5'], "*-1\r\n", []];
        yield 'LLEN' => [static fn(Client $c): mixed => $c->llen('l'), ['LLEN', 'l'], ":0\r\n", 0];
        yield 'LRANGE' => [static fn(Client $c): mixed => $c->lrange('l', 0, -1), ['LRANGE', 'l', '0', '-1'], "*2\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'b']];
        yield 'LINDEX' => [static fn(Client $c): mixed => $c->lindex('l', -1), ['LINDEX', 'l', '-1'], "$1\r\nb\r\n", 'b'];
        yield 'LINDEX out of range' => [static fn(Client $c): mixed => $c->lindex('l', 9), ['LINDEX', 'l', '9'], "$-1\r\n", null];
        yield 'LSET' => [static function (Client $c): mixed {
            $c->lset('l', 0, 'z');

            return null;
        }, ['LSET', 'l', '0', 'z'], "+OK\r\n", null];
        yield 'LINSERT BEFORE' => [static fn(Client $c): mixed => $c->linsert('l', Placement::Before, 'b', 'x'), ['LINSERT', 'l', 'BEFORE', 'b', 'x'], ":3\r\n", 3];
        yield 'LINSERT AFTER a missing pivot' => [static fn(Client $c): mixed => $c->linsert('l', Placement::After, 'q', 'x'), ['LINSERT', 'l', 'AFTER', 'q', 'x'], ":-1\r\n", null];
        yield 'LINSERT into a missing list' => [static fn(Client $c): mixed => $c->linsert('l', Placement::After, 'q', 'x'), ['LINSERT', 'l', 'AFTER', 'q', 'x'], ":0\r\n", 0];
        yield 'LREM, every match' => [static fn(Client $c): mixed => $c->lrem('l', 'a'), ['LREM', 'l', '0', 'a'], ":3\r\n", 3];
        yield 'LREM, two from the head' => [static fn(Client $c): mixed => $c->lrem('l', 'a', 2), ['LREM', 'l', '2', 'a'], ":2\r\n", 2];
        yield 'LREM, one from the tail' => [static fn(Client $c): mixed => $c->lrem('l', 'a', 1, ListEnd::Right), ['LREM', 'l', '-1', 'a'], ":1\r\n", 1];
        yield 'LTRIM' => [static function (Client $c): mixed {
            $c->ltrim('l', 1, -1);

            return null;
        }, ['LTRIM', 'l', '1', '-1'], "+OK\r\n", null];
        yield 'LPOS' => [static fn(Client $c): mixed => $c->lpos('l', 'a'), ['LPOS', 'l', 'a', 'RANK', '1'], ":2\r\n", 2];
        yield 'LPOS from the tail, without a match' => [static fn(Client $c): mixed => $c->lpos('l', 'a', -1), ['LPOS', 'l', 'a', 'RANK', '-1'], "_\r\n", null];
        yield 'LPOS, every match' => [static fn(Client $c): mixed => $c->lposAll('l', 'a'), ['LPOS', 'l', 'a', 'RANK', '1', 'COUNT', '0'], "*2\r\n:3\r\n:5\r\n", [3, 5]];
        yield 'LPOS, every match from the second' => [static fn(Client $c): mixed => $c->lposAll('l', 'a', 2), ['LPOS', 'l', 'a', 'RANK', '2', 'COUNT', '0'], "*1\r\n:5\r\n", [5]];
        yield 'LMOVE' => [static fn(Client $c): mixed => $c->lmove('a', 'b', ListMove::of(ListEnd::Right, ListEnd::Left)), ['LMOVE', 'a', 'b', 'RIGHT', 'LEFT'], "$1\r\nx\r\n", 'x'];
        yield 'LMOVE from a missing list' => [static fn(Client $c): mixed => $c->lmove('a', 'b', ListMove::of(ListEnd::Left, ListEnd::Right)), ['LMOVE', 'a', 'b', 'LEFT', 'RIGHT'], "_\r\n", null];
        yield 'BLMOVE' => [static fn(Client $c): mixed => $c->blmove('a', 'b', ListMove::of(ListEnd::Left, ListEnd::Left), $wait), ['BLMOVE', 'a', 'b', 'LEFT', 'LEFT', '1.5'], "$1\r\nx\r\n", 'x'];
        yield 'BLMOVE, the wait ended' => [static fn(Client $c): mixed => $c->blmove('a', 'b', ListMove::of(ListEnd::Right, ListEnd::Right), $wait), ['BLMOVE', 'a', 'b', 'RIGHT', 'RIGHT', '1.5'], "_\r\n", null];
        yield 'LMPOP' => [static fn(Client $c): mixed => $pop($c->lmpop(['a', 'b'], ListEnd::Left)), ['LMPOP', '2', 'a', 'b', 'LEFT', 'COUNT', '1'], "*2\r\n$1\r\nb\r\n*1\r\n$1\r\nx\r\n", ['b', ['x']]];
        yield 'LMPOP reads the names, not the keys, of $keys' => [static fn(Client $c): mixed => $pop($c->lmpop(['first' => 'a'], ListEnd::Right, 3)), ['LMPOP', '1', 'a', 'RIGHT', 'COUNT', '3'], "*2\r\n$1\r\na\r\n*2\r\n$1\r\nx\r\n$1\r\ny\r\n", ['a', ['x', 'y']]];
        yield 'LMPOP of nothing' => [static fn(Client $c): mixed => $pop($c->lmpop(['a'], ListEnd::Left)), ['LMPOP', '1', 'a', 'LEFT', 'COUNT', '1'], "*-1\r\n", null];
        yield 'BLMPOP' => [static fn(Client $c): mixed => $pop($c->blmpop($wait, ['a'], ListEnd::Right, 2)), ['BLMPOP', '1.5', '1', 'a', 'RIGHT', 'COUNT', '2'], "*2\r\n$1\r\na\r\n*1\r\n$1\r\nx\r\n", ['a', ['x']]];
        yield 'BLMPOP, one element' => [static fn(Client $c): mixed => $pop($c->blmpop($wait, ['a', 'b'], ListEnd::Left)), ['BLMPOP', '1.5', '2', 'a', 'b', 'LEFT', 'COUNT', '1'], "*2\r\n$1\r\na\r\n*1\r\n$1\r\nx\r\n", ['a', ['x']]];
        yield 'BLPOP' => [static fn(Client $c): mixed => $pop($c->blpop($wait, 'a', 'b', 'c')), ['BLPOP', 'a', 'b', 'c', '1.5'], "*2\r\n$1\r\nb\r\n$1\r\nx\r\n", ['b', ['x']]];
        yield 'BLPOP, the wait ended' => [static fn(Client $c): mixed => $pop($c->blpop($wait, 'a')), ['BLPOP', 'a', '1.5'], "_\r\n", null];
        yield 'BRPOP without end' => [static fn(Client $c): mixed => $pop($c->brpop(Block::forever(), 'a', 'b', 'c')), ['BRPOP', 'a', 'b', 'c', '0'], "*2\r\n$1\r\na\r\n$1\r\nx\r\n", ['a', ['x']]];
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
    public function refusesBeforeSendingWhatTheServerWouldRefuse(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        foreach ([
            '"LPOP" was not sent: a count is 1 or more.' => static fn(): mixed => $client->lpopCount('l', 0),
            '"RPOP" was not sent: a count is 1 or more.' => static fn(): mixed => $client->rpopCount('l', -1),
            '"LREM" was not sent: a count is 1 or more.' => static fn(): mixed => $client->lrem('l', 'a', 0),
            '"LPOS" was not sent: a rank is not 0; 1 is the first match and -1 the last.' => static fn(): mixed => $client->lpos('l', 'a', 0),
            '"LMPOP" was not sent: it takes at least one key.' => static fn(): mixed => $client->lmpop([], ListEnd::Left),
            '"LMPOP" was not sent: a count is 1 or more.' => static fn(): mixed => $client->lmpop(['a'], ListEnd::Left, 0),
            '"BLMPOP" was not sent: it takes at least one key.' => static fn(): mixed => $client->blmpop(Block::forever(), [], ListEnd::Left),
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
    public function refusesABlockTimeThatIsNotAboveZeroOrIsInfinite(): void
    {
        foreach ([0.0, -1.0, INF, NAN] as $seconds) {
            try {
                Block::seconds($seconds);
                self::fail((string) $seconds);
            } catch (ArgumentRefusedException $e) {
                self::assertSame('[RD_4760] A block time is more than 0 seconds and finite; Block::forever() waits without end.', $e->getMessage());
            }
        }

        self::assertSame([0.001, 0, null], [Block::seconds(0.001)->word(), Block::forever()->word(), Block::seconds(2)->deadline()]);
        self::assertSame(2.0, Block::seconds(2)->word());
        self::assertTrue(Block::forever()->deadline()?->isNone());
    }

    /** @return iterable<string, array{string}> */
    public static function otherPops(): iterable
    {
        yield 'a string' => ["$1\r\na\r\n"];
        yield 'one element' => ["*1\r\n$1\r\na\r\n"];
        yield 'three elements' => ["*3\r\n$1\r\na\r\n$1\r\nb\r\n$1\r\nc\r\n"];
        yield 'no element popped' => ["*2\r\n$1\r\na\r\n*0\r\n"];
        yield 'an integer for the key' => ["*2\r\n:1\r\n$1\r\nx\r\n"];
        yield 'an integer for the element' => ["*2\r\n$1\r\na\r\n:1\r\n"];
    }

    #[Test]
    #[DataProvider('otherPops')]
    public function refusesAPopOfAnotherShape(string $reply): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, $reply]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $this->expectException(UnexpectedReplyException::class);
        $client->lmpop(['a'], ListEnd::Left);
    }
}
