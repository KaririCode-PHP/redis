<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use Closure;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\HashSlot;
use KaririCode\Redis\Core\Catalog\KeyExtractor;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;

/**
 * Servers in memory (SPEC-001 §16), a cluster or a group Redis Sentinel
 * watches, which answer a client's commands as Redis and Valkey do:
 * `MOVED`, `ASK` for a key that left a migrating slot, reads on a cluster's
 * replica only after `READONLY`, `ROLE`, writes refused on a replica,
 * `MULTI` with the refusals that discard it. A test moves slots, kills and
 * promotes nodes while a client runs, and reads which node was sent what.
 * Shard 1 has its primary at 10.0.0.1:7000 and its replicas at
 * 10.0.1.1:7000 and 10.0.2.1:7000; the Sentinels are 10.1.0.1:26379 and on.
 */
final class SimulatedServers
{
    private const int SLOTS = 16_384;

    /** @var array<int, SimulatedShard> by number, from 1 */
    public private(set) array $shards;

    /** Whether a slot that moved refuses a transaction at `EXEC`, as in Valkey 9, or at the queued command, as in Redis. */
    public bool $refusesAtExec = false;

    /** Whether a replica runs a write it is sent: `replica-read-only no`. */
    public bool $replicasTakeWrites = false;

    /** @var array<string, string> the health `CLUSTER SHARDS` gives a node, or the flags a Sentinel does, when not healthy */
    public array $health = [];

    /** @var array<string, string> the availability zone of each node that names one */
    public array $zones = [];

    /** @var array<string, string> the state of a replica's link to its primary, in `ROLE`, when not `connected` */
    public array $links = [];

    /** @var array<string, string> what a node answers to `ROLE`, `master` or `slave`, while the Sentinels say otherwise of it */
    public array $roles = [];

    /** Whether the Sentinels watch a service named `cache`. */
    public bool $knowsTheService = true;

    /** @var list<string> the address of each socket opened, in order */
    public private(set) array $opened = [];

    /** How many times a node was asked for the slot map, or a Sentinel for the primary of the service. */
    public private(set) int $questions = 0;

    /** @var list<array{string, bool, non-empty-list<string>, bool}> each command received: its node, whether that was a replica, its words, and whether its connection is one that reads from a replica */
    private array $received = [];

    /** @var array<int, int> the shard of each slot that moved */
    private array $moved = [];

    /** @var array<int, int> the shard each migrating slot goes to */
    private array $migrating = [];

    /** @var array<string, bool> the nodes that are down, and whether each was a primary then */
    private array $down = [];

    /** @var array<string, int> how many times each node closed all its connections */
    private array $closings = [];

    /** @var array<string, list<string>> the errors a node answers its next commands of a name with, by "node name" */
    private array $refusals = [];

    /** @var array<string, true> the commands whose reply is lost, once each */
    private array $lost = [];

    /** @var array<string, true> the scripts each node has, as "node sha1" */
    private array $scripts = [];

    private readonly CommandCatalog $catalog;

    private readonly KeyExtractor $keys;

    /** @param list<string> $sentinels the addresses of the Sentinels; none for a cluster */
    private function __construct(int $shards, int $replicas, private readonly array $sentinels)
    {
        $list = [];
        for ($number = 1; $number <= $shards; ++$number) {
            $list[$number] = new SimulatedShard("10.0.0.{$number}:7000", array_map(static fn(int $replica): string => "10.0.{$replica}.{$number}:7000", $replicas === 0 ? [] : range(1, $replicas)));
        }

        $this->shards = $list;
        $this->catalog = new CommandCatalog();
        $this->keys = new KeyExtractor();
    }

    /** A cluster whose shards share the slots evenly, in order. */
    public static function cluster(int $shards = 3, int $replicas = 1): self
    {
        return new self(shards: $shards, replicas: $replicas, sentinels: []);
    }

    /** A primary with replicas, watched by two Sentinels under the name `cache`. */
    public static function group(int $replicas = 2): self
    {
        return new self(shards: 1, replicas: $replicas, sentinels: ['10.1.0.1:26379', '10.1.0.2:26379']);
    }

