<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Core\Routing\SlotMap;
use KaririCode\Redis\Core\Routing\SlotMapReader;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Reply\Map;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The slot map read from `CLUSTER SHARDS` and `CLUSTER SLOTS`, in RESP3 and RESP2 (SPEC-001 §7.3). */
#[CoversClass(SlotMapReader::class)]
final class SlotMapReaderTest extends TestCase
{
    #[Test]
    public function readsTheShardsOfBothProtocols(): void
    {
        $shards = [
            self::shard([0, 5460, 10923, 12000], [
                self::node(role: 'master', port: 7000, endpoint: '10.0.0.1', health: 'online'),
                self::node(role: 'replica', port: 7003, endpoint: '10.0.0.4', health: 'online'),
                self::node(role: 'replica', port: 7006, endpoint: '10.0.0.7', health: 'loading'),
                self::node(role: 'replica', port: 7007, endpoint: '10.0.0.8', health: 'failed'),
            ]),
            self::shard([5461, 10922], [self::node(role: 'master', port: 7001, endpoint: '?', health: 'failed', ip: '10.0.0.2')]),
            self::shard([12001, 16383], [self::node(role: 'master', port: 7002, endpoint: '', health: 'online')]),
            self::shard([], [self::node(role: 'master', port: 7009, endpoint: '10.0.0.9', health: 'online')]),
            self::shard([16000, 16000], [self::node(role: 'replica', port: 7010, endpoint: '10.0.0.10', health: 'online')]),
        ];
        $reader = new SlotMapReader(Endpoint::tcp('10.0.0.5', 7005), tls: false);

        foreach ([$shards, self::flat($shards)] as $reply) {
            $map = $reader->shards($reply);
            self::assertSame('10.0.0.1:7000', $map->rangeOf(12000)?->primary->label());
            self::assertSame(['10.0.0.4:7003'], self::replicasAt($map, 0), 'only online replicas');
            self::assertSame('10.0.0.5:7001', $map->rangeOf(5461)?->primary->label(), 'an unknown endpoint is the answering host; a failed primary still owns its slots');
            self::assertSame('10.0.0.5:7002', $map->rangeOf(16383)?->primary->label(), 'an empty endpoint too');
            self::assertSame(12001, $map->rangeOf(16000)?->start, 'a shard without a primary serves nothing');
            self::assertSame(['10.0.0.1:7000', '10.0.0.5:7001', '10.0.0.5:7002', '10.0.0.4:7003'], array_map(static fn(Endpoint $node): string => $node->label(), $map->nodes()));
        }
    }

    /**
     * After the second failover of a shard, both servers name two masters
     * in it until the dead one returns, in either order. Its slots are the
     * healthy one's; the first healthy one's while both answer.
     */
    #[Test]
    public function givesTheSlotsOfAShardWithTwoPrimariesToTheHealthyOne(): void
    {
        $promoted = self::node(role: 'master', port: 7002, endpoint: '10.0.0.2', health: 'online');
        $dead = self::node(role: 'master', port: 7005, endpoint: '10.0.0.5', health: 'fail');
        $returned = self::node(role: 'master', port: 7005, endpoint: '10.0.0.5', health: 'online');
        $reader = new SlotMapReader(Endpoint::tcp('10.0.0.1', 7001), tls: false);

        foreach ([[$promoted, $dead], [$dead, $promoted], [$promoted, $returned]] as $nodes) {
            $map = $reader->shards([self::shard([5461, 10922], $nodes)]);

            self::assertSame('10.0.0.2:7002', $map->rangeOf(5461)?->primary->label());
            self::assertSame([], self::replicasAt($map, 5461), 'the other one is no replica yet');
        }

        self::assertSame('10.0.0.5:7005', $reader->shards([self::shard([5461, 10922], [$dead])])->rangeOf(5461)?->primary->label(), 'alone, the dead one still owns them');
    }

