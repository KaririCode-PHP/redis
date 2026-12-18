<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * The step of an exchange with a server in which a failure happened
 * (SPEC-001 §9.3): opening the socket and TLS, the handshake's round trip,
 * writing a command, or waiting for its reply.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$e->diagnostics->phase === Phase::Read`.
 *
 * References: ADR-007; SPEC-001 §9.3.
 *
 * @api
 */
enum Phase
{
    case Connect;
    case Handshake;
    case Write;
    case Read;
}
