<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use Closure;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;

/**
 * The order in which the nodes of a shard, or of a Sentinel service, are
 * asked for a command that only reads (ADR-013). `PreferReplica` asks the
 * replicas, then the primary; `Replica`, only the replicas;
 * `PreferSameZone`, the nodes in the client's zone, then the others, the
 * replicas before the primary in each; `SameZoneOnly`, only the nodes in
 * the zone. A node's zone is the one the configuration gives it, else the
 * one the servers told; a node without one is in no client's zone.
 *
 * Each client puts the replicas in an order of its own, at random, and
 * keeps it: it holds one connection per shard, and the clients together
 * spread their reads evenly. A node that failed goes last for ten seconds,
 * so a replica that is down costs one failure, not one per command.
 *
 * Preconditions: the preferences by zone come with the client's zone
 * (`ClientConfig`).
 *
 * Thread-safety: holds the nodes that failed; one per router.
 *
 * Side effects: none of its own; firstThatOpens() opens connections
 * through its caller.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Routing\ReadOrder;
 * use KaririCode\Redis\Enum\ReadPreference;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $order = new ReadOrder(zone: 'zone-a');
 * $primary = Endpoint::tcp('10.0.0.1', 7000);
 * $replicas = [Endpoint::tcp('10.0.0.2', 7000), Endpoint::tcp('10.0.0.3', 7000)];
 * $nodes = $order->nodes(ReadPreference::PreferSameZone, $primary, $replicas, ['10.0.0.3:7000' => 'zone-a']);
 *
 * assert(array_map(static fn(array $node): string => $node[0]->label(), $nodes) === ['10.0.0.3:7000', '10.0.0.2:7000', '10.0.0.1:7000']);
 * assert($nodes[0][1] && !$nodes[2][1]);
 * ```
 *
 * References: ADR-013; SPEC-001 §7.2, §7.3.
 *
 * @internal
 */
final class ReadOrder
{
    /** How long a node that failed goes last. */
    private const int AVOIDED_NS = 10_000_000_000;

    /** What makes this client's order of the replicas its own. */
    private readonly int $seed;

    /** @var array<string, int> until when each node that failed goes last, on the monotonic clock */
    private array $avoided = [];

    /**
     * @param string $zone the client's zone
     * @param array<string, string> $nodeZones the zones the configuration gives, by the node's label
     * @param (Closure(int, int): int)|null $random picks a whole number from its first argument to its second:
     *                                       random_int() unless a test fixes the order
     * @param (Closure(): int)|null $clock the monotonic time in nanoseconds: hrtime(true) unless a test moves it
     */
    public function __construct(
        private readonly string $zone,
        private readonly array $nodeZones = [],
        ?Closure $random = null,
        private readonly ?Closure $clock = null,
    ) {
        $this->seed = ($random ?? random_int(...))(0, PHP_INT_MAX);
    }

    /**
     * The nodes that may answer, in the order to ask them, each with
     * whether it is a replica.
     *
     * @param list<Endpoint> $replicas
     * @param array<string, string> $zones the zones the servers told, by the node's label
     *
     * @return list<array{Endpoint, bool}>
     */
    public function nodes(ReadPreference $preference, Endpoint $primary, array $replicas, array $zones = []): array
    {
        usort($replicas, fn(Endpoint $one, Endpoint $other): int => strcmp($this->place($one), $this->place($other)));
        $copies = array_map(static fn(Endpoint $replica): array => [$replica, true], $replicas);
        $nodes = [...$copies, [$primary, false]];
        $near = array_filter($nodes, fn(array $node): bool => $this->isNear($node[0], $zones));

        return $this->failedLast(match ($preference) {
            ReadPreference::Primary => [[$primary, false]],
            ReadPreference::PreferReplica => $nodes,
            ReadPreference::Replica => $copies,
            ReadPreference::PreferSameZone => [...$near, ...array_diff_key($nodes, $near)],
            ReadPreference::SameZoneOnly => array_values($near),
        });
    }

