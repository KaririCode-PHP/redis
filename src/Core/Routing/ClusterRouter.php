<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\NodeRole;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\SlotUnassignedException;
use KaririCode\Redis\Exception\TopologyUnavailableException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\ServerInfo;

/**
 * The router of a Redis Cluster (SPEC-001 §7.3, ADR-011): each command
 * goes to the primary of its keys' slot, by a slot map read with `CLUSTER
 * SHARDS` (`CLUSTER SLOTS` before 7.0) from the nodes it knows and the
 * seeds, in random order. `MOVED` gives the slot to the node it names at
 * once and reads the map again before the next attempt; a fourth `MOVED`
 * in one attempt reads it at once. `ASK` sends the command to the node it
 * names once, after `ASKING`, and changes nothing. A slot no node serves
 * reads the map again, then fails with RD_4701. The map is read again
 * after `READONLY`, `LOADING`, `MASTERDOWN`, `CLUSTERDOWN` or a failed
 * connection (§7.4), at most once per 100 ms, and a read that fails keeps
 * the map it had.
 *
 * A read goes to the node of the slot's shard that the attempt's
 * preference puts first and that opens (ReadOrder): a replica of the map,
 * on a connection of its own that sends `READONLY` in its handshake, or
 * the primary. That node answers the shard's reads until it fails or the
 * map is read again, which reads from replicas ask for every ten seconds:
 * a replica that joined, left or fell behind gives no signal of its own.
 *
 * Preconditions: ClusterDispatcher gives primary() and reader() the slot of
 * each command with keys, and the client gives each failure to failed()
 * (Router).
 *
 * Thread-safety: holds a connection per node and the map; one per process
 * and caller, as its client.
 *
 * Side effects: network I/O to the nodes.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Configuration\ClusterSeeds;
 * use KaririCode\Redis\Core\Connection\Attempt;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Routing\ClusterRouter;
 * use KaririCode\Redis\ValueObject\Deadline;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $seeds = new ClusterSeeds([Endpoint::tcp('10.0.0.1', 7000)]);
 * $shards = "*1\r\n%2\r\n+slots\r\n*2\r\n:0\r\n:16383\r\n+nodes\r\n*1\r\n%3\r\n+endpoint\r\n+10.0.0.1\r\n+port\r\n:7000\r\n+role\r\n+master\r\n";
 * $router = new ClusterRouter(new ClientConfig($seeds), static fn() => new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", $shards]));
 *
 * assert($router->primary(Deadline::in(1_000), new Attempt(), slot: 42)->node() === '10.0.0.1:7000');
 * ```
 *
 * References: ADR-010; ADR-011; ADR-013; SPEC-001 §7.3, §7.4, §8.4, §9.1
 * (RD_4700 to RD_4702, RD_4705); redis.io "Redis cluster specification",
 * `CLUSTER SHARDS`, "Scaling reads using replica nodes".
 *
 * @internal
 */
final class ClusterRouter implements Router
{
    /** The shortest time between two reads of the map (SPEC-001 §7.3). */
    private const int REFRESH_INTERVAL_NS = 100_000_000;

    /** How old the map may be for a read from a replica (ADR-013). */
    private const int TRUSTED_NS = 10_000_000_000;

    /** After this many `MOVED` in one attempt, the map is read before the next hop (SPEC-001 §7.4). */
    private const int MOVED_BEFORE_REFRESH = 3;

    /** Replies after which the map is read again: the node is no longer, or not yet, the primary (§7.4). */
    private const array REFRESHING = [ReadOnlyReplicaException::class, ServerLoadingException::class, MasterDownException::class, ClusterDownException::class];

    /** The nodes the client was given, read when the map's nodes do not answer. */
    private readonly ClusterSeeds $seeds;

    private readonly ReadOrder $order;

    private SlotMap $map;

    /** @var array<string, Connection> the connection to each node, by its label, a replica's for reads with the role before it */
    private array $connections = [];

    /** @var array<string, Endpoint> each node a connection reaches, by its label */
    private array $endpoints = [];

