<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * The order a range of a sorted set comes in: from the lowest score up, or
 * from the highest down (`REV`) (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->zrange('board', 0, 9, Order::Descending)` gives the top
 * ten.
 *
 * References: redis.io "ZRANGE" (REV); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum Order
{
    case Ascending;
    case Descending;
}