    /**
     * The connection to the first of the nodes that opens. A node that
     * does not answer, or is not ready to serve, is avoided from then on
     * and the next one is asked; any other failure, such as wrong
     * credentials, ends the search.
     *
     * @param list<array{Endpoint, bool}> $nodes as nodes() gives them
     * @param Closure(Endpoint, bool): Connection $open opens the connection to a node, given whether it is a replica
     *
     * @return Connection|ExchangeFailure|null the connection, or how the last node failed; null without nodes
     *
     * @throws RedisException a failure that another node would not mend
     */
    public function firstThatOpens(array $nodes, Closure $open): Connection|ExchangeFailure|null
    {
        $last = null;
        foreach ($nodes as [$node, $isReplica]) {
            try {
                return $open($node, $isReplica);
            } catch (ExchangeFailure $failure) {
                $last = Unanswered::orNotReady($failure) ? $failure : throw $failure;
                $this->avoid($node->label());
            }
        }

        return $last;
    }

    /**
     * Ends a search in which no node opened: with the last node's failure
     * when the preference leads to the primary in the end, and with RD_4705
     * when it does not, since the primary was not asked.
     *
     * @param ExchangeFailure|null $last what firstThatOpens() returned
     * @param string $asked the primary whose replicas were asked, or the Sentinel service
     *
     * @throws NoReplicaAvailableException for Replica and SameZoneOnly
     * @throws ExchangeFailure
     */
    public static function noneOpened(?ExchangeFailure $last, string $asked, Attempt $attempt): never
    {
        $failure = $last?->diagnostics;
        $diagnostics = new Diagnostics(
            node: $asked,
            phase: $failure->phase ?? Phase::Connect,
            execution: Execution::NotSent,
            idempotent: $attempt->idempotent,
            elapsedMs: $failure->elapsedMs ?? 0,
            limitMs: $failure?->limitMs,
            attempt: $attempt->number,
            systemError: $failure->systemError ?? '',
            serverError: $failure->serverError ?? '',
        );

        throw match (true) {
            $attempt->preference === ReadPreference::Replica => NoReplicaAvailableException::ofThePrimary($diagnostics),
            $attempt->preference === ReadPreference::SameZoneOnly || $last === null => NoReplicaAvailableException::inTheZone($diagnostics),
            default => $last,
        };
    }

    /** Puts a node that failed last for ten seconds. */
    public function avoid(string $node): void
    {
        $now = $this->now();
        $this->avoided = array_filter($this->avoided, static fn(int $until): bool => $until > $now);
        $this->avoided[$node] = $now + self::AVOIDED_NS;
    }

    /** Whether a node failed less than ten seconds ago. */
    public function isAvoided(string $node): bool
    {
        return ($this->avoided[$node] ?? 0) > $this->now();
    }

    /**
     * The same nodes, those avoided after the others.
     *
     * @param list<array{Endpoint, bool}> $nodes
     *
     * @return list<array{Endpoint, bool}>
     */
    private function failedLast(array $nodes): array
    {
        if ($this->avoided === []) {
            return $nodes;
        }

        $failed = array_filter($nodes, fn(array $node): bool => $this->isAvoided($node[0]->label()));

        return [...array_diff_key($nodes, $failed), ...$failed];
    }

    /**
     * Whether a node is in the client's zone.
     *
     * @param array<string, string> $zones the zones the servers told, by the node's label
     */
    private function isNear(Endpoint $node, array $zones): bool
    {
        return ($this->nodeZones[$node->label()] ?? $zones[$node->label()] ?? '') === $this->zone;
    }

    /** A node's place in this client's order: a hash, so the nodes that stay keep their places when another one leaves. */
    private function place(Endpoint $node): string
    {
        return hash('xxh64', $this->seed . ' ' . $node->label());
    }

    /** The monotonic time, in nanoseconds. */
    private function now(): int
    {
        return $this->clock === null ? hrtime(true) : ($this->clock)();
    }
}
