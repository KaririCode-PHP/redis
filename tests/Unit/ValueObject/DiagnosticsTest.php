<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\ValueObject\Diagnostics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The record every exchange failure carries (SPEC-001 §9.3): what was not
 * measured reads as a first attempt with nothing sent, no limit and no
 * words from the server or the system.
 */
#[CoversClass(Diagnostics::class)]
final class DiagnosticsTest extends TestCase
{
    #[Test]
    public function readsAsAFirstAttemptWhereNothingWasMeasured(): void
    {
        $diagnostics = new Diagnostics(node: '127.0.0.1:6379', phase: Phase::Connect, execution: Execution::NotSent);

        self::assertSame(['127.0.0.1:6379', Phase::Connect, Execution::NotSent], [$diagnostics->node, $diagnostics->phase, $diagnostics->execution]);
        self::assertFalse($diagnostics->idempotent, 'a call may not run twice unless it says so');
        self::assertSame([0, null, ''], [$diagnostics->elapsedMs, $diagnostics->limitMs, $diagnostics->command]);
        self::assertSame([0, 0, 1, 0], [$diagnostics->bytesWritten, $diagnostics->bytesRead, $diagnostics->attempt, $diagnostics->redirects]);
        self::assertSame(['', ''], [$diagnostics->serverError, $diagnostics->systemError]);
    }

    #[Test]
    public function keepsWhatTheExchangeMeasured(): void
    {
        $diagnostics = new Diagnostics(
            node: '[::1]:6380',
            phase: Phase::Read,
            execution: Execution::Unknown,
            idempotent: true,
            elapsedMs: 2_001,
            limitMs: 2_000,
            command: 'CLIENT SETINFO',
            bytesWritten: 52,
            bytesRead: 7,
            attempt: 2,
            redirects: 1,
            serverError: 'ERR unknown subcommand',
            systemError: 'Connection reset by peer',
        );

        self::assertTrue($diagnostics->idempotent);
        self::assertSame([2_001, 2_000, 'CLIENT SETINFO'], [$diagnostics->elapsedMs, $diagnostics->limitMs, $diagnostics->command]);
        self::assertSame([52, 7, 2, 1], [$diagnostics->bytesWritten, $diagnostics->bytesRead, $diagnostics->attempt, $diagnostics->redirects]);
        self::assertSame(['ERR unknown subcommand', 'Connection reset by peer'], [$diagnostics->serverError, $diagnostics->systemError]);
    }
}
