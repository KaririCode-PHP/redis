<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4701: no node of the cluster serves the slot of the command's keys,
 * even after the client read the slot map again (SPEC-001 §7.3).
 *
 * The cluster is missing slots, as while a node that owned them is down
 * and no replica took over: the Runtime family (ADR-027).
 *
 * Preconditions: built only through the named constructor, after one
 * refresh of the slot map.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $client->get('cart:42');
 *     } catch (SlotUnassignedException $e) {
 *         $e->diagnostics->node; // the seeds the client knows
 *     }
 *
 * References: ADR-011; ADR-027; SPEC-001 §7.3, §9.1; redis.io "Redis
 * cluster specification".
 *
 * @api
 */
final class SlotUnassignedException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew when it gave up: the cluster, the command and the attempt. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::SlotUnassigned, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function afterRefresh(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'No node serves the slot of the keys, even after the slot map was read again: the cluster is missing slots.');
    }
}