    /** @var array<string, Connection> the node that answers the reads of each shard, by the preference and the primary's label */
    private array $readers = [];

    /** True when the map must be read before the next attempt. */
    private bool $stale = true;

    /** When the map was last read, on the monotonic clock. */
    private int $readAt = 0;

    /** The `MOVED` the current attempt has followed. */
    private int $moved = 0;

    /**
     * @param ClientConfig $config the client's configuration: its seeds, and the options each node's connection takes
     * @param Closure(): Transport $transports makes the transport of each socket
     * @param (Closure(int, int): int)|null $random picks a whole number from its first argument to its second:
     *                                       random_int() unless a test fixes the order of the seeds and replicas
     * @param (Closure(): int)|null $clock the monotonic time in nanoseconds: hrtime(true) unless a test moves it
     *
     * @throws InvalidOptionException when the configuration names no cluster
     */
    public function __construct(
        private readonly ClientConfig $config,
        private readonly Closure $transports,
        private readonly ?Closure $random = null,
        private readonly ?Closure $clock = null,
    ) {
        $this->seeds = $config->endpoint instanceof ClusterSeeds ? $config->endpoint : throw InvalidOptionException::noSeed();
        $this->map = SlotMap::empty();
        $this->order = new ReadOrder(zone: $config->zone, nodeZones: $config->nodeZones, random: $random, clock: $clock);
    }

    /**
     * The primary of $slot, or a random primary for a command without
     * keys; the map is read first when it must be.
     *
     * @throws TopologyUnavailableException when no node answered and the client has no map
     * @throws SlotUnassignedException when no node serves the slot after the map was read again
     * @throws RedisException a node's error reply to the question
     */
    #[\Override]
    public function primary(Deadline $operation, Attempt $attempt, ?int $slot = null): Connection
    {
        return $this->connectionTo($this->range(operation: $operation, attempt: $attempt, slot: $slot)->primary);
    }

    /**
     * The node that answers the reads of $slot by the attempt's
     * preference, or those of a random shard for a read without keys. When
     * no node of the shard opens, the map is read again and its nodes are
     * asked once more.
     *
     * @throws NoReplicaAvailableException for Replica and SameZoneOnly, when no node that may answer opens
     * @throws TopologyUnavailableException when no node answered and the client has no map
     * @throws SlotUnassignedException when no node serves the slot after the map was read again
     * @throws RedisException a node's error reply, or the failure to open the last node that may answer
     */
    #[\Override]
    public function reader(Deadline $operation, Attempt $attempt, ?int $slot = null): Connection
    {
        if ($attempt->preference === ReadPreference::Primary) {
            return $this->primary(operation: $operation, attempt: $attempt, slot: $slot);
        }

        $this->stale = $this->stale || $this->now() - $this->readAt >= self::TRUSTED_NS;
        $range = $this->range(operation: $operation, attempt: $attempt, slot: $slot);
        $reader = $this->readers[self::readerOf($range, $attempt)] ?? null;
        if ($reader !== null && $reader->tidy() === ConnectionState::Ready) {
            return $reader;
        }

        $reader = $this->firstReader(range: $range, operation: $operation, attempt: $attempt);
        if (!$reader instanceof Connection && $this->refresh($operation, $attempt)) {
            $range = $this->map->rangeOf($range->start) ?? $range;
            $reader = $this->firstReader(range: $range, operation: $operation, attempt: $attempt);
        }

        return $this->readers[self::readerOf($range, $attempt)] = $reader instanceof Connection ? $reader : ReadOrder::noneOpened(last: $reader, asked: $range->primary->label(), attempt: $attempt);
    }

