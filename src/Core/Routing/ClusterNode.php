<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\ValueObject\Endpoint;

/**
 * What a node of a cluster is, as another node tells it (SPEC-001 §7.3):
 * its address, whether it is a primary, whether it is healthy, and its
 * availability zone, empty when none is told.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Routing\ClusterNode;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $node = new ClusterNode(endpoint: Endpoint::tcp('10.0.0.4', 7003), isPrimary: false, isOnline: true, zone: 'zone-a');
 * assert(!$node->isPrimary && $node->isOnline && $node->zone === 'zone-a');
 * ```
 *
 * References: ADR-011; ADR-013; SPEC-001 §7.3.
 *
 * @internal
 */
final readonly class ClusterNode
{
    public function __construct(
        public Endpoint $endpoint,
        public bool $isPrimary,
        public bool $isOnline,
        public string $zone = '',
    ) {}
}
