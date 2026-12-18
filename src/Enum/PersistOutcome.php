<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * What `HPERSIST` did to one hash field, without the reply's integer codes
 * (ADR-014): the field or the key does not exist, the field had no expiry,
 * or its expiry was removed.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->hpersist('session:7', 'token')` gives
 * `[PersistOutcome::Removed]` when the field was expiring.
 *
 * References: redis.io "HPERSIST" (-2, -1, 1); valkey.io "HPERSIST";
 * ADR-014; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum PersistOutcome
{
    case Missing;
    case NoExpiry;
    case Removed;
}
