<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Where a connection stands in its lifecycle (SPEC-001 §6.1, ADR-008).
 * `Busy` has replies still due; `Poisoned` failed with a reply in doubt and
 * can only be closed; `Abandoned` was inherited across `fork()` and is
 * dropped without a byte written or read, because the parent process still
 * owns its socket.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\ConnectionState;
 * use KaririCode\Redis\Core\Connection\Lifecycle;
 * use KaririCode\Redis\Enum\ConnectionEvent;
 *
 * // The internal lifecycle below illustrates the state, not a consumer extension point.
 * $state = Lifecycle::closed()->after(ConnectionEvent::Open)->after(ConnectionEvent::SocketReady)->after(ConnectionEvent::HandshakeDone);
 * assert($state->state === ConnectionState::Ready && $state->pending === 0);
 * ```
 *
 * References: ADR-008; SPEC-001 §6.1.
 *
 * @api
 */
enum ConnectionState
{
    case Closed;
    case Connecting;
    case Handshaking;
    case Ready;
    case Busy;
    case Subscribed;
    case Poisoned;
    case Abandoned;
}
