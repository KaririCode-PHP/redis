<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Execution\Script;
use KaririCode\Redis\Core\Routing\ClusterDispatcher;
use KaririCode\Redis\Core\Routing\ClusterRouter;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\KeysSpanSlotsException;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Tests\Support\EveryWayToWrite;
use KaririCode\Redis\Tests\Support\NodeTraffic;
use KaririCode\Redis\Tests\Support\ServerConnection;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A client of a real cluster that stays as it is (SPEC-001 §7.3): routing,
 * the policies of §8.4, batches over several nodes, and which node answers
 * the reads of each preference (ADR-013). In ClusterChangeTest the cluster
 * changes.
 */
#[CoversClass(ClusterRouter::class)]
#[CoversClass(ClusterDispatcher::class)]
final class ClusterTest extends ClusterTestCase
{
    /** The zone of no node. */
    private const string ELSEWHERE = 'zone-z';

    /** No redirect: the client counts slots and reads the map as the servers do. */
    #[Test]
    #[DataProvider('families')]
    public function sendsEachCommandToTheNodeOfItsSlot(ServerFamily $family): void
    {
        $cluster = self::cluster($family);
        $traffic = new NodeTraffic();
        $client = self::client($family, traffic: $traffic);
        $keys = array_map(static fn(int $number): string => 'kariricode-' . bin2hex(random_bytes(4)) . '-' . $number, range(1, 40));
        $expected = [];
        foreach ($keys as $key) {
            self::assertTrue($client->set($key, 'here'));
            $expected[$cluster->primaryOf($key)][] = 'SET ' . $key . ' here';
        }

        self::assertCount(3, $expected, 'forty keys reach every primary');
        foreach ($expected as $node => $commands) {
            self::assertSame($commands, $traffic->sentTo($node), $node);
        }
        self::assertSame(40, $client->del(...$keys));
    }

    /** Scenario S21: `MGET`, `DEL` and their like run on the node of each slot and answer as one server would. */
    #[Test]
    #[DataProvider('families')]
    public function splitsACommandWhoseKeysSpanSlots(ServerFamily $family): void
    {
        $cluster = self::cluster($family);
        $traffic = new NodeTraffic();
        $client = self::client($family, traffic: $traffic);
        [$one, $two, $three] = self::keys();

        $client->mset([$one => '1', $two => '2', $three => '3']);
        self::assertSame(['3', null, '1', '2', '3'], $client->mget($three, $one . '-missing', $one, $two, $three));
        self::assertSame(3, $client->exists($one, $two, $three, $two . '-missing'));
        self::assertSame(1, $client->unlink($two, $two . '-missing'));
        self::assertSame(2, $client->del($one, $two, $three));

        self::assertSame(
            [sprintf('MSET %s 1', $one), sprintf('MGET %s-missing %s', $one, $one), 'EXISTS ' . $one, 'DEL ' . $one],
            $traffic->sentTo($cluster->primaryOf($one)),
        );
    }

    /** `KEYS` and `SCRIPT LOAD` run on every primary and `SCAN` on one after another: together they see the whole cluster. */
    #[Test]
    #[DataProvider('families')]
    public function asksEveryPrimaryWhenACommandHasNoKeys(ServerFamily $family): void
    {
        $client = self::client($family);
        $values = [];
        foreach (self::keys() as $key) {
            foreach (range(1, 100) as $number) {
                $values[$key . $number] = 'x';
            }
        }
        $client->mset($values);
        $keys = array_keys($values);
        $pattern = strstr($keys[0], '{', before_needle: true) . '*';

        self::assertEqualsCanonicalizing($keys, $client->keys($pattern));
        self::assertEqualsCanonicalizing($keys, array_unique(iterator_to_array($client->scan(match: $pattern, count: 20), preserve_keys: false)));

        $digest = $client->execute(Command::of('SCRIPT', 'LOAD', 'return "' . $pattern . '"'));
        self::assertIsString($digest);
        foreach (self::keys() as $key) {
            self::assertSame($pattern, $client->execute(Command::of('EVALSHA', $digest, 1, $key)), 'every primary has the script');
        }
        self::assertSame(300, $client->del(...$keys));
    }

    /** The replies come in the order of the commands, whichever node gave them, and a refusal keeps its place. */
    #[Test]
    #[DataProvider('families')]
    public function runsAPipelineOverSeveralNodes(ServerFamily $family): void
    {
        $client = self::client($family);
        [$one, $two, $three] = self::keys();

        $values = $client->pipeline(
            Command::of('SET', $one, 'a'),
            Command::of('RPUSH', $two, 'x', 'y'),
            Command::of('INCR', $three),
            Command::of('INCR', $one),
            Command::of('MGET', $three, $one),
            Command::of('LRANGE', $two, 0, -1),
            Command::of('INCR', $three),
        )->values();

        self::assertInstanceOf(ErrorReply::class, $values[3]);
        unset($values[3]);
        self::assertSame(['OK', 2, 1, ['1', 'a'], ['x', 'y'], 2], array_values($values));
        self::assertSame(3, $client->del($one, $two, $three));
    }

