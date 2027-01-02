<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\Dsn;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Core\Routing\SentinelRouter;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\SentinelMasterUnknownException;
use KaririCode\Redis\Exception\SentinelUnreachableException;
use KaririCode\Redis\Tests\Support\EveryWayToWrite;
use KaririCode\Redis\Tests\Support\NodeTraffic;
use KaririCode\Redis\Tests\Support\ServerConnection;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The Sentinel topology of SPEC-001 §7.2 against real groups: a primary, a
 * replica and three Sentinels per family, which tools/sentinel/group.sh
 * starts, and which of the two nodes answers the reads of each preference
 * (ADR-013). The tests of the group `failover` reconfigure a group (kind F
 * of §15), so the mutation run leaves them out; the others only read it.
 */
#[CoversClass(SentinelRouter::class)]
final class SentinelTest extends ServerTestCase
{
    /** A port nothing listens on: a connection to it is refused at once. */
    private const int DOWN = 1;

    /** A forced failover the Sentinel gave up on (failover-timeout 5 s) is asked for again after this long. */
    private const int ASK_AGAIN_SECONDS = 12;

    /** @return iterable<string, array{ServerFamily}> */
    public static function families(): iterable
    {
        yield 'Redis' => [ServerFamily::Redis];
        yield 'Valkey' => [ServerFamily::Valkey];
    }

    #[Test]
    #[DataProvider('families')]
    public function writesAndReadsOnThePrimaryTheSentinelsName(ServerFamily $family): void
    {
        $client = Client::fromDsn(self::sentinelDsn($family) . '/1');
        $key = 'kariricode-sentinel-' . bin2hex(random_bytes(4));

        self::assertTrue($client->set($key, 'on the primary'));
        self::assertSame('on the primary', $client->get($key));
        self::assertSame('master', $client->server()?->role);
        self::assertSame($family, $client->server()?->family());

        $primary = self::open(self::primaryOf($family));
        self::assertSame('OK', $primary->call('SELECT', 1));
        self::assertSame('on the primary', $primary->call('GET', $key), 'database 1 of the node the Sentinels name');
        self::assertSame(1, $client->del($key));
    }

    /** Scenario S11: the first Sentinel is down; the next one answers and the call runs. */
    #[Test]
    #[DataProvider('families')]
    public function asksTheNextSentinelWhenTheFirstIsDown(ServerFamily $family): void
    {
        $service = self::service($family);
        $client = new Client(new ClientConfig(new SentinelService($service->name, [Endpoint::tcp('127.0.0.1', self::DOWN), ...$service->sentinels])));

        self::assertSame('PONG', $client->execute(Command::of('PING')));
        self::assertSame('master', $client->server()?->role);
    }

    #[Test]
    #[DataProvider('families')]
    public function failsForAServiceNoSentinelKnows(ServerFamily $family): void
    {
        $client = new Client(new ClientConfig(new SentinelService('kariricode-no-such-service', self::service($family)->sentinels)));

        $this->expectException(SentinelMasterUnknownException::class);
        $this->expectExceptionMessage('[RD_4731] Every Sentinel that answered knows no primary of the configured service.');

        $client->execute(Command::of('PING'));
    }

    #[Test]
    public function failsWhenNoSentinelAnswers(): void
    {
        $client = new Client(new ClientConfig(
            endpoint: new SentinelService('cache', [Endpoint::tcp('127.0.0.1', self::DOWN), Endpoint::tcp('127.0.0.1', self::DOWN + 1)]),
            retry: new DefaultRetryPolicy(attempts: 1),
        ));

        try {
            $client->execute(Command::of('PING'));
            self::fail('no Sentinel listens');
        } catch (SentinelUnreachableException $unreachable) {
            self::assertSame('127.0.0.1:1,127.0.0.1:2/cache', $unreachable->diagnostics->node);
            self::assertSame(Phase::Connect, $unreachable->diagnostics->phase);
            self::assertNotSame('', $unreachable->diagnostics->systemError);
        }
    }

