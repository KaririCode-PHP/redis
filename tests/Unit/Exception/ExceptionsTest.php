<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Exception;

use Closure;
use KaririCode\Exception\ConfigurationException as ConfigurationFailure;
use KaririCode\Exception\ProtocolException;
use KaririCode\Exception\ValidationException;
use KaririCode\Redis\Configuration\ParserLimits;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ArgumentException;
use KaririCode\Redis\Exception\ConfigurationException;
use KaririCode\Redis\Exception\ProtocolViolationException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Each exception of the first milestone: its code, the contract family it
 * belongs to, and a message that names the cause and the remedy without
 * echoing what the caller passed (ADR-007, SPEC-001 §9).
 */
#[CoversClass(ProtocolViolationException::class)]
#[CoversClass(ArgumentException::class)]
#[CoversClass(ConfigurationException::class)]
#[CoversClass(RedisCode::class)]
#[CoversClass(ParserLimits::class)]
#[CoversClass(ServerFamily::class)]
final class ExceptionsTest extends TestCase
{
    /**
     * Each exception is built inside the test, so coverage and mutation testing attribute it there.
     *
     * @return iterable<string, array{Closure(): Throwable, RedisCode, class-string<Throwable>, string}>
     */
    public static function exceptions(): iterable
    {
        yield 'malformed frame' => [
            static fn(): Throwable => ProtocolViolationException::malformedFrame(12, 'a null with content'),
            RedisCode::MalformedFrame,
            ProtocolException::class,
            '[RD_4550] The server sent a malformed RESP frame at byte 12: a null with content. The connection is discarded; report the server or proxy if it repeats.',
        ];
        yield 'limit exceeded' => [
            static fn(): Throwable => ProtocolViolationException::limitExceeded(limit: 'bulk', announced: 9, maximum: 8),
            RedisCode::ReplyLimitExceeded,
            ProtocolException::class,
            '[RD_4551] A reply announced 9 for the bulk limit, above the maximum of 8. Raise the parser limit if the reply is expected, or reduce what the command returns.',
        ];
        yield 'unexpected reply' => [
            static fn(): Throwable => ProtocolViolationException::unexpectedReply(command: 'HELLO', expected: 'a map', received: 'an array'),
            RedisCode::UnexpectedReply,
            ProtocolException::class,
            '[RD_4552] HELLO expected a map and received an array.',
        ];
        yield 'RESP3 unavailable' => [
            static fn(): Throwable => ProtocolViolationException::resp3Unavailable('the server replied NOPROTO'),
            RedisCode::Resp3Unavailable,
            ProtocolException::class,
            '[RD_4553] RESP3 is required and the server cannot switch to it: the server replied NOPROTO. Allow RESP2 (protocol=auto) or upgrade the server to 6.0 or later.',
        ];
        yield 'invalid argument' => [
            static fn(): Throwable => ArgumentException::invalidArgument('SET', 'the expiry must be positive'),
            RedisCode::ArgumentInvalid,
            ValidationException::class,
            '[RD_4660] SET was not sent: the expiry must be positive.',
        ];
        yield 'invalid command name' => [
            static fn(): Throwable => ArgumentException::invalidCommandName("GET\r\n"),
            RedisCode::CommandNameInvalid,
            ValidationException::class,
            '[RD_4661] The command name "GET\r\n" is not valid: use letters, digits, dots, underscores and hyphens, starting with a letter.',
        ];
        yield 'command not allowed' => [
            static fn(): Throwable => ArgumentException::notAllowed('SUBSCRIBE', 'inside a transaction'),
            RedisCode::CommandNotAllowed,
            ValidationException::class,
            '[RD_4662] SUBSCRIBE is not allowed here: inside a transaction.',
        ];
        yield 'invalid option' => [
            static fn(): Throwable => ConfigurationException::invalidOption('limits.depth', 'at least 1'),
            RedisCode::OptionInvalid,
            ConfigurationFailure::class,
            '[RD_4503] The option limits.depth is out of range: it must be at least 1.',
        ];
    }

    /**
     * @param Closure(): Throwable $build
     * @param class-string<Throwable> $family
     */
    #[Test]
    #[DataProvider('exceptions')]
    public function carriesItsCodeFamilyAndMessage(Closure $build, RedisCode $code, string $family, string $message): void
    {
        $exception = $build();

        self::assertInstanceOf(RedisException::class, $exception);
        self::assertInstanceOf($family, $exception);
        self::assertSame($code, $exception->errorCode);
        self::assertSame($message, $exception->getMessage());
    }

    #[Test]
    #[TestWith(['bulkBytes'])]
    #[TestWith(['lineBytes'])]
    #[TestWith(['aggregateElements'])]
    #[TestWith(['depth'])]
    public function refusesALimitBelowOne(string $limit): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("[RD_4503] The option limits.{$limit} is out of range: it must be at least 1.");

        new ParserLimits(...[$limit => 0]);
    }

    #[Test]
    public function keepsTheDocumentedDefaultLimits(): void
    {
        $limits = new ParserLimits();
        $smallest = new ParserLimits(bulkBytes: 1, lineBytes: 1, aggregateElements: 1, depth: 1);

        self::assertSame([536_870_912, 65_536, 16_777_216, 64], [$limits->bulkBytes, $limits->lineBytes, $limits->aggregateElements, $limits->depth]);
        self::assertSame([1, 1, 1, 1], [$smallest->bulkBytes, $smallest->lineBytes, $smallest->aggregateElements, $smallest->depth]);
    }

    #[Test]
    public function numbersEveryCodeInsideTheBlock(): void
    {
        self::assertSame('RD', RedisCode::prefix());
        self::assertSame([4500, 4699], [RedisCode::block()->first, RedisCode::block()->last]);
        foreach (RedisCode::cases() as $code) {
            self::assertGreaterThanOrEqual(4500, $code->value, $code->name);
            self::assertLessThanOrEqual(4699, $code->value, $code->name);
        }
    }

    #[Test]
    #[TestWith(['redis', ServerFamily::Redis])]
    #[TestWith(['valkey', ServerFamily::Valkey])]
    #[TestWith(['Valkey', ServerFamily::Valkey])]
    #[TestWith(['VALKEY', ServerFamily::Valkey])]
    #[TestWith(['keydb', ServerFamily::Redis])]
    #[TestWith(['', ServerFamily::Redis])]
    public function readsTheFamilyFromTheHelloReply(string $server, ServerFamily $family): void
    {
        self::assertSame($family, ServerFamily::fromHello($server));
    }
}