    /** A transaction runs on the node of its keys' one slot; keys of two slots are refused before anything is sent. */
    #[Test]
    #[DataProvider('families')]
    public function runsATransactionOnOneNode(ServerFamily $family): void
    {
        $client = self::client($family);
        $other = self::client($family);
        [$one, $two] = self::keys();

        $committed = $client->transaction(static fn(): array => [Command::of('SET', $one, '1'), Command::of('INCR', $one), Command::of('GET', $one)]);
        self::assertSame(['OK', 2, '2'], $committed->replies()->values());

        $aborted = $client->transaction(static function () use ($client, $other, $one): array {
            $seen = (int) $client->get($one);
            $other->incr($one);

            return [Command::of('SET', $one, (string) ($seen + 10))];
        }, watch: [$one]);
        self::assertTrue($aborted->isAborted(), 'another client wrote the watched key');
        self::assertSame('3', $client->get($one));

        try {
            $client->transaction(static fn(): array => [Command::of('INCR', $one), Command::of('INCR', $two)]);
            self::fail('one transaction ran on two nodes');
        } catch (KeysSpanSlotsException) {
            self::assertSame(['3', null], $client->mget($one, $two));
        }
        self::assertSame(1, $client->del($one));
    }

    /** Each node is sent the source of a script it lacks; a blocking command waits on the node of its key. */
    #[Test]
    #[DataProvider('families')]
    public function runsScriptsAndBlockingCommandsOnTheNodeOfTheirKeys(ServerFamily $family): void
    {
        $client = self::client($family);
        $keys = self::keys();
        $script = Script::of('return {redis.call("INCR", KEYS[1]), "' . $keys[0] . '"}');

        foreach ([...$keys, ...$keys] as $turn => $key) {
            self::assertSame([$turn < 3 ? 1 : 2, $keys[0]], $client->runScript($script, [$key]));
        }
        self::assertSame(3, $client->del(...$keys));

        $client->rpush($keys[2], 'job');
        self::assertSame('job', $client->blpop(Block::seconds(1), $keys[2])?->elements[0]);
        self::assertNull($client->blpop(Block::seconds(0.05), $keys[2]));
    }

    /**
     * Each preference, the client being in the zone of the replica, of the
     * primary or of no node, and which of the two then answers a read.
     *
     * @return iterable<string, array{ServerFamily, ReadPreference, string, string}>
     */
    public static function preferences(): iterable
    {
        foreach (self::families() as $name => [$family]) {
            yield $name . ': Primary' => [$family, ReadPreference::Primary, '', 'primary'];
            yield $name . ': PreferReplica' => [$family, ReadPreference::PreferReplica, '', 'replica'];
            yield $name . ': Replica' => [$family, ReadPreference::Replica, '', 'replica'];
            yield $name . ': PreferSameZone, near the replica' => [$family, ReadPreference::PreferSameZone, 'replica', 'replica'];
            yield $name . ': PreferSameZone, near the primary' => [$family, ReadPreference::PreferSameZone, 'primary', 'primary'];
            yield $name . ': PreferSameZone, elsewhere' => [$family, ReadPreference::PreferSameZone, '', 'replica'];
            yield $name . ': SameZoneOnly, near the replica' => [$family, ReadPreference::SameZoneOnly, 'replica', 'replica'];
            yield $name . ': SameZoneOnly, near the primary' => [$family, ReadPreference::SameZoneOnly, 'primary', 'primary'];
        }
    }

    /**
     * Scenario S19: Valkey tells the zone of each node, and a client in
     * the replica's zone reads there; for Redis, which has none, the
     * configuration tells it.
     */
    #[Test]
    #[DataProvider('preferences')]
    public function readsFromTheNodeThePreferenceNames(ServerFamily $family, ReadPreference $preference, string $near, string $answers): void
    {
        $cluster = self::cluster($family);
        [$key] = self::keys();
        $nodes = ['primary' => $cluster->primaryOf($key), 'replica' => $cluster->replicaOf($key)];
        $traffic = new NodeTraffic();
        $client = new Client(self::inAZone(family: $family, preference: $preference, nodes: $nodes, near: $near), $traffic->transport(...));
        self::copied($nodes['primary'], $key);

        self::assertSame('copied', $client->get($key));

        self::assertSame(['GET ' . $key], $traffic->sentTo($nodes[$answers]));
        self::assertSame([], $traffic->sentTo($nodes[$answers === 'replica' ? 'primary' : 'replica']));
        self::assertSame(1, $client->del($key));
    }

