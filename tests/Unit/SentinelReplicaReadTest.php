<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit;

use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Core\Execution\Script;
use KaririCode\Redis\Core\Routing\SentinelRouter;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Idempotent;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\NoPermissionException;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Tests\Support\RecordingRetryPolicy;
use KaririCode\Redis\Tests\Support\ReplicaWalk;
use KaririCode\Redis\Tests\Support\SimulatedServers;
use KaririCode\Redis\ValueObject\Command;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Reads from the replicas of a service Redis Sentinel watches (ADR-013;
 * SPEC-001 §7.2): which node answers with each preference, on every path a
 * command takes, and that a command which may write never reaches a
 * replica, whatever the preference and what the Sentinels and nodes say.
 */
#[CoversClass(Client::class)]
#[CoversClass(SentinelRouter::class)]
final class SentinelReplicaReadTest extends TestCase
{
    private const string SENTINEL = '10.1.0.1:26379';

    private const string PRIMARY = '10.0.0.1:7000';

    private const string REPLICA = '10.0.1.1:7000';

    /** The second replica, in the groups that have one. */
    private const string SECOND_REPLICA = '10.0.2.1:7000';

    #[Test]
    public function readsFromThePrimaryUntilTheClientSaysOtherwise(): void
    {
        $servers = SimulatedServers::group();
        $client = self::client($servers, ReadPreference::Primary);

        $client->set('cart:1', 'ana');

        self::assertSame('ana', $client->get('cart:1'));
        self::assertSame(['SET cart:1 ana', 'GET cart:1'], $servers->sentTo(self::PRIMARY));
        self::assertSame([self::SENTINEL, self::PRIMARY], $servers->opened);
    }

    #[Test]
    #[TestWith([ReadPreference::PreferReplica])]
    #[TestWith([ReadPreference::Replica])]
    public function readsFromAReplicaOfTheService(ReadPreference $preference): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $client = self::client($servers, $preference);

        self::assertNull($client->get('cart:1'));
        $client->set('cart:1', 'ana');
        self::assertSame(['ana', 1], [$client->get('cart:1'), $client->dbSize()]);
        self::assertSame(['ana', [null, 'ana']], $client->pipeline(Command::of('GET', 'cart:1'), Command::of('MGET', 'cart:2', 'cart:1'))->values());

