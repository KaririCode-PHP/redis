<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit;

use Generator;
use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Core\Execution\Script;
use KaririCode\Redis\Core\Execution\WatchScope;
use KaririCode\Redis\Core\Routing\ClusterDispatcher;
use KaririCode\Redis\Core\Routing\ClusterRouter;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Idempotent;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\NoPermissionException;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Tests\Support\RecordingRetryPolicy;
use KaririCode\Redis\Tests\Support\SimulatedServers;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Key;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Reads from the replicas of a cluster (ADR-013; SPEC-001 §7.3): which
 * node answers with each preference, on every path a command takes, and
 * that a command which may write never reaches a replica, whatever the
 * preference, the state of the client's map and what the nodes answer.
 */
#[CoversClass(Client::class)]
#[CoversClass(ClusterDispatcher::class)]
#[CoversClass(ClusterRouter::class)]
#[CoversClass(WatchScope::class)]
final class ClusterReplicaReadTest extends TestCase
{
    /** A key of each shard, by its number. */
    private const array KEYS = [1 => 'cart:1', 2 => 'cart:3', 3 => 'cart:2'];

    private const string PRIMARY = '10.0.0.1:7000';

    private const string REPLICA = '10.0.1.1:7000';

    /** The second replica of the first shard, in the clusters that have one. */
    private const string SECOND_REPLICA = '10.0.2.1:7000';

    #[Test]
    public function readsFromThePrimaryUntilTheClientSaysOtherwise(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::Primary);

        $client->set('cart:1', 'ana');

