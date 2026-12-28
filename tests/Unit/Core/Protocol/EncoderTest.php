<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Protocol;

use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Key;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Commands as the server reads them: one RESP array of bulk strings per
 * command, binary-safe, and pipelines as their concatenation
 * (SPEC-001 §4.1).
 */
#[CoversClass(Encoder::class)]
final class EncoderTest extends TestCase
{
    #[Test]
    public function writesACommandAsAnArrayOfBulkStrings(): void
    {
        $bytes = (new Encoder())->encode(Command::of('set', 'user:1', 'Ana', 'EX', 60));

        self::assertSame("*5\r\n\$3\r\nSET\r\n\$6\r\nuser:1\r\n\$3\r\nAna\r\n\$2\r\nEX\r\n\$2\r\n60\r\n", $bytes);
    }

    /** Scenario S07: a value with CR and LF stays one argument of one command. */
    #[Group('fail-closed')]
    #[Test]
    public function keepsCarriageReturnsAndLineFeedsInsideTheirBulkString(): void
    {
        $bytes = (new Encoder())->encode(Command::of('SET', "a\r\n*1\r\n\$4\r\nQUIT\r\n", ''));

        self::assertSame("*3\r\n\$3\r\nSET\r\n\$17\r\na\r\n*1\r\n\$4\r\nQUIT\r\n\r\n\$0\r\n\r\n", $bytes);
        self::assertSame(['SET', "a\r\n*1\r\n\$4\r\nQUIT\r\n", ''], self::readBack($bytes));
    }

    #[Test]
    public function writesNumbersAndMarkedKeysAsTheirWords(): void
    {
        $bytes = (new Encoder())->encode(Command::of('ZADD', Key::of('board'), 1.5, 'ana', -INF, 'bia', 7, 'caio'));

        self::assertSame(['ZADD', 'board', '1.5', 'ana', '-inf', 'bia', '7', 'caio'], self::readBack($bytes));
    }

    #[Test]
    public function writesACommandWithoutArguments(): void
    {
        self::assertSame("*1\r\n\$4\r\nPING\r\n", (new Encoder())->encode(Command::of('PING')));
    }

    #[Test]
    public function writesAPipelineAsTheCommandsInOrder(): void
    {
        $encoder = new Encoder();
        $first = Command::of('MULTI');
        $second = Command::of('INCR', 'hits');
        $third = Command::of('EXEC');

        self::assertSame(
            $encoder->encode($first) . $encoder->encode($second) . $encoder->encode($third),
            $encoder->encodeAll($first, $second, $third),
        );
        self::assertSame('', $encoder->encodeAll());
    }

    /** @return list<string> */
    private static function readBack(string $bytes): array
    {
        $parser = new Parser();
        $parser->feed($bytes);
        $value = $parser->next()?->value;
        self::assertIsArray($value);
        self::assertTrue($parser->isBetweenFrames());
        $words = [];
        foreach ($value as $word) {
            self::assertIsString($word);
            $words[] = $word;
        }

        return $words;
    }
}
