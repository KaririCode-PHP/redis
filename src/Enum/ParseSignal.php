<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * What a parsing step produced when it did not produce a value: the buffer
 * ends inside a frame, or an aggregate (or an attribute) was opened and its
 * elements come next. No RESP value can be one of these cases, so a step's
 * result is never ambiguous.
 *
 * Preconditions: none.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$step === ParseSignal::NeedMore`.
 *
 * References: ADR-005.
 *
 * @internal
 */
enum ParseSignal
{
    case NeedMore;
    case Opened;
}