        self::assertSame('ana', $client->get('cart:1'));
        self::assertSame(['SET cart:1 ana', 'GET cart:1'], $servers->sentTo(self::PRIMARY));
        self::assertSame([self::PRIMARY], $servers->opened, 'the seed, and no replica');
    }

    #[Test]
    #[TestWith([ReadPreference::PreferReplica])]
    #[TestWith([ReadPreference::Replica])]
    public function readsFromTheReplicaOfTheShardThatHasTheKey(ReadPreference $preference): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, $preference);
        $client->set('cart:1', 'ana');
        $client->set('cart:3', 'rui');

        self::assertSame(['ana', 'ana', 'rui'], [$client->get('cart:1'), $client->get('cart:1'), $client->get('cart:3')]);

        self::assertSame(['GET cart:1', 'GET cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame(['GET cart:3'], $servers->sentTo('10.0.1.2:7000'));
        self::assertSame(['SET cart:1 ana'], $servers->sentTo(self::PRIMARY));
        self::assertSame([self::PRIMARY, '10.0.0.2:7000', self::REPLICA, '10.0.1.2:7000'], $servers->opened, 'one connection to each');
    }

    /** @return iterable<string, array{Command}> what a replica may not answer, or would answer for itself alone */
    public static function commandsOfThePrimary(): iterable
    {
        yield 'a write' => [Command::of('SET', 'cart:1', 'ana')];
        yield 'a write that reads' => [Command::of('GETDEL', 'cart:1')];
        yield 'a read that sets an expiry' => [Command::of('GETEX', 'cart:1', 'EX', 10)];
        yield 'a read with an option that writes' => [Command::of('SORT', 'cart:1')];
        yield 'a read that may rewrite its key' => [Command::of('PFCOUNT', 'cart:1')];
        yield 'a script' => [Command::of('EVAL', 'return 1', 1, 'cart:1')];
        yield 'a function' => [Command::of('FCALL', 'total', 1, 'cart:1')];
        yield 'a command that waits' => [Command::of('BLPOP', 'cart:1', 1)];
        yield 'a read that may wait' => [Command::of('XREAD', 'COUNT', 1, 'STREAMS', 'cart:1', '0')];
        yield 'a command the catalog does not know' => [Command::of('JSON.GET', Key::of('cart:1'))];
        yield 'a scan, whose cursor is one node\'s' => [Command::of('SCAN', '0')];
        yield 'a scan of one key' => [Command::of('HSCAN', 'cart:1', '0')];
        yield 'an access that the eviction counts' => [Command::of('TOUCH', 'cart:1')];
        yield 'how long a key was idle, for the eviction' => [Command::of('OBJECT', 'IDLETIME', 'cart:1')];
        yield 'a message' => [Command::of('PUBLISH', 'news', 'x')];
    }

    #[Group('fail-closed')]
    #[Test]
    #[DataProvider('commandsOfThePrimary')]
    public function sendsEverythingButReadsToThePrimaryWhateverThePreference(Command $command): void
    {
        foreach (ReadPreference::cases() as $preference) {
            $servers = self::zoned();
            $client = self::client($servers, $preference);

            $client->execute($command);
            $client->execute($command, idempotent: Idempotent::Yes);
            $command->name === 'BLPOP' ? $client->blockingPipeline(null, $command) : $client->pipeline($command);

            self::assertSame(0, $servers->sentToReplicas(), $preference->name);
        }
    }

    #[Test]
    public function splitsAReadAcrossTheReplicasAndAWriteAcrossThePrimaries(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::PreferReplica);

        $client->execute(Command::of('MSET', 'cart:1', 'ana', 'cart:2', 'eva', 'cart:3', 'rui'));

        self::assertSame(['eva', 'ana', 'rui'], $client->execute(Command::of('MGET', 'cart:2', 'cart:1', 'cart:3')));
        self::assertSame(['MGET cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame(['MGET cart:3'], $servers->sentTo('10.0.1.2:7000'));
        self::assertSame(['MGET cart:2'], $servers->sentTo('10.0.1.3:7000'));
        self::assertSame(['MSET cart:1 ana'], $servers->sentTo(self::PRIMARY));
    }

    /** A read of the whole keyspace asks one node of each shard; a command for every node asks them all, with any preference. */
    #[Test]
    public function asksOneReplicaOfEachShardForAReadOfThemAll(): void
    {
        $servers = SimulatedServers::cluster(replicas: 2);
        $client = self::client($servers, ReadPreference::Replica);
        foreach (self::KEYS as $key) {
            $client->set($key, 'x');
        }

        self::assertSame(3, $client->dbSize());
        self::assertSame(3, $servers->sentToReplicas());

        $client->flushDb();
        self::assertSame(3, $servers->sentToReplicas(), 'a write for every shard: the primaries');

        $client->execute(Command::of('CONFIG', 'SET', 'maxmemory-samples', '5'));
        self::assertSame(9, $servers->sentToReplicas(), 'a setting of each node: every node');
    }

    #[Test]
    public function readsAPipelineOfReadsFromTheReplicas(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::PreferReplica);
        $client->execute(Command::of('MSET', 'cart:1', 'ana', 'cart:3', 'rui'));

        $result = $client->pipeline(Command::of('GET', 'cart:1'), Command::of('MGET', 'cart:3', 'cart:1'), Command::of('GET', 'cart:3'));

        self::assertSame(['ana', ['rui', 'ana'], 'rui'], $result->values());
        self::assertSame(['GET cart:1', 'MGET cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame(['MSET cart:1 ana'], $servers->sentTo(self::PRIMARY));
    }

    /** One command that writes sends the whole batch to the primaries, so its reads see its writes. */
    #[Group('fail-closed')]
    #[Test]
    public function readsItsOwnWritesInAPipeline(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::Replica);

        $result = $client->pipeline(Command::of('GET', 'cart:3'), Command::of('SET', 'cart:1', 'ana'), Command::of('GET', 'cart:1'));

        self::assertSame([null, 'OK', 'ana'], $result->values());
        self::assertSame(0, $servers->sentToReplicas());
    }

    /**
     * A watched value read from a replica could be old while `EXEC` still
     * succeeds, so the reads between `WATCH` and `EXEC` go to the primary,
     * those of a build that runs as its commands are taken too.
     */
    #[Group('fail-closed')]
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function readsFromThePrimaryBetweenWatchAndExec(bool $isLazy): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::Replica);
        $client->set('cart:1', '5');
        $eager = static fn(): array => [Command::of('SET', 'cart:1', (string) ((int) $client->get('cart:1') - 1)), Command::of('GET', 'cart:1')];
        $lazy = static function () use ($client): Generator {
            $left = $client->pipeline(Command::of('GET', 'cart:1'))->values()[0];
            yield Command::of('SET', 'cart:1', is_string($left) ? (string) ((int) $left - 1) : '');
            yield Command::of('GET', 'cart:1');
        };

        $result = $client->transaction($isLazy ? $lazy : $eager, watch: ['cart:1']);

        self::assertSame(['OK', '4'], $result->replies()->values());
        self::assertSame(0, $servers->sentToReplicas());
        self::assertSame(['SET cart:1 5', 'WATCH cart:1', 'GET cart:1', 'MULTI', 'SET cart:1 4', 'GET cart:1', 'EXEC'], $servers->sentTo(self::PRIMARY));

        self::assertSame('4', $client->get('cart:1'));
        self::assertSame(1, $servers->sentToReplicas(), 'the preference is back after the transaction');
    }

    #[Test]
    public function readsFromTheReplicasAgainAfterABuildThatThrewAndInOneThatWatchesNothing(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::PreferReplica);

        try {
            $client->transaction(static fn(): array => throw new \DomainException('out of stock'), watch: ['cart:1']);
        } catch (\DomainException) {
        }
        $client->get('cart:1');
        self::assertSame(1, $servers->sentToReplicas());

        $client->transaction(static fn(): array => [Command::of('SET', 'cart:1', $client->get('cart:1') ?? 'none')]);
        self::assertSame(['GET cart:1', 'GET cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame('none', $servers->shardOf('cart:1')->values['cart:1']);
    }

    /** A script that only reads runs on the replica, its source sent there when that node lacks it (SPEC-001 §8.6). */
    #[Test]
    public function runsAScriptThatOnlyReadsOnAReplica(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::Replica);
        [$reads, $writes] = [Script::readsOnly('return 1'), Script::of('return 1')];

        self::assertSame(['ran', 'ran'], [$client->runScript($writes, ['cart:1']), $client->runScript($reads, ['cart:1'])]);

        self::assertSame(["EVALSHA_RO {$reads->sha1} 1 cart:1", 'EVAL_RO return 1 1 cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame(["EVALSHA {$writes->sha1} 1 cart:1", 'EVAL return 1 1 cart:1'], $servers->sentTo(self::PRIMARY));
    }

    /** Scenario S18: with no replica to ask, a client that prefers one reads from the primary. */
    #[Test]
    #[TestWith(['no replica'])]
    #[TestWith(['unhealthy'])]
    #[TestWith(['down'])]
    public function fallsBackToThePrimaryWhenNoReplicaIsAvailable(string $case): void
    {
        $servers = SimulatedServers::cluster(replicas: $case === 'no replica' ? 0 : 1);
        $servers->health = $case === 'unhealthy' ? [self::REPLICA => 'loading'] : [];
        $policy = new RecordingRetryPolicy();
        $client = self::client($servers, ReadPreference::PreferReplica, retry: $policy);
        $client->set('cart:1', 'ana');
        if ($case === 'down') {
            $servers->kill(self::REPLICA);
        }

        self::assertSame(['ana', 'ana'], [$client->get('cart:1'), $client->get('cart:1')]);
        self::assertSame([], $policy->attempts, 'in the same attempt');
        self::assertCount($case === 'down' ? 1 : 0, array_keys($servers->opened, self::REPLICA, true), 'a node that failed is not asked again at once');
        self::assertSame(0, $servers->sentToReplicas());
    }

    #[Group('fail-closed')]
    #[Test]
    #[TestWith([ReadPreference::Replica, 'has no replica that is available'])]
    #[TestWith([ReadPreference::SameZoneOnly, "in the client's zone"])]
    public function failsWithRd4705WhenNoNodeMayAnswer(ReadPreference $preference, string $why): void
    {
        $servers = self::zoned();
        $client = self::client($servers, $preference, zone: 'zone-b');
        $client->set('cart:1', 'ana');
        $servers->kill(self::REPLICA);

        try {
            $client->get('cart:1');
            self::fail('RD_4705 was expected');
        } catch (NoReplicaAvailableException $error) {
            self::assertSame(RedisCode::NoReplicaAvailable, $error->errorCode);
            self::assertStringContainsString($why, $error->getMessage());
            self::assertSame([self::PRIMARY, Execution::NotSent, 3, 'Connection refused'], [$error->diagnostics->node, $error->diagnostics->execution, $error->diagnostics->attempt, $error->diagnostics->systemError]);
        }

        self::assertSame(['SET cart:1 ana'], $servers->sentTo(self::PRIMARY), 'the primary is not asked instead');
        $client->set('cart:1', 'eva');
        self::assertSame('eva', $servers->shardOf('cart:1')->values['cart:1'], 'the writes go on');

        $servers->start(self::REPLICA);
        self::assertSame('eva', $client->get('cart:1'), 'asked again although it failed a moment ago: no other node may answer');
    }

    /** Scenario S19: a node that tells its zone (Valkey 9.1), or that the configuration puts in one, answers the client in it. */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function readsInTheClientsZone(bool $told): void
    {
        $servers = SimulatedServers::cluster(shards: 1, replicas: 2);
        $zones = [self::PRIMARY => 'zone-a', self::REPLICA => 'zone-b', self::SECOND_REPLICA => 'zone-c'];
        $servers->zones = $told ? $zones : [];
        $expected = ['zone-a' => self::PRIMARY, 'zone-b' => self::REPLICA, 'zone-c' => self::SECOND_REPLICA];
        foreach ($expected as $zone => $node) {
            foreach ([ReadPreference::PreferSameZone, ReadPreference::SameZoneOnly] as $preference) {
                $before = count($servers->sentTo($node));
                self::client($servers, $preference, zone: $zone, nodeZones: $told ? [] : $zones)->get('cart:1');

                self::assertCount($before + 1, $servers->sentTo($node), $zone . ' ' . $preference->name);
            }
        }

        self::client($servers, ReadPreference::PreferSameZone, zone: 'zone-d', nodeZones: $told ? [] : $zones)->get('cart:1');
        self::assertCount(2, $servers->sentTo(self::PRIMARY), 'outside every zone, a replica before the primary');
    }

    /** @return iterable<string, array{string}> how a node refuses every command for its own state */
    public static function refusals(): iterable
    {
        yield 'loading' => ['LOADING Redis is loading the dataset in memory'];
        yield 'without its primary' => ["MASTERDOWN Link with MASTER is down and replica-serve-stale-data is set to 'no'."];
        yield 'in a cluster that is down' => ['CLUSTERDOWN The cluster is down'];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function readsFromAnotherNodeWhenOneIsNotReady(string $error): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::PreferReplica);
        $client->set('cart:1', 'ana');
        $servers->refuse(self::REPLICA, 'GET', $error, times: 9);

        self::assertSame('ana', $client->get('cart:1'));
        self::assertSame(['ana'], $client->pipeline(Command::of('GET', 'cart:1'))->values());
        self::assertSame(['GET cart:1'], $servers->sentTo(self::REPLICA), 'left alone for a while');
    }

    /** A batch of reads goes on to the next node too, and keeps what the others answered when none is ready. */
    #[Test]
    public function readsAPipelineFromAnotherNodeWhenOneIsNotReady(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::PreferReplica);
        $client->execute(Command::of('MSET', 'cart:1', 'ana', 'cart:3', 'rui'));
        $reads = [Command::of('GET', 'cart:3'), Command::of('GET', 'cart:1')];
        $servers->refuse(self::REPLICA, 'GET', 'LOADING Redis is loading the dataset in memory', times: 9);

        self::assertSame(['rui', 'ana'], $client->pipeline(...$reads)->values());
        self::assertSame(['MSET cart:1 ana', 'GET cart:1'], $servers->sentTo(self::PRIMARY));

        $servers->refuse(self::PRIMARY, 'GET', 'LOADING Redis is loading the dataset in memory', times: 9);
        [$rui, $refused] = $client->pipeline(...$reads)->values();
        self::assertSame('rui', $rui);
        self::assertInstanceOf(ErrorReply::class, $refused);
        self::assertSame(RedisCode::ServerLoading, $refused->code());
    }

    /** A pipeline of reads for the primary keeps the refusal at its position, sent once (SPEC-001 §8.2). */
    #[Test]
    public function keepsARefusalOfThePrimaryInAPipelineOfReadsAtItsPosition(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::Primary);
        $servers->refuse(self::PRIMARY, 'GET', 'LOADING Redis is loading the dataset in memory');

        self::assertInstanceOf(ErrorReply::class, $client->pipeline(Command::of('GET', 'cart:1'))->values()[0]);
        self::assertSame(['GET cart:1'], $servers->sentTo(self::PRIMARY));
    }

    /** A refusal only the configuration can mend is told at once: another node would hide it, and the primary take every read. */
    #[Group('fail-closed')]
    #[Test]
    public function tellsThatTheUserMayNotReadFromAReplica(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::PreferReplica);
        $servers->refuse(self::REPLICA, 'GET', "NOPERM User app has no permissions to run the 'get' command");

        $this->expectException(NoPermissionException::class);

        $client->get('cart:1');
    }

    /** A read may run twice, so a lost reply sends it to the next node; a write is never sent again by itself. */
    #[Test]
    public function readsAgainFromAnotherNodeWhenTheReplyIsLost(): void
    {
        $servers = SimulatedServers::cluster(replicas: 2);
        $client = self::client($servers, ReadPreference::Replica);
        $client->set('cart:1', 'ana');
        $servers->loseReplyTo('GET');

        self::assertSame('ana', $client->get('cart:1'));
        self::assertSame([1, 1], [count($servers->sentTo(self::REPLICA)), count($servers->sentTo(self::SECOND_REPLICA))]);
        self::assertSame(['SET cart:1 ana'], $servers->sentTo(self::PRIMARY));
    }

    /** A write that may run twice runs twice on the primary. */
    #[Group('fail-closed')]
    #[Test]
    public function sendsAWriteThatMayRunTwiceToThePrimaryBothTimes(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::PreferReplica);
        $servers->loseReplyTo('SET');

        self::assertSame('OK', $client->execute(Command::of('SET', 'cart:1', 'ana'), idempotent: Idempotent::Yes));
        self::assertSame(['SET cart:1 ana', 'SET cart:1 ana'], $servers->sentTo(self::PRIMARY));
        self::assertSame(0, $servers->sentToReplicas());
    }

    /** A replica knows that a slot moved: `MOVED` names the new primary, and the next read of the map its replica. */
    #[Test]
    public function followsAReplicasMovedToThePrimaryItNames(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::Replica, retry: new RecordingRetryPolicy(delayMs: 120));
        $client->set('cart:1', 'ana');
        $servers->move('cart:1', to: 2);

        self::assertSame('ana', $client->get('cart:1'));
        self::assertSame(['GET cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame(['GET cart:1'], $servers->sentTo('10.0.0.2:7000'));

        self::assertSame('ana', $client->get('cart:1'));
        self::assertSame(['GET cart:1'], $servers->sentTo('10.0.1.2:7000'), 'the replica of the new owner');
        $client->set('cart:1', 'eva');
        self::assertSame(['GET cart:1', 'SET cart:1 eva'], $servers->sentTo('10.0.0.2:7000'));
    }

    /** In a migrating slot a replica sends a key that left (Valkey) to the node that takes the slot, once each time. */
    #[Test]
    public function followsAReplicasAskAfterAsking(): void
    {
        $servers = SimulatedServers::cluster();
        $client = self::client($servers, ReadPreference::Replica);
        $client->set('cart:1', 'ana');
        $servers->migrate('cart:1', to: 2);

        self::assertSame(['ana', 'ana'], [$client->get('cart:1'), $client->get('cart:1')]);
        self::assertSame(['GET cart:1', 'GET cart:1'], $servers->sentTo(self::REPLICA));
        self::assertSame(['GET cart:1', 'GET cart:1'], $servers->sentTo('10.0.0.2:7000'));
    }

    /** After a failover the reads and writes of every preference find the new primary, and the old one once it is a replica. */
    #[Test]
    #[DataProvider('preferences')]
    public function followsAFailover(ReadPreference $preference): void
    {
        $servers = self::zoned();
        $client = self::client($servers, $preference, retry: new RecordingRetryPolicy(delayMs: 120));
        $client->set('cart:1', 'ana');
        $client->get('cart:1');

        $servers->kill(self::PRIMARY);
        $servers->promote(self::REPLICA);

        $client->set('cart:1', 'eva');
        self::assertSame(['SET cart:1 eva'], array_slice(array: $servers->sentTo(self::REPLICA), offset: -1), 'the new primary');
        if ($preference !== ReadPreference::Replica) {
            self::assertSame('eva', $client->get('cart:1'));
        }

        $servers->start(self::PRIMARY);
        $later = self::client($servers, $preference);
        self::assertSame('eva', $later->get('cart:1'));
        $later->set('cart:1', 'rui');
        $client->set('cart:1', 'rui');
        self::assertSame('rui', $servers->shardOf('cart:1')->values['cart:1']);
        self::assertSame([], $servers->writesForReplicas());
    }

    /** @return iterable<string, array{ReadPreference}> */
    public static function preferences(): iterable
    {
        foreach (ReadPreference::cases() as $preference) {
            yield $preference->name => [$preference];
        }
    }

    /**
     * Clients whose maps are of different ages work through failovers,
     * resharding, restarts, refusals and lost replies, in an order a seed
     * fixes: no command that may write is ever sent to a replica, and every
     * increment that was acknowledged is counted, once.
     */
    #[Group('fail-closed')]
    #[Test]
    #[DataProvider('preferences')]
    public function neverSendsAWriteToAReplicaWhileTheClusterChanges(ReadPreference $preference): void
    {
        $acknowledged = 0;
        for ($seed = 1; $seed <= 4; ++$seed) {
            $servers = self::zoned(replicas: 2);

            foreach (self::walk($servers, $preference, new Randomizer(new Mt19937($seed))) as $key => $count) {
                self::assertSame($count, (int) ($servers->shardOf($key)->values[$key] ?? '0'), "seed {$seed}, {$key}");
                $acknowledged += $count;
            }

            self::assertSame([], $servers->writesForReplicas(), "seed {$seed}");
            self::assertSame($preference !== ReadPreference::Primary, $servers->readsForReplicas() > 0, "seed {$seed}: replicas were read");
        }

        self::assertGreaterThan(200, $acknowledged, 'of 400: the clients worked through the changes');
    }

    /**
     * A hundred steps of work while the cluster changes.
     *
     * @return array<string, int> the increments of each key that were acknowledged
     */
    private static function walk(SimulatedServers $servers, ReadPreference $preference, Randomizer $random): array
    {
        $clients = array_map(static fn(int $number): Client => self::client($servers, $preference), [0, 1, 2]);
        $counted = array_fill_keys(self::KEYS, 0);
        for ($step = 0; $step < 100; ++$step) {
            self::disturb($servers, $random);
            if ($random->getInt(0, 9) === 0) {
                $clients = [$clients[1], $clients[2], self::client($servers, $preference)];
            }

            $key = self::KEYS[$random->getInt(1, 3)];
            $servers->loseReplyTo($random->getInt(0, 19) === 0 ? 'GET' : 'NOTHING');
            try {
                $counted[$key] += self::work($clients[$random->getInt(0, 2)], $random, $key) ? 1 : 0;
            } catch (ExchangeFailure) {
                // A node or the whole shard is away: nothing was acknowledged. RD_4762, a write for a replica, is no such failure.
            }
        }

        return $counted;
    }

    /** Reads, then increments $key in one of the ways a client can write; true when the increment was acknowledged. */
    private static function work(Client $client, Randomizer $random, string $key): bool
    {
        $increment = Command::of('INCR', $key);
        $read = Command::of('GET', $key);
        $way = $random->getInt(0, 3);
        if ($way === 0) {
            $client->execute(Command::of('MGET', ...self::KEYS));

            return is_int($client->execute($increment));
        }

        if ($way === 1) {
            $client->pipeline($read, Command::of('DBSIZE'));

            return is_int($client->pipeline($read, $increment, $read)->values()[1]);
        }

        $transaction = $client->transaction(static function () use ($client, $read, $increment): array {
            $client->execute($read);

            return [$increment, $read];
        }, watch: $way === 2 ? [] : [$key]);

        return $transaction->isCommitted() && is_int($transaction->replies()->values()[0]);
    }

    /** Changes the cluster one time in ten: a failover, a node that stops or starts, a slot that moves, a node not ready. */
    private static function disturb(SimulatedServers $servers, Randomizer $random): void
    {
        $shard = $random->getInt(1, 3);
        $nodes = $servers->shards[$shard]->nodes();
        $replica = $nodes[$random->getInt(1, 2)];
        match ($random->getInt(0, 59)) {
            0 => $servers->isDown($replica) ? $servers->start($replica) : $servers->promote($replica),
            1 => $servers->kill($nodes[0]),
            2 => $servers->kill($replica),
            3, 4, 5 => array_map($servers->start(...), $nodes),
            6 => $servers->move(self::KEYS[$shard], to: $random->getInt(1, 3)),
            7 => $servers->refuse($replica, 'GET', 'LOADING Redis is loading the dataset in memory'),
            8 => $servers->refuse($nodes[0], 'INCR', 'CLUSTERDOWN The cluster is down'),
            9 => $servers->health[$replica] = 'loading',
            default => null,
        };
    }

    /** Three shards, each primary in zone-a and its replicas in zone-b. */
    private static function zoned(int $replicas = 1): SimulatedServers
    {
        $servers = SimulatedServers::cluster(replicas: $replicas);
        foreach ($servers->shards as $shard) {
            $servers->zones += [$shard->primary => 'zone-a', ...array_fill_keys($shard->replicas, 'zone-b')];
        }

        return $servers;
    }

    /** @param array<string, string> $nodeZones */
    private static function client(SimulatedServers $servers, ReadPreference $preference, string $zone = 'zone-b', array $nodeZones = [], ?RetryPolicy $retry = null): Client
    {
        return new Client(new ClientConfig(
            endpoint: $servers->endpoint(),
            retry: $retry ?? new DefaultRetryPolicy(random: static fn(int $min, int $max): int => $min),
            readPreference: $preference,
            zone: $zone,
            nodeZones: $nodeZones,
        ), $servers->transports());
    }
}