    /** A Sentinel closes the clients of a primary it demotes: the next call finds the primary again first. */
    #[Test]
    #[DataProvider('families')]
    public function findsThePrimaryAgainAfterTheServerClosedTheConnection(ServerFamily $family): void
    {
        $client = Client::fromDsn(self::sentinelDsn($family));
        self::assertSame('PONG', $client->execute(Command::of('PING')));
        $killed = $client->server()?->clientId;

        self::assertSame(1, self::open(self::primaryOf($family))->call('CLIENT', 'KILL', 'ID', (string) $killed));

        self::assertSame('PONG', $client->execute(Command::of('PING')));
        self::assertNotSame($killed, $client->server()?->clientId, 'a new connection');
    }

    /**
     * Each preference, the client being in the zone the configuration gives
     * the replica or the primary, or in none, and which of the two answers.
     *
     * @return iterable<string, array{ServerFamily, ReadPreference, string, string}>
     */
    public static function preferences(): iterable
    {
        foreach (self::families() as $name => [$family]) {
            yield $name . ': PreferReplica' => [$family, ReadPreference::PreferReplica, '', 'replica'];
            yield $name . ': Replica' => [$family, ReadPreference::Replica, '', 'replica'];
            yield $name . ': PreferSameZone, near the primary' => [$family, ReadPreference::PreferSameZone, 'zone-a', 'primary'];
            yield $name . ': PreferSameZone, elsewhere' => [$family, ReadPreference::PreferSameZone, 'zone-z', 'replica'];
            yield $name . ': SameZoneOnly, near the replica' => [$family, ReadPreference::SameZoneOnly, 'zone-b', 'replica'];
        }
    }

    #[Test]
    #[DataProvider('preferences')]
    public function readsFromTheNodeThePreferenceNames(ServerFamily $family, ReadPreference $preference, string $zone, string $answers): void
    {
        $nodes = ['primary' => self::primaryOf($family), 'replica' => self::replicaOf($family)];
        $traffic = new NodeTraffic();
        $client = new Client(new ClientConfig(
            endpoint: self::service($family),
            readPreference: $preference,
            zone: $zone,
            nodeZones: [$nodes['primary']->label() => 'zone-a', $nodes['replica']->label() => 'zone-b'],
        ), $traffic->transport(...));
        $key = 'kariricode-near-' . bin2hex(random_bytes(4));
        $primary = self::open($nodes['primary']);
        self::assertSame('OK', $primary->call('SET', $key, 'copied'));
        self::assertSame(1, $primary->call('WAIT', 1, 2_000));

        self::assertSame('copied', $client->get($key));

        self::assertSame(['GET ' . $key], $traffic->sentTo($nodes[$answers]->label()));
        self::assertSame([], $traffic->sentTo($nodes[$answers === 'replica' ? 'primary' : 'replica']->label()));
        self::assertSame(1, $client->del($key));
    }

    /** Whatever a client that reads from replicas sent the replica is a command the server itself flags as one that only reads. */
    #[Group('fail-closed')]
    #[Test]
    #[DataProvider('families')]
    public function sendsNoWriteToAReplica(ServerFamily $family): void
    {
        $traffic = new NodeTraffic();
        $client = new Client(ClientConfig::fromDsn(self::sentinelDsn($family) . '?read_preference=replica'), $traffic->transport(...));
        $key = 'kariricode-ways-' . bin2hex(random_bytes(4));

        self::assertSame((string) (1 + EveryWayToWrite::INCREMENTS), EveryWayToWrite::run($client, $key, $key . ':2', $key . ':3'));

        $sent = $traffic->sentTo(self::replicaOf($family)->label());
        self::assertContains('GET ' . $key, $sent);
        self::assertOnlyReads(self::open(self::primaryOf($family)), $sent);
    }

