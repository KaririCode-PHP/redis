<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\Exception\InvalidOptionException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Absolute deadlines on the monotonic clock (ADR-009, SPEC-001 §6.3): what
 * is left is always measured from the same instant, rounded up so that only
 * a passed deadline has nothing left, and none waits without end.
 */
#[CoversClass(Deadline::class)]
#[CoversClass(InvalidOptionException::class)]
final class DeadlineTest extends TestCase
{
    #[Test]
    #[TestWith([0, 2_000])]
    #[TestWith([1_000_000_000, 1_000])]
    #[TestWith([1_998_999_999, 2], 'a millisecond and one nanosecond left')]
    #[TestWith([1_999_000_000, 1], 'exactly a millisecond left')]
    #[TestWith([1_999_999_999, 1], 'a nanosecond left')]
    #[TestWith([2_000_000_000, 0], 'the instant itself')]
    #[TestWith([9_000_000_000, 0], 'long past')]
    public function leavesTheMillisecondsUpToTheInstantRoundedUp(int $now, int $left): void
    {
        self::assertSame($left, Deadline::startingAt(start: 0, milliseconds: 2_000)->remainingMilliseconds($now));
    }

    #[Test]
    public function passesAtItsInstantAndNotBefore(): void
    {
        $deadline = Deadline::startingAt(start: 5_000, milliseconds: 1);

        self::assertFalse($deadline->hasPassed(1_004_999));
        self::assertTrue($deadline->hasPassed(1_005_000));
        self::assertTrue($deadline->hasPassed(1_005_001));
        self::assertFalse($deadline->isNone());
        self::assertSame(1, $deadline->limitMs);
    }

    #[Test]
    #[TestWith([5_000_000, 0])]
    #[TestWith([5_999_999, 0])]
    #[TestWith([6_000_000, 1])]
    #[TestWith([7_500_000, 2])]
    #[TestWith([3_000_000, 0], 'a reading before the start')]
    public function measuresWholeMillisecondsFromItsStart(int $now, int $elapsed): void
    {
        self::assertSame($elapsed, Deadline::startingAt(start: 5_000_000, milliseconds: 100)->elapsedMs($now));
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([1_000_000_000_000])]
    public function takesABudgetFromZeroToTenToTheTwelfthMilliseconds(int $milliseconds): void
    {
        $deadline = Deadline::startingAt(start: 0, milliseconds: $milliseconds);

        self::assertSame($milliseconds, $deadline->limitMs);
        self::assertTrue($deadline->hasPassed($milliseconds * 1_000_000));
    }

    #[Test]
    #[TestWith([-1])]
    #[TestWith([1_000_000_000_001])]
    public function refusesABudgetOutsideItsRange(int $milliseconds): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('[RD_4603] A deadline is a whole number of milliseconds from 0 to 1000000000000; Deadline::none() waits without one.');

        Deadline::startingAt(start: 0, milliseconds: $milliseconds);
    }

    #[Test]
    public function startsABudgetOnTheMonotonicClock(): void
    {
        $before = hrtime(true);
        $deadline = Deadline::in(5);
        $after = hrtime(true);

        self::assertSame(5, $deadline->limitMs);
        self::assertFalse($deadline->hasPassed($before + 4_999_999));
        self::assertTrue($deadline->hasPassed($after + 5_000_000));
        self::assertGreaterThanOrEqual(5, $deadline->remainingMilliseconds($before));
        self::assertLessThanOrEqual(5 + intdiv($after - $before, 1_000_000) + 1, $deadline->remainingMilliseconds($before));
    }

    #[Test]
    public function waitsWithoutEndWhenThereIsNone(): void
    {
        $before = hrtime(true);
        $none = Deadline::none();
        $after = hrtime(true);

        self::assertTrue($none->isNone());
        self::assertNull($none->limitMs);
        self::assertNull($none->remainingMilliseconds($after));
        self::assertFalse($none->hasPassed(PHP_INT_MAX));
        self::assertGreaterThanOrEqual(3, $none->elapsedMs($after + 3_000_000));
        self::assertLessThanOrEqual(3 + intdiv($after - $before, 1_000_000) + 1, $none->elapsedMs($after + 3_000_000));
    }

    #[Test]
    public function picksTheDeadlineThatEndsFirst(): void
    {
        $five = Deadline::startingAt(start: 0, milliseconds: 5);
        $three = Deadline::startingAt(start: 0, milliseconds: 3);
        $alsoFive = Deadline::startingAt(start: 1_000_000, milliseconds: 4);
        $none = Deadline::none();

        self::assertSame($three, $five->earliest($three));
        self::assertSame($three, $three->earliest($five));
        self::assertSame($five, $five->earliest($alsoFive), 'a tie keeps the receiver');
        self::assertSame($alsoFive, $alsoFive->earliest($five));
        self::assertSame($five, $five->earliest($none));
        self::assertSame($five, $none->earliest($five));
        self::assertSame($none, $none->earliest(Deadline::none()));
    }
}