    /** What a client's configuration names: the first primary as the cluster's seed, or the service with its Sentinels. */
    public function endpoint(): ClusterSeeds|SentinelService
    {
        return $this->sentinels === []
            ? new ClusterSeeds([Endpoint::tcp('10.0.0.1', 7000)])
            : new SentinelService('cache', [Endpoint::tcp('10.1.0.1', 26379), Endpoint::tcp('10.1.0.2', 26379)]);
    }

    /** @return Closure(): Transport a transport per connection, which reaches the node its open() names */
    public function transports(): Closure
    {
        return fn(): Transport => new SimulatedSocket($this);
    }

    /** The shard that serves $key. */
    public function shardOf(string $key): SimulatedShard
    {
        return $this->shards[$this->owner(HashSlot::of($key))];
    }

    /** Moves $key's slot to shard $to, with every key in it. */
    public function move(string $key, int $to): void
    {
        $slot = HashSlot::of($key);
        foreach (array_keys($this->shardOf($key)->values) as $name) {
            if (HashSlot::of((string) $name) === $slot) {
                $this->carry((string) $name, $to);
            }
        }

        $this->moved[$slot] = $to;
        unset($this->migrating[$slot]);
    }

    /** Starts to move $key's slot to shard $to: $key goes first, the slot's other keys stay for now. */
    public function migrate(string $key, int $to): void
    {
        $this->carry($key, $to);
        $this->migrating[HashSlot::of($key)] = $to;
    }

    /** Ends a node: its connections close, and it takes no new one. */
    public function kill(string $node): void
    {
        $this->closeClientsOf($node);
        $this->down[$node] = !$this->isReplica($node);
        $this->health[$node] = $this->sentinels === [] ? 'fail' : 's_down,slave,disconnected';
    }

    /** Starts a node that was killed. */
    public function start(string $node): void
    {
        unset($this->down[$node], $this->health[$node]);
    }

    /** Makes a replica the primary of its shard; the old one becomes its replica. */
    public function promote(string $replica): void
    {
        $this->shards[$this->shardWith($replica)]->promote($replica);
    }

    /** Promotes a replica as a Sentinel does, which closes the clients of every node it gives a new role or primary. */
    public function failOver(string $replica): void
    {
        $this->promote($replica);
        array_map($this->closeClientsOf(...), $this->shards[$this->shardWith($replica)]->nodes());
    }

    /** Closes the connections $node has; it takes new ones. */
    public function closeClientsOf(string $node): void
    {
        $this->closings[$node] = $this->closingsOf($node) + 1;
    }

    /** How many times $node has closed all its connections: one opened before the last time is closed. */
    public function closingsOf(string $node): int
    {
        return $this->closings[$node] ?? 0;
    }

    /** Makes $node refuse the next $command it is sent with $error, and the ones after it, $times in all. */
    public function refuse(string $node, string $command, string $error, int $times = 1): void
    {
        $this->refusals[$node . ' ' . $command] = array_fill(start_index: 0, count: $times, value: $error);
    }

    /** Makes the next $command run and its connection close before the reply. */
    public function loseReplyTo(string $command): void
    {
        $this->lost[$command] = true;
    }

    /** @return list<string> the commands $node was sent, without handshakes and questions about the topology */
    public function sentTo(string $node): array
    {
        return array_values(array_map(static fn(array $entry): string => implode(' ', $entry[2]), array_filter($this->received, static fn(array $entry): bool => $entry[0] === $node)));
    }

    /**
     * The commands that are not reads for the catalog and came on a
     * connection that reads from a replica, each with its node: a client
     * never sends one, however old what it knows is. Such a connection sent
     * `READONLY`, or had `slave` in the reply to its `ROLE`; on any other
     * one a replica refuses the write, with `MOVED` in a cluster.
     *
     * @return list<string>
     */
    public function writesForReplicas(): array
    {
        $writes = array_filter($this->received, fn(array $entry): bool => $entry[3] && $this->catalog->resolve($entry[2])?->isReadOnly() !== true);

        return array_values(array_map(static fn(array $entry): string => $entry[0] . ': ' . implode(' ', $entry[2]), $writes));
    }

    /** How many commands were sent to a node while it was a replica, on any connection. */
    public function sentToReplicas(): int
    {
        return count(array_filter($this->received, static fn(array $entry): bool => $entry[1]));
    }

    /** How many commands came on a connection that reads from a replica. */
    public function readsForReplicas(): int
    {
        return count(array_filter($this->received, static fn(array $entry): bool => $entry[3])) - count($this->writesForReplicas());
    }

