<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Connection;

use KaririCode\Redis\Core\Connection\Lifecycle;
use KaririCode\Redis\Enum\ConnectionEvent;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Exception\IllegalConnectionStateException;
use KaririCode\Redis\Exception\RedisCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The table of SPEC-001 §6.1, row by row: every transition it lists, the
 * replies due that `Sent` and `Replied` count, and RD_4628 for a pair it
 * does not list (ADR-008).
 */
#[CoversClass(Lifecycle::class)]
#[CoversClass(IllegalConnectionStateException::class)]
final class LifecycleTest extends TestCase
{
    private const array CONNECTING = [ConnectionEvent::Open];

    private const array HANDSHAKING = [ConnectionEvent::Open, ConnectionEvent::SocketReady];

    private const array READY = [ConnectionEvent::Open, ConnectionEvent::SocketReady, ConnectionEvent::HandshakeDone];

    private const array BUSY_TWO = [...self::READY, ConnectionEvent::Sent, ConnectionEvent::Sent];

    private const array SUBSCRIBED = [...self::READY, ConnectionEvent::Subscribe];

    private const array POISONED = [...self::READY, ConnectionEvent::Failed];

    private const array ABANDONED = [...self::READY, ConnectionEvent::ProcessChanged];

    /** @return iterable<string, array{list<ConnectionEvent>, ConnectionEvent, ConnectionState, int}> */
    public static function transitions(): iterable
    {
        yield 'Closed, open' => [[], ConnectionEvent::Open, ConnectionState::Connecting, 0];
        yield 'Connecting, socket ready' => [self::CONNECTING, ConnectionEvent::SocketReady, ConnectionState::Handshaking, 0];
        yield 'Connecting, connect failed' => [self::CONNECTING, ConnectionEvent::ConnectFailed, ConnectionState::Closed, 0];
        yield 'Handshaking, handshake command sent' => [self::HANDSHAKING, ConnectionEvent::Sent, ConnectionState::Handshaking, 1];
        yield 'Handshaking, a second one sent' => [[...self::HANDSHAKING, ConnectionEvent::Sent], ConnectionEvent::Sent, ConnectionState::Handshaking, 2];
        yield 'Handshaking, a handshake reply read' => [[...self::HANDSHAKING, ConnectionEvent::Sent, ConnectionEvent::Sent], ConnectionEvent::Replied, ConnectionState::Handshaking, 1];
        yield 'Handshaking, the last handshake reply read' => [[...self::HANDSHAKING, ConnectionEvent::Sent], ConnectionEvent::Replied, ConnectionState::Handshaking, 0];
        yield 'Handshaking, every reply accepted' => [self::HANDSHAKING, ConnectionEvent::HandshakeDone, ConnectionState::Ready, 0];
        yield 'Handshaking, failed with a reply due' => [[...self::HANDSHAKING, ConnectionEvent::Sent], ConnectionEvent::Failed, ConnectionState::Poisoned, 0];
        yield 'Handshaking, another process' => [[...self::HANDSHAKING, ConnectionEvent::Sent], ConnectionEvent::ProcessChanged, ConnectionState::Abandoned, 0];
        yield 'Ready, a command sent' => [self::READY, ConnectionEvent::Sent, ConnectionState::Busy, 1];
        yield 'Busy(2), another sent' => [self::BUSY_TWO, ConnectionEvent::Sent, ConnectionState::Busy, 3];
        yield 'Busy(2), a reply read' => [self::BUSY_TWO, ConnectionEvent::Replied, ConnectionState::Busy, 1];
        yield 'Busy(1), the last reply read' => [[...self::READY, ConnectionEvent::Sent], ConnectionEvent::Replied, ConnectionState::Ready, 0];
        yield 'Ready, reused' => [self::READY, ConnectionEvent::Reuse, ConnectionState::Handshaking, 0];
        yield 'Ready, subscribed' => [self::READY, ConnectionEvent::Subscribe, ConnectionState::Subscribed, 0];
        yield 'Subscribed, the last subscription removed' => [self::SUBSCRIBED, ConnectionEvent::Unsubscribe, ConnectionState::Ready, 0];
        yield 'Ready, failed while writing' => [self::READY, ConnectionEvent::Failed, ConnectionState::Poisoned, 0];
        yield 'Busy(2), failed' => [self::BUSY_TWO, ConnectionEvent::Failed, ConnectionState::Poisoned, 0];
        yield 'Subscribed, failed' => [self::SUBSCRIBED, ConnectionEvent::Failed, ConnectionState::Poisoned, 0];
        yield 'Ready, another process' => [self::READY, ConnectionEvent::ProcessChanged, ConnectionState::Abandoned, 0];
        yield 'Busy(2), another process' => [self::BUSY_TWO, ConnectionEvent::ProcessChanged, ConnectionState::Abandoned, 0];
        yield 'Subscribed, another process' => [self::SUBSCRIBED, ConnectionEvent::ProcessChanged, ConnectionState::Abandoned, 0];
        yield 'Poisoned, closed' => [self::POISONED, ConnectionEvent::Close, ConnectionState::Closed, 0];
        yield 'Busy(2), closed' => [self::BUSY_TWO, ConnectionEvent::Close, ConnectionState::Closed, 0];
        yield 'Closed, closed again' => [[], ConnectionEvent::Close, ConnectionState::Closed, 0];
        yield 'Connecting, closed' => [self::CONNECTING, ConnectionEvent::Close, ConnectionState::Closed, 0];
        yield 'Abandoned, dropped' => [self::ABANDONED, ConnectionEvent::Close, ConnectionState::Closed, 0];
        yield 'Abandoned and dropped, opened in the new process' => [[...self::ABANDONED, ConnectionEvent::Close], ConnectionEvent::Open, ConnectionState::Connecting, 0];
    }

