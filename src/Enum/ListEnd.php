<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * An end of a list: its head (`LEFT`) or its tail (`RIGHT`), where `LMOVE`,
 * `LMPOP` and `LREM` take or remove elements (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->lmpop(['jobs'], ListEnd::Right, 10)` pops up to ten
 * elements from the tail.
 *
 * References: redis.io "LMOVE", "LMPOP", "LREM"; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum ListEnd
{
    case Left;
    case Right;
}