    public function isDown(string $node): bool
    {
        return isset($this->down[$node]);
    }

    /** Whether $node takes a connection, which counts as opened either way. */
    public function accepts(string $node): bool
    {
        $this->opened[] = $node;

        return !$this->isDown($node);
    }

    /**
     * The bytes that answer a command on $socket; null when the connection
     * closes instead.
     *
     * @param non-empty-list<string> $words
     */
    public function answer(SimulatedSocket $socket, array $words): ?string
    {
        if ($socket->isClosedByPeer()) {
            return null;
        }

        $reply = $this->setup($socket, $words);
        if ($reply === null) {
            $this->received[] = [$socket->node, $this->isReplica($socket->node), $words, $socket->isReadOnly];
            $reply = [$this->command($socket, $words)];
        }

        $socket->isAsking = $words[0] === 'ASKING' || $socket->queue !== null && $socket->isAsking;
        if (isset($this->lost[$words[0]])) {
            unset($this->lost[$words[0]]);

            return null;
        }

        return self::encoded($reply[0]);
    }

    /**
     * The reply to a command of the handshake or a question about the
     * topology, in a list of its own; null for any other command.
     *
     * @param non-empty-list<string> $words
     *
     * @return array{mixed}|null
     */
    private function setup(SimulatedSocket $socket, array $words): ?array
    {
        $socket->isReadOnly = $socket->isReadOnly || $words[0] === 'READONLY' || $words[0] === 'ROLE' && $this->role($socket->node)[0] === 'slave';
        $this->questions += $words[0] === 'CLUSTER' || ($words[1] ?? '') === 'get-master-addr-by-name' ? 1 : 0;

        return match (true) {
            $words[0] === 'HELLO' => [Map::fromPairs(['server', 'redis', 'version', '8.12.2', 'proto', 3, 'id', 1, 'mode', $this->sentinels === [] ? 'cluster' : 'standalone', 'role', 'master', 'modules', []])],
            in_array(needle: $words[0], haystack: ['CLIENT', 'READONLY', 'ASKING'], strict: true) => ['OK'],
            $words[0] === 'ROLE' => [$this->role($socket->node)],
            $words[0] === 'CLUSTER' => [array_values(array_map($this->description(...), array_keys($this->shards)))],
            $words[0] === 'SENTINEL' => [$this->sentinel($words[1])],
            default => null,
        };
    }

    /** @param non-empty-list<string> $words */
    private function command(SimulatedSocket $socket, array $words): mixed
    {
        $refusal = $this->refusal($socket, $words);
        if ($words[0] === 'EXEC') {
            return $this->exec($socket, $refusal);
        }

        if ($refusal !== null) {
            $socket->isRefused = $socket->queue !== null;

            return $refusal;
        }

        if ($words[0] === 'MULTI') {
            $socket->queue = [];

            return 'OK';
        }

        if ($socket->queue !== null) {
            $socket->queue[] = $words;

            return 'QUEUED';
        }

        return $this->run($socket, $words);
    }

    /** @param non-empty-list<string> $words */
    private function run(SimulatedSocket $socket, array $words): mixed
    {
        $shard = $this->shards[$this->shardWith($socket->node)];
        if ($words[0] === 'WATCH') {
            foreach (array_slice(array: $words, offset: 1) as $key) {
                $socket->watched[$key] = $shard->writes[$key] ?? 0;
            }

            return 'OK';
        }

        if ($words[0] === 'UNWATCH') {
            $socket->watched = [];

            return 'OK';
        }

        if (str_starts_with($words[0], 'EVAL')) {
            return $this->script(node: $socket->node, words: $words);
        }

        return $shard->run($words);
    }

    /**
     * `EVALSHA` answers `NOSCRIPT` on a node that has not run the script's
     * source yet.
     *
     * @param non-empty-list<string> $words
     */
    private function script(string $node, array $words): mixed
    {
        $bySource = !str_starts_with($words[0], 'EVALSHA');
        $script = $node . ' ' . ($bySource ? sha1($words[1] ?? '') : $words[1] ?? '');
        if (!$bySource && !isset($this->scripts[$script])) {
            return ErrorReply::parse('NOSCRIPT No matching script. Please use EVAL.');
        }

        $this->scripts[$script] = true;

        return 'ran';
    }

