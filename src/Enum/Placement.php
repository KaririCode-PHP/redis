<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Where `LINSERT` puts an element: before or after the pivot (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->linsert('steps', Placement::Before, 'ship', 'test')`.
 *
 * References: redis.io "LINSERT" (BEFORE, AFTER); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum Placement
{
    case Before;
    case After;
}
