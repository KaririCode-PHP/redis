<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Protocol;

use KaririCode\Redis\Configuration\ParserLimits;
use KaririCode\Redis\Core\Protocol\OpenAggregate;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\Exception\ProtocolViolationException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Tests\Support\Shapes;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\BigNumber;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\Push;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The parser against the RESP2 and RESP3 specifications: every type with
 * the examples the specifications give, any split of the bytes, the frames
 * the grammar forbids and the limits of ADR-005 (SPEC-001 §4.2, §4.3).
 */
#[CoversClass(Parser::class)]
#[CoversClass(OpenAggregate::class)]
#[CoversClass(Frame::class)]
final class ParserTest extends TestCase
{
    /** @return iterable<string, array{string, mixed}> */
    public static function replies(): iterable
    {
        yield 'simple string' => ["+OK\r\n", 'OK'];
        yield 'empty simple string' => ["+\r\n", ''];
        yield 'simple error' => ["-ERR unknown command 'foo'\r\n", new ErrorReply('ERR', "ERR unknown command 'foo'")];
        yield 'number' => [":1000\r\n", 1000];
        yield 'negative number' => [":-42\r\n", -42];
        yield 'zero' => [":0\r\n", 0];
        yield 'largest number' => [":9223372036854775807\r\n", PHP_INT_MAX];
        yield 'smallest number' => [":-9223372036854775808\r\n", PHP_INT_MIN];
        yield 'blob string' => ["\$11\r\nhello world\r\n", 'hello world'];
        yield 'empty blob string' => ["\$0\r\n\r\n", ''];
        yield 'binary blob string' => ["\$6\r\na\r\nb\0c\r\n", "a\r\nb\0c"];
        yield 'RESP2 null bulk string' => ["\$-1\r\n", null];
        yield 'RESP2 null array' => ["*-1\r\n", null];
        yield 'null' => ["_\r\n", null];
        yield 'array' => ["*2\r\n:1\r\n\$5\r\nhello\r\n", [1, 'hello']];
        yield 'empty array' => ["*0\r\n", []];
        yield 'nested arrays' => ["*2\r\n*1\r\n:1\r\n*0\r\n", [[1], []]];
        yield 'null inside an array' => ["*3\r\n:1\r\n\$-1\r\n_\r\n", [1, null, null]];
        yield 'double' => [",1.23\r\n", 1.23];
        yield 'double without a fraction' => [",10\r\n", 10.0];
        yield 'double with an exponent' => [",-1.5e+3\r\n", -1500.0];
        yield 'double with an upper-case exponent' => [",2E-2\r\n", 0.02];
        yield 'positive infinity' => [",inf\r\n", INF];
        yield 'negative infinity' => [",-inf\r\n", -INF];
        yield 'NaN' => [",nan\r\n", NAN];
        yield 'negative NaN before 7.2' => [",-nan\r\n", NAN];
        yield 'upper-case NaN before 7.2' => [",NAN\r\n", NAN];
        yield 'NaN with a payload before 7.2' => [",nan(0x7ff8)\r\n", NAN];
        yield 'true' => ["#t\r\n", true];
        yield 'false' => ["#f\r\n", false];
        yield 'blob error' => ["!21\r\nSYNTAX invalid syntax\r\n", new ErrorReply('SYNTAX', 'SYNTAX invalid syntax')];
        yield 'verbatim string' => ["=15\r\ntxt:Some string\r\n", new VerbatimString('txt', 'Some string')];
        yield 'empty verbatim string' => ["=4\r\nmkd:\r\n", new VerbatimString('mkd', '')];
        yield 'big number' => ["(3492890328409238509324850943850943825024385\r\n", new BigNumber('3492890328409238509324850943850943825024385')];
        yield 'one-digit negative big number' => ["(-5\r\n", new BigNumber('-5')];
        yield 'negative big number' => ["(-3492890328409238509324850943850943825024385\r\n", new BigNumber('-3492890328409238509324850943850943825024385')];
        yield 'map' => ["%2\r\n+first\r\n:1\r\n+second\r\n:2\r\n", Map::fromPairs(['first', 1, 'second', 2])];
        yield 'map with number keys' => ["%2\r\n:1\r\n+a\r\n\$1\r\n1\r\n+b\r\n", Map::fromPairs([1, 'a', '1', 'b'])];
        yield 'empty map' => ["%0\r\n", Map::fromPairs([])];
        yield 'set' => ["~3\r\n+orange\r\n+apple\r\n#t\r\n", ['orange', 'apple', true]];
        yield 'streamed string' => ["\$?\r\n;4\r\nHell\r\n;5\r\no wor\r\n;1\r\nd\r\n;0\r\n", 'Hello word'];
        yield 'empty streamed string' => ["\$?\r\n;0\r\n", ''];
        yield 'streamed array' => ["*?\r\n:1\r\n:2\r\n:3\r\n.\r\n", [1, 2, 3]];
        yield 'empty streamed array' => ["*?\r\n.\r\n", []];
        yield 'streamed set' => ["~?\r\n+a\r\n.\r\n", ['a']];
        yield 'streamed map' => ["%?\r\n+a\r\n:1\r\n+b\r\n:2\r\n.\r\n", Map::fromPairs(['a', 1, 'b', 2])];
        yield 'streamed array inside an array' => ["*2\r\n*?\r\n:1\r\n.\r\n:2\r\n", [[1], 2]];
        yield 'error inside an array' => ["*2\r\n:1\r\n-ERR no\r\n", [1, new ErrorReply('ERR', 'ERR no')]];
    }