    /** What `EXEC` answers: a refusal, `EXECABORT`, nil for a watched key that changed, or the replies. */
    private function exec(SimulatedSocket $socket, ?ErrorReply $refusal): mixed
    {
        [$queue, $watched, $isRefused] = [$socket->queue, $socket->watched, $socket->isRefused];
        [$socket->queue, $socket->watched, $socket->isRefused] = [null, [], false];
        if ($isRefused) {
            return ErrorReply::parse('EXECABORT Transaction discarded because of previous errors.');
        }

        if ($refusal !== null) {
            return $refusal;
        }

        $writes = $this->shards[$this->shardWith($socket->node)]->writes;
        if (array_any($watched, static fn(int $count, int|string $key): bool => ($writes[$key] ?? 0) !== $count)) {
            return null;
        }

        return array_map(fn(array $words): mixed => $this->run($socket, $words), $queue ?? []);
    }

    /**
     * Why the node does not run the command, or null when it does.
     *
     * @param non-empty-list<string> $words
     */
    private function refusal(SimulatedSocket $socket, array $words): ?ErrorReply
    {
        $planned = $this->refusals[$socket->node . ' ' . $words[0]] ?? [];
        if ($planned !== []) {
            $this->refusals[$socket->node . ' ' . $words[0]] = array_slice(array: $planned, offset: 1);

            return ErrorReply::parse($planned[0]);
        }

        if ($words[0] === 'EXEC') {
            $refusals = array_map(fn(array $queued): ?ErrorReply => $this->misplaced($socket, $queued), $socket->queue ?? []);

            return array_find($refusals, static fn(?ErrorReply $refusal): bool => $refusal !== null);
        }

        return $socket->queue !== null && $this->refusesAtExec ? null : $this->misplaced($socket, $words);
    }

    /**
     * The refusal of a command the node does not serve: a write on a
     * replica, or keys of a slot of another shard.
     *
     * @param non-empty-list<string> $words
     */
    private function misplaced(SimulatedSocket $socket, array $words): ?ErrorReply
    {
        $spec = $this->catalog->resolve($words);
        $isReplica = $this->isReplica($socket->node);
        if ($this->sentinels !== []) {
            return $isReplica && !$this->replicasTakeWrites && $spec?->isReadOnly() !== true && $spec?->keySpecs !== [] ? ErrorReply::parse("READONLY You can't write against a read only replica.") : null;
        }

        $keys = $spec === null ? [] : $this->keys->extract($spec, $words)->slotWords($words);
        if ($keys === []) {
            return null;
        }

        $slot = HashSlot::of($keys[0]);
        if (array_any($keys, static fn(string $key): bool => HashSlot::of($key) !== $slot)) {
            return ErrorReply::parse("CROSSSLOT Keys in request don't hash to the same slot");
        }

        $here = $this->shardWith($socket->node);
        $owner = $this->owner($slot);
        $isImporting = ($this->migrating[$slot] ?? null) === $here && $socket->isAsking && !$isReplica;
        if ($here !== $owner && !$isImporting || $isReplica && !($socket->isReadOnly && $spec?->isReadOnly() === true)) {
            return ErrorReply::parse("MOVED {$slot} " . $this->shards[$owner]->primary);
        }

        return isset($this->migrating[$slot]) ? $this->unmoved(slot: $slot, keys: $keys, shard: $here) : null;
    }

    /**
     * In a migrating slot, a node runs a command only when it has the keys:
     * the old owner sends a missing one to the new owner (`ASK`), and
     * neither runs a command whose keys are on both.
     *
     * @param non-empty-list<string> $keys
     */
    private function unmoved(int $slot, array $keys, int $shard): ?ErrorReply
    {
        $missing = array_filter($keys, fn(string $key): bool => !isset($this->shards[$shard]->values[$key]));
        if (count($keys) > 1 && $missing !== [] && count($missing) < count($keys)) {
            return ErrorReply::parse('TRYAGAIN Multiple keys request during rehashing of slot');
        }

        return $missing !== [] && $shard === $this->owner($slot) ? ErrorReply::parse("ASK {$slot} " . $this->shards[$this->migrating[$slot]]->primary) : null;
    }