    /** @param list<ConnectionEvent> $path */
    #[Test]
    #[DataProvider('transitions')]
    public function followsEveryRowOfTheTable(array $path, ConnectionEvent $event, ConnectionState $state, int $pending): void
    {
        $after = self::reach($path)->after($event);

        self::assertSame($state, $after->state);
        self::assertSame($pending, $after->pending);
    }

    /** @return iterable<string, array{list<ConnectionEvent>, ConnectionEvent, ConnectionState}> */
    public static function forbidden(): iterable
    {
        $pairs = [
            [[], [ConnectionEvent::SocketReady, ConnectionEvent::ConnectFailed, ConnectionEvent::Sent, ConnectionEvent::Replied, ConnectionEvent::HandshakeDone, ConnectionEvent::Failed, ConnectionEvent::ProcessChanged], ConnectionState::Closed],
            [self::CONNECTING, [ConnectionEvent::Open, ConnectionEvent::Sent, ConnectionEvent::Failed, ConnectionEvent::ProcessChanged], ConnectionState::Connecting],
            [self::HANDSHAKING, [ConnectionEvent::Replied, ConnectionEvent::Open, ConnectionEvent::Reuse], ConnectionState::Handshaking],
            [[...self::HANDSHAKING, ConnectionEvent::Sent], [ConnectionEvent::HandshakeDone], ConnectionState::Handshaking],
            [self::READY, [ConnectionEvent::Replied, ConnectionEvent::Open, ConnectionEvent::Unsubscribe, ConnectionEvent::HandshakeDone], ConnectionState::Ready],
            [self::BUSY_TWO, [ConnectionEvent::Reuse, ConnectionEvent::Subscribe, ConnectionEvent::HandshakeDone, ConnectionEvent::Open], ConnectionState::Busy],
            [self::SUBSCRIBED, [ConnectionEvent::Sent, ConnectionEvent::Replied, ConnectionEvent::Subscribe], ConnectionState::Subscribed],
            [self::POISONED, [ConnectionEvent::Sent, ConnectionEvent::Replied, ConnectionEvent::Failed, ConnectionEvent::ProcessChanged, ConnectionEvent::Open], ConnectionState::Poisoned],
            [self::ABANDONED, [ConnectionEvent::Sent, ConnectionEvent::Open, ConnectionEvent::Failed, ConnectionEvent::ProcessChanged], ConnectionState::Abandoned],
        ];

        foreach ($pairs as [$path, $events, $state]) {
            foreach ($events as $event) {
                yield $state->name . ' (' . count($path) . ' events), ' . $event->name => [$path, $event, $state];
            }
        }
    }

    /** @param list<ConnectionEvent> $path */
    #[Test]
    #[DataProvider('forbidden')]
    public function refusesEveryPairTheTableDoesNotList(array $path, ConnectionEvent $event, ConnectionState $state): void
    {
        $from = self::reach($path);

        try {
            $from->after($event);
            self::fail($state->name . ' took ' . $event->name);
        } catch (IllegalConnectionStateException $e) {
            self::assertSame(RedisCode::IllegalConnectionState, $e->errorCode);
            self::assertSame($state, $e->state);
            self::assertSame($event, $e->event);
            self::assertSame($state, $from->state, 'the value is unchanged');
        }
    }

    #[Test]
    public function startsClosedWithNoReplyDue(): void
    {
        $closed = Lifecycle::closed();

        self::assertSame(ConnectionState::Closed, $closed->state);
        self::assertSame(0, $closed->pending);
    }

    /** @param list<ConnectionEvent> $path */
    private static function reach(array $path): Lifecycle
    {
        return array_reduce($path, static fn(Lifecycle $lifecycle, ConnectionEvent $event): Lifecycle => $lifecycle->after($event), Lifecycle::closed());
    }
}
