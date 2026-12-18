<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * The end of a sorted set a pop takes from: the lowest scores (`MIN`) or
 * the highest (`MAX`) (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->zmpop(['tasks'], ScoreEnd::Lowest, 5)` takes the five
 * lowest scores.
 *
 * References: redis.io "ZMPOP", "BZMPOP" (MIN, MAX); ADR-026; SPEC-001
 * §8.1.
 *
 * @api
 */
enum ScoreEnd
{
    case Lowest;
    case Highest;
}