        self::assertSame(['GET cart:1', 'GET cart:1', 'DBSIZE', 'GET cart:1', 'MGET cart:2 cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame(['SET cart:1 ana'], $servers->sentTo(self::PRIMARY));
        self::assertSame([self::SENTINEL, self::REPLICA, self::PRIMARY], $servers->opened, 'one question for both nodes, one connection to each');
    }

    #[Group('fail-closed')]
    #[Test]
    #[DataProviderExternal(ClusterReplicaReadTest::class, 'commandsOfThePrimary')]
    public function sendsEverythingButReadsToThePrimaryWhateverThePreference(Command $command): void
    {
        foreach (ReadPreference::cases() as $preference) {
            $servers = SimulatedServers::group();
            $client = self::client($servers, $preference);

            $client->execute($command);
            $client->execute($command, idempotent: Idempotent::Yes);
            $command->name === 'BLPOP' ? $client->blockingPipeline(null, $command) : $client->pipeline($command);

            self::assertSame([0, 3], [$servers->sentToReplicas(), count($servers->sentTo(self::PRIMARY))], $preference->name);
        }
    }

    /** One command that writes sends the whole batch to the primary, so its reads see its writes; and so does a watched key. */
    #[Group('fail-closed')]
    #[Test]
    public function readsFromThePrimaryWhatABatchOrATransactionWrites(): void
    {
        $servers = SimulatedServers::group();
        $client = self::client($servers, ReadPreference::Replica);

        self::assertSame(['OK', '5'], $client->pipeline(Command::of('SET', 'cart:1', '5'), Command::of('GET', 'cart:1'))->values());
        $result = $client->transaction(static fn(): array => [Command::of('SET', 'cart:1', (string) ((int) $client->get('cart:1') - 1)), Command::of('GET', 'cart:1')], watch: ['cart:1']);

        self::assertSame(['OK', '4'], $result->replies()->values());
        self::assertSame(0, $servers->sentToReplicas());
        self::assertSame(['SET cart:1 5', 'GET cart:1', 'WATCH cart:1', 'GET cart:1', 'MULTI', 'SET cart:1 4', 'GET cart:1', 'EXEC'], $servers->sentTo(self::PRIMARY));
    }

    /** A script that only reads runs on the replica, its source sent there when that node lacks it (SPEC-001 §8.6). */
    #[Test]
    public function runsAScriptThatOnlyReadsOnAReplica(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $client = self::client($servers, ReadPreference::PreferReplica);
        [$reads, $writes] = [Script::readsOnly('return 1'), Script::of('return 1')];

        self::assertSame(['ran', 'ran'], [$client->runScript($writes, ['cart:1']), $client->runScript($reads, ['cart:1'])]);

        self::assertSame(["EVALSHA_RO {$reads->sha1} 1 cart:1", 'EVAL_RO return 1 1 cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame(["EVALSHA {$writes->sha1} 1 cart:1", 'EVAL return 1 1 cart:1'], $servers->sentTo(self::PRIMARY));
    }

    /** Scenario S18: with no replica to ask, a client that prefers one reads from the primary, in the same attempt. */
    #[Test]
    #[TestWith(['no replica'])]
    #[TestWith(['down for the Sentinels'])]
    #[TestWith(['refuses connections'])]
    #[TestWith(['copies its data'])]
    #[TestWith(['takes itself for the primary'])]
    public function fallsBackToThePrimaryWhenNoReplicaIsAvailable(string $case): void
    {
        $servers = SimulatedServers::group(replicas: $case === 'no replica' ? 0 : 1);
        if ($case === 'refuses connections') {
            $servers->kill(self::REPLICA);
        }
        $servers->health = $case === 'down for the Sentinels' ? [self::REPLICA => 's_down,slave'] : [];
        $servers->links = $case === 'copies its data' ? [self::REPLICA => 'sync'] : [];
        $servers->roles = $case === 'takes itself for the primary' ? [self::REPLICA => 'master'] : [];
        $policy = new RecordingRetryPolicy();
        $client = self::client($servers, ReadPreference::PreferReplica, retry: $policy);
        $client->set('cart:1', 'ana');

        self::assertSame(['ana', 'ana'], [$client->get('cart:1'), $client->get('cart:1')]);

        self::assertSame([], $policy->attempts);
        self::assertSame(['SET cart:1 ana', 'GET cart:1', 'GET cart:1'], $servers->sentTo(self::PRIMARY));
        self::assertLessThanOrEqual(1, count(array_keys($servers->opened, self::REPLICA, true)), 'a node that failed is not asked again at once');
    }

    #[Group('fail-closed')]
    #[Test]
    #[TestWith([ReadPreference::Replica, 'has no replica that is available'])]
    #[TestWith([ReadPreference::SameZoneOnly, "in the client's zone"])]
    public function failsWithRd4705WhenNoNodeMayAnswer(ReadPreference $preference, string $why): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $client = self::client($servers, $preference);
        $client->set('cart:1', 'ana');
        $servers->kill(self::REPLICA);
        $servers->health = [];

        try {
            $client->get('cart:1');
            self::fail('RD_4705 was expected');
        } catch (NoReplicaAvailableException $error) {
            self::assertSame(RedisCode::NoReplicaAvailable, $error->errorCode);
            self::assertStringContainsString($why, $error->getMessage());
            self::assertSame(['10.1.0.1:26379,10.1.0.2:26379/cache', Execution::NotSent, 3, 'Connection refused'], [$error->diagnostics->node, $error->diagnostics->execution, $error->diagnostics->attempt, $error->diagnostics->systemError]);
        }

        self::assertSame(['SET cart:1 ana'], $servers->sentTo(self::PRIMARY), 'the primary is not asked instead');
        $client->set('cart:1', 'eva');
        $servers->start(self::REPLICA);
        self::assertSame('eva', $client->get('cart:1'), 'asked again although it failed a moment ago: no other node may answer');
    }

    /** Sentinels tell no zone, so the configuration's `nodeZones` do. */
    #[Test]
    public function readsInTheClientsZone(): void
    {
        $servers = SimulatedServers::group();
        foreach (['zone-a' => self::PRIMARY, 'zone-b' => self::REPLICA, 'zone-c' => self::SECOND_REPLICA] as $zone => $node) {
            foreach ([ReadPreference::PreferSameZone, ReadPreference::SameZoneOnly] as $preference) {
                $before = count($servers->sentTo($node));
                self::client($servers, $preference, zone: $zone)->get('cart:1');

                self::assertCount($before + 1, $servers->sentTo($node), $zone . ' ' . $preference->name);
            }
        }

        self::client($servers, ReadPreference::PreferSameZone, zone: 'zone-d')->get('cart:1');
        self::assertCount(2, $servers->sentTo(self::PRIMARY), 'outside every zone, a replica before the primary');
    }

    #[Test]
    #[TestWith(['LOADING Redis is loading the dataset in memory'])]
    #[TestWith(["MASTERDOWN Link with MASTER is down and replica-serve-stale-data is set to 'no'."])]
    public function readsFromAnotherNodeWhenOneIsNotReady(string $error): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $client = self::client($servers, ReadPreference::PreferReplica);
        $client->set('cart:1', 'ana');
        $servers->refuse(self::REPLICA, 'GET', $error, times: 9);

        self::assertSame('ana', $client->get('cart:1'));
        self::assertSame(['ana'], $client->pipeline(Command::of('GET', 'cart:1'))->values());
        self::assertSame(['GET cart:1'], $servers->sentTo(self::REPLICA), 'left alone for a while');
    }

    /** A refusal only the configuration can mend is told at once: another node would hide it, and the primary take every read. */
    #[Group('fail-closed')]
    #[Test]
    public function tellsThatTheUserMayNotReadFromAReplica(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $servers->refuse(self::REPLICA, 'GET', "NOPERM User app has no permissions to run the 'get' command");

        $this->expectException(NoPermissionException::class);

        self::client($servers, ReadPreference::PreferReplica)->get('cart:1');
    }

    /** A read may run twice, so a lost reply sends it to the next node; a write that may run twice goes to the primary both times. */
    #[Group('fail-closed')]
    #[Test]
    public function sendsWhatMayRunTwiceWhereItBelongsBothTimes(): void
    {
        $servers = SimulatedServers::group();
        $client = self::client($servers, ReadPreference::Replica);
        $servers->loseReplyTo('SET');
        $client->execute(Command::of('SET', 'cart:1', 'ana'), idempotent: Idempotent::Yes);
        $servers->loseReplyTo('GET');

        self::assertSame('ana', $client->get('cart:1'));
        self::assertSame([1, 1], [count($servers->sentTo(self::REPLICA)), count($servers->sentTo(self::SECOND_REPLICA))]);
        self::assertSame(['SET cart:1 ana', 'SET cart:1 ana'], $servers->sentTo(self::PRIMARY));
    }

    /** After a failover the reads and writes of every preference find the new primary, and the old one once it is a replica. */
    #[Test]
    #[DataProviderExternal(ClusterReplicaReadTest::class, 'preferences')]
    public function followsAFailover(ReadPreference $preference): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $client = self::client($servers, $preference, retry: new RecordingRetryPolicy(delayMs: 120));
        $client->set('cart:1', 'ana');
        $client->get('cart:1');

        $servers->kill(self::PRIMARY);
        $servers->failOver(self::REPLICA);

        $client->set('cart:1', 'eva');
        self::assertSame(['SET cart:1 eva'], array_slice(array: $servers->sentTo(self::REPLICA), offset: -1), 'the new primary');
        if ($preference !== ReadPreference::Replica) {
            self::assertSame('eva', $client->get('cart:1'));
        }

        $servers->start(self::PRIMARY);
        self::assertSame('eva', self::client($servers, $preference)->get('cart:1'));
        $client->set('cart:1', 'rui');
        self::assertSame('rui', $servers->shardOf('cart:1')->values['cart:1']);
        self::assertSame([], $servers->writesForReplicas());
    }