    #[Group('fail-closed')]
    #[Test]
    #[DataProvider('families')]
    public function readsFromNoOtherZoneUnderSameZoneOnly(ServerFamily $family): void
    {
        $cluster = self::cluster($family);
        [$key] = self::keys();
        $client = new Client(self::inAZone(
            family: $family,
            preference: ReadPreference::SameZoneOnly,
            nodes: ['primary' => $cluster->primaryOf($key), 'replica' => $cluster->replicaOf($key)],
            near: '',
        ));

        $this->expectException(NoReplicaAvailableException::class);

        $client->get($key);
    }

    /** A split read, a batch of reads, a fan-out and a script that only reads leave the primaries alone. */
    #[Test]
    #[DataProvider('families')]
    public function readsInEveryWayFromTheReplicas(ServerFamily $family): void
    {
        $cluster = self::cluster($family);
        $traffic = new NodeTraffic();
        $client = self::client($family, '?read_preference=replica', $traffic);
        [$one, $two, $three] = $keys = self::keys();
        foreach ($keys as $key) {
            self::copied($cluster->primaryOf($key), $key);
        }

        self::assertSame(['copied', null, 'copied', 'copied'], $client->mget($three, $one . '-missing', $one, $two));
        self::assertSame(['copied', 1, 'string'], $client->pipeline(Command::of('GET', $one), Command::of('EXISTS', $two), Command::of('TYPE', $three))->values());
        self::assertSame('copied', $client->runScript(Script::readsOnly('return redis.call("GET", KEYS[1])'), [$one]));
        self::assertGreaterThanOrEqual(3, $client->dbSize());

        foreach ($keys as $key) {
            self::assertSame([], $traffic->sentTo($cluster->primaryOf($key)));
            self::assertContains('DBSIZE', $traffic->sentTo($cluster->replicaOf($key)));
        }
        self::assertSame(3, $client->del(...$keys));
    }

    /** @return iterable<string, array{ServerFamily, string}> */
    public static function preferencesWithReplicas(): iterable
    {
        foreach (self::families() as $name => [$family]) {
            yield $name . ': prefer_replica' => [$family, '?read_preference=prefer_replica'];
            yield $name . ': replica' => [$family, '?read_preference=replica'];
            yield $name . ': prefer_same_zone' => [$family, '?read_preference=prefer_same_zone&zone=' . self::ELSEWHERE];
        }
    }

    /**
     * The rule ADR-013 rests on, by the servers' word: whatever the client
     * sent over a connection it opened to read from a replica is a command
     * the server itself flags as one that only reads.
     */
    #[Group('fail-closed')]
    #[Test]
    #[DataProvider('preferencesWithReplicas')]
    public function sendsNoWriteToAReplica(ServerFamily $family, string $options): void
    {
        $cluster = self::cluster($family);
        $traffic = new NodeTraffic();

        $keys = self::keys();

        self::assertSame((string) (1 + EveryWayToWrite::INCREMENTS), EveryWayToWrite::run(self::client($family, $options, $traffic), ...$keys));

        $sent = $traffic->sentAfterReadonly();
        self::assertContains('GET ' . $keys[0], $sent);
        self::assertOnlyReads(ServerConnection::open('tcp://' . $cluster->primaryOf($keys[0])), $sent);
    }

    /**
     * The configuration of a client in the zone of the primary, of the
     * replica or of neither: by the zone Valkey gives each node, or by the
     * map the configuration holds for Redis.
     *
     * @param array{primary: string, replica: string} $nodes
     */
    private static function inAZone(ServerFamily $family, ReadPreference $preference, array $nodes, string $near): ClientConfig
    {
        $tells = $family === ServerFamily::Valkey;
        $zones = $tells ? array_map(self::zoneOf(...), $nodes) : ['primary' => 'zone-a', 'replica' => 'zone-b'];
        self::assertNotSame($zones['primary'], $zones['replica']);

        return new ClientConfig(
            endpoint: ClientConfig::fromDsn(self::clusterDsn($family))->endpoint,
            readPreference: $preference,
            zone: $zones[$near] ?? self::ELSEWHERE,
            nodeZones: $tells ? [] : [$nodes['primary'] => $zones['primary'], $nodes['replica'] => $zones['replica']],
        );
    }

    /** The availability zone a Valkey node was started in. */
    private static function zoneOf(string $node): string
    {
        $option = ServerConnection::open('tcp://' . $node)->call('CONFIG', 'GET', 'availability-zone');
        self::assertIsArray($option);
        self::assertIsString($option[1] ?? null);

        return $option[1];
    }

    /** Writes a key on its primary and waits for the replica to have it. */
    private static function copied(string $primary, string $key): void
    {
        $connection = ServerConnection::open('tcp://' . $primary);
        self::assertSame('OK', $connection->call('SET', $key, 'copied'));
        self::assertSame(1, $connection->call('WAIT', 1, 2_000));
        $connection->close();
    }
}
