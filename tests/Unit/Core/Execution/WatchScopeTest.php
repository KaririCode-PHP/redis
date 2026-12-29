<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Execution;

use KaririCode\Redis\Core\Execution\WatchScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Whether a transaction that watches keys is being built, when no replica is read (ADR-013). */
#[CoversClass(WatchScope::class)]
final class WatchScopeTest extends TestCase
{
    #[Test]
    public function isOpenOnlyWhileTheBuildRuns(): void
    {
        $watches = new WatchScope();

        self::assertFalse($watches->isOpen());
        self::assertSame([true, 'built'], $watches->during(static fn(): array => [$watches->isOpen(), 'built']));
        self::assertFalse($watches->isOpen());
    }

    /** A transaction inside the build of another one ends first, and leaves the scope of the outer one open. */
    #[Test]
    public function staysOpenUntilTheOuterBuildEnds(): void
    {
        $watches = new WatchScope();

        self::assertTrue($watches->during(static function () use ($watches): bool {
            $watches->during(static fn(): bool => true);

            return $watches->isOpen();
        }));
        self::assertFalse($watches->isOpen());
    }

    #[Test]
    public function closesWhenTheBuildThrows(): void
    {
        $watches = new WatchScope();
        $failure = '';

        try {
            $watches->during(static fn(): never => throw new \DomainException('out of stock'));
        } catch (\DomainException $thrown) {
            $failure = $thrown->getMessage();
        }

        self::assertSame(['out of stock', false], [$failure, $watches->isOpen()], 'the exception of the build goes on');
    }
}
