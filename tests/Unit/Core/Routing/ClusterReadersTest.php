<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Routing\ClusterRouter;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\Tests\Support\SimulatedServers;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The nodes a cluster's router gives for reads (ADR-013; SPEC-001 §7.3):
 * one for each shard until it fails or the map is read again, which reads
 * from replicas ask for every ten seconds and when no node opens.
 */
#[CoversClass(ClusterRouter::class)]
final class ClusterReadersTest extends TestCase
{
    private const int SECOND = 1_000_000_000;

    /** A slot of the first shard. */
    private const int SLOT = 42;

    private const string PRIMARY = '10.0.0.1:7000';

    private const string REPLICA = '10.0.1.1:7000';

    private const string SECOND_REPLICA = '10.0.2.1:7000';

    /** The router's monotonic clock, in nanoseconds; the tests move it. */
    private int $now = self::SECOND;

    /** A replica that joined, left or fell behind gives no signal, so a read from one trusts the map for ten seconds. */
    #[Test]
    public function readsTheMapAgainEveryTenSecondsForReadsFromReplicas(): void
    {
        $servers = SimulatedServers::cluster();
        $servers->health = [self::REPLICA => 'loading'];
        $router = $this->router($servers);

        self::assertSame(self::PRIMARY, self::reader($router)->node(), 'the replica is still loading');
        $servers->health = [];
        $this->now += 10 * self::SECOND - 1;
        self::assertSame(self::PRIMARY, self::reader($router)->node());
        self::assertSame(1, $servers->questions);

        ++$this->now;
        self::assertSame(self::PRIMARY, $router->primary(self::soon(), new Attempt(), slot: self::SLOT)->node());
        self::assertSame(self::PRIMARY, $router->reader(self::soon(), new Attempt(), slot: self::SLOT)->node());
        self::assertSame(1, $servers->questions, 'a client that reads from the primary asks after a signal only');

        self::assertSame(self::REPLICA, self::reader($router)->node());
        self::assertSame(2, $servers->questions);
    }

    #[Test]
    public function givesOneNodeForEachShardUntilItFails(): void
    {
        $servers = SimulatedServers::cluster(replicas: 2);
        $router = $this->router($servers);
        $reader = self::reader($router);

        self::assertSame(ConnectionState::Ready, $reader->state(), 'opened before it is chosen');
        self::assertSame($reader, self::reader($router));
        self::assertNotSame($reader, self::reader($router, slot: 6000), 'another shard');

        $router->failed(WrongTypeException::byServer(self::seen($reader->node(), Execution::Rejected)));
        self::assertSame($reader, self::reader($router), 'an error of the command says nothing about the node');

        $router->failed(MasterDownException::byServer(self::seen($reader->node(), Execution::Rejected)));
        $other = self::reader($router);
        self::assertEqualsCanonicalizing([self::REPLICA, self::SECOND_REPLICA], [$reader->node(), $other->node()]);

        $this->now += 10 * self::SECOND;
        self::assertSame($reader, self::reader($router), 'back to it when the failure is ten seconds old');
    }

    /** An idle connection that the node closed is opened again: that is no failure. */
    #[Test]
    public function opensItsNodeAgainWhenTheConnectionClosed(): void
    {
        $servers = SimulatedServers::cluster(replicas: 2);
        $router = $this->router($servers);
        $reader = self::reader($router);
        $reader->close();

        self::assertSame($reader, self::reader($router));
        self::assertSame(ConnectionState::Ready, $reader->state());
    }

    /** The clients of a cluster do not all ask its first node for the map: each asks one that it talks to. */
    #[Test]
    public function readsTheMapFromANodeItIsConnectedTo(): void
    {
        $servers = SimulatedServers::cluster();
        $router = $this->router($servers, seed: '10.0.0.3');
        self::reader($router, slot: 16_383);
        $opened = $servers->opened;
        $this->now += 10 * self::SECOND;

        self::reader($router, slot: 16_383);

        self::assertSame([$opened, 2], [$servers->opened, $servers->questions]);
    }

    /** A client that runs for months holds no connection to a node that is gone; the seeds stay, to read the map from. */
    #[Test]
    public function closesTheConnectionsToNodesThatLeftTheCluster(): void
    {
        $servers = SimulatedServers::cluster();
        $router = $this->router($servers);
        $reader = self::reader($router);
        $primary = $router->primary(self::soon(), new Attempt(), slot: self::SLOT);
        $servers->health = [self::REPLICA => 'fail'];
        $this->now += 10 * self::SECOND;

        self::assertSame($primary, self::reader($router));
        self::assertSame([ConnectionState::Closed, ConnectionState::Ready], [$reader->state(), $primary->state()]);

        $servers->health = [];
        $this->now += 10 * self::SECOND;
        $again = self::reader($router);
        self::assertSame(self::REPLICA, $again->node());
        self::assertNotSame($reader, $again, 'a new one when it is back');
    }

    /** With no node that opens, the map is read again at once, unless it is 100 ms young, and its nodes are asked. */
    #[Test]
    public function readsTheMapAgainWhenNoNodeOpens(): void
    {
        $servers = SimulatedServers::cluster(replicas: 2);
        $servers->health = [self::SECOND_REPLICA => 'loading'];
        $router = $this->router($servers);
        self::reader($router, ReadPreference::Replica);
        $servers->kill(self::REPLICA);
        $servers->health = [self::REPLICA => 'fail'];

        try {
            self::reader($router, ReadPreference::Replica);
            self::fail('RD_4705 was expected');
        } catch (NoReplicaAvailableException $error) {
            self::assertSame([self::PRIMARY, Phase::Connect, 'Connection refused'], [$error->diagnostics->node, $error->diagnostics->phase, $error->diagnostics->systemError]);
        }

        $this->now += self::SECOND;
        self::assertSame(self::SECOND_REPLICA, self::reader($router, ReadPreference::Replica)->node());
        self::assertSame(2, $servers->questions);
    }

