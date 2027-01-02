<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * What a connection expects of its node, or tells it, at the end of the
 * handshake (SPEC-001 §4.5): nothing for `Any`, the one node of a
 * configuration or a primary of a slot map, which redirects what it does
 * not serve; `Primary` and `Replica`, which a Sentinel named, must answer
 * `ROLE` as one (§7.2); `ClusterReplica` gets `READONLY`, after which a
 * replica of a cluster answers reads instead of redirecting them (§7.3).
 *
 * A connection to a replica takes only the commands the catalog knows as
 * reads (ADR-013).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\NodeRole;
 *
 * assert(NodeRole::ClusterReplica->isReplica() && NodeRole::Replica->isReplica());
 * assert(!NodeRole::Any->isReplica() && !NodeRole::Primary->isReplica());
 * ```
 *
 * References: ADR-010; ADR-013; SPEC-001 §4.5, §7.2, §7.3; redis.io
 * "ROLE", "READONLY".
 *
 * @internal
 */
enum NodeRole
{
    case Any;
    case Primary;
    case Replica;
    case ClusterReplica;

    /** Whether the node is a replica, which takes no write. */
    public function isReplica(): bool
    {
        return $this === self::Replica || $this === self::ClusterReplica;
    }
}
