<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * What `HEXPIRE` and its kin did to one hash field, without the reply's
 * integer codes (ADR-014): the field or the key does not exist, the
 * condition was not met, the expiry was set, or the field was deleted
 * because its time had passed (0 seconds, or a moment gone by).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->hexpire('session:7', 60, ['token'])` gives
 * `[ExpiryOutcome::Set]` when the field exists.
 *
 * References: redis.io "HEXPIRE" (-2, 0, 1, 2); valkey.io "HEXPIRE";
 * ADR-014; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum ExpiryOutcome
{
    case Missing;
    case ConditionNotMet;
    case Set;
    case Deleted;
}