    /**
     * Valkey 9.1 and later tell each node's zone, in `CLUSTER SHARDS` as a
     * field and in `CLUSTER SLOTS` among the metadata after the node's ID;
     * a node without one has no field, and Redis has none at all.
     */
    #[Test]
    public function readsTheZonesOfTheNodes(): void
    {
        $reader = new SlotMapReader(Endpoint::tcp('10.0.0.5', 7005), tls: false);
        $shards = [self::shard([0, 16383], [
            self::node(role: 'master', port: 7000, endpoint: '10.0.0.1', health: 'online', zone: 'zone-a'),
            self::node(role: 'replica', port: 7003, endpoint: '', health: 'online', zone: 'zona única'),
            self::node(role: 'replica', port: 7004, endpoint: '10.0.0.4', health: 'online'),
            self::node(role: 'replica', port: 7006, endpoint: '10.0.0.6', health: 'online', zone: ''),
        ])];
        $slots = static fn(\Closure $metadata): array => [[0, 16383, ['10.0.0.1', 7000, 'a1', $metadata('zone-a')], [null, 7003, 'b2', $metadata('zona única')], ['10.0.0.4', 7004, 'c3', []], ['10.0.0.6', 7006]]];
        $zones = ['10.0.0.1:7000' => 'zone-a', '10.0.0.5:7003' => 'zona única'];

        self::assertSame($zones, $reader->shards($shards)->zones);
        self::assertSame($zones, $reader->shards(self::flat($shards))->zones);
        self::assertSame($zones, $reader->slots($slots(static fn(string $zone): Map => Map::fromPairs(['hostname', 'h', 'availability-zone', $zone])))->zones);
        self::assertSame($zones, $reader->slots($slots(static fn(string $zone): array => ['availability-zone', $zone]))->zones);
        self::assertCount(3, $reader->slots($slots(static fn(string $zone): array => []))->rangeOf(0)->replicas ?? []);
    }

    #[Test]
    public function takesTheIpWithoutAnEndpointAndTheTlsPortUnderTls(): void
    {
        $node = Map::fromPairs(['role', 'master', 'port', 7000, 'tls-port', 17000, 'ip', '10.0.0.1', 'health', 'online']);
        $reply = [Map::fromPairs(['slots', [0, 16383], 'nodes', [$node]])];

        self::assertSame('10.0.0.1:17000', new SlotMapReader(Endpoint::tcp('10.0.0.5', 7005), tls: true)->shards($reply)->rangeOf(0)?->primary->label());
        self::assertSame('10.0.0.1:7000', new SlotMapReader(Endpoint::tcp('10.0.0.5', 7005), tls: false)->shards($reply)->rangeOf(0)?->primary->label());
        $plain = [Map::fromPairs(['slots', [0, 16383], 'nodes', [Map::fromPairs(['role', 'master', 'port', 7000, 'ip', '10.0.0.1'])]])];
        self::assertSame('10.0.0.1:7000', new SlotMapReader(Endpoint::tcp('10.0.0.5', 7005), tls: true)->shards($plain)->rangeOf(0)?->primary->label(), 'no TLS port: the port');
    }

    #[Test]
    public function readsTheSlotsOfOlderServers(): void
    {
        $reader = new SlotMapReader(Endpoint::tcp('10.0.0.5', 7005), tls: false);

        $map = $reader->slots([
            [0, 8191, ['10.0.0.1', 7000, 'a1', []], ['10.0.0.4', 7003, 'd4']],
            [8192, 16383, [null, 7001, 'b2']],
        ]);

        self::assertSame(['10.0.0.1:7000', ['10.0.0.4:7003']], [$map->rangeOf(8191)?->primary->label(), self::replicasAt($map, 0)]);
        self::assertSame('10.0.0.5:7001', $map->rangeOf(8192)?->primary->label());
        self::assertTrue($reader->slots([])->isEmpty());
    }

