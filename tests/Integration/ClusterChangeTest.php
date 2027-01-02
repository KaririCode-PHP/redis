<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use Closure;
use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Routing\ClusterDispatcher;
use KaririCode\Redis\Core\Routing\ClusterRouter;
use KaririCode\Redis\Core\Routing\ClusterScan;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Tests\Support\ClusterNodes;
use KaririCode\Redis\Tests\Support\NodeTraffic;
use KaririCode\Redis\Tests\Support\ServerConnection;
use KaririCode\Redis\Tests\Support\SlotMove;
use KaririCode\Redis\ValueObject\Command;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

/**
 * A client of a real cluster while it changes (kind F of SPEC-001 §15): a
 * slot that moves, a primary that dies, a planned failover, a replica that
 * hangs. Each test leaves the cluster whole for the next one, and the
 * mutation run, whose mutants run in parallel, leaves the group out.
 */
#[CoversClass(ClusterRouter::class)]
#[CoversClass(ClusterDispatcher::class)]
#[CoversClass(ClusterScan::class)]
#[Group('failover')]
final class ClusterChangeTest extends ClusterTestCase
{
    /** The cluster a test changes, until tearDown() finds it whole. */
    private ?ClusterNodes $changed = null;

    #[\Override]
    protected function tearDown(): void
    {
        $changed = $this->changed;
        if ($changed !== null) {
            self::eventually(static fn(): ?bool => $changed->isWhole() ? true : null, 'the cluster is whole again');
        }
        parent::tearDown();
    }

    /**
     * Scenario S14: a slot moves key by key while the client works. A key
     * that left is asked for at the node that takes the slot, which the
     * map does not record (`ASK`); a command whose keys are on both sides
     * waits until they are together (`TRYAGAIN`); once the slot has its new
     * owner, one redirect corrects the map (`MOVED`), a transaction's too.
     */
    #[Test]
    #[DataProvider('families')]
    public function followsASlotThatMovesKeyByKey(ServerFamily $family): void
    {
        $cluster = $this->changing($family);
        $traffic = new NodeTraffic();
        $client = self::client($family, traffic: $traffic);
        $late = self::client($family);
        [$tag] = self::keys();
        [$stays, $leaves, $new] = [$tag . 'stays', $tag . 'leaves', $tag . 'new'];
        $client->mset([$stays => '1', $leaves => '1']);
        self::assertSame('1', $late->get($stays), 'this client knows the slot where it was');
        $move = new SlotMove(cluster: $cluster, slot: $cluster->slotOf($tag), source: $cluster->primaryOf($tag), target: $cluster->primaryWithout($tag));

        $move->start();
        $move->carry($leaves);
        self::assertSame(2, $client->incr($leaves), 'it left');
        self::assertSame(2, $client->incr($stays), 'it is where the slot still is');
        self::assertTrue($client->set($new, 'made while the slot moves'));
        self::assertSame([3, '3'], $client->transaction(static fn(): array => [Command::of('INCR', $leaves), Command::of('GET', $leaves)])->replies()->values());
        self::assertSame(['INCR ' . $leaves, 'SET ' . $new . ' made while the slot moves', 'MULTI', 'INCR ' . $leaves, 'GET ' . $leaves, 'EXEC'], $traffic->sentTo($move->target));

        $waiting = new Client(new ClientConfig(
            endpoint: ClientConfig::fromDsn(self::clusterDsn($family))->endpoint,
            retry: self::retryingAfter(static fn() => $move->carry($stays)),
        ));
        self::assertSame(['2', '3'], $waiting->mget($stays, $leaves), 'half of the keys had left');

        $move->finish();
        self::assertSame(3, $client->incr($stays));
        $asked = count($traffic->sentTo($move->source));
        self::assertSame(4, $client->incr($stays));
        self::assertCount($asked, $traffic->sentTo($move->source), 'the map has the new owner after one redirect');
        self::assertSame([5, '5'], $late->transaction(static fn(): array => [Command::of('INCR', $stays), Command::of('GET', $stays)], watch: [$stays])->replies()->values());

        $back = $move->back();
        $back->start();
        $back->carry($stays, $leaves, $new);
        $back->finish();
        self::assertSame(3, $client->del($stays, $leaves, $new));
    }