    /**
     * Clients whose knowledge of the service is of different ages work
     * through failovers, with and without a Sentinel that closes their
     * connections, restarts, refusals, lost replies and Sentinels that are
     * down, in an order a seed fixes: no command that may write is ever
     * sent to a replica, and every increment that was acknowledged is
     * counted, once.
     */
    #[Group('fail-closed')]
    #[Test]
    #[DataProviderExternal(ClusterReplicaReadTest::class, 'preferences')]
    public function neverSendsAWriteToAReplicaWhileTheServiceChanges(ReadPreference $preference): void
    {
        $acknowledged = 0;
        for ($seed = 1; $seed <= 4; ++$seed) {
            $servers = SimulatedServers::group();
            $walk = new ReplicaWalk(servers: $servers, client: static fn(): Client => self::client($servers, $preference), disturb: static fn(Randomizer $random) => self::disturb($servers, $random));

            foreach ($walk->run(new Randomizer(new Mt19937($seed))) as $key => $count) {
                self::assertSame($count, (int) ($servers->shardOf($key)->values[$key] ?? '0'), "seed {$seed}, {$key}");
                $acknowledged += $count;
            }

            self::assertSame([], $servers->writesForReplicas(), "seed {$seed}");
            self::assertSame($preference !== ReadPreference::Primary, $servers->readsForReplicas() > 0, "seed {$seed}: replicas were read");
        }

        self::assertGreaterThan(200, $acknowledged, 'of 400: the clients worked through the changes');
    }

