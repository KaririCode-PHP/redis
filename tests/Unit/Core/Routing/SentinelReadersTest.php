<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Routing\SentinelRouter;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\SentinelMasterUnknownException;
use KaririCode\Redis\Exception\SentinelUnreachableException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\Tests\Support\SimulatedServers;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The nodes a Sentinel service's router gives for reads (ADR-013; SPEC-001
 * §7.2): one until it fails, its connection closes or the Sentinels are
 * asked again, which reads from replicas do every ten seconds. Each node
 * answers `ROLE` as what the Sentinels say it is, or another one is asked.
 */
#[CoversClass(SentinelRouter::class)]
final class SentinelReadersTest extends TestCase
{
    private const int SECOND = 1_000_000_000;

    private const string PRIMARY = '10.0.0.1:7000';

    private const string REPLICA = '10.0.1.1:7000';

    private const string SECOND_REPLICA = '10.0.2.1:7000';

    private const array SENTINELS = ['10.1.0.1:26379', '10.1.0.2:26379'];

    /** The router's monotonic clock, in nanoseconds; the tests move it, and so do the router's pauses. */
    private int $now = self::SECOND;

    /** A replica that joined or left gives no signal, so a read from one trusts what the Sentinels said for ten seconds. */
    #[Test]
    public function asksTheSentinelsAgainEveryTenSecondsForReadsFromReplicas(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $servers->health = [self::REPLICA => 's_down,slave'];
        $router = $this->router($servers);

        self::assertSame(self::PRIMARY, self::reader($router)->node(), 'the replica is down for the Sentinels');
        $servers->health = [];
        $this->now += 10 * self::SECOND - 1;
        self::assertSame(self::PRIMARY, self::reader($router)->node());
        self::assertSame(1, $servers->questions);

        ++$this->now;
        self::assertSame(self::PRIMARY, $router->primary(self::soon(), new Attempt())->node());
        self::assertSame(self::PRIMARY, $router->reader(self::soon(), new Attempt())->node());
        self::assertSame(1, $servers->questions, 'a client that reads from the primary asks after a signal only');

        self::assertSame(self::REPLICA, self::reader($router)->node());
        self::assertSame(2, $servers->questions);
    }

    #[Test]
    public function givesOneNodeUntilItFails(): void
    {
        $servers = SimulatedServers::group();
        $router = $this->router($servers);
        $reader = self::reader($router);

        self::assertSame(ConnectionState::Ready, $reader->state(), 'opened before it is chosen');
        self::assertSame($reader, self::reader($router));
        self::assertCount(2, $servers->opened, 'a Sentinel and the node');

        $router->failed(WrongTypeException::byServer(self::seen($reader->node(), Execution::Rejected)));
        self::assertSame($reader, self::reader($router), 'an error of the command says nothing about the node');

        $router->failed(MasterDownException::byServer(self::seen($reader->node(), Execution::Rejected)));
        $other = self::reader($router);
        self::assertEqualsCanonicalizing([self::REPLICA, self::SECOND_REPLICA], [$reader->node(), $other->node()]);

        $this->now += 10 * self::SECOND;
        self::assertSame($reader, self::reader($router), 'back to it when the failure is ten seconds old');
    }

    /** A Sentinel closes the clients of a node it gives a new role or primary: the Sentinels then say where to read. */
    #[Test]
    public function asksTheSentinelsAgainWhenItsConnectionIsGone(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $router = $this->router($servers);
        $reader = self::reader($router);
        $servers->closeClientsOf(self::REPLICA);

        self::assertSame($reader, self::reader($router));
        self::assertSame(ConnectionState::Ready, $reader->state());
        self::assertSame(1, $servers->questions, 'they answered less than 100 ms ago');

        $this->now += 100_000_000;
        $servers->failOver(self::REPLICA);

        self::assertSame(self::PRIMARY, self::reader($router)->node(), 'the replica now');
        self::assertSame(2, $servers->questions);
    }

    /**
     * Until a Sentinel tells a demoted primary, it answers as one; a
     * replica that copies its data has none, or only a part.
     *
     * @param array<string, string> $roles
     * @param array<string, string> $links
     */
    #[Group('fail-closed')]
    #[Test]
    #[TestWith([['10.0.0.1:7000' => 'master'], [], 'master'])]
    #[TestWith([[], ['10.0.0.1:7000' => 'sync'], 'slave sync'])]
    #[TestWith([[], ['10.0.0.1:7000' => 'handshake'], 'slave handshake'])]
    public function readsFromNoNodeThatAnswersAnotherRole(array $roles, array $links, string $answer): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $servers->failOver(self::REPLICA);
        $servers->roles = $roles;
        $servers->links = $links;
        $router = $this->router($servers);

        self::assertSame(self::REPLICA, self::reader($router)->node(), 'the primary');
        try {
            self::reader($router, ReadPreference::Replica);
            self::fail('RD_4705 was expected');
        } catch (NoReplicaAvailableException $error) {
            self::assertSame([implode(',', self::SENTINELS) . '/cache', Phase::Handshake, $answer], [$error->diagnostics->node, $error->diagnostics->phase, $error->diagnostics->serverError]);
        }