    /** A shard whose nodes are all away fails as its last node did, when the preference leads to the primary. */
    #[Test]
    public function failsAsThePrimaryDidWhenNoNodeOfTheShardOpens(): void
    {
        $servers = SimulatedServers::cluster();
        $router = $this->router($servers);
        self::reader($router);
        $servers->kill(self::PRIMARY);
        $servers->kill(self::REPLICA);

        $this->expectExceptionObject(ConnectionRefusedException::byNode(self::seen(self::PRIMARY, Execution::NotSent)));

        self::reader($router);
    }

    /** RD_4705 names the primary whose replicas were asked, which did not fail and keeps its place. */
    #[Test]
    public function keepsThePlaceOfAPrimaryWhoseReplicasFailed(): void
    {
        $servers = SimulatedServers::cluster();
        $servers->zones = [self::PRIMARY => 'zone-a', self::REPLICA => 'zone-b'];
        $router = $this->router($servers, zone: 'zone-a');

        $router->failed(NoReplicaAvailableException::ofThePrimary(self::seen(self::PRIMARY, Execution::NotSent)));

        self::assertSame(self::PRIMARY, self::reader($router, ReadPreference::PreferSameZone)->node());
    }

    /** A command for every shard asks one node of each, those of the new map when it changed on the way. */
    #[Test]
    public function takesOneNodeOfEachShardOfOneMap(): void
    {
        $servers = SimulatedServers::cluster();
        $servers->health = ['10.0.1.2:7000' => 'loading'];
        $router = $this->router($servers);
        self::assertSame([self::REPLICA, '10.0.0.2:7000', '10.0.1.3:7000'], self::labels($router->shards(self::soon(), new Attempt(preference: ReadPreference::PreferReplica))));

        $servers->kill('10.0.0.2:7000');
        $servers->promote('10.0.1.2:7000');
        $servers->health = ['10.0.0.2:7000' => 'fail', self::REPLICA => 'loading'];
        $this->now += self::SECOND;

        self::assertSame([self::PRIMARY, '10.0.1.2:7000', '10.0.1.3:7000'], self::labels($router->shards(self::soon(), new Attempt(preference: ReadPreference::PreferReplica))), 'the first shard has no replica in the new map');
        self::assertSame([self::PRIMARY, '10.0.1.2:7000', '10.0.0.3:7000'], self::labels($router->shards(self::soon(), new Attempt())));
    }

    #[Test]
    public function connectsToEveryNodeForACommandThatIsForThemAll(): void
    {
        $router = $this->router(SimulatedServers::cluster(shards: 2));

        self::assertSame([self::PRIMARY, '10.0.0.2:7000', self::REPLICA, '10.0.1.2:7000'], self::labels($router->nodes(self::soon(), new Attempt())));
    }

    /** The connection that reads from a replica answers no write, so the same node as a primary has another one. */
    #[Test]
    public function keepsTheConnectionOfAReplicaApartFromThatOfThePrimaryItBecomes(): void
    {
        $servers = SimulatedServers::cluster();
        $router = $this->router($servers);
        $reader = self::reader($router);
        $servers->promote(self::REPLICA);
        $router->failed(MasterDownException::byServer(self::seen(self::PRIMARY, Execution::Rejected)));
        $this->now += self::SECOND;

        $primary = $router->primary(self::soon(), new Attempt(), slot: self::SLOT);
        self::assertSame([self::REPLICA, self::REPLICA], [$reader->node(), $primary->node()]);
        self::assertNotSame($reader, $primary);
        self::assertSame('OK', $primary->exchange([Command::of('SET', 'cart:1', 'ana')], self::soon())[0]->value);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function closesTheConnectionsToReplicasToo(bool $isIdle): void
    {
        $router = $this->router(SimulatedServers::cluster());
        $reader = self::reader($router);
        if (!$isIdle) {
            $reader->send([Command::of('GET', 'cart:1')], self::soon());
        }

        $isIdle ? $router->close() : $router->discardPending();

        self::assertSame(ConnectionState::Closed, $reader->state());
    }

    private function router(SimulatedServers $servers, string $zone = '', string $seed = '10.0.0.1'): ClusterRouter
    {
        return new ClusterRouter(
            config: new ClientConfig(endpoint: new ClusterSeeds([Endpoint::tcp($seed, 7000)]), zone: $zone),
            transports: $servers->transports(),
            random: static fn(int $min, int $max): int => $min,
            clock: fn(): int => $this->now,
        );
    }

    private static function reader(ClusterRouter $router, ReadPreference $preference = ReadPreference::PreferReplica, int $slot = self::SLOT): Connection
    {
        return $router->reader(self::soon(), new Attempt(preference: $preference), slot: $slot);
    }

    /**
     * @param list<Connection> $connections
     *
     * @return list<string>
     */
    private static function labels(array $connections): array
    {
        return array_map(static fn(Connection $connection): string => $connection->node(), $connections);
    }

    private static function seen(string $node, Execution $execution): Diagnostics
    {
        return new Diagnostics(node: $node, phase: Phase::Read, execution: $execution);
    }

    private static function soon(): Deadline
    {
        return Deadline::in(1_000);
    }
}
