<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Core\Routing\Redirect;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** `MOVED` and `ASK` as the cluster specification writes them (SPEC-001 §7.3, S15). */
#[CoversClass(Redirect::class)]
final class RedirectTest extends TestCase
{
    /** Scenario S15: `MOVED` with an empty endpoint names the same host, on the port given. */
    #[Test]
    public function readsMovedAndAskAnEmptyHostBeingTheSenders(): void
    {
        $from = Endpoint::tcp('10.0.0.1', 7000);

        $moved = Redirect::from(ErrorReply::parse('MOVED 3999 10.0.0.2:7001'), $from);
        $ask = Redirect::from(ErrorReply::parse('ASK 16383 :7002'), $from);
        $ipv6 = Redirect::from(ErrorReply::parse('MOVED 0 ::1:7003'), $from);

        self::assertSame([false, 3999, '10.0.0.2:7001'], [$moved?->isAsk, $moved?->slot, $moved?->node->label()]);
        self::assertSame([true, 16383, '10.0.0.1:7002'], [$ask?->isAsk, $ask?->slot, $ask?->node->label()]);
        self::assertSame('[::1]:7003', $ipv6?->node->label(), 'the server writes IPv6 without brackets');
    }

    #[Test]
    #[TestWith(['WRONGTYPE Operation against a key holding the wrong kind of value'])]
    #[TestWith(['MOVED 16384 10.0.0.2:7001'])]
    #[TestWith(['MOVED 3999 10.0.0.2'])]
    #[TestWith(['MOVED 3999 10.0.0.2:0'])]
    #[TestWith(['MOVED 3999 10.0.0.2:70000'])]
    #[TestWith(['MOVED x 10.0.0.2:7001'])]
    #[TestWith(['MOVED 3999 bad host:7001'])]
    #[TestWith(['ASKING 3999 10.0.0.2:7001'])]
    #[TestWith(['MOVED 3999 10.0.0.2:7001 extra'])]
    public function readsAnyOtherErrorAsNoRedirect(string $error): void
    {
        self::assertNull(Redirect::from(ErrorReply::parse($error), Endpoint::tcp('10.0.0.1', 7000)));
    }
}