        $servers->roles = $servers->links = [];
        self::assertSame(self::PRIMARY, self::reader($router, ReadPreference::Replica)->node(), 'a replica like any other');
    }

    /** When no node opens, a read finds the primary as every other command does: it waits for the failover to end. */
    #[Test]
    #[TestWith([ReadPreference::PreferReplica])]
    #[TestWith([ReadPreference::PreferSameZone])]
    public function waitsForAFailoverToReadFromThePrimary(ReadPreference $preference): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $servers->roles = [self::PRIMARY => 'slave', self::REPLICA => 'master'];
        $pauses = 0;
        $router = $this->router($servers, static function () use ($servers, &$pauses): void {
            if (++$pauses === 2) {
                $servers->failOver(self::REPLICA);
            }
        });

        $reader = self::reader($router, $preference);

        self::assertSame([self::REPLICA, 2], [$reader->node(), $pauses]);
        self::assertSame($router->primary(self::soon(), new Attempt()), $reader);
    }

    #[Test]
    public function failsAsThePrimaryDidWhenNoNodeOpens(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $router = $this->router($servers);
        self::reader($router);
        $servers->kill(self::PRIMARY);
        $servers->kill(self::REPLICA);

        $this->expectExceptionObject(ConnectionRefusedException::byNode(self::seen(self::PRIMARY, Execution::NotSent)));

        self::reader($router);
    }

    /** The Sentinels are on no command's way: while none answers, or in time, the nodes they named last serve. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function readsFromTheNodesItKnowsWhileNoSentinelAnswers(bool $isGone): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $router = $this->router($servers);
        $reader = self::reader($router);
        array_map($servers->kill(...), self::SENTINELS);
        $this->now += 10 * self::SECOND;
        if ($isGone) {
            $reader->close();
        }

        self::assertSame($reader, self::reader($router));
        self::assertSame(ConnectionState::Ready, $reader->state());

        $opened = $servers->opened;
        $this->now += 10 * self::SECOND - 1;
        self::reader($router);
        self::assertSame($opened, $servers->opened, 'asked again after ten seconds, or a signal');

        array_map($servers->start(...), self::SENTINELS);
        ++$this->now;
        self::reader($router);
        self::assertSame(2, $servers->questions);
    }

    /** @return iterable<string, array{Closure(SimulatedServers): void, class-string<ExchangeFailure|SentinelMasterUnknownException>}> */
    public static function silences(): iterable
    {
        yield 'down' => [static function (SimulatedServers $servers): void {
            array_map($servers->kill(...), self::SENTINELS);
        }, SentinelUnreachableException::class];
        yield 'without the service' => [static function (SimulatedServers $servers): void {
            $servers->knowsTheService = false;
        }, SentinelMasterUnknownException::class];
    }

    /**
     * @param Closure(SimulatedServers): void $silence
     * @param class-string<ExchangeFailure|SentinelMasterUnknownException> $exception
     */
    #[Test]
    #[DataProvider('silences')]
    public function failsWhenNoSentinelEverNamedANode(Closure $silence, string $exception): void
    {
        $servers = SimulatedServers::group();
        $silence($servers);

        $this->expectException($exception);

        self::reader($this->router($servers));
    }

    /** The primary's address comes with the replicas', so the write after a read costs no second question. */
    #[Test]
    public function takesTheAddressOfThePrimaryThatCameWithTheReplicas(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $router = $this->router($servers);
        self::reader($router);
        $this->now += 100_000_000 - 1;

        $primary = $router->primary(self::soon(), new Attempt());
        self::assertSame([self::PRIMARY, 1], [$primary->node(), $servers->questions]);

        $primary->close();
        $router->primary(self::soon(), new Attempt());
        self::assertSame(2, $servers->questions, 'its connection is gone: it may be another node now');
    }

    /** @return iterable<string, array{int, ?Closure(Diagnostics): ExchangeFailure}> */
    public static function doubts(): iterable
    {
        yield 'the answer is 100 ms old' => [100_000_000, null];
        yield 'a connection failed since' => [0, ConnectionRefusedException::byNode(...)];
        yield 'a node is loading since' => [0, ServerLoadingException::byServer(...)];
    }

    /** @param (Closure(Diagnostics): ExchangeFailure)|null $failure */
    #[Test]
    #[DataProvider('doubts')]
    public function asksForThePrimaryAgainWhenAnotherNodeMayBeIt(int $elapsed, ?Closure $failure): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $router = $this->router($servers);
        self::reader($router);
        $this->now += $elapsed;
        if ($failure !== null) {
            $router->failed($failure(self::seen(self::REPLICA, Execution::NotSent)));
        }
        $servers->promote(self::REPLICA);

        self::assertSame(self::REPLICA, $router->primary(self::soon(), new Attempt())->node());
        self::assertSame(2, $servers->questions);
    }

    /** A primary the Sentinels demoted takes writes until it is told, then loses them: a client that reads from replicas leaves it before. */
    #[Group('fail-closed')]
    #[Test]
    public function leavesAPrimaryTheSentinelsNoLongerName(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $router = $this->router($servers);
        $old = $router->primary(self::soon(), new Attempt());
        $servers->promote(self::REPLICA);
        $servers->roles = [self::PRIMARY => 'master'];
        self::assertSame($old, $router->primary(self::soon(), new Attempt()), 'nothing told the client');

        self::assertSame(self::REPLICA, self::reader($router)->node());

        self::assertSame(ConnectionState::Closed, $old->state());
        self::assertSame(self::REPLICA, $router->primary(self::soon(), new Attempt())->node());
    }

    /** The primary found last is the one a read falls back to, whatever the older answer about the replicas said. */
    #[Group('fail-closed')]
    #[Test]
    public function fallsBackToThePrimaryItFoundLast(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $servers->links = [self::REPLICA => 'sync'];
        $router = $this->router($servers);
        self::assertSame(self::PRIMARY, self::reader($router)->node());
        $servers->closeClientsOf(self::PRIMARY);
        $servers->promote(self::REPLICA);
        $servers->roles = [self::PRIMARY => 'master'];

        $primary = $router->primary(self::soon(), new Attempt());

        self::assertSame([self::REPLICA, ConnectionState::Ready], [$primary->node(), $primary->state()]);
        self::assertSame($primary, self::reader($router), 'within the 100 ms in which the Sentinels are not asked for the replicas again');
        self::assertSame($primary, $router->primary(self::soon(), new Attempt()));
    }

    /** A connection to a replica that left closes, so a client that runs for months holds none to a node that is gone. */
    #[Test]
    public function closesTheConnectionToAReplicaTheSentinelsNoLongerName(): void
    {
        $servers = SimulatedServers::group();
        $router = $this->router($servers);
        $reader = self::reader($router);
        $servers->health = [$reader->node() => 's_down,slave'];
        $this->now += 10 * self::SECOND;

        $other = self::reader($router);

        self::assertSame([ConnectionState::Closed, ConnectionState::Ready], [$reader->state(), $other->state()]);
        $servers->health = [];
        $this->now += 10 * self::SECOND;
        self::assertNotSame($reader, self::reader($router), 'a new one when it is back');
        self::assertSame(ConnectionState::Ready, $other->state());
    }

    /** A signal from another node than the primary leaves the primary's connection open. */
    #[Test]
    public function keepsThePrimaryWhenAReplicaIsNotReady(): void
    {
        $router = $this->router(SimulatedServers::group(replicas: 1));
        $primary = $router->primary(self::soon(), new Attempt());

        $router->failed(MasterDownException::byServer(self::seen(self::REPLICA, Execution::Rejected)));

        self::assertSame(ConnectionState::Ready, $primary->state());
    }

    /** RD_4705 says that no node opened, not that one failed: each keeps its place. */
    #[Test]
    public function keepsThePlaceOfTheNodesAfterRd4705(): void
    {
        $router = $this->router(SimulatedServers::group(replicas: 1));

        $router->failed(NoReplicaAvailableException::ofThePrimary(self::seen(self::REPLICA, Execution::NotSent)));

        self::assertSame(self::REPLICA, self::reader($router)->node());
    }

    #[Test]
    public function tellsWhatAReplicaSaidAboutItselfWhenTheClientOnlyRead(): void
    {
        $router = $this->router(SimulatedServers::group());

        self::reader($router);

        self::assertSame('redis', $router->server()?->name);
    }

    #[Test]
    public function closesTheConnectionsToReplicasToo(): void
    {
        $router = $this->router(SimulatedServers::group());
        $connections = [self::reader($router), $router->primary(self::soon(), new Attempt())];

        $router->close();

        self::assertSame([ConnectionState::Closed, ConnectionState::Closed], array_map(static fn(Connection $connection): ConnectionState => $connection->state(), $connections));
    }

    /** @param (Closure(int): void)|null $pause what happens during each pause, whose time passes too */
    private function router(SimulatedServers $servers, ?Closure $pause = null): SentinelRouter
    {
        $service = new SentinelService(name: 'cache', sentinels: [Endpoint::tcp('10.1.0.1', 26379), Endpoint::tcp('10.1.0.2', 26379)]);

        return new SentinelRouter(
            config: new ClientConfig(endpoint: $service, zone: 'zone-a'),
            transports: $servers->transports(),
            pause: function (int $milliseconds) use ($pause): void {
                $this->now += $milliseconds * 1_000_000;
                if ($pause !== null) {
                    $pause($milliseconds);
                }
            },
            clock: fn(): int => $this->now,
        );
    }

    private static function reader(SentinelRouter $router, ReadPreference $preference = ReadPreference::PreferReplica): Connection
    {
        return $router->reader(self::soon(), new Attempt(preference: $preference));
    }

    private static function seen(string $node, Execution $execution): Diagnostics
    {
        return new Diagnostics(node: $node, phase: Phase::Read, execution: $execution);
    }

    private static function soon(): Deadline
    {
        return Deadline::in(10_000);
    }
}