    /**
     * The node a `MOVED` or `ASK` names; for `MOVED`, the slot is that
     * node's from now on, and a fourth one in an attempt reads the map
     * first, so the command goes to the slot's owner by the new map. Null
     * for an error that is no redirect.
     *
     * @return array{Connection, bool}|null the connection, and whether `ASKING` goes first
     *
     * @throws RedisException when the map read again fails
     */
    public function redirected(ErrorReply $error, Connection $from, Deadline $operation, Attempt $attempt): ?array
    {
        $sender = $this->endpoints[$from->node()] ?? null;
        $redirect = $sender === null ? null : Redirect::from($error, $sender);
        if ($redirect === null) {
            return null;
        }

        if ($redirect->isAsk) {
            return [$this->connectionTo($redirect->node), true];
        }

        $this->stale = true;
        $this->map = $this->map->withOwner($redirect->slot, $redirect->node);
        if (++$this->moved > self::MOVED_BEFORE_REFRESH) {
            $this->refresh($operation, $attempt);
        }

        $range = $this->map->rangeOf($redirect->slot);

        return [$this->connectionTo($range === null ? $redirect->node : $range->primary), false];
    }

    /**
     * A connection to a node of each shard, the one reader() gives, where a
     * command of the policy `all_shards` goes (SPEC-001 §8.4). When the map
     * changes on the way, the nodes are taken again from the new one, so
     * each shard is asked once.
     *
     * @return list<Connection>
     *
     * @throws RedisException as reader()
     */
    public function shards(Deadline $operation, Attempt $attempt): array
    {
        $this->freshen($operation, $attempt);
        do {
            $map = $this->map;
            $nodes = array_map(fn(int $slot): Connection => $this->reader(operation: $operation, attempt: $attempt, slot: $slot), $map->firstSlots());
        } while ($map !== $this->map);

        return $nodes;
    }

    /**
     * A connection to every primary and every replica: where a command of
     * the policy `all_nodes` goes (SPEC-001 §8.4).
     *
     * @return list<Connection>
     *
     * @throws TopologyUnavailableException|RedisException when the map must be read and cannot be
     */
    public function nodes(Deadline $operation, Attempt $attempt): array
    {
        $this->freshen($operation, $attempt);

        return array_map(fn(Endpoint $node): Connection => $this->connectionTo($node), $this->map->nodes());
    }

    /**
     * The first slot of each primary, in order: a scan of the cluster
     * walks the primaries in this order (SPEC-001 §8.4).
     *
     * @return list<int>
     *
     * @throws TopologyUnavailableException|RedisException when the map must be read and cannot be
     */
    public function firstSlots(Deadline $operation, Attempt $attempt): array
    {
        $this->freshen($operation, $attempt);

        return $this->map->firstSlots();
    }

    /**
     * Reads the map again before the next attempt after a signal of §7.4: a
     * reply above, or a failed connection. The node that failed is asked
     * after the others for a while, for reads and for the map; RD_4705
     * names none.
     */
    #[\Override]
    public function failed(ExchangeFailure $failure): void
    {
        $execution = $failure->diagnostics->execution;
        if (!in_array(needle: $failure::class, haystack: self::REFRESHING, strict: true) && ($execution === Execution::Rejected || $execution === Execution::Executed)) {
            return;
        }

        $this->stale = true;
        $this->readers = [];
        if (!$failure instanceof NoReplicaAvailableException) {
            $this->order->avoid($failure->diagnostics->node);
        }
    }

    /** Always: a slot moves to another node in a failover or a resharding (ADR-010). */
    #[\Override]
    public function canFindAnotherPrimary(): bool
    {
        return true;
    }

    /** What the first node that shook hands said about itself; null before any did. */
    #[\Override]
    public function server(): ?ServerInfo
    {
        foreach ($this->connections as $connection) {
            $server = $connection->server();
            if ($server !== null) {
                return $server;
            }
        }

        return null;
    }

    /** Discard in-progress exchanges without closing unrelated idle connections. */
    public function discardPending(): void
    {
        foreach ($this->connections as $connection) {
            $connection->closeUnlessIdle();
        }
    }

    #[\Override]
    public function close(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
    }

