<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Routing\ReadOrder;
use KaririCode\Redis\Core\Routing\Unanswered;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\MaxClientsReachedException;
use KaririCode\Redis\Exception\NoPermissionException;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\Exception\RoleMismatchException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\WrongCredentialsException;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The order in which the nodes of a shard are asked for a read, by each
 * preference (ADR-013), and how the search for one passes over a node that
 * cannot serve.
 */
#[CoversClass(ReadOrder::class)]
#[CoversClass(Unanswered::class)]
final class ReadOrderTest extends TestCase
{
    private const string PRIMARY = '10.0.0.1:7000';

    /** Two replicas in each of two zones; the primary is in the zone the test names. */
    private const array ZONES = ['10.0.1.1:7000' => 'zone-a', '10.0.1.2:7000' => 'zone-a', '10.0.2.1:7000' => 'zone-b', '10.0.2.2:7000' => 'zone-b'];

    /**
     * Each group in order, its nodes in the client's own order.
     *
     * @return iterable<string, array{ReadPreference, string, list<list<string>>}>
     */
    public static function orders(): iterable
    {
        $all = array_keys(self::ZONES);
        $near = ['10.0.1.1:7000', '10.0.1.2:7000'];
        $far = ['10.0.2.1:7000', '10.0.2.2:7000'];

        yield 'the primary' => [ReadPreference::Primary, 'zone-a', [[self::PRIMARY]]];
        yield 'a replica, else the primary' => [ReadPreference::PreferReplica, 'zone-a', [$all, [self::PRIMARY]]];
        yield 'a replica' => [ReadPreference::Replica, 'zone-a', [$all]];
        yield 'the zone first, the primary in it' => [ReadPreference::PreferSameZone, 'zone-a', [$near, [self::PRIMARY], $far]];
        yield 'the zone first, the primary in another' => [ReadPreference::PreferSameZone, 'zone-b', [$near, $far, [self::PRIMARY]]];
        yield 'the zone first, the primary in none' => [ReadPreference::PreferSameZone, '', [$near, $far, [self::PRIMARY]]];
        yield 'only the zone, the primary in it' => [ReadPreference::SameZoneOnly, 'zone-a', [$near, [self::PRIMARY]]];
        yield 'only the zone, the primary in another' => [ReadPreference::SameZoneOnly, 'zone-b', [$near]];
    }

    /** @param list<list<string>> $groups */
    #[Test]
    #[DataProvider('orders')]
    public function asksTheNodesInTheOrderOfThePreference(ReadPreference $preference, string $primaryZone, array $groups): void
    {
        $order = new ReadOrder(zone: 'zone-a')->nodes(preference: $preference, primary: self::primary(), replicas: self::replicas(), zones: self::ZONES + [self::PRIMARY => $primaryZone]);

        $labels = self::labels($order);
        $offset = 0;
        foreach ($groups as $group) {
            self::assertEqualsCanonicalizing($group, array_slice(array: $labels, offset: $offset, length: count($group)));
            $offset += count($group);
        }

        self::assertCount($offset, $labels);
        self::assertSame(array_map(static fn(string $label): bool => $label !== self::PRIMARY, $labels), array_column($order, 1), 'each says whether it is a replica');
    }

    /** Without zones (Redis, a Sentinel service), the zone preferences know only what the configuration says of a node. */
    #[Test]
    public function takesTheZonesOfTheConfigurationBeforeTheServers(): void
    {
        $configured = new ReadOrder(zone: 'zone-a', nodeZones: ['10.0.2.1:7000' => 'zone-a', '10.0.1.1:7000' => 'zone-b']);

        self::assertEqualsCanonicalizing(
            ['10.0.2.1:7000', '10.0.1.2:7000'],
            self::labels($configured->nodes(preference: ReadPreference::SameZoneOnly, primary: self::primary(), replicas: self::replicas(), zones: self::ZONES)),
        );
        self::assertSame(['10.0.2.1:7000'], self::labels($configured->nodes(preference: ReadPreference::SameZoneOnly, primary: self::primary(), replicas: self::replicas())));
        self::assertSame([], new ReadOrder(zone: 'zone-a')->nodes(preference: ReadPreference::SameZoneOnly, primary: self::primary(), replicas: self::replicas()), 'no node has a zone: none is in the client\'s');
    }

