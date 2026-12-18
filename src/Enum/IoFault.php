<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Why a transport could not open, write or read (ADR-003): the facts the
 * connection turns into exceptions, with the phase, the budget and the
 * command it alone knows (SPEC-001 §9.1). `Refused` covers a refused TCP
 * connection, an unreachable host and a missing socket path; `Closed` is
 * an end of file, which PHP's stream layer also reports for a reset seen
 * while reading; `Reset` is a reset or a broken pipe while writing.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `new IoFailure(fault: IoFault::TimedOut)`.
 *
 * References: ADR-003; ADR-008; SPEC-001 §9.1.
 *
 * @api
 */
enum IoFault
{
    case Refused;
    case Unresolved;
    case TimedOut;
    case TlsFailed;
    case Closed;
    case Reset;
}