    /**
     * Slots can move at once, with their keys (Redis 8.4 `CLUSTER MIGRATION
     * IMPORT`, Valkey 9.0 `CLUSTER MIGRATESLOTS`): the client writes all the
     * while, and every increment it saw acknowledged is there after.
     */
    #[Test]
    #[DataProvider('families')]
    public function losesNoWriteWhileSlotsMoveAtOnce(ServerFamily $family): void
    {
        $cluster = $this->changing($family);
        $client = self::client($family);
        [$tag] = self::keys();
        $keys = array_map(static fn(int $number): string => $tag . $number, range(1, 200));
        $slot = $cluster->slotOf($tag);
        $source = $cluster->primaryOf($tag);
        $target = $cluster->primaryWithout($tag);
        $rounds = 0;

        foreach ([[$source, $target], [$target, $source]] as [$from, $to]) {
            $asked = $family === ServerFamily::Valkey
                ? $cluster->call($from, 'CLUSTER', 'MIGRATESLOTS', 'SLOTSRANGE', $slot, $slot, 'NODE', $cluster->idOf($to))
                : $cluster->call($to, 'CLUSTER', 'MIGRATION', 'IMPORT', $slot, $slot);
            self::assertIsString($asked, 'the move began');
            do {
                $isMoved = $cluster->primaryOf($tag) === $to;
                foreach ($keys as $key) {
                    $client->incr($key);
                }
                ++$rounds;
            } while (!$isMoved);
        }

        self::assertSame(array_fill(0, 200, (string) $rounds), $client->mget(...$keys));
        self::assertSame(200, $client->del(...$keys));
    }

    /**
     * Scenario S13: the primary of a shard dies while it holds a command
     * it did not answer. The client says that it does not know whether
     * that one ran, and does not send it again; the failures after it say
     * that nothing ran, and end once the replica took over. While the dead
     * node is still listed, a new client finds the shard's primary too, and
     * a read that wants a replica fails rather than come from the primary.
     * When the node is back, it is a replica that answers such reads.
     */
    #[Test]
    #[DataProvider('families')]
    public function writesToTheNewPrimaryAfterTheOldOneDied(ServerFamily $family): void
    {
        $cluster = $this->changing($family);
        $client = self::client($family);
        [$key] = self::keys();
        $old = $cluster->primaryOf($key);
        $new = $cluster->replicaOf($key);
        self::assertSame(1, $client->incr($key));

        $operator = ServerConnection::open('tcp://' . $old);
        self::assertSame(2, $operator->call('INCR', $key));
        self::assertSame(1, $operator->call('WAIT', 1, 2_000), 'the replica has the two increments');
        $operator->send('DEBUG', 'SLEEP', 1);
        $operator->send('SHUTDOWN', 'NOSAVE', 'NOW');
        usleep(200_000);
        self::assertSame(Execution::Unknown, self::executionOf(static fn(): int => $client->incr($key)));

        $failures = [];
        $value = self::eventually(static function () use ($client, $key, &$failures): ?int {
            $value = null;
            $failures[] = self::executionOf(static function () use ($client, $key, &$value): void {
                $value = $client->incr($key);
            });

            return $value;
        }, 'the replica takes over');
        self::assertSame([], array_filter($failures, static fn(?Execution $execution): bool => $execution === Execution::Unknown), 'nothing else was left unknown');
        self::assertSame(3, $value, 'the increment without a reply had not run, and was not sent again');

        self::assertSame(4, self::client($family)->incr($key), 'a new client, while the dead node is listed');
        self::assertSame('4', $client->withReadPreference(ReadPreference::PreferReplica)->get($key));
        try {
            $client->withReadPreference(ReadPreference::Replica)->get($key);
            self::fail('the shard has no replica up');
        } catch (NoReplicaAvailableException $none) {
            self::assertSame($new, $none->diagnostics->node);
        }

        self::eventually(static fn(): ?bool => $cluster->isWhole() ? true : null, 'the old primary is back');
        self::assertFalse($cluster->isPrimary($old));
        self::assertSame(1, self::client($family)->del($key));
    }

    /**
     * A planned failover in the middle of a scan, whose cursor means
     * nothing to the new primary: the scan starts that shard again there,
     * so every key comes at least once. The reads of the same client that
     * want a replica go to the old primary from then on.
     */
    #[Test]
    #[DataProvider('families')]
    public function finishesAScanWhosePrimaryChanged(ServerFamily $family): void
    {
        $cluster = $this->changing($family);
        $traffic = new NodeTraffic();
        $client = self::client($family, '?read_preference=replica', $traffic);
        [$tag] = self::keys();
        $keys = array_map(static fn(int $number): string => $tag . $number, range(1, 2_000));
        $client->mset(array_fill_keys($keys, 'x'));
        $old = $cluster->primaryOf($tag);
        $new = $cluster->replicaOf($tag);

        $found = [];
        foreach ($client->scan(match: $tag . '*', count: 100) as $key) {
            if ($found === []) {
                self::failOver($cluster, $old, $new);
            }
            $found[$key] = true;
        }

        self::assertCount(2_000, $found);
        self::assertTrue($client->set($tag . '1', 'after'));
        self::assertContains('SET ' . $tag . '1 after', $traffic->sentTo($new));
        self::assertSame('after', self::eventually(static fn(): ?string => $client->get($tag . '1') === 'after' ? 'after' : null, 'the replica has the write'));
        self::assertContains('GET ' . $tag . '1', $traffic->sentTo($old));
        self::assertSame(2_000, $client->del(...$keys));
    }