    #[Test]
    #[DataProvider('replies')]
    public function readsEveryTypeAsTheReplyModelSays(string $wire, mixed $expected): void
    {
        $frames = self::parse($wire);

        self::assertCount(1, $frames);
        self::assertSame(Shapes::of($expected), Shapes::of($frames[0]->value));
        self::assertSame(FrameKind::Reply, $frames[0]->kind);
        self::assertFalse($frames[0]->isPush());
        self::assertSame([], $frames[0]->attributes);
    }

    #[Test]
    #[DataProvider('replies')]
    public function readsTheSameFramesWhateverTheSplit(string $wire, mixed $expected): void
    {
        $parser = new Parser();
        $frames = [];
        foreach (str_split($wire) as $byte) {
            $parser->feed($byte);
            $frames = [...$frames, ...self::drain($parser)];
        }

        self::assertCount(1, $frames);
        self::assertSame(Shapes::of($expected), Shapes::of($frames[0]->value));
        self::assertTrue($parser->isBetweenFrames());
        self::assertSame(0, $parser->bufferedBytes());
    }

    #[Test]
    public function readsAPipelineOfFramesInOrder(): void
    {
        $wire = implode('', array_column(iterator_to_array(self::replies()), 0));
        $expected = array_column(iterator_to_array(self::replies()), 1);

        $frames = self::parse($wire);

        self::assertSame(Shapes::of($expected), Shapes::of(array_map(static fn(Frame $frame): mixed => $frame->value, $frames)));
    }

    #[Test]
    public function returnsNullUntilTheFrameIsComplete(): void
    {
        $parser = new Parser();
        $parser->feed("*2\r\n:1\r\n\$5\r\nhel");

        self::assertNull($parser->next());
        self::assertFalse($parser->isBetweenFrames());
        self::assertSame(7, $parser->bufferedBytes(), 'the two elements read into the array are parsed');

        $parser->feed("lo\r\n");
        self::assertSame([1, 'hello'], $parser->next()?->value);
        self::assertNull($parser->next());
        self::assertTrue($parser->isBetweenFrames());
    }

    #[Test]
    public function startsBetweenFrames(): void
    {
        $parser = new Parser();

        self::assertTrue($parser->isBetweenFrames());
        self::assertSame(0, $parser->bufferedBytes());
        self::assertNull($parser->next());
    }

    #[Test]
    public function keepsUnreadFramesBuffered(): void
    {
        $parser = new Parser();
        $parser->feed("+a\r\n+b\r\n+c");

        self::assertSame('a', $parser->next()?->value);
        self::assertSame(6, $parser->bufferedBytes());
        self::assertFalse($parser->isBetweenFrames());
        self::assertSame('b', $parser->next()?->value);
        self::assertNull($parser->next());
        self::assertSame(2, $parser->bufferedBytes());
    }

