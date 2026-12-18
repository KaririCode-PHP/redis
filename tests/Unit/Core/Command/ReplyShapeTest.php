<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** One documented shape per typed method, the same in RESP2 and RESP3 (ADR-015, S32). */
#[CoversClass(ReplyShape::class)]
final class ReplyShapeTest extends TestCase
{
    #[Test]
    public function readsTheShapesOfBothProtocols(): void
    {
        $shape = new ReplyShape('127.0.0.1:6379');
        $command = Command::of('X');

        self::assertSame('abc', $shape->text($command, 'abc'));
        self::assertSame('hello', $shape->text($command, new VerbatimString('txt', 'hello')), 'a verbatim string is its text');
        self::assertNull($shape->nullableText($command, null));
        self::assertSame('', $shape->nullableText($command, ''));
        self::assertSame(['a', null, ''], $shape->nullableTexts($command, ['a', null, '']));
        self::assertSame(['a'], $shape->nullableTexts($command, [3 => 'a']), 'a list');
        self::assertSame(-7, $shape->integer($command, -7));
        self::assertSame([1.5, 1.5, 2.0], [$shape->number($command, 1.5), $shape->number($command, '1.5'), $shape->number($command, '2')]);
        self::assertSame([INF, INF, -INF, -INF, INF], [$shape->number($command, INF), $shape->number($command, 'inf'), $shape->number($command, '-inf'), $shape->number($command, '-INF'), $shape->number($command, '+inf')]);
        self::assertSame([true, false, true, false], [$shape->flag($command, 1), $shape->flag($command, 0), $shape->flag($command, true), $shape->flag($command, false)]);
        self::assertSame([true, false], [$shape->written($command, 'OK'), $shape->written($command, null)]);
        $shape->ok($command, 'OK');
    }

    /** @return iterable<string, array{\Closure(ReplyShape, Command, mixed): mixed, mixed}> */
    public static function otherShapes(): iterable
    {
        $text = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->text($command, $value);
        $nullableText = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->nullableText($command, $value);
        $nullableTexts = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->nullableTexts($command, $value);
        $integer = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->integer($command, $value);
        $number = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->number($command, $value);
        $flag = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->flag($command, $value);
        $written = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->written($command, $value);
        $ok = static function (ReplyShape $shape, Command $command, mixed $value): mixed {
            $shape->ok($command, $value);

            return null;
        };

        yield 'text: an integer' => [$text, 7];
        yield 'text: null' => [$text, null];
        yield 'nullable text: a list' => [$nullableText, ['a']];
        yield 'nullable texts: a string' => [$nullableTexts, 'a'];
        yield 'nullable texts: an integer inside' => [$nullableTexts, ['a', 7]];
        yield 'integer: a string' => [$integer, '7'];
        yield 'integer: a float' => [$integer, 7.0];
        yield 'number: a word' => [$number, 'seven'];
        yield 'number: an integer, which neither protocol sends for a double' => [$number, 3];
        yield 'number: null' => [$number, null];
        yield 'number: a map' => [$number, Map::fromPairs([])];
        yield 'flag: 2' => [$flag, 2];
        yield 'flag: a string' => [$flag, '1'];
        yield 'written: another string' => [$written, 'QUEUED'];
        yield 'written: true' => [$written, true];
        yield 'ok: null' => [$ok, null];
        yield 'ok: another string' => [$ok, 'QUEUED'];
    }

    /** @param \Closure(ReplyShape, Command, mixed): mixed $read */
    #[Test]
    #[DataProvider('otherShapes')]
    public function reportsAnotherShapeAsAnUnexpectedReply(\Closure $read, mixed $value): void
    {
        try {
            $read(new ReplyShape('10.0.0.7:6380'), Command::of('GET', 'k'), $value);
            self::fail('the shape was accepted');
        } catch (UnexpectedReplyException $e) {
            self::assertSame('[RD_4652] The reply has another shape than the command documents, which the typed method cannot read.', $e->getMessage());
            self::assertSame(['10.0.0.7:6380', Phase::Read, Execution::Executed, 'GET'], [$e->diagnostics->node, $e->diagnostics->phase, $e->diagnostics->execution, $e->diagnostics->command]);
        }
    }
}
