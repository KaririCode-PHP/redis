<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\ValueObject\Reply\BigNumber;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\Push;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The reply values of SPEC-001 §4.4 that PHP has no type for: maps with
 * keys of any type in the server's order, errors inside aggregates, big
 * numbers, verbatim strings and pushes.
 */
#[CoversClass(Map::class)]
#[CoversClass(ErrorReply::class)]
#[CoversClass(BigNumber::class)]
#[CoversClass(VerbatimString::class)]
#[CoversClass(Push::class)]
final class RepliesTest extends TestCase
{
    #[Test]
    public function keepsThePairsOfAMapInTheServersOrder(): void
    {
        $map = Map::fromPairs(['server', 'redis', 'proto', 3, 'modules', []]);

        self::assertCount(3, $map);
        self::assertSame(['server', 'proto', 'modules'], $map->keys());
        self::assertSame(['redis', 3, []], $map->values());
        self::assertSame(['server' => 'redis', 'proto' => 3, 'modules' => []], iterator_to_array($map));
        self::assertSame(3, $map->get('proto'));
        self::assertTrue($map->has('modules'));
        self::assertFalse($map->has('version'));
        self::assertNull($map->get('version'));
    }

    /** PHP arrays would merge the keys `1` and `"1"`; a RESP3 map keeps both. */
    #[Test]
    public function tellsNumberKeysFromStringKeys(): void
    {
        $map = Map::fromPairs([1, 'number', '1', 'string', 1.5, 'double', true, 'boolean', null, 'null', [1, 2], 'array']);
        $pairs = [];
        foreach ($map as $key => $value) {
            $pairs[] = [$key, $value];
        }

        self::assertSame('number', $map->get(1));
        self::assertSame('string', $map->get('1'));
        self::assertSame('double', $map->get(1.5));
        self::assertSame('boolean', $map->get(true));
        self::assertSame('null', $map->get(null));
        self::assertSame('array', $map->get([1, 2]));
        self::assertFalse($map->has(false));
        self::assertFalse($map->has('1.5'));
        self::assertSame([[1, 'number'], ['1', 'string'], [1.5, 'double'], [true, 'boolean'], [null, 'null'], [[1, 2], 'array']], $pairs);
    }

    /** A string key that spells the tag of a number key (`i1`) stays apart from the number. */
    #[Test]
    public function keepsEveryNumberAndStringKeyApart(): void
    {
        $map = Map::fromPairs(['i1', 'string', 1, 'one', 2, 'two', 's1', 'tag']);

        self::assertSame('one', $map->get(1));
        self::assertSame('two', $map->get(2));
        self::assertSame('string', $map->get('i1'));
        self::assertSame('tag', $map->get('s1'));
    }

    #[Test]
    public function dropsATrailingKeyWithoutAValue(): void
    {
        $map = Map::fromPairs(['a', 1, 'b']);

        self::assertCount(1, $map);
        self::assertSame(['a'], $map->keys());
        self::assertFalse($map->has('b'));
    }

    #[Test]
    public function returnsTheFirstOfRepeatedKeys(): void
    {
        $map = Map::fromPairs(['a', 1, 'a', 2, 7, 'x', 7, 'y', 0.5, 'p', 0.5, 'q']);

        self::assertSame(1, $map->get('a'));
        self::assertSame('x', $map->get(7));
        self::assertSame('p', $map->get(0.5));
        self::assertCount(6, $map);
    }

    #[Test]
    public function buildsAnEmptyMap(): void
    {
        $map = Map::fromPairs([]);

        self::assertCount(0, $map);
        self::assertSame([], $map->keys());
        self::assertSame([], iterator_to_array($map));
    }

    #[Test]
    #[TestWith(['ERR unknown command', 'ERR'])]
    #[TestWith(['WRONGTYPE Operation against a key holding the wrong kind of value', 'WRONGTYPE'])]
    #[TestWith(['MOVED 3999 127.0.0.1:6381', 'MOVED'])]
    #[TestWith(['NOSCRIPT', 'NOSCRIPT'])]
    #[TestWith(['', ''])]
    public function takesTheFirstWordOfAnErrorAsItsPrefix(string $text, string $prefix): void
    {
        $error = ErrorReply::parse($text);

        self::assertSame($prefix, $error->prefix);
        self::assertSame($text, $error->message);
        self::assertTrue($error->is($prefix));
        self::assertFalse($error->is(strtolower($prefix) . 'X'));
    }

    #[Test]
    public function comparesPrefixesExactly(): void
    {
        $error = ErrorReply::parse('BUSYGROUP Consumer Group name already exists');

        self::assertTrue($error->is('BUSYGROUP'));
        self::assertFalse($error->is('BUSY'));
        self::assertFalse($error->is('busygroup'));
    }

    #[Test]
    #[TestWith(['9223372036854775807', false, true])]
    #[TestWith(['9223372036854775808', false, false])]
    #[TestWith(['-9223372036854775808', true, true])]
    #[TestWith(['-9223372036854775809', true, false])]
    #[TestWith(['3492890328409238509324850943850943825024385', false, false])]
    #[TestWith(['0', false, true])]
    public function tellsWhetherABigNumberFitsAnInteger(string $digits, bool $negative, bool $fits): void
    {
        $number = new BigNumber($digits);

        self::assertSame($digits, $number->digits);
        self::assertSame($negative, $number->isNegative());
        self::assertSame($fits, $number->fitsInInt());
    }

    #[Test]
    public function keepsTheFormatOfAVerbatimStringAndThePushKind(): void
    {
        $text = new VerbatimString('txt', "# Server\r\nredis_version:8.12.2");
        $push = new Push('invalidate', [['user:1']]);

        self::assertSame(['txt', "# Server\r\nredis_version:8.12.2"], [$text->format, $text->text]);
        self::assertSame(['invalidate', [['user:1']]], [$push->kind, $push->data]);
    }
}