    /** Changes the service one time in ten: a failover, a node that stops or starts, one that is not ready, or not what it was. */
    private static function disturb(SimulatedServers $servers, Randomizer $random): void
    {
        $nodes = $servers->shards[1]->nodes();
        $replica = $nodes[$random->getInt(1, 2)];
        match ($random->getInt(0, 79)) {
            0 => $servers->isDown($replica) ? $servers->start($replica) : $servers->failOver($replica),
            1 => $servers->isDown($replica) ? $servers->start($replica) : $servers->promote($replica),
            2 => $servers->kill($nodes[0]),
            3 => $servers->kill($replica),
            4, 5, 6 => array_map($servers->start(...), [...$nodes, self::SENTINEL]),
            7 => $servers->refuse($replica, 'GET', 'LOADING Redis is loading the dataset in memory'),
            8 => $servers->refuse($nodes[0], 'INCR', "READONLY You can't write against a read only replica."),
            9 => $servers->links = $servers->links === [] ? [$replica => 'sync'] : [],
            10 => $servers->roles = $servers->roles === [] ? [$replica => 'master'] : [],
            11 => $servers->kill(self::SENTINEL),
            default => null,
        };
    }

    private static function client(SimulatedServers $servers, ReadPreference $preference, string $zone = 'zone-b', ?RetryPolicy $retry = null): Client
    {
        return new Client(new ClientConfig(
            endpoint: $servers->endpoint(),
            retry: $retry ?? new DefaultRetryPolicy(random: static fn(int $min, int $max): int => $min),
            readPreference: $preference,
            zone: $zone,
            nodeZones: [self::PRIMARY => 'zone-a', self::REPLICA => 'zone-b', self::SECOND_REPLICA => 'zone-c'],
        ), $servers->transports());
    }
}
