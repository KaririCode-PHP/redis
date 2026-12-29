<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * What happened to a connection: the input of its state machine, one case
 * per event of SPEC-001 §6.1. `Sent` is one command written and `Replied`
 * one reply read, so the replies still due are always the commands written
 * minus the replies read. `Failed` is a timeout, a reset, an end of file, a
 * protocol error or an error reply to the handshake.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\ConnectionEvent;
 * use KaririCode\Redis\Core\Connection\Lifecycle;
 * use KaririCode\Redis\Enum\ConnectionState;
 *
 * // Inspect the internal transition without opening a connection.
 * $state = Lifecycle::closed()->after(ConnectionEvent::Open);
 * assert($state->state === ConnectionState::Connecting);
 * assert($state->after(ConnectionEvent::ConnectFailed)->state === ConnectionState::Closed);
 * ```
 *
 * References: ADR-008; SPEC-001 §6.1, §6.2.
 *
 * @api
 */
enum ConnectionEvent
{
    case Open;
    case SocketReady;
    case ConnectFailed;
    case Sent;
    case Replied;
    case HandshakeDone;
    case Reuse;
    case Subscribe;
    case Unsubscribe;
    case Failed;
    case ProcessChanged;
    case Close;
}
