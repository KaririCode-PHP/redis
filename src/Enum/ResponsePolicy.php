<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * How the replies of several shards combine into one, from the command's
 * `response_policy` tip.
 *
 * Preconditions: values are the official tip values; `agg_logical_or` and
 * `agg_max` are defined by the documentation although no command of the
 * pinned sources uses them yet. Backed by the tip values (ARFA 1.3 E-003):
 * the catalog maps the `response_policy:` tips with `from()`.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\ResponsePolicy;
 *
 * assert(ResponsePolicy::from('agg_sum') === ResponsePolicy::AggregateSum);
 * assert(ResponsePolicy::tryFrom('unknown') === null);
 * ```
 *
 * References: redis.io "Command tips" (response_policy); ADR-011.
 *
 * @api
 */
enum ResponsePolicy: string
{
    case OneSucceeded = 'one_succeeded';
    case AllSucceeded = 'all_succeeded';
    case AggregateLogicalAnd = 'agg_logical_and';
    case AggregateLogicalOr = 'agg_logical_or';
    case AggregateMin = 'agg_min';
    case AggregateMax = 'agg_max';
    case AggregateSum = 'agg_sum';
    case Special = 'special';
}
