<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Command;

use DateTimeImmutable;
use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\SetCondition;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The expiries and conditions `SET` and `GETEX` take (ADR-026). */
#[CoversClass(Expiry::class)]
#[CoversClass(SetCondition::class)]
final class ExpiryTest extends TestCase
{
    /** @return iterable<string, array{\Closure(): Expiry, list<string>}> */
    public static function expiries(): iterable
    {
        yield 'seconds' => [static fn(): Expiry => Expiry::seconds(600), ['EX', '600']];
        yield 'milliseconds' => [static fn(): Expiry => Expiry::milliseconds(1), ['PX', '1']];
        yield 'a Unix time in seconds' => [static fn(): Expiry => Expiry::atUnixSeconds(1_767_225_600), ['EXAT', '1767225600']];
        yield 'a Unix time in milliseconds' => [static fn(): Expiry => Expiry::atUnixMilliseconds(1_767_225_600_250), ['PXAT', '1767225600250']];
        yield 'an instant, to the millisecond' => [static fn(): Expiry => Expiry::at(new DateTimeImmutable('@1767225600.250999')), ['PXAT', '1767225600250']];
        yield 'the time to live the key has' => [static fn(): Expiry => Expiry::keepTtl(), ['KEEPTTL']];
        yield 'none' => [static fn(): Expiry => Expiry::persist(), ['PERSIST']];
    }

    /**
     * Built inside the test, so the forms count as covered by it.
     *
     * @param \Closure(): Expiry $build
     * @param list<string> $words
     */
    #[Test]
    #[DataProvider('expiries')]
    public function writesTheWordsOfItsForm(\Closure $build, array $words): void
    {
        $expiry = $build();

        self::assertSame($words, $expiry->words());
        self::assertSame($words === ['KEEPTTL'], $expiry->keepsTtl());
        self::assertSame($words === ['PERSIST'], $expiry->persists());
    }

    /** @return iterable<string, array{\Closure(): Expiry}> */
    public static function refused(): iterable
    {
        yield 'no seconds' => [static fn(): Expiry => Expiry::seconds(0)];
        yield 'negative milliseconds' => [static fn(): Expiry => Expiry::milliseconds(-1)];
        yield 'the epoch in seconds' => [static fn(): Expiry => Expiry::atUnixSeconds(0)];
        yield 'before the epoch in milliseconds' => [static fn(): Expiry => Expiry::atUnixMilliseconds(-5)];
        yield 'an instant before 1970' => [static fn(): Expiry => Expiry::at(new DateTimeImmutable('1969-12-31 23:59:59 UTC'))];
    }

    /** @param \Closure(): Expiry $build */
    #[Test]
    #[DataProvider('refused')]
    public function refusesWhatTheServerWouldRefuse(\Closure $build): void
    {
        $this->expectException(ArgumentRefusedException::class);
        $this->expectExceptionMessage('An expiry is a positive number of seconds or milliseconds, or a Unix time after 1970.');

        $build();
    }

    #[Test]
    public function writesTheWordsOfEachCondition(): void
    {
        self::assertSame(['NX'], SetCondition::ifAbsent()->words());
        self::assertSame(['XX'], SetCondition::ifPresent()->words());
    }
}
