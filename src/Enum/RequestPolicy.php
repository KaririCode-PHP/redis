<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Where a command runs in a cluster when the default rule (keyless to any
 * shard, keyed to the slot's shard) does not apply, from the command's
 * `request_policy` tip.
 *
 * Preconditions: values are the official tip values. Backed by them
 * (ARFA 1.3 E-003): the catalog maps the `request_policy:` tips with
 * `from()`.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\RequestPolicy;
 *
 * assert(RequestPolicy::from('multi_shard') === RequestPolicy::MultiShard);
 * assert(RequestPolicy::tryFrom('unknown') === null);
 * ```
 *
 * References: redis.io "Command tips" (request_policy); ADR-011.
 *
 * @api
 */
enum RequestPolicy: string
{
    case AllNodes = 'all_nodes';
    case AllShards = 'all_shards';
    case MultiShard = 'multi_shard';
    case Special = 'special';
}
