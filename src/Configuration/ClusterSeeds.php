<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\ValueObject\Endpoint;

/**
 * An endpoint that is a Redis Cluster, named by some of its nodes (SPEC-001
 * §7.3): the client reads the slot map from the first seed that answers,
 * tried in random order, and from then on from any node it knows.
 *
 * Preconditions: at least one seed. One seed is enough; more keep the
 * client starting while a node is down.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; nothing is connected here.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Configuration\ClusterSeeds;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $seeds = new ClusterSeeds([Endpoint::tcp('10.0.0.1', 7000), Endpoint::tcp('10.0.0.2', 7000)]);
 * $config = new ClientConfig(endpoint: $seeds);
 *
 * assert($seeds->label() === '10.0.0.1:7000,10.0.0.2:7000');
 * assert(ClientConfig::fromDsn('redis+cluster://10.0.0.1:7000,10.0.0.2:7000')->endpoint == $seeds);
 * ```
 *
 * References: ADR-010; ADR-011; SPEC-001 §7.3, §10.1, §10.2.
 *
 * @api
 */
final readonly class ClusterSeeds
{
    /**
     * @param list<Endpoint> $seeds nodes of the cluster: at least one
     *
     * @throws InvalidOptionException when no seed is named
     */
    public function __construct(
        public array $seeds,
    ) {
        if ($seeds === []) {
            throw InvalidOptionException::noSeed();
        }
    }

    /** The cluster as diagnostics name it: its seeds, as a cluster DSN writes them. */
    public function label(): string
    {
        return implode(',', array_map(static fn(Endpoint $seed): string => $seed->label(), $this->seeds));
    }
}
