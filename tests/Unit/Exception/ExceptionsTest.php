<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Exception;

use Closure;
use KaririCode\Exception\ConfigurationException as ConfigurationFailure;
use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\Configuration\ParserLimits;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\InvalidCommandNameException;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\MalformedFrameException;
use KaririCode\Redis\Exception\ReplyLimitExceededException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * One final class per failure, as kariricode/exception sets: each named
 * constructor fixes its code and states the rule, never the rejected value
 * (E-047), keeps the failure's data in typed properties, and is reported at
 * the line that called it, in the family of whoever must act (ADR-027,
 * SPEC-001 §9).
 */
#[CoversClass(MalformedFrameException::class)]
#[CoversClass(ReplyLimitExceededException::class)]
#[CoversClass(InvalidCommandNameException::class)]
#[CoversClass(ArgumentRefusedException::class)]
#[CoversClass(InvalidOptionException::class)]
#[CoversClass(RedisCode::class)]
#[CoversClass(ParserLimits::class)]
#[CoversClass(ServerFamily::class)]
final class ExceptionsTest extends TestCase
{
    private const string DISCARDED = ' The connection is discarded; report the server or proxy if it repeats.';

    /**
     * Every named constructor, built inside the test so coverage and mutation testing attribute it there.
     *
     * @return iterable<string, array{Closure(): Throwable, RedisCode, class-string<Throwable>, string}>
     */
    public static function exceptions(): iterable
    {
        $frames = [
            'unknownType' => [static fn(): Throwable => MalformedFrameException::unknownType(3), 'The server sent a frame whose first byte is not a RESP type.'],
            'payloadWithoutCrlf' => [static fn(): Throwable => MalformedFrameException::payloadWithoutCrlf(3), 'The server sent a payload that CRLF does not end.'],
            'pushInsideAggregate' => [static fn(): Throwable => MalformedFrameException::pushInsideAggregate(3), 'The server sent a push inside an aggregate; pushes come only at the top level.'],
            'streamedTypeNotAllowed' => [static fn(): Throwable => MalformedFrameException::streamedTypeNotAllowed(3), 'The server streamed a type that RESP3 does not stream; only arrays, sets and maps are streamed.'],
            'chunkWithoutSemicolon' => [static fn(): Throwable => MalformedFrameException::chunkWithoutSemicolon(3), 'The server sent a streamed string chunk that does not start with ";".'],
            'endOutsideStream' => [static fn(): Throwable => MalformedFrameException::endOutsideStream(3), 'The server sent the "." end marker outside a streamed aggregate.'],
            'oddMap' => [static fn(): Throwable => MalformedFrameException::oddMap(3), 'The server sent a map with an odd number of elements.'],
            'pushWithoutKind' => [static fn(): Throwable => MalformedFrameException::pushWithoutKind(3), 'The server sent a push whose first element is not its kind as a string.'],
            'negativeLength' => [static fn(): Throwable => MalformedFrameException::negativeLength(3), 'The server announced a negative length other than the RESP2 null.'],
            'integerOutsideGrammar' => [static fn(): Throwable => MalformedFrameException::integerOutsideGrammar(3), 'The server sent an integer that is not a canonical decimal of at most 64 bits.'],
            'doubleOutsideGrammar' => [static fn(): Throwable => MalformedFrameException::doubleOutsideGrammar(3), 'The server sent a double outside the RESP3 grammar.'],
            'booleanOutsideGrammar' => [static fn(): Throwable => MalformedFrameException::booleanOutsideGrammar(3), 'The server sent a boolean other than "t" or "f".'],
            'bigNumberOutsideGrammar' => [static fn(): Throwable => MalformedFrameException::bigNumberOutsideGrammar(3), 'The server sent a big number with characters other than a sign and decimal digits.'],
            'nullWithContent' => [static fn(): Throwable => MalformedFrameException::nullWithContent(3), 'The server sent a null that carries content.'],
            'verbatimWithoutFormat' => [static fn(): Throwable => MalformedFrameException::verbatimWithoutFormat(3), 'The server sent a verbatim string without its three-byte format and ":".'],
        ];
        foreach ($frames as $name => [$build, $text]) {
            yield 'malformed frame: ' . $name => [$build, RedisCode::MalformedFrame, RuntimeFailure::class, '[RD_4650] ' . $text . self::DISCARDED];
        }

        $limits = [
            'lineTooLong' => [static fn(): Throwable => ReplyLimitExceededException::lineTooLong(8), 'A reply line is longer than the 8 bytes of ParserLimits::$lineBytes.'],
            'aggregateTooLarge' => [static fn(): Throwable => ReplyLimitExceededException::aggregateTooLarge(8), 'An aggregate announced more than the 8 elements of ParserLimits::$aggregateElements.'],
            'nestedTooDeep' => [static fn(): Throwable => ReplyLimitExceededException::nestedTooDeep(8), 'Aggregates are nested deeper than the 8 levels of ParserLimits::$depth.'],
            'bulkTooLarge' => [static fn(): Throwable => ReplyLimitExceededException::bulkTooLarge(8), 'A string announced more than the 8 bytes of ParserLimits::$bulkBytes.'],
        ];
        foreach ($limits as $name => [$build, $text]) {
            yield 'limit: ' . $name => [$build, RedisCode::ReplyLimitExceeded, RuntimeFailure::class, '[RD_4651] ' . $text . ' Raise the limit if the reply is expected.'];
        }

        yield 'command name' => [
            static fn(): Throwable => InvalidCommandNameException::notAName(),
            RedisCode::CommandNameInvalid,
            ConfigurationFailure::class,
            '[RD_4761] A command name starts with a letter and holds only letters, digits, dots, underscores and hyphens.',
        ];
        yield 'argument' => [
            static fn(): Throwable => ArgumentRefusedException::notANumber('INCRBYFLOAT'),
            RedisCode::ArgumentInvalid,
            ConfigurationFailure::class,
            '[RD_4760] "INCRBYFLOAT" was not sent: one of its arguments is NaN, which Redis does not take as a number.',
        ];
        yield 'option' => [
            static fn(): Throwable => InvalidOptionException::limitBelowOne('depth'),
            RedisCode::OptionInvalid,
            ConfigurationFailure::class,
            '[RD_4603] The parser limit "depth" must be at least 1.',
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
        self::assertSame(__FILE__, $exception->getFile(), 'the line that called the named constructor');
    }

    #[Test]
    public function carriesTheDataOfTheFailureInTypedProperties(): void
    {
        self::assertSame(42, MalformedFrameException::nullWithContent(42)->offset);
        self::assertSame(1024, ReplyLimitExceededException::bulkTooLarge(1024)->maximum);
    }

    #[Test]
    #[TestWith(['bulkBytes'])]
    #[TestWith(['lineBytes'])]
    #[TestWith(['aggregateElements'])]
    #[TestWith(['depth'])]
    public function refusesALimitBelowOne(string $limit): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage("[RD_4603] The parser limit \"{$limit}\" must be at least 1.");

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
        self::assertSame([4600, 4799], [RedisCode::block()->first, RedisCode::block()->last]);
        foreach (RedisCode::cases() as $code) {
            self::assertGreaterThanOrEqual(4600, $code->value, $code->name);
            self::assertLessThanOrEqual(4799, $code->value, $code->name);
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