    /**
     * The slots with their nodes: the range of $slot, or, without one, the
     * first of a shard at random; the map is read first when it must be,
     * and again when no node serves the slot.
     *
     * @throws SlotUnassignedException when no node serves the slot after the map was read again
     * @throws TopologyUnavailableException|RedisException
     */
    private function range(Deadline $operation, Attempt $attempt, ?int $slot): SlotRange
    {
        $this->moved = 0;
        $this->freshen($operation, $attempt);
        if ($slot === null) {
            $firsts = $this->map->firstSlots();
            $slot = $firsts[$this->pick(count($firsts) - 1)];
        }

        $range = $this->map->rangeOf($slot);
        if ($range !== null) {
            return $range;
        }

        $this->refresh($operation, $attempt);

        return $this->map->rangeOf($slot) ?? throw SlotUnassignedException::afterRefresh(new Diagnostics(
            node: $this->seeds->label(),
            phase: Phase::Connect,
            execution: Execution::NotSent,
            idempotent: $attempt->idempotent,
            attempt: $attempt->number,
        ));
    }

    /**
     * The first node of a shard that opens, in the order of the attempt's
     * preference, or how the last one failed; null when the preference
     * leaves none to ask.
     *
     * @throws RedisException a failure that another node would not mend
     */
    private function firstReader(SlotRange $range, Deadline $operation, Attempt $attempt): Connection|ExchangeFailure|null
    {
        $nodes = $this->order->nodes(preference: $attempt->preference, primary: $range->primary, replicas: $range->replicas, zones: $this->map->zones);

        return $this->order->firstThatOpens($nodes, function (Endpoint $node, bool $isReplica) use ($operation, $attempt): Connection {
            $connection = $this->connectionTo($node, $isReplica ? NodeRole::ClusterReplica : NodeRole::Any);
            $connection->ready($operation, $attempt);

            return $connection;
        });
    }

    /** The name of a shard's reader for the attempt's preference. */
    private static function readerOf(SlotRange $range, Attempt $attempt): string
    {
        return $attempt->preference->name . ' ' . $range->primary->label();
    }

    /**
     * Reads the map when it must be: before the first call, and after a
     * signal that it changed.
     *
     * @throws TopologyUnavailableException|RedisException
     */
    private function freshen(Deadline $operation, Attempt $attempt): void
    {
        if ($this->stale) {
            $this->refresh($operation, $attempt);
        }
    }

    /**
     * Reads the map from the first node that gives one with slots: the
     * nodes it knows, then the seeds in random order. Read at most once per
     * 100 ms; when no node answers, the old map stays, or, with none,
     * RD_4702 ends the call.
     *
     * @return bool whether a node gave a map now
     *
     * @throws TopologyUnavailableException|RedisException
     */
    private function refresh(Deadline $operation, Attempt $attempt): bool
    {
        if (!$this->map->isEmpty() && $this->now() - $this->readAt < self::REFRESH_INTERVAL_NS) {
            return false;
        }

        $silence = null;
        foreach ($this->sources() as $source) {
            try {
                $map = $this->read(node: $source, operation: $operation, attempt: $attempt);
            } catch (ExchangeFailure $failure) {
                $silence = Unanswered::is($failure) ? $failure : throw $failure;
                $this->order->avoid($source->label());

                continue;
            }

            if (!$map->isEmpty()) {
                $this->map = $map;
                $this->readers = [];
                $this->stale = false;
                $this->readAt = $this->now();
                $this->leaveAllBut([...$map->nodes(), ...$this->seeds->seeds]);

                return true;
            }
        }

        if ($this->map->isEmpty()) {
            throw TopologyUnavailableException::noNodeAnswered($this->unreachable(silence: $silence, attempt: $attempt));
        }

        $this->readAt = $this->now();

        return false;
    }