    /**
     * One client asks the replicas in one order, so it holds one connection
     * per shard; other clients take other orders, so all replicas share the
     * reads evenly.
     */
    #[Test]
    public function keepsOneOrderPerClientAndSpreadsTheClients(): void
    {
        $first = [];
        for ($seed = 0; $seed < 400; ++$seed) {
            $order = new ReadOrder(zone: '', random: static fn(int $least, int $most): int => $seed);
            $labels = self::labels($order->nodes(preference: ReadPreference::Replica, primary: self::primary(), replicas: self::replicas()));

            self::assertSame($labels, self::labels($order->nodes(preference: ReadPreference::Replica, primary: self::primary(), replicas: array_reverse(self::replicas()))), 'whatever order the server lists them in');
            $left = array_values(array_filter(self::replicas(), static fn(Endpoint $replica): bool => $replica->label() !== $labels[1]));
            self::assertSame([$labels[0], $labels[2], $labels[3]], self::labels($order->nodes(preference: ReadPreference::Replica, primary: self::primary(), replicas: $left)), 'the others keep their places when one leaves');
            $first[$labels[0]] = ($first[$labels[0]] ?? 0) + 1;
        }

        self::assertCount(4, $first);
        self::assertGreaterThan(70, min($first), 'about a quarter of the clients each');
        self::assertLessThan(130, max($first));
    }

    #[Test]
    public function asksANodeThatFailedLastForTenSeconds(): void
    {
        $now = 5_000_000_000;
        $order = new ReadOrder(zone: '', clock: static function () use (&$now): int {
            return $now;
        });
        $labels = static fn(ReadPreference $preference): array => self::labels($order->nodes(preference: $preference, primary: self::primary(), replicas: self::replicas()));
        $before = $labels(ReadPreference::PreferReplica);

        $order->avoid($before[0]);
        self::assertSame([$before[1], $before[2], $before[3], self::PRIMARY, $before[0]], $labels(ReadPreference::PreferReplica), 'after the primary too');
        self::assertSame([$before[1], $before[2], $before[3], $before[0]], $labels(ReadPreference::Replica), 'last, not left out');

        $now += 4_000_000_000;
        $order->avoid($before[1]);
        $now += 5_999_999_999;
        self::assertSame([$before[2], $before[3], self::PRIMARY, $before[0], $before[1]], $labels(ReadPreference::PreferReplica));
        ++$now;
        self::assertSame([$before[0], $before[2], $before[3], self::PRIMARY, $before[1]], $labels(ReadPreference::PreferReplica), 'back in its place');
        self::assertSame([false, true], [$order->isAvoided($before[0]), $order->isAvoided($before[1])]);
    }

    #[Test]
    public function takesTheFirstNodeThatOpensAndAvoidsTheOthers(): void
    {
        $order = new ReadOrder(zone: '');
        $nodes = $order->nodes(preference: ReadPreference::PreferReplica, primary: self::primary(), replicas: self::replicas());
        $asked = [];
        $running = $nodes[2][0]->label();
        $open = static function (Endpoint $node, bool $isReplica) use (&$asked, $running): Connection {
            $asked[] = [$node->label(), $isReplica];

            return $node->label() === $running ? self::connection($node) : throw ConnectionRefusedException::byNode(self::failure($node->label(), Execution::NotSent));
        };

        $found = $order->firstThatOpens($nodes, $open);

        self::assertInstanceOf(Connection::class, $found);
        self::assertSame($nodes[2][0]->label(), $found->node());
        self::assertSame(array_map(static fn(array $node): array => [$node[0]->label(), $node[1]], array_slice(array: $nodes, offset: 0, length: 3)), $asked);
        $after = self::labels($order->nodes(preference: ReadPreference::PreferReplica, primary: self::primary(), replicas: self::replicas()));
        self::assertSame([$nodes[2][0]->label(), $nodes[3][0]->label(), self::PRIMARY, $nodes[0][0]->label(), $nodes[1][0]->label()], $after);
    }

