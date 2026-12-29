<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Core\Catalog\HashSlot;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Reply\Map;

/**
 * Reads the slot map from `CLUSTER SHARDS` (7.0 and later) or `CLUSTER
 * SLOTS` (before), in RESP3 or RESP2 (SPEC-001 §7.3). A node's address is
 * its preferred endpoint, or its IP; an empty or unknown one (`?`, null)
 * is the host of the node that answered. Under TLS a node's `tls-port`
 * comes first. A replica that is not `online` is left out. A primary is
 * kept whatever its health, since it owns its slots until a replica takes
 * them; when a shard names two, after a failover, the first `online` one
 * is its primary. A node's availability zone is read when it tells one
 * (Valkey 9.1 and later).
 *
 * Preconditions: $answered is the node that sent the reply.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Routing\SlotMapReader;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $reader = new SlotMapReader(Endpoint::tcp('10.0.0.1', 7000), tls: false);
 * $map = $reader->slots([[0, 16383, ['', 7000, 'a1'], ['10.0.0.2', 7000, 'b2']]]);
 * assert($map->rangeOf(42)?->primary->label() === '10.0.0.1:7000');
 * assert($map->rangeOf(42)?->replicas[0]->label() === '10.0.0.2:7000');
 * ```
 *
 * References: ADR-011; ADR-013; SPEC-001 §7.3; redis.io `CLUSTER SHARDS`,
 * `CLUSTER SLOTS`; Redis 8.12.2 and Valkey 9.2.2
 * `src/commands/cluster-shards.json`.
 *
 * @internal
 */
