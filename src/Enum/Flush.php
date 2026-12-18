<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * How `FLUSHDB` and `FLUSHALL` free the memory of the keys they delete:
 * before replying (`SYNC`) or in the background (`ASYNC`); without either,
 * the server's `lazyfree-lazy-user-flush` decides (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->flushDb(Flush::Async)` replies at once and frees the
 * memory afterwards.
 *
 * References: redis.io "FLUSHDB", "FLUSHALL" (ASYNC, SYNC); ADR-026;
 * SPEC-001 §8.1.
 *
 * @api
 */
enum Flush
{
    case Sync;
    case Async;
}