    /** The primary changes between `WATCH` and `EXEC`: nothing runs, and the next try does. */
    #[Test]
    #[DataProvider('families')]
    public function abortsATransactionWhosePrimaryChanged(ServerFamily $family): void
    {
        $cluster = $this->changing($family);
        $client = self::client($family);
        [$key] = self::keys();
        $client->set($key, '1');
        $old = $cluster->primaryOf($key);
        $new = $cluster->replicaOf($key);
        $double = static fn(): array => [Command::of('SET', $key, (string) (2 * (int) $client->get($key)))];

        $aborted = $client->transaction(static function () use ($cluster, $old, $new, $double): array {
            $commands = $double();
            self::failOver($cluster, $old, $new);

            return $commands;
        }, watch: [$key]);
        self::assertTrue($aborted->isAborted());
        self::assertSame('1', $client->get($key));
        self::assertTrue($client->transaction($double, watch: [$key])->isCommitted());
        self::assertSame('2', $cluster->call($new, 'GET', $key));
        self::assertSame(1, $client->del($key));
    }

    /** A replica that hangs costs one read budget: the read goes on to the primary, and so do the next ones, at once. */
    #[Test]
    #[DataProvider('families')]
    public function readsFromThePrimaryWhenTheReplicaHangs(ServerFamily $family): void
    {
        $cluster = $this->changing($family);
        $traffic = new NodeTraffic();
        $client = self::client($family, '?read_preference=prefer_replica&read_timeout=200', $traffic);
        [$key] = self::keys();
        $client->set($key, 'here');
        $replica = $cluster->replicaOf($key);
        self::assertSame('here', self::eventually(static fn(): ?string => $client->get($key), 'the replica has the key'));
        self::assertContains('GET ' . $key, $traffic->sentTo($replica));

        ServerConnection::open('tcp://' . $replica)->send('DEBUG', 'SLEEP', 1.5);
        usleep(200_000);
        $start = hrtime(true);
        self::assertSame('here', $client->get($key));
        $first = hrtime(true);
        self::assertSame('here', $client->get($key));

        self::assertLessThan(1_000, ($first - $start) / 1e6, 'the replica slept longer');
        self::assertLessThan(200, (hrtime(true) - $first) / 1e6, 'the second read did not wait for it');
        self::assertSame(1, $client->del($key));
    }

    /** The cluster of a family, which this test changes. */
    private function changing(ServerFamily $family): ClusterNodes
    {
        return $this->changed = self::cluster($family);
    }

    /** Swaps a primary and its replica, as an operator does before maintenance, and waits until both know. */
    private static function failOver(ClusterNodes $cluster, string $old, string $new): void
    {
        self::assertSame('OK', $cluster->call($new, 'CLUSTER', 'FAILOVER'));
        self::eventually(static fn(): ?bool => $cluster->isPrimary($new) === true && $cluster->isPrimary($old) === false ? true : null, 'the roles are swapped');
    }

    /**
     * What the client says about the command of a call that failed; null
     * when it succeeded.
     *
     * @param Closure(): mixed $call
     */
    private static function executionOf(Closure $call): ?Execution
    {
        try {
            $call();

            return null;
        } catch (ExchangeFailure $failure) {
            return $failure->diagnostics->execution;
        }
    }

    /**
     * A policy that retries once $wait has run, for a moment the client
     * must wait for.
     *
     * @param Closure(): void $wait
     */
    private static function retryingAfter(Closure $wait): RetryPolicy
    {
        return new readonly class ($wait) implements RetryPolicy {
            /** @param Closure(): void $wait */
            public function __construct(private Closure $wait) {}

            #[\Override]
            public function shouldRetry(Throwable $error, int $attempt): bool
            {
                return $attempt === 1;
            }

            #[\Override]
            public function delayMilliseconds(Throwable $error, int $attempt): int
            {
                ($this->wait)();

                return 0;
            }
        };
    }
}
