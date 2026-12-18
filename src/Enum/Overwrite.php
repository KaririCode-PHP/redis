<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Whether a command that writes to a key may replace one that exists
 * (`REPLACE`): `COPY` and `RESTORE` leave an existing destination alone
 * unless told `Yes` (ADR-026, which prefers a named value to a boolean
 * flag).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->copy('template', 'draft:7', overwrite: Overwrite::Yes)`
 * replaces any `draft:7`.
 *
 * References: redis.io "COPY" (REPLACE); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum Overwrite
{
    case Yes;
    case No;
}
