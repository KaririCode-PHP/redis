<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Whether one call may run twice without harm, as its caller declares it
 * (ADR-012). The client repeats a call whose fate is unknown (the command
 * left and no reply came) only when its command only reads, by the
 * catalog's flags, or the call says `Yes`: a `SET` of a fixed value may run
 * twice, an `INCR` may not. `No` leaves the decision to the catalog.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->execute(Command::of('SET', 'flag', 'on'), idempotent:
 * Idempotent::Yes)` is sent again after a lost reply, within the deadline.
 *
 * References: ADR-012; SPEC-001 §8.1, §8.5.
 *
 * @api
 */
enum Idempotent
{
    case Yes;
    case No;
}
