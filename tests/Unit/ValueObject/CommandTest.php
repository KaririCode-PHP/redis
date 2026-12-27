<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\InvalidCommandNameException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Key;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Commands before they reach the wire: valid names, canonical names and
 * the words integers, floats and keys become (SPEC-001 §4.1).
 */
#[CoversClass(Command::class)]
#[CoversClass(Key::class)]
final class CommandTest extends TestCase
{
    #[Test]
    #[TestWith(['get', 'GET'])]
    #[TestWith(['JSON.SET', 'JSON.SET'])]
    #[TestWith(['ft._list', 'FT._LIST'])]
    #[TestWith(['my-command2', 'MY-COMMAND2'])]
    #[TestWith(['x', 'X'])]
    public function acceptsCommandAndModuleNames(string $name, string $canonical): void
    {
        self::assertSame($canonical, Command::of($name)->name);
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['1GET'])]
    #[TestWith(['_GET'])]
    #[TestWith(['GET X'])]
    #[TestWith(["GET\r\nFLUSHALL"])]
    #[TestWith(["GET\n"])]
    #[TestWith(['GÉT'])]
    #[Group('fail-closed')]
    public function refusesNamesThatAreNotOneWord(string $name): void
    {
        try {
            Command::of($name);
            self::fail('The name was accepted.');
        } catch (InvalidCommandNameException $exception) {
            self::assertSame(RedisCode::CommandNameInvalid, $exception->errorCode);
            self::assertSame('[RD_4761] A command name starts with a letter and holds only letters, digits, dots, underscores and hyphens.', $exception->getMessage());
        }
    }

    #[Test]
    public function refusesNotANumber(): void
    {
        $this->expectException(ArgumentRefusedException::class);
        $this->expectExceptionMessage('[RD_4760] "INCRBYFLOAT" was not sent: one of its arguments is NaN, which Redis does not take as a number.');

        Command::of('incrbyfloat', 'k', 1.0, NAN);
    }

    #[Test]
    public function keepsTheArgumentsInOrder(): void
    {
        $key = Key::of('user:1');
        $command = Command::of('HSET', $key, 'name', 'Ana', 'age', 33);

        self::assertSame([$key, 'name', 'Ana', 'age', 33], $command->arguments);
        self::assertSame(['HSET', 'user:1', 'name', 'Ana', 'age', '33'], $command->words());
    }

    /** Arguments passed by name to the variadic stay positional words. */
    #[Test]
    public function keepsNamedArgumentsAsPositionalWords(): void
    {
        $command = Command::of('SET', key: 'k', value: 'v');

        self::assertSame(['k', 'v'], $command->arguments);
        self::assertSame(['SET', 'k', 'v'], $command->words());
    }

    #[Test]
    public function writesIntegersInDecimal(): void
    {
        self::assertSame(
            ['INCRBY', 'k', '-9223372036854775808', '0', '9223372036854775807'],
            Command::of('INCRBY', 'k', PHP_INT_MIN, 0, PHP_INT_MAX)->words(),
        );
    }

    /** @return iterable<string, array{float, string}> */
    public static function floats(): iterable
    {
        yield 'one decimal' => [1.5, '1.5'];
        yield 'integral float' => [3.0, '3'];
        yield 'integral float with zeros' => [100.0, '100'];
        yield 'integral float the exponent would shorten' => [1500.0, '1500'];
        yield 'negative integral float' => [-20.0, '-20'];
        yield 'largest whole number in plain digits' => [999_999_999_999_999.0, '999999999999999'];
        yield 'smallest whole number with an exponent' => [1e15, '1.0e+15'];
        yield 'tenth' => [0.1, '0.1'];
        yield 'sum that needs seventeen digits' => [0.1 + 0.2, '0.30000000000000004'];
        yield 'negative' => [-2.25, '-2.25'];
        yield 'negative zero' => [-0.0, '-0'];
        yield 'large exponent' => [1e100, '1.0e+100'];
        yield 'small exponent' => [1e-7, '1.0e-7'];
        yield 'largest double' => [PHP_FLOAT_MAX, '1.7976931348623157e+308'];
        yield 'smallest normal double' => [PHP_FLOAT_MIN, '2.2250738585072014e-308'];
        yield 'smallest subnormal double' => [5e-324, '5.0e-324'];
        yield 'many digits' => [123456789.123, '123456789.123'];
        yield 'positive infinity' => [INF, 'inf'];
        yield 'negative infinity' => [-INF, '-inf'];
    }

    #[Test]
    #[DataProvider('floats')]
    public function writesFloatsInTheShortestDecimalThatReadsBack(float $value, string $word): void
    {
        $written = Command::of('ZADD', 'k', $value, 'm')->words()[2];

        self::assertSame($word, $written);
        self::assertSame($word, Command::word($value), 'the word an argument is sent as, asked alone');
        if (is_finite($value)) {
            self::assertSame($value, (float) $written);
        }
    }

    #[Test]
    public function writesFloatsWithAPointWhateverTheLocale(): void
    {
        $previous = setlocale(LC_NUMERIC, '0');
        $locale = setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'pt_BR.UTF-8', 'fr_FR.UTF-8');
        if ($locale === false) {
            self::markTestSkipped('No locale with a decimal comma is installed.');
        }

        try {
            self::assertSame('1.5', Command::of('ZADD', 'k', 1.5, 'm')->words()[2]);
        } finally {
            setlocale(LC_NUMERIC, (string) $previous);
        }
    }

    #[Test]
    public function locatesTheMarkedKeysByTheirWord(): void
    {
        $command = Command::of('MODULE.CMD', Key::of('a'), 'x', Key::of('b'));

        self::assertSame([1, 3], $command->markedKeys());
        self::assertSame([], Command::of('PING', 'a')->markedKeys());
    }
}
