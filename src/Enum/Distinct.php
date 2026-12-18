<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Whether a random pick of several elements may repeat one: `HRANDFIELD`,
 * `SRANDMEMBER` and `ZRANDMEMBER` take a positive count for distinct
 * elements and a negative one for picks that may repeat, which this names
 * instead of a sign (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example: `$client->hrandFields('user:7', 5, Distinct::No)` sends
 * `HRANDFIELD user:7 -5`: five picks, a field possibly more than once.
 *
 * References: redis.io "HRANDFIELD", "SRANDMEMBER", "ZRANDMEMBER";
 * ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum Distinct
{
    case Yes;
    case No;
}
