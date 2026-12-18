<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Connection;

use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The scripted transport the connection's tests run against (ADR-003):
 * reads replay the script, an exhausted script is a silent server, opens
 * follow their own script, and writes are kept, up to a scripted failure.
 */
#[CoversClass(RecordedTransport::class)]
#[CoversClass(IoFailure::class)]
final class RecordedTransportTest extends TestCase
{
    #[Test]
    public function replaysTheIncomingScriptAndThenTimesOut(): void
    {
        $closed = new IoFailure(fault: IoFault::Closed, detail: 'end of file');
        $transport = new RecordedTransport(incoming: ["+OK\r\n", "$5\r\nhel", $closed]);
        self::open($transport);

        self::assertSame("+OK\r\n", $transport->receive(Deadline::none()));
        self::assertSame("$5\r\nhel", $transport->receive(Deadline::none()));
        self::assertSame($closed, $transport->receive(Deadline::none()));
        self::assertEquals(new IoFailure(fault: IoFault::TimedOut), $transport->receive(Deadline::none()));
    }

    #[Test]
    public function keepsEveryByteWritten(): void
    {
        $transport = new RecordedTransport();
        self::open($transport);

        self::assertSame(14, $transport->send("*1\r\n$4\r\nPING\r\n", Deadline::none()));
        self::assertSame(3, $transport->send('abc', Deadline::none()));
        self::assertSame("*1\r\n$4\r\nPING\r\nabc", $transport->written);
    }

    #[Test]
    public function takesBytesUpToTheScriptedFailureAndThenFails(): void
    {
        $reset = new IoFailure(fault: IoFault::Reset, detail: 'Broken pipe');
        $transport = new RecordedTransport(sendFailure: $reset, failAfterBytes: 5);
        self::open($transport);

        self::assertSame(3, $transport->send('abc', Deadline::none()));
        self::assertSame(2, $transport->send('defgh', Deadline::none()), 'a write that crosses the limit is partial');
        self::assertSame($reset, $transport->send('ijk', Deadline::none()));
        self::assertSame('abcde', $transport->written);
    }

    #[Test]
    public function failsAtOnceWhenTheLimitIsZero(): void
    {
        $timeout = new IoFailure(fault: IoFault::TimedOut);
        $transport = new RecordedTransport(sendFailure: $timeout, failAfterBytes: 0);
        self::open($transport);

        self::assertSame($timeout, $transport->send('a', Deadline::none()));
        self::assertSame('', $transport->written);
    }

    #[Test]
    public function takesEveryByteWhenNoLimitIsSet(): void
    {
        $transport = new RecordedTransport(sendFailure: new IoFailure(fault: IoFault::Reset));
        self::open($transport);

        self::assertSame(3, $transport->send('abc', Deadline::none()));
        self::assertSame('abc', $transport->written);
    }

    #[Test]
    public function followsTheScriptOfOpensAndThenOpens(): void
    {
        $refused = new IoFailure(fault: IoFault::Refused, detail: 'Connection refused');
        $transport = new RecordedTransport(incoming: ["+OK\r\n"], opens: [$refused, null]);

        self::assertSame($refused, $transport->open(Endpoint::tcp('127.0.0.1'), new TlsOptions(), Deadline::in(1_000)));
        self::assertFalse($transport->isOpen());
        self::assertEquals(new IoFailure(fault: IoFault::Closed), $transport->receive(Deadline::none()), 'nothing is read before an open succeeds');
        self::assertNull($transport->open(Endpoint::tcp('127.0.0.1'), new TlsOptions(), Deadline::in(1_000)));
        self::assertTrue($transport->isOpen());
        self::assertNull($transport->open(Endpoint::tcp('127.0.0.1'), new TlsOptions(), Deadline::in(1_000)), 'opens once the script runs out');
        self::assertSame("+OK\r\n", $transport->receive(Deadline::none()));
    }

    #[Test]
    public function keepsTheReuseKeyOfEachOpen(): void
    {
        $transport = new RecordedTransport();
        $transport->open(Endpoint::tcp('127.0.0.1'), new TlsOptions(), Deadline::in(1_000));
        $transport->open(Endpoint::tcp('127.0.0.1'), new TlsOptions(), Deadline::in(1_000), reuseKey: 'kariricode-redis-k-1');

        self::assertSame([null, 'kariricode-redis-k-1'], $transport->reuseKeys);
    }

    #[Test]
    public function neitherReadsNorWritesOnceClosed(): void
    {
        $transport = new RecordedTransport(incoming: ["+OK\r\n"]);
        self::open($transport);
        $transport->close();

        self::assertFalse($transport->isOpen());
        self::assertEquals(new IoFailure(fault: IoFault::Closed), $transport->send('a', Deadline::none()));
        self::assertEquals(new IoFailure(fault: IoFault::Closed), $transport->receive(Deadline::none()));
        self::assertSame('', $transport->written);
        self::open($transport);
        self::assertSame("+OK\r\n", $transport->receive(Deadline::none()), 'the script survives a reconnection');
    }

    #[Test]
    public function readsAsClosedByThePeerOnceToldUntilItOpensAgain(): void
    {
        $transport = new RecordedTransport();
        $transport->closeByPeer();
        self::assertFalse($transport->isClosedByPeer(), 'nothing is open');

        self::open($transport);
        self::assertFalse($transport->isClosedByPeer());
        $transport->closeByPeer();
        self::assertTrue($transport->isClosedByPeer());

        self::open($transport);
        self::assertFalse($transport->isClosedByPeer(), 'a new socket');
    }

    private static function open(RecordedTransport $transport): void
    {
        self::assertNull($transport->open(Endpoint::tcp('127.0.0.1'), new TlsOptions(), Deadline::in(1_000)));
    }
}