    /** @return list<mixed> the reply to `ROLE` */
    private function role(string $node): array
    {
        $shard = $this->shards[$this->shardWith($node)];
        if (($this->roles[$node] ?? ($shard->primary === $node ? 'master' : 'slave')) === 'master') {
            return ['master', 0, []];
        }

        [$host, $port] = explode(':', $shard->primary);

        return ['slave', $host, (int) $port, $this->links[$node] ?? 'connected', 0];
    }

    /** What `CLUSTER SHARDS` says of a shard; a primary that is down stays one until it starts again. */
    private function description(int $number): Map
    {
        $shard = $this->shards[$number];
        $nodes = array_map(function (string $node) use ($shard): Map {
            [$host, $port] = explode(':', $node);
            $zone = isset($this->zones[$node]) ? ['availability-zone', $this->zones[$node]] : [];

            return Map::fromPairs(['id', sha1($node), 'port', (int) $port, 'ip', $host, 'endpoint', $host, 'role', $node === $shard->primary || ($this->down[$node] ?? false) ? 'master' : 'replica', 'replication-offset', 1, 'health', $this->health[$node] ?? 'online', ...$zone]);
        }, $shard->nodes());

        return Map::fromPairs(['slots', $this->ranges($number), 'nodes', $nodes]);
    }

    /** @return list<mixed>|ErrorReply|null what a Sentinel answers about the service: its replicas, or its primary's address */
    private function sentinel(string $question): array|ErrorReply|null
    {
        if ($question !== 'replicas') {
            return $this->knowsTheService ? explode(':', $this->shards[1]->primary) : null;
        }

        return $this->knowsTheService ? array_map(function (string $node): Map {
            [$host, $port] = explode(':', $node);

            return Map::fromPairs(['name', $node, 'ip', $host, 'port', $port, 'flags', $this->health[$node] ?? 'slave', 'master-link-status', 'ok']);
        }, $this->shards[1]->replicas) : ErrorReply::parse('ERR No such master with that name');
    }

    /** @return list<int> the first and last slot of each range of a shard */
    private function ranges(int $shard): array
    {
        $count = count($this->shards);
        $starts = array_map(static fn(int $number): int => intdiv(($number - 1) * self::SLOTS + $count - 1, $count), array_keys($this->shards));
        foreach (array_keys($this->moved) as $slot) {
            array_push($starts, $slot, $slot + 1);
        }

        sort($starts);
        $starts = array_values(array_unique(array_filter($starts, static fn(int $slot): bool => $slot < self::SLOTS)));
        $ranges = [];
        foreach ($starts as $index => $start) {
            if ($this->owner($start) === $shard) {
                array_push($ranges, $start, ($starts[$index + 1] ?? self::SLOTS) - 1);
            }
        }

        return $ranges;
    }

    private function owner(int $slot): int
    {
        return $this->moved[$slot] ?? intdiv($slot * count($this->shards), self::SLOTS) + 1;
    }

    private function carry(string $key, int $to): void
    {
        $from = $this->shardOf($key);
        if ($from !== $this->shards[$to] && isset($from->values[$key])) {
            $this->shards[$to]->values[$key] = $from->values[$key];
            unset($from->values[$key]);
        }
    }

    private function isReplica(string $node): bool
    {
        return array_any($this->shards, static fn(SimulatedShard $shard): bool => in_array(needle: $node, haystack: $shard->replicas, strict: true));
    }

    private function shardWith(string $node): int
    {
        return array_find_key($this->shards, static fn(SimulatedShard $shard): bool => in_array(needle: $node, haystack: $shard->nodes(), strict: true)) ?? 1;
    }

    /** $value as RESP3 bytes. */
    private static function encoded(mixed $value): string
    {
        return match (true) {
            $value === null => "_\r\n",
            is_int($value) => ":{$value}\r\n",
            is_string($value) => '$' . strlen($value) . "\r\n{$value}\r\n",
            $value instanceof ErrorReply => "-{$value->message}\r\n",
            $value instanceof Map => '%' . count($value) . "\r\n" . implode('', array_map(static fn(mixed $name, mixed $field): string => self::encoded($name) . self::encoded($field), $value->keys(), $value->values())),
            is_array($value) => '*' . count($value) . "\r\n" . implode('', array_map(self::encoded(...), $value)),
            default => throw new \LogicException('The simulated servers send no ' . get_debug_type($value) . '.'),
        };
    }
}