    #[Test]
    public function returnsPushesAsPushFrames(): void
    {
        $frame = self::parse(">3\r\n+message\r\n+news\r\n\$5\r\nhello\r\n")[0];

        self::assertSame(FrameKind::Push, $frame->kind);
        self::assertTrue($frame->isPush());
        self::assertSame(Shapes::of(new Push('message', ['news', 'hello'])), Shapes::of($frame->value));
    }

    #[Test]
    public function returnsAPushBetweenTwoReplies(): void
    {
        $frames = self::parse(":1\r\n>2\r\n+invalidate\r\n*1\r\n+key\r\n:2\r\n");

        self::assertSame([1, 2], [$frames[0]->value, $frames[2]->value]);
        self::assertSame(
            [FrameKind::Reply, FrameKind::Push, FrameKind::Reply],
            array_map(static fn(Frame $frame): FrameKind => $frame->kind, $frames),
        );
        self::assertSame(Shapes::of(new Push('invalidate', [['key']])), Shapes::of($frames[1]->value));
    }

    /** The attribute example of the RESP3 specification: the popularity of two keys before the reply. */
    #[Test]
    public function setsAttributesAsideFromTheValue(): void
    {
        $wire = "|1\r\n+key-popularity\r\n%2\r\n\$1\r\na\r\n,0.1923\r\n\$1\r\nb\r\n,0.0012\r\n"
            . "*2\r\n:2039123\r\n:9543892\r\n";

        $frames = self::parse($wire);

        self::assertCount(1, $frames);
        self::assertSame([2039123, 9543892], $frames[0]->value);
        self::assertSame(
            Shapes::of([Map::fromPairs(['key-popularity', Map::fromPairs(['a', 0.1923, 'b', 0.0012])])]),
            Shapes::of($frames[0]->attributes),
        );
    }

    #[Test]
    public function collectsAttributesOfNestedElementsIntoTheFrame(): void
    {
        $frames = self::parse("*2\r\n|1\r\n+ttl\r\n:3600\r\n:1\r\n|0\r\n:2\r\n+next\r\n");

        self::assertSame([1, 2], $frames[0]->value);
        self::assertSame(Shapes::of([Map::fromPairs(['ttl', 3600]), Map::fromPairs([])]), Shapes::of($frames[0]->attributes));
        self::assertSame('next', $frames[1]->value);
        self::assertSame([], $frames[1]->attributes);
    }