    /** @return iterable<string, array{\Closure(SlotMapReader): SlotMap}> */
    public static function otherShapes(): iterable
    {
        $node = Map::fromPairs(['role', 'master', 'port', 7000, 'endpoint', '10.0.0.1']);
        $shard = static fn(mixed $slots, ?array $nodes = null): array => [Map::fromPairs(['slots', $slots, 'nodes', $nodes ?? [$node]])];

        yield 'shards: a string' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards('x')];
        yield 'shards: a shard that is a number' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards([7])];
        yield 'shards: an odd list of fields' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards([['slots', [0, 1], 'nodes']])];
        yield 'shards: a field name that is a number' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards([[7, [0, 1], 'nodes', []]])];
        yield 'shards: no slots' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards([Map::fromPairs(['nodes', [$node]])])];
        yield 'shards: no nodes' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards([Map::fromPairs(['slots', [0, 1]])])];
        yield 'shards: a slot past the last' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards($shard([0, 16384]))];
        yield 'shards: a range backwards' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards($shard([9, 8]))];
        yield 'shards: a negative slot' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards($shard([-1, 8]))];
        yield 'shards: a slot that is a string' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards($shard(['0', 8]))];
        yield 'shards: a port that is a string' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards($shard([0, 8], [Map::fromPairs(['role', 'master', 'port', '7000', 'endpoint', 'h'])]))];
        yield 'shards: a host with a space' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards($shard([0, 8], [Map::fromPairs(['role', 'master', 'port', 7000, 'endpoint', 'a b'])]))];
        yield 'shards: a host that is a number' => [static fn(SlotMapReader $reader): SlotMap => $reader->shards($shard([0, 8], [Map::fromPairs(['role', 'master', 'port', 7000, 'endpoint', 7])]))];
        yield 'slots: a string' => [static fn(SlotMapReader $reader): SlotMap => $reader->slots('x')];
        yield 'slots: an entry without nodes' => [static fn(SlotMapReader $reader): SlotMap => $reader->slots([[0, 1]])];
        yield 'slots: a node that is a string' => [static fn(SlotMapReader $reader): SlotMap => $reader->slots([[0, 1, 'h:7000']])];
        yield 'slots: a node without a port' => [static fn(SlotMapReader $reader): SlotMap => $reader->slots([[0, 1, ['h']]])];
        yield 'slots: metadata that is a string' => [static fn(SlotMapReader $reader): SlotMap => $reader->slots([[0, 1, ['h', 7000, 'a1', 'zone-a']]])];
        yield 'slots: metadata with a name and no value' => [static fn(SlotMapReader $reader): SlotMap => $reader->slots([[0, 1, ['h', 7000, 'a1', ['availability-zone']]]])];
        yield 'slots: a range backwards' => [static fn(SlotMapReader $reader): SlotMap => $reader->slots([[9, 8, ['h', 7000]]])];
    }

    /** @param \Closure(SlotMapReader): SlotMap $read */
    #[Test]
    #[DataProvider('otherShapes')]
    public function refusesAReplyOfAnotherShape(\Closure $read): void
    {
        try {
            $read(new SlotMapReader(Endpoint::tcp('10.0.0.5', 7005), tls: false));
            self::fail('read');
        } catch (UnexpectedReplyException $unexpected) {
            self::assertSame(['10.0.0.5:7005', Execution::Executed], [$unexpected->diagnostics->node, $unexpected->diagnostics->execution]);
            self::assertStringStartsWith('CLUSTER S', $unexpected->diagnostics->command);
        }
    }

    /**
     * @param list<int> $slots
     * @param list<Map> $nodes
     */
    private static function shard(array $slots, array $nodes): Map
    {
        return Map::fromPairs(['slots', $slots, 'nodes', $nodes]);
    }

    private static function node(string $role, int $port, string $endpoint, string $health, string $ip = '', ?string $zone = null): Map
    {
        return Map::fromPairs(['id', 'x', 'port', $port, 'ip', $ip, 'endpoint', $endpoint, 'role', $role, 'replication-offset', 7, 'health', $health, ...($zone === null ? [] : ['availability-zone', $zone])]);
    }

    /** @return list<string> */
    private static function replicasAt(SlotMap $map, int $slot): array
    {
        $range = $map->rangeOf($slot);
        self::assertNotNull($range);

        return array_map(static fn(Endpoint $replica): string => $replica->label(), $range->replicas);
    }

    /**
     * The same shards as RESP2 sends them: flat lists of names and values.
     *
     * @param list<Map> $shards
     *
     * @return list<list<mixed>>
     */
    private static function flat(array $shards): array
    {
        $flatten = static fn(Map $map): array => array_merge(...array_map(static fn(mixed $name, mixed $value): array => [$name, $value], $map->keys(), $map->values()));

        return array_map(static function (Map $shard) use ($flatten): array {
            $nodes = $shard->get('nodes');

            return ['slots', $shard->get('slots'), 'nodes', array_map($flatten, is_array($nodes) ? array_filter($nodes, static fn(mixed $node): bool => $node instanceof Map) : [])];
        }, $shards);
    }
}