final readonly class SlotMapReader
{
    public function __construct(
        private Endpoint $answered,
        private bool $tls,
    ) {}

    /**
     * The map a `CLUSTER SHARDS` reply describes.
     *
     * @throws UnexpectedReplyException
     */
    public function shards(mixed $value): SlotMap
    {
        $ranges = [];
        $known = [];
        foreach (array_map(fn(mixed $shard): Map => $this->fields(command: 'CLUSTER SHARDS', value: $shard), $this->list(command: 'CLUSTER SHARDS', value: $value)) as $shard) {
            $nodes = array_map($this->shardNode(...), $this->list(command: 'CLUSTER SHARDS', value: $shard->get('nodes')));
            $slots = $this->list(command: 'CLUSTER SHARDS', value: $shard->get('slots'));
            for ($index = 0; $index + 1 < count($slots); $index += 2) {
                $ranges[] = $this->range(command: 'CLUSTER SHARDS', start: $slots[$index], end: $slots[$index + 1], nodes: $nodes);
            }

            $known[] = $nodes;
        }

        return SlotMap::of(array_values(array_filter($ranges)), self::zones(array_merge(...$known)));
    }

    /**
     * The map a `CLUSTER SLOTS` reply describes: each entry is a range, its
     * primary and its replicas, each node its host, port, ID and metadata.
     *
     * @throws UnexpectedReplyException
     */
    public function slots(mixed $value): SlotMap
    {
        $ranges = [];
        $known = [];
        foreach (array_map(fn(mixed $entry): array => $this->list(command: 'CLUSTER SLOTS', value: $entry), $this->list(command: 'CLUSTER SLOTS', value: $value)) as $entry) {
            $nodes = array_slice(array: $entry, offset: 2);
            $nodes = array_map(fn(mixed $node, int $position): ClusterNode => $this->slotNode($node, isPrimary: $position === 0), $nodes, array_keys($nodes));
            $ranges[] = $this->range(command: 'CLUSTER SLOTS', start: $entry[0] ?? null, end: $entry[1] ?? null, nodes: $nodes) ?? $this->unreadable('CLUSTER SLOTS');
            $known[] = $nodes;
        }

        return SlotMap::of($ranges, self::zones(array_merge(...$known)));
    }

    /**
     * A run of slots with its nodes: the primary, the first `online` one
     * when there are two, and the `online` replicas. Null without a
     * primary, since nobody serves the slots then.
     *
     * @param list<ClusterNode> $nodes
     *
     * @throws UnexpectedReplyException
     */
    private function range(string $command, mixed $start, mixed $end, array $nodes): ?SlotRange
    {
        $primaries = array_filter($nodes, static fn(ClusterNode $node): bool => $node->isPrimary);
        $primary = [...array_filter($primaries, static fn(ClusterNode $node): bool => $node->isOnline), ...$primaries][0] ?? null;
        if ($primary === null) {
            return null;
        }

        [$first, $last] = $this->bounds(command: $command, start: $start, end: $end);
        $replicas = array_filter($nodes, static fn(ClusterNode $node): bool => !$node->isPrimary && $node->isOnline);

        return new SlotRange(start: $first, end: $last, primary: $primary->endpoint, replicas: array_values(array_map(static fn(ClusterNode $node): Endpoint => $node->endpoint, $replicas)));
    }

    /**
     * A node of `CLUSTER SHARDS`.
     *
     * @throws UnexpectedReplyException
     */
    private function shardNode(mixed $value): ClusterNode
    {
        $node = $this->fields(command: 'CLUSTER SHARDS', value: $value);

        return new ClusterNode(
            endpoint: $this->endpoint(
                command: 'CLUSTER SHARDS',
                host: $node->get('endpoint') ?? $node->get('ip'),
                port: $this->tls && is_int($node->get('tls-port')) ? $node->get('tls-port') : $node->get('port'),
            ),
            isPrimary: $node->get('role') === 'master',
            isOnline: $node->get('health') === 'online',
            zone: self::zone($node->get('availability-zone')),
        );
    }

    /**
     * A node of `CLUSTER SLOTS`, which lists only healthy replicas.
     *
     * @throws UnexpectedReplyException
     */
    private function slotNode(mixed $value, bool $isPrimary): ClusterNode
    {
        $node = $this->list(command: 'CLUSTER SLOTS', value: $value);

        return new ClusterNode(
            endpoint: $this->endpoint(command: 'CLUSTER SLOTS', host: $node[0] ?? null, port: $node[1] ?? null),
            isPrimary: $isPrimary,
            isOnline: true,
            zone: self::zone($this->fields(command: 'CLUSTER SLOTS', value: $node[3] ?? [])->get('availability-zone')),
        );
    }

    /** The availability zone a node tells; empty when it tells none. */
    private static function zone(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * The zone of each node that tells one, by its label.
     *
     * @param list<ClusterNode> $nodes
     *
     * @return array<string, string>
     */
    private static function zones(array $nodes): array
    {
        $zones = [];
        foreach ($nodes as $node) {
            if ($node->zone !== '') {
                $zones[$node->endpoint->label()] = $node->zone;
            }
        }

        return $zones;
    }

    /**
     * The first and last slot of a range, each a slot and in order.
     *
     * @return array{int, int}
     *
     * @throws UnexpectedReplyException
     */
    private function bounds(string $command, mixed $start, mixed $end): array
    {
        if (!is_int($start) || !is_int($end) || $start < 0 || $start > $end || $end >= HashSlot::COUNT) {
            $this->unreadable($command);
        }

        return [$start, $end];
    }

    /**
     * A node's address; an empty or unknown host (`?`, null) is the host of
     * the node that answered.
     *
     * @throws UnexpectedReplyException
     */
    private function endpoint(string $command, mixed $host, mixed $port): Endpoint
    {
        if ($host === null || $host === '' || $host === '?') {
            return $this->endpoint(command: $command, host: $this->answered->host, port: $port);
        }

        if (!is_string($host) || !is_int($port) || !Endpoint::isTcpAddress($host, $port)) {
            $this->unreadable($command);
        }

        return Endpoint::tcp($host, $port);
    }

    /**
     * The fields of a RESP3 map, or of RESP2's flat list of names and values.
     *
     * @throws UnexpectedReplyException
     */
    private function fields(string $command, mixed $value): Map
    {
        if ($value instanceof Map) {
            return $value;
        }

        $flat = $this->list($command, $value);

        return count($flat) % 2 === 0 ? Map::fromPairs($flat) : $this->unreadable($command);
    }

    /**
     * @return list<mixed>
     *
     * @throws UnexpectedReplyException
     */
    private function list(string $command, mixed $value): array
    {
        return is_array($value) ? array_values($value) : $this->unreadable($command);
    }

    /** @throws UnexpectedReplyException */
    private function unreadable(string $command): never
    {
        throw UnexpectedReplyException::ofAnotherShape(new Diagnostics(node: $this->answered->label(), phase: Phase::Read, execution: Execution::Executed, command: $command));
    }
}