    /**
     * The map $node gives: `CLUSTER SHARDS`, or `CLUSTER SLOTS` from a
     * server that does not know it (before 7.0).
     *
     * @throws RedisException
     */
    private function read(Endpoint $node, Deadline $operation, Attempt $attempt): SlotMap
    {
        $connection = $this->connectionTo($node);
        $reader = new SlotMapReader(answered: $node, tls: $this->config->tls->enabled);
        $shards = Command::of('CLUSTER', 'SHARDS');
        $reply = $connection->exchange(commands: [$shards], operation: $operation, attempt: $attempt)[0];
        if ($reply->value instanceof ErrorReply && $reply->value->code() === RedisCode::CommandRejected) {
            $slots = Command::of('CLUSTER', 'SLOTS');

            return $reader->slots($connection->valueOf($slots, $connection->exchange(commands: [$slots], operation: $operation, attempt: $attempt)[0]));
        }

        return $reader->shards($connection->valueOf($shards, $reply));
    }

    /**
     * Closes the connections to any other node and drops them, so a client
     * that runs for months holds none to a node that is gone.
     *
     * @param list<Endpoint> $nodes the nodes of the map, and the seeds
     */
    private function leaveAllBut(array $nodes): void
    {
        $known = array_flip(array_map(static fn(Endpoint $node): string => $node->label(), $nodes));
        foreach ($this->connections as $name => $connection) {
            if (!isset($known[$connection->node()])) {
                $connection->close();
                unset($this->connections[$name]);
            }
        }
    }

    /**
     * The nodes to read the map from, each once: those of the map, then the
     * seeds, shuffled. One with an open connection goes before the others,
     * so the clients do not all ask the first node of the map; one that
     * failed a moment ago goes last, since it may hang, or hold an old map
     * when the others left it.
     *
     * @return list<Endpoint>
     */
    private function sources(): array
    {
        $seeds = $this->seeds->seeds;
        for ($index = count($seeds) - 1; $index > 0; --$index) {
            $other = $this->pick($index);
            [$seeds[$index], $seeds[$other]] = [$seeds[$other], $seeds[$index]];
        }

        $sources = [];
        foreach ([...$this->map->nodes(), ...$seeds] as $node) {
            $sources[$node->label()] = $node;
        }

        usort($sources, fn(Endpoint $one, Endpoint $other): int => $this->place($one->label()) <=> $this->place($other->label()));

        return $sources;
    }

    /** Where a node goes among those to read the map from: 0 with an open connection, 2 when it failed a moment ago, else 1. */
    private function place(string $node): int
    {
        return match (true) {
            $this->order->isAvoided($node) => 2,
            ($this->connections[$node] ?? null)?->session() !== null => 0,
            default => 1,
        };
    }

    /** A whole number from 0 to $most, at random. */
    private function pick(int $most): int
    {
        return ($this->random ?? random_int(...))(0, $most);
    }

    /** The monotonic time, in nanoseconds. */
    private function now(): int
    {
        return $this->clock === null ? hrtime(true) : ($this->clock)();
    }

    /** The connection to $node in a role, made the first time it is needed. */
    private function connectionTo(Endpoint $node, NodeRole $role = NodeRole::Any): Connection
    {
        $label = $node->label();
        $name = $role === NodeRole::Any ? $label : $role->name . ' ' . $label;
        if (!isset($this->connections[$name])) {
            $this->connections[$name] = Connection::inRole(role: $role, config: $this->config->atNode($node), transports: $this->transports);
            $this->endpoints[$label] = $node;
        }

        return $this->connections[$name];
    }

    /**
     * The diagnostics of RD_4702: the seeds, the attempt, and how the last
     * node that did not answer failed, when one did not.
     */
    private function unreachable(?ExchangeFailure $silence, Attempt $attempt): Diagnostics
    {
        $last = $silence?->diagnostics;

        return new Diagnostics(
            node: $this->seeds->label(),
            phase: $last->phase ?? Phase::Connect,
            execution: Execution::NotSent,
            idempotent: $attempt->idempotent,
            elapsedMs: $last->elapsedMs ?? 0,
            limitMs: $last?->limitMs,
            command: $last->command ?? 'CLUSTER SHARDS',
            attempt: $attempt->number,
            systemError: $last->systemError ?? '',
        );
    }
}