    /**
     * Scenario S10: a Sentinel failover during a worker's life. Once the
     * Sentinels promote the replica and turn the old primary into a
     * replica, which closes its clients, the same client writes to the new
     * primary, and reads from the old one when it asks for a replica. A
     * forced failover that the Sentinel abandons, or refuses while the
     * replica still syncs after the last one, is asked for again.
     */
    #[Test]
    #[Group('failover')]
    #[DataProvider('families')]
    public function writesToTheNewPrimaryAfterAFailover(ServerFamily $family): void
    {
        $service = self::service($family);
        $traffic = new NodeTraffic();
        $client = new Client(ClientConfig::fromDsn(self::sentinelDsn($family)), $traffic->transport(...));
        $key = 'kariricode-s10-' . bin2hex(random_bytes(4));
        self::assertTrue($client->set($key, 'before'));
        $old = self::primaryOf($family);

        $asked = 0.0;
        $new = self::eventually(static function () use ($family, $service, $old, &$asked): ?Endpoint {
            $now = self::primaryOf($family);
            if ($now->label() !== $old->label()) {
                return $now;
            }

            if (microtime(true) - $asked > self::ASK_AGAIN_SECONDS && self::failOver($service)) {
                $asked = microtime(true);
            }

            return null;
        }, 'the Sentinels name a new primary');
        self::eventually(static fn(): ?bool => self::roleOf($old) === 'slave' ? true : null, 'the old primary is a replica');
        $written = count($traffic->sentTo($old->label()));

        self::assertTrue($client->set($key, 'after'));
        self::assertSame('after', $client->get($key));
        self::assertSame('after', self::open($new)->call('GET', $key), 'the write reached the new primary');

        $reader = $client->withReadPreference(ReadPreference::Replica);
        self::eventually(static function () use ($reader, $key): ?bool {
            try {
                return $reader->get($key) === 'after' ? true : null;
            } catch (NoReplicaAvailableException) {
                return null; // it is still copying the new primary
            }
        }, 'the old primary answers as a replica');
        self::assertSame(['GET ' . $key], array_values(array_unique(array_slice($traffic->sentTo($old->label()), $written))));
        self::assertSame(1, $client->del($key));
    }

    /** The service a family's Sentinel DSN names. */
    private static function service(ServerFamily $family): SentinelService
    {
        $service = Dsn::parse(self::sentinelDsn($family))->endpoint;
        self::assertInstanceOf(SentinelService::class, $service);

        return $service;
    }

    /** The primary the first Sentinel of the family's group names. */
    private static function primaryOf(ServerFamily $family): Endpoint
    {
        $service = self::service($family);
        $address = self::open($service->sentinels[0])->call('SENTINEL', 'get-master-addr-by-name', $service->name);
        self::assertIsArray($address);
        self::assertIsString($address[0] ?? null);
        self::assertIsString($address[1] ?? null);

        return Endpoint::tcp($address[0], (int) $address[1]);
    }

    /** The replica the first Sentinel of the family's group names. */
    private static function replicaOf(ServerFamily $family): Endpoint
    {
        $service = self::service($family);
        $replicas = self::open($service->sentinels[0])->call('SENTINEL', 'replicas', $service->name);
        self::assertIsArray($replicas);
        self::assertIsArray($replicas[0] ?? null);
        self::assertIsString($replicas[0][3] ?? null, 'name, its value, ip, its value');
        self::assertIsString($replicas[0][5] ?? null, 'port, its value');

        return Endpoint::tcp($replicas[0][3], (int) $replicas[0][5]);
    }

    private static function roleOf(Endpoint $node): string
    {
        $role = self::open($node)->call('ROLE');
        self::assertIsArray($role);
        self::assertIsString($role[0] ?? null);

        return $role[0];
    }

    /**
     * Asks a Sentinel to fail the service over: false while one is in
     * progress or no replica is ready yet, as after the last failover.
     */
    private static function failOver(SentinelService $service): bool
    {
        return !self::open($service->sentinels[0])->call('SENTINEL', 'FAILOVER', $service->name) instanceof ErrorReply;
    }

    private static function open(Endpoint $node): ServerConnection
    {
        return ServerConnection::open($node->address());
    }
}
