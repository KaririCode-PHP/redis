<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

use KaririCode\Redis\Enum\ConnectionEvent;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Exception\IllegalConnectionStateException;

/**
 * The state machine of SPEC-001 §6.1 as a value: a connection's state and
 * the replies still due. `after()` is the transition function, pure, and a
 * transition the table does not list is a defect of the client, RD_4628,
 * never a fault of the server. Each command written is one `Sent` and each
 * reply read one `Replied`, so `Ready` never has a reply due, and a reply
 * cannot be read for the wrong command (ADR-008).
 *
 * Preconditions: none; it starts `Closed` with no reply due.
 *
 * Thread-safety: immutable; each transition returns a new value.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Connection\Lifecycle;
 * use KaririCode\Redis\Enum\ConnectionEvent;
 * use KaririCode\Redis\Enum\ConnectionState;
 *
 * $busy = Lifecycle::closed()
 *     ->after(ConnectionEvent::Open)
 *     ->after(ConnectionEvent::SocketReady)
 *     ->after(ConnectionEvent::HandshakeDone)
 *     ->after(ConnectionEvent::Sent);
 * assert($busy->state === ConnectionState::Busy && $busy->pending === 1);
 * assert($busy->after(ConnectionEvent::Replied)->state === ConnectionState::Ready);
 * ```
 *
 * References: ADR-008; SPEC-001 §6.1, §6.2; KaririCode Spec §8.5
 * (guarded transitions).
 *
 * @internal
 */
final readonly class Lifecycle
{
    /** @param int $pending the replies still due, never negative */
    private function __construct(
        public ConnectionState $state,
        public int $pending,
    ) {}

    public static function closed(): self
    {
        return new self(state: ConnectionState::Closed, pending: 0);
    }

    /**
     * The state after $event; replies due are counted by `Sent` and
     * `Replied`, and dropped by every other event.
     *
     * @throws IllegalConnectionStateException when SPEC-001 §6.1 has no such transition from this state
     */
    public function after(ConnectionEvent $event): self
    {
        $state = $this->target($event);
        if ($state === null) {
            throw IllegalConnectionStateException::forbidden($this->state, $event);
        }

        return new self(state: $state, pending: match ($event) {
            ConnectionEvent::Sent => $this->pending + 1,
            ConnectionEvent::Replied => $this->pending - 1,
            default => 0,
        });
    }

    /** The table of SPEC-001 §6.1: the state $event leads to, or null when it is not allowed. */
    private function target(ConnectionEvent $event): ?ConnectionState
    {
        if ($event === ConnectionEvent::Close) {
            return ConnectionState::Closed;
        }

        return match ([$this->state, $event]) {
            [ConnectionState::Closed, ConnectionEvent::Open] => ConnectionState::Connecting,
            [ConnectionState::Connecting, ConnectionEvent::SocketReady] => ConnectionState::Handshaking,
            [ConnectionState::Connecting, ConnectionEvent::ConnectFailed] => ConnectionState::Closed,
            [ConnectionState::Handshaking, ConnectionEvent::Sent] => ConnectionState::Handshaking,
            [ConnectionState::Handshaking, ConnectionEvent::Replied] => $this->pending > 0 ? ConnectionState::Handshaking : null,
            [ConnectionState::Handshaking, ConnectionEvent::HandshakeDone] => $this->pending === 0 ? ConnectionState::Ready : null,
            [ConnectionState::Ready, ConnectionEvent::Sent],
            [ConnectionState::Busy, ConnectionEvent::Sent] => ConnectionState::Busy,
            [ConnectionState::Busy, ConnectionEvent::Replied] => $this->pending > 1 ? ConnectionState::Busy : ConnectionState::Ready,
            [ConnectionState::Ready, ConnectionEvent::Reuse] => ConnectionState::Handshaking,
            [ConnectionState::Ready, ConnectionEvent::Subscribe] => ConnectionState::Subscribed,
            [ConnectionState::Subscribed, ConnectionEvent::Unsubscribe] => ConnectionState::Ready,
            [ConnectionState::Handshaking, ConnectionEvent::Failed],
            [ConnectionState::Ready, ConnectionEvent::Failed],
            [ConnectionState::Busy, ConnectionEvent::Failed],
            [ConnectionState::Subscribed, ConnectionEvent::Failed] => ConnectionState::Poisoned,
            [ConnectionState::Handshaking, ConnectionEvent::ProcessChanged],
            [ConnectionState::Ready, ConnectionEvent::ProcessChanged],
            [ConnectionState::Busy, ConnectionEvent::ProcessChanged],
            [ConnectionState::Subscribed, ConnectionEvent::ProcessChanged] => ConnectionState::Abandoned,
            default => null,
        };
    }
}
