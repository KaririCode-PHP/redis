<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4702: no seed and no node the client knew answered `CLUSTER SHARDS`
 * or `CLUSTER SLOTS` (SPEC-001 §7.3), so it has no slot map to route by.
 *
 * The nodes may answer a later call, and nothing of the caller's was
 * sent: the Runtime family (ADR-027), which the retries of §8.5 may
 * repeat.
 *
 * Preconditions: built only through the named constructor, after the last
 * node failed; the diagnostics name the nodes tried and carry the system's
 * words of the last failure.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $client->get('cart:42');
 *     } catch (TopologyUnavailableException $e) {
 *         $e->diagnostics->node; // '10.0.0.1:7000,10.0.0.2:7000'
 *     }
 *
 * References: ADR-011; ADR-027; SPEC-001 §7.3, §9.1.
 *
 * @api
 */
final class TopologyUnavailableException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the last node it asked. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::TopologyUnavailable, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function noNodeAnswered(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'No seed or known node of the cluster answered: the client has no slot map.');
    }
}
