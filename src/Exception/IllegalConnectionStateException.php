<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;
use KaririCode\Redis\Enum\ConnectionEvent;
use KaririCode\Redis\Enum\ConnectionState;

/**
 * RD_4628: the client asked a connection for a transition that its state
 * forbids (SPEC-001 §6.1), such as reading a reply that is not due or
 * writing to a poisoned connection. The state machine is internal, so this
 * is a defect of the client, never of the server or of the caller's data:
 * the Configuration family, which only a change of code fixes (ADR-027).
 *
 * Preconditions: built only through the named constructor, at the line
 * that found the fault.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\IllegalConnectionStateException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\ConnectionState;
 * use KaririCode\Redis\Enum\ConnectionEvent;
 *
 * $error = IllegalConnectionStateException::forbidden(ConnectionState::Ready, ConnectionEvent::Replied);
 * assert($error->errorCode === RedisCode::IllegalConnectionState);
 * assert($error->state === ConnectionState::Ready && $error->event === ConnectionEvent::Replied);
 * ```
 *
 * References: ADR-008; ADR-027; SPEC-001 §6.1, §9.1.
 *
 * @api
 */
final class IllegalConnectionStateException extends ConfigurationFailure implements RedisException
{
    /** The state the connection was in. */
    public readonly ConnectionState $state;

    /** The event it could not take. */
    public readonly ConnectionEvent $event;

    private function __construct(ConnectionState $state, ConnectionEvent $event, string $rule)
    {
        parent::__construct(errorCode: RedisCode::IllegalConnectionState, message: $rule);
        $this->state = $state;
        $this->event = $event;
    }

    public static function forbidden(ConnectionState $state, ConnectionEvent $event): self
    {
        return new self(
            state: $state,
            event: $event,
            rule: 'A connection in the state ' . self::quote($state->name) . ' cannot take the event ' . self::quote($event->name)
                . ' (SPEC-001 §6.1). This is a defect of the client: please report it with the stack trace.',
        );
    }
}