    #[Test]
    public function setsAStreamedAttributeAside(): void
    {
        $frames = self::parse("|1\r\n+a\r\n:1\r\n+value\r\n");

        self::assertSame('value', $frames[0]->value);
        self::assertSame(Shapes::of([Map::fromPairs(['a', 1])]), Shapes::of($frames[0]->attributes));
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedFrames(): iterable
    {
        yield 'unknown type byte' => ["@x\r\n", 'unknown type byte 0x40'];
        yield 'number with a plus sign' => [":+1\r\n", 'not canonical decimal'];
        yield 'number with a leading zero' => [":01\r\n", 'not canonical decimal'];
        yield 'number with a fraction' => [":1.5\r\n", 'not canonical decimal'];
        yield 'empty number' => [":\r\n", 'not canonical decimal'];
        yield 'number past 64 bits' => [":9223372036854775808\r\n", 'overflows 64 bits'];
        yield 'length with a plus sign' => ["\$+5\r\nhello\r\n", 'not canonical decimal'];
        yield 'negative length' => ["\$-2\r\n", 'a negative length -2'];
        yield 'negative aggregate length' => ["*-2\r\n", 'a negative length -2'];
        yield 'null map' => ["%-1\r\n", 'a negative length -1'];
        yield 'payload without CRLF' => ["\$5\r\nhelloXY", 'a payload of 5 bytes is not followed by CRLF'];
        yield 'double with a trailing point' => [",1.\r\n", 'a double outside the RESP3 grammar'];
        yield 'double with a leading point' => [",.5\r\n", 'a double outside the RESP3 grammar'];
        yield 'double with a plus sign' => [",+1.5\r\n", 'a double outside the RESP3 grammar'];
        yield 'double without exponent digits' => [",1e\r\n", 'a double outside the RESP3 grammar'];
        yield 'double that is a word' => [",infinity\r\n", 'a double outside the RESP3 grammar'];
        yield 'boolean other than t or f' => ["#x\r\n", 'a boolean other than "t" or "f"'];
        yield 'big number with a letter' => ["(12a\r\n", 'a big number with non-decimal characters'];
        yield 'empty big number' => ["(\r\n", 'a big number with non-decimal characters'];
        yield 'big number that is a sign' => ["(-\r\n", 'a big number with non-decimal characters'];
        yield 'null with content' => ["_x\r\n", 'a null with content'];
        yield 'verbatim string too short' => ["=3\r\ntxt\r\n", 'a verbatim string without a three-byte format and ":"'];
        yield 'verbatim string without a colon' => ["=5\r\ntxtab\r\n", 'a verbatim string without a three-byte format and ":"'];
        yield 'map with an odd count' => ["%?\r\n+a\r\n.\r\n", 'a map with an odd number of elements'];
        yield 'attribute with an odd count' => ["|?\r\n", 'a streamed aggregate other than an array, a set or a map'];
        yield 'streamed push' => [">?\r\n", 'a streamed aggregate other than an array, a set or a map'];
        yield 'end outside a stream' => [".\r\n", '"." outside a streamed aggregate'];
        yield 'end inside a counted array' => ["*1\r\n.\r\n", '"." outside a streamed aggregate'];
        yield 'end with content' => ["*?\r\n.x\r\n", '"." outside a streamed aggregate'];
        yield 'chunk without a semicolon' => ["\$?\r\n:1\r\n", 'a streamed string chunk must start with ";"'];
        yield 'negative chunk length' => ["\$?\r\n;-1\r\n", 'a negative length -1'];
        yield 'push inside an array' => ["*1\r\n>1\r\n+a\r\n", 'a push inside an aggregate'];
        yield 'push without a kind' => [">1\r\n:1\r\n", 'a push whose first element is not a string'];
        yield 'empty push' => [">0\r\n", 'a push whose first element is not a string'];
    }

    #[Test]
    #[DataProvider('malformedFrames')]
    public function refusesFramesTheGrammarForbids(string $wire, string $rule): void
    {
        $parser = new Parser();
        $parser->feed($wire);

        try {
            self::drain($parser);
            self::fail('The frame was accepted.');
        } catch (ProtocolViolationException $exception) {
            self::assertSame(RedisCode::MalformedFrame, $exception->errorCode);
            self::assertStringContainsString($rule, $exception->getMessage());
        }
    }

    #[Test]
    public function reportsTheAbsoluteOffsetOfAMalformedFrame(): void
    {
        $parser = new Parser();
        $parser->feed("+OK\r\n:1\r\n");
        self::drain($parser);
        $parser->feed('@');

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('[RD_4650] The server sent a malformed RESP frame at byte 9: unknown type byte 0x40.');

        $parser->next();
    }

    /** Twenty thousand frames move the read position past the compaction threshold. */
    #[Test]
    public function keepsOffsetsAbsoluteAcrossALongStream(): void
    {
        $parser = new Parser();
        $parser->feed(str_repeat("+x\r\n", 20_000) . '+y');

        self::assertCount(20_000, self::drain($parser));
        self::assertSame(2, $parser->bufferedBytes());

        $parser->feed("\r\n@");
        self::assertSame('y', $parser->next()?->value);

        $this->expectExceptionMessage('at byte 80004:');
        $parser->next();
    }

    /** Two compactions in a row still count every byte read before them. */
    #[Test]
    public function keepsOffsetsAbsoluteAcrossTwoCompactions(): void
    {
        $parser = new Parser();
        foreach ([1, 2] as $round) {
            $parser->feed(str_repeat("+x\r\n", 17_000) . '+y');
            self::assertCount(17_000, self::drain($parser), 'round ' . $round);
            $parser->feed("\r\n");
            self::assertSame('y', $parser->next()?->value);
        }
        $parser->feed('@');

        $this->expectExceptionMessage('at byte 136008:');
        $parser->next();
    }

    #[Test]
    public function readsAFrameThatStraddlesTheCompactionThreshold(): void
    {
        $parser = new Parser();
        $parser->feed(str_repeat("+x\r\n", 16_384) . "\$5\r\nhe");

        self::assertCount(16_384, self::drain($parser));

        $parser->feed("llo\r\n");
        self::assertSame('hello', $parser->next()?->value);
        self::assertTrue($parser->isBetweenFrames());
    }

    /** @return iterable<string, array{array<string, int>, string, string}> */
    public static function limits(): iterable
    {
        yield 'line before its CRLF arrives' => [['lineBytes' => 8], '+123456789', 'announced 9 for the line limit, above the maximum of 8'];
        yield 'bulk string header' => [['bulkBytes' => 4], "\$5\r\n", 'announced 5 for the bulk limit, above the maximum of 4'];
        yield 'blob error header' => [['bulkBytes' => 4], "!5\r\n", 'announced 5 for the bulk limit, above the maximum of 4'];
        yield 'array header' => [['aggregateElements' => 3], "*4\r\n", 'announced 4 for the aggregate limit, above the maximum of 3'];
        yield 'map pairs count twice' => [['aggregateElements' => 3], "%2\r\n", 'announced 4 for the aggregate limit, above the maximum of 3'];
        yield 'nesting depth' => [['depth' => 2], "*1\r\n*1\r\n*1\r\n", 'announced 3 for the depth limit, above the maximum of 2'];
        yield 'streamed string total' => [['bulkBytes' => 5], "\$?\r\n;3\r\nabc\r\n;3\r\ndef\r\n", 'announced 6 for the bulk limit, above the maximum of 5'];
        yield 'streamed string chunk' => [['bulkBytes' => 5], "\$?\r\n;6\r\n", 'announced 6 for the bulk limit, above the maximum of 5'];
    }

    /**
     * Scenario S33: a header past a limit fails before its payload is buffered.
     *
     * @param array<string, int> $limits
     */
    #[Test]
    #[DataProvider('limits')]
    public function refusesWhatABoundExceedsBeforeBufferingIt(array $limits, string $wire, string $message): void
    {
        $parser = new Parser(new ParserLimits(...$limits));
        $parser->feed($wire);

        try {
            $parser->next();
            self::fail('The limit was not enforced.');
        } catch (ProtocolViolationException $exception) {
            self::assertSame(RedisCode::ReplyLimitExceeded, $exception->errorCode);
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, int>, string, mixed}> */
    public static function limitsMet(): iterable
    {
        yield 'line at the limit' => [['lineBytes' => 8], "+12345678\r\n", '12345678'];
        yield 'bulk string at the limit' => [['bulkBytes' => 4], "\$4\r\nabcd\r\n", 'abcd'];
        yield 'aggregate at the limit' => [['aggregateElements' => 4], "%2\r\n:1\r\n:2\r\n:3\r\n:4\r\n", Map::fromPairs([1, 2, 3, 4])];
        yield 'depth at the limit' => [['depth' => 2], "*1\r\n*1\r\n:1\r\n", [[1]]];
        yield 'streamed string at the limit' => [['bulkBytes' => 6], "\$?\r\n;3\r\nabc\r\n;3\r\ndef\r\n;0\r\n", 'abcdef'];
    }

    /** @param array<string, int> $limits */
    #[Test]
    #[DataProvider('limitsMet')]
    public function acceptsWhatALimitAllows(array $limits, string $wire, mixed $expected): void
    {
        $parser = new Parser(new ParserLimits(...$limits));
        $parser->feed($wire);

        self::assertSame(Shapes::of($expected), Shapes::of($parser->next()?->value));
    }

    #[Test]
    public function usesTheDocumentedLimitsByDefault(): void
    {
        $parser = new Parser();
        $parser->feed("\$536870913\r\n");

        $this->expectExceptionMessage('announced 536870913 for the bulk limit, above the maximum of 536870912');
        $parser->next();
    }

    /** @return list<Frame> */
    private static function parse(string $wire): array
    {
        $parser = new Parser();
        $parser->feed($wire);
        $frames = self::drain($parser);
        self::assertTrue($parser->isBetweenFrames());

        return $frames;
    }

    /** @return list<Frame> */
    private static function drain(Parser $parser): array
    {
        $frames = [];
        while (($frame = $parser->next()) !== null) {
            $frames[] = $frame;
        }

        return $frames;
    }
}