    #[Test]
    public function returnsTheLastFailureWhenNoNodeOpens(): void
    {
        $order = new ReadOrder(zone: '');
        $nodes = $order->nodes(preference: ReadPreference::Replica, primary: self::primary(), replicas: self::replicas());

        $failure = $order->firstThatOpens($nodes, static fn(Endpoint $node): Connection => throw ConnectionRefusedException::byNode(self::failure($node->label(), Execution::NotSent)));

        self::assertInstanceOf(ConnectionRefusedException::class, $failure);
        self::assertSame($nodes[3][0]->label(), $failure->diagnostics->node);
        self::assertNull($order->firstThatOpens([], static fn(Endpoint $node): Connection => self::connection($node)), 'no node, no failure');
    }

    /** @return iterable<string, array{ExchangeFailure, bool}> whether the search goes on after the failure */
    public static function failures(): iterable
    {
        $unsent = self::failure('10.0.1.1:7000', Execution::NotSent);
        $refused = self::failure('10.0.1.1:7000', Execution::Rejected);

        yield 'refused' => [ConnectionRefusedException::byNode($unsent), true];
        yield 'another role, or a copy that is not whole' => [RoleMismatchException::notReplica($unsent), true];
        yield 'loading' => [ServerLoadingException::byServer($refused), true];
        yield 'without its primary, and told not to serve' => [MasterDownException::byServer($refused), true];
        yield 'in a cluster that is down' => [ClusterDownException::byServer($refused), true];
        yield 'full' => [MaxClientsReachedException::byServer($refused), true];
        yield 'the call\'s deadline' => [OperationDeadlineExceededException::beforeItEnded($unsent), false];
        yield 'wrong credentials' => [WrongCredentialsException::byServer($refused), false];
        yield 'no permission' => [NoPermissionException::byServer($refused), false];
    }

    /** What only the configuration can fix is not hidden by another node, or a wrong ACL would send every read to the primary. */
    #[Test]
    #[DataProvider('failures')]
    public function passesOverANodeForItsStateNotForTheConfiguration(ExchangeFailure $failure, bool $goesOn): void
    {
        self::assertSame($goesOn, Unanswered::orNotReady($failure));

        $order = new ReadOrder(zone: '');
        $nodes = $order->nodes(preference: ReadPreference::Replica, primary: self::primary(), replicas: self::replicas());
        $asked = 0;
        $open = static function (Endpoint $node) use (&$asked, $failure): Connection {
            return ++$asked === 1 ? throw $failure : self::connection($node);
        };

        try {
            $found = $order->firstThatOpens($nodes, $open);
            self::assertSame([true, 2], [$goesOn && $found instanceof Connection, $asked]);
        } catch (ExchangeFailure $surfaced) {
            self::assertSame([$failure, false, 1], [$surfaced, $goesOn, $asked]);
        }
    }

    private static function primary(): Endpoint
    {
        return Endpoint::tcp('10.0.0.1', 7000);
    }

    /** @return list<Endpoint> */
    private static function replicas(): array
    {
        return array_map(static fn(string $label): Endpoint => Endpoint::tcp(explode(':', $label)[0], 7000), array_keys(self::ZONES));
    }

    /**
     * @param list<array{Endpoint, bool}> $order
     *
     * @return list<string>
     */
    private static function labels(array $order): array
    {
        return array_map(static fn(array $node): string => $node[0]->label(), $order);
    }

    private static function connection(Endpoint $node): Connection
    {
        return new Connection(new ClientConfig($node), static fn(): RecordedTransport => new RecordedTransport());
    }

    private static function failure(string $node, Execution $execution): Diagnostics
    {
        return new Diagnostics(node: $node, phase: Phase::Connect, execution: $execution);
    }
}
