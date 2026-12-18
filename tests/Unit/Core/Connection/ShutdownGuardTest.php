<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Connection;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Connection\ShutdownGuard;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Frame;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The hold a shutdown function keeps on a connection while an exchange is under way (ADR-008). */
#[CoversClass(ShutdownGuard::class)]
final class ShutdownGuardTest extends TestCase
{
    #[Test]
    public function closesTheSocketOfAConnectionItWatchesInTheMiddleOfAnExchange(): void
    {
        $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n>2\r\n+message\r\n+news\r\n"]);
        $connection = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport, pushes: static function (Frame $push): void {
            throw new \RuntimeException('the listener failed');
        });
        try {
            $connection->exchange([Command::of('PING')], Deadline::in(5_000));
        } catch (\RuntimeException) {
        }
        $guard = new ShutdownGuard();

        $guard->closeAtShutdown();
        self::assertTrue($transport->isOpen(), 'nothing watched');

        $guard->watch($connection);
        $guard->release();
        $guard->closeAtShutdown();
        self::assertTrue($transport->isOpen(), 'released');

        $guard->watch($connection);
        $guard->closeAtShutdown();
        self::assertFalse($transport->isOpen());
        self::assertSame(ConnectionState::Closed, $connection->state());
    }
}
