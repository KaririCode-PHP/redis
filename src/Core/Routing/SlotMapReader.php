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
 * is its primary.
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
 * References: ADR-011; SPEC-001 §7.3; redis.io `CLUSTER SHARDS`, `CLUSTER
 * SLOTS`; Redis 8.12.2 and Valkey 9.2.2 `src/commands/cluster-shards.json`.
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
        foreach (array_map(fn(mixed $shard): Map => $this->fields(command: 'CLUSTER SHARDS', value: $shard), $this->list(command: 'CLUSTER SHARDS', value: $value)) as $shard) {
            foreach ($this->shardRanges($shard) as $range) {
                $ranges[] = $range;
            }
        }

        return SlotMap::of($ranges);
    }

    /**
     * The map a `CLUSTER SLOTS` reply describes: each entry is a range, its
     * primary and its replicas, each node its host, port and ID first.
     *
     * @throws UnexpectedReplyException
     */
    public function slots(mixed $value): SlotMap
    {
        return SlotMap::of(array_map(fn(mixed $entry): SlotRange => $this->slotRange($this->list(command: 'CLUSTER SLOTS', value: $entry)), $this->list(command: 'CLUSTER SLOTS', value: $value)));
    }

    /**
     * @return list<SlotRange>
     *
     * @throws UnexpectedReplyException
     */
    private function shardRanges(Map $shard): array
    {
        [$primary, $replicas] = $this->shardNodes($shard);
        $slots = $this->list(command: 'CLUSTER SHARDS', value: $shard->get('slots'));
        $ranges = [];
        for ($index = 0; $primary !== null && $index + 1 < count($slots); $index += 2) {
            [$start, $end] = $this->bounds(command: 'CLUSTER SHARDS', start: $slots[$index], end: $slots[$index + 1]);
            $ranges[] = new SlotRange(start: $start, end: $end, primary: $primary, replicas: $replicas);
        }

        return $ranges;
    }

    /**
     * The primary of a shard, the first `online` one when it names two, and
     * its `online` replicas.
     *
     * @return array{Endpoint|null, list<Endpoint>}
     *
     * @throws UnexpectedReplyException
     */
    private function shardNodes(Map $shard): array
    {
        $online = [];
        $others = [];
        $replicas = [];
        foreach (array_map(fn(mixed $node): Map => $this->fields(command: 'CLUSTER SHARDS', value: $node), $this->list(command: 'CLUSTER SHARDS', value: $shard->get('nodes'))) as $node) {
            $endpoint = $this->endpoint(
                command: 'CLUSTER SHARDS',
                host: $node->get('endpoint') ?? $node->get('ip'),
                port: $this->tls && is_int($node->get('tls-port')) ? $node->get('tls-port') : $node->get('port'),
            );
            $isOnline = $node->get('health') === 'online';
            match (true) {
                $node->get('role') === 'master' && $isOnline => $online[] = $endpoint,
                $node->get('role') === 'master' => $others[] = $endpoint,
                $isOnline => $replicas[] = $endpoint,
                default => null,
            };
        }

        return [$online[0] ?? $others[0] ?? null, $replicas];
    }

    /**
     * @param list<mixed> $entry
     *
     * @throws UnexpectedReplyException
     */
    private function slotRange(array $entry): SlotRange
    {
        $nodes = array_map(fn(mixed $node): Endpoint => $this->slotNode($this->list(command: 'CLUSTER SLOTS', value: $node)), array_slice(array: $entry, offset: 2));
        $primary = array_shift($nodes) ?? $this->unreadable('CLUSTER SLOTS');

        [$start, $end] = $this->bounds(command: 'CLUSTER SLOTS', start: $entry[0] ?? null, end: $entry[1] ?? null);

        return new SlotRange(start: $start, end: $end, primary: $primary, replicas: $nodes);
    }

    /**
     * @param list<mixed> $node
     *
     * @throws UnexpectedReplyException
     */
    private function slotNode(array $node): Endpoint
    {
        return $this->endpoint(command: 'CLUSTER SLOTS', host: $node[0] ?? null, port: $node[1] ?? null);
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
