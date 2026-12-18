<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Connection;

use KaririCode\Redis\Core\Connection\Attempt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The attempt a connection records in the diagnostics of a failure (ADR-012). */
#[CoversClass(Attempt::class)]
final class AttemptTest extends TestCase
{
    #[Test]
    public function startsAtTheFirstAttemptOfACallThatMayNotRunTwice(): void
    {
        $attempt = new Attempt();

        self::assertSame([1, false], [$attempt->number, $attempt->idempotent]);
    }

    #[Test]
    public function countsTheNextAttemptOfTheSameCall(): void
    {
        $third = new Attempt(idempotent: true)->next()->next();

        self::assertSame([3, true], [$third->number, $third->idempotent]);
        self::assertSame([2, false], [new Attempt()->next()->number, new Attempt()->next()->idempotent]);
    }
}
