<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use RuntimeException;

/**
 * A real cluster (tools/cluster/group.sh) in the words of its own nodes,
 * asked over connections apart from the client's, so a test compares the
 * client with the servers: which node has a key's slot, which one copies
 * it, and whether the cluster is whole.
 *
 * @phpstan-type Node array{id: string, address: string, flags: list<string>, primary: string, slots: list<array{int, int}>}
 */
final readonly class ClusterNodes
{
    /** The nodes the script starts: three primaries, a replica of each. */
    private const int NODES = 6;

    /** A line of `CLUSTER NODES`: id, address, flags, the id of its primary or `-`, and its slots. */
    private const string LINE = '/^(\w+) ([^@\s]+)@\S+ (\S+) (\S+) \S+ \S+ \S+ \S+ ?(.*)$/m';

    /** @param list<string> $seeds the nodes to ask about the cluster, as `host:port` */
    public function __construct(
        private array $seeds,
    ) {}

    /** The reply of one node to one command, over a connection of its own. */
    public function call(string $node, string|int ...$words): mixed
    {
        $connection = ServerConnection::open('tcp://' . $node);
        try {
            return $connection->call(...$words);
        } finally {
            $connection->close();
        }
    }

    /** The slot of a key, by the servers' own count. */
    public function slotOf(string $key): int
    {
        $slot = $this->answer('CLUSTER', 'KEYSLOT', $key);

        return is_int($slot) ? $slot : throw new RuntimeException('No node gave the slot of ' . $key . '.');
    }

    /** The primary that has the slot of a key. */
    public function primaryOf(string $key): string
    {
        $slot = $this->slotOf($key);
        foreach ($this->nodes() as $node) {
            if (array_any($node['slots'], static fn(array $range): bool => $range[0] <= $slot && $slot <= $range[1])) {
                return $node['address'];
            }
        }

        throw new RuntimeException('No node has slot ' . $slot . '.');
    }

    /** The replica of the primary that has the slot of a key. */
    public function replicaOf(string $key): string
    {
        $primary = $this->idOf($this->primaryOf($key));
        foreach ($this->nodes() as $node) {
            if ($node['primary'] === $primary && self::isUp($node)) {
                return $node['address'];
            }
        }

        throw new RuntimeException('The primary of ' . $key . ' has no replica.');
    }

    /** A primary that does not have the slot of a key. */
    public function primaryWithout(string $key): string
    {
        $owner = $this->primaryOf($key);
        foreach ($this->nodes() as $node) {
            if ($node['slots'] !== [] && $node['address'] !== $owner) {
                return $node['address'];
            }
        }

        throw new RuntimeException('One node has every slot.');
    }

    /** The name a node has in the cluster. */
    public function idOf(string $node): string
    {
        $id = $this->call($node, 'CLUSTER', 'MYID');

        return is_string($id) ? $id : throw new RuntimeException($node . ' gave no id.');
    }

    /** Whether a node is a primary, or a replica, by its own word; null while it does not answer. */
    public function isPrimary(string $node): ?bool
    {
        try {
            $role = $this->call($node, 'ROLE');
        } catch (RuntimeException) {
            return null;
        }

        return is_array($role) ? ($role[0] ?? null) === 'master' : null;
    }

    /** Whether all the nodes answer, see each other up, and share the slots among three primaries, a replica in step with each. */
    public function isWhole(): bool
    {
        $nodes = array_map(static fn(array $node): string => $node['address'], $this->nodes());

        return count($nodes) === self::NODES && array_all($nodes, $this->seesTheClusterWhole(...));
    }

    private function seesTheClusterWhole(string $node): bool
    {
        try {
            $nodes = self::parsed($this->call($node, 'CLUSTER', 'NODES'));
            $role = $this->call($node, 'ROLE');
        } catch (RuntimeException) {
            return false;
        }

        $primaries = array_filter($nodes, static fn(array $node): bool => $node['slots'] !== []);
        // ROLE: ['master', offset, its replicas] or ['slave', host, port, the state of the link, offset].
        $isLinked = is_array($role) && (is_array($role[2] ?? null) ? count($role[2]) === 1 : ($role[3] ?? null) === 'connected');

        return $isLinked && count($nodes) === self::NODES && count($primaries) === self::NODES / 2 && array_all($nodes, self::isUp(...));
    }

    /** @param Node $node */
    private static function isUp(array $node): bool
    {
        return array_intersect($node['flags'], ['fail', 'fail?', 'handshake', 'noaddr']) === [];
    }

    /** @return list<Node> as the first seed that answers sees them */
    private function nodes(): array
    {
        return self::parsed($this->answer('CLUSTER', 'NODES'));
    }

    /** The reply of the first seed that answers. */
    private function answer(string|int ...$words): mixed
    {
        $last = null;
        foreach ($this->seeds as $seed) {
            try {
                return $this->call($seed, ...$words);
            } catch (RuntimeException $silent) {
                $last = $silent;
            }
        }

        throw new RuntimeException('No seed answers.', previous: $last);
    }

    /** @return list<Node> */
    private static function parsed(mixed $lines): array
    {
        if (!is_string($lines) || preg_match_all(self::LINE, $lines, $found, PREG_SET_ORDER) === 0) {
            throw new RuntimeException('CLUSTER NODES gave no lines.');
        }

        return array_map(static fn(array $line): array => [
            'id' => $line[1],
            'address' => $line[2],
            'flags' => explode(',', $line[3]),
            'primary' => $line[4],
            'slots' => self::ranges($line[5]),
        ], $found);
    }

    /** @return list<array{int, int}> of `0-5460 5470`, a slot that is moving left out: `[93->-…]` */
    private static function ranges(string $slots): array
    {
        preg_match_all('/(?<!\S)(\d+)(?:-(\d+))?(?!\S)/', $slots, $found, PREG_SET_ORDER);

        return array_map(static fn(array $range): array => [(int) $range[1], (int) ($range[2] ?? $range[1])], $found);
    }
}
