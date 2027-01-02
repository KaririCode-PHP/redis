<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Core\Routing\ClusterDispatcher;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\KeysSpanSlotsException;
use KaririCode\Redis\Exception\RedirectLimitExceededException;
use KaririCode\Redis\Exception\TransactionDiscardedException;
use KaririCode\Redis\Exception\TryAgainException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\Tests\Support\SimulatedServers;
use KaririCode\Redis\ValueObject\Command;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Transactions in a cluster (SPEC-001 §8.3): one goes whole to the primary
 * of its slot, whole to the node a redirect names, and runs again when the
 * node refused it for its own state, since the server then ran nothing.
 */
#[CoversClass(Client::class)]
#[CoversClass(ClusterDispatcher::class)]
final class ClusterTransactionTest extends TestCase
{
    private const string FIRST = '10.0.0.1:7000';

    private const string SECOND = '10.0.0.2:7000';

    /** A key of the first shard. */
    private const string KEY = 'cart:1';

    /** Redis refuses the queued command of a slot that moved; Valkey 9 refuses `EXEC`. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function followsASlotThatMovedWithTheWholeTransaction(bool $refusesAtExec): void
    {
        [$client, $servers] = self::client();
        $servers->refusesAtExec = $refusesAtExec;
        $client->set(self::KEY, '1');
        $servers->move(self::KEY, to: 2);

        $result = $client->transaction(static fn(): array => [Command::of('INCR', self::KEY), Command::of('GET', self::KEY)]);

        self::assertSame([2, '2'], $result->replies()->values());
        self::assertSame(['MULTI', 'INCR ' . self::KEY, 'GET ' . self::KEY, 'EXEC'], $servers->sentTo(self::SECOND));

        self::assertSame([3], $client->transaction(static fn(): array => [Command::of('INCR', self::KEY)])->replies()->values());
        self::assertCount(5, $servers->sentTo(self::FIRST), 'SET and the first transaction: the next one goes to the new owner at once');
    }

    /** While a slot migrates, a transaction on a key that left goes to the new owner after ASKING, each time. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function followsAKeyThatLeftAMigratingSlot(bool $refusesAtExec): void
    {
        [$client, $servers] = self::client();
        $servers->refusesAtExec = $refusesAtExec;
        $client->set(self::KEY, '1');
        $servers->migrate(self::KEY, to: 2);

        self::assertSame([2], $client->transaction(static fn(): array => [Command::of('INCR', self::KEY)])->replies()->values());
        self::assertSame([3], $client->transaction(static fn(): array => [Command::of('INCR', self::KEY)])->replies()->values());
        self::assertCount(7, $servers->sentTo(self::FIRST), 'SET, then each transaction first: the slot is still its own');
        self::assertCount(6, $servers->sentTo(self::SECOND));
    }

    /** `WATCH`, the reads of the build and the transaction all go to the node that has the keys now. */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function watchesAKeyWhereARedirectSendsIt(bool $hasMoved): void
    {
        [$client, $servers] = self::client();
        $client->set(self::KEY, '5');
        $hasMoved ? $servers->move(self::KEY, to: 2) : $servers->migrate(self::KEY, to: 2);

        $result = $client->transaction(static fn(): array => [Command::of('SET', self::KEY, (string) ((int) $client->get(self::KEY) - 1))], watch: [self::KEY]);

        self::assertTrue($result->isCommitted());
        self::assertSame('4', $client->get(self::KEY));
        self::assertSame(['WATCH ' . self::KEY, 'GET ' . self::KEY, 'MULTI', 'SET ' . self::KEY . ' 4', 'EXEC'], array_slice(array: $servers->sentTo(self::SECOND), offset: 0, length: 5));
    }

    /** Another client's write to a watched key aborts the transaction on the node a redirect named too. */
    #[Test]
    public function abortsWhenAWatchedKeyChangedOnTheNewOwner(): void
    {
        [$client, $servers] = self::client();
        [$other] = self::client($servers);
        $client->set(self::KEY, '5');
        $servers->migrate(self::KEY, to: 2);

        $result = $client->transaction(static function () use ($other): array {
            $other->set(self::KEY, '9');

            return [Command::of('SET', self::KEY, '4')];
        }, watch: [self::KEY]);

        self::assertTrue($result->isAborted());
        self::assertSame('9', $client->get(self::KEY));
    }

    /**
     * A slot that moves between `WATCH` and `EXEC` leaves the `WATCH`
     * behind, so the transaction is aborted, not sent on; built again, it
     * goes to the new owner.
     */
    #[Test]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function abortsWhenTheSlotMovedAfterTheWatch(bool $refusesAtExec, bool $isMigrating): void
    {
        [$client, $servers] = self::client();
        $servers->refusesAtExec = $refusesAtExec;
        $client->set(self::KEY, '5');

        $aborted = $client->transaction(static function () use ($servers, $isMigrating): array {
            $isMigrating ? $servers->migrate(self::KEY, to: 2) : $servers->move(self::KEY, to: 2);

            return [Command::of('INCR', self::KEY)];
        }, watch: [self::KEY]);

        self::assertTrue($aborted->isAborted());
        self::assertSame([], $servers->sentTo(self::SECOND), 'never sent on without its WATCH');
        self::assertSame([6], $client->transaction(static fn(): array => [Command::of('INCR', self::KEY)], watch: [self::KEY])->replies()->values());
    }

    /**
     * The node closes the idle socket after `WATCH`, and the `WATCH` goes
     * with it: nothing is sent, on a new socket or to another node, and the
     * write of another client stands. The second node took the `WATCH`
     * after `ASKING`, so the transaction would go there after one as well.
     */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([self::FIRST, false])]
    #[TestWith([self::SECOND, true])]
    public function abortsWhenTheNodeClosedTheIdleSocketThatHeldTheWatch(string $node, bool $isMigrating): void
    {
        [$client, $servers] = self::client();
        [$other] = self::client($servers);
        $client->set(self::KEY, '5');
        if ($isMigrating) {
            $servers->migrate(self::KEY, to: 2);
        }

        $sent = $opened = [];
        $result = $client->transaction(static function () use ($other, $servers, $node, &$sent, &$opened): array {
            $other->set(self::KEY, '9');
            $servers->closeClientsOf($node);
            [$sent, $opened] = [[$servers->sentTo(self::FIRST), $servers->sentTo(self::SECOND)], $servers->opened];

            return [Command::of('SET', self::KEY, '4')];
        }, watch: [self::KEY]);

        self::assertTrue($result->isAborted(), 'a new socket holds no WATCH');
        self::assertSame($sent, [$servers->sentTo(self::FIRST), $servers->sentTo(self::SECOND)], 'nothing sent after the socket closed');
        self::assertSame($opened, $servers->opened, 'no socket opened for it');
        self::assertSame('9', $client->get(self::KEY));
    }

    /** `TRYAGAIN` and `CLUSTERDOWN` say that nothing ran: the policy decides, as for a single command (§8.5). */
    #[Test]
    public function runsAgainWhenTheNodeRefusedForItsOwnState(): void
    {
        [$client, $servers] = self::client();
        $servers->refuse(self::FIRST, 'INCR', 'TRYAGAIN Multiple keys request during rehashing of slot');
        $servers->refuse(self::FIRST, 'EXEC', 'CLUSTERDOWN The cluster is down', times: 2);

        self::assertSame([1], $client->transaction(static fn(): array => [Command::of('INCR', self::KEY)])->replies()->values());
        self::assertSame(3, substr_count(implode("\n", $servers->sentTo(self::FIRST)), 'EXEC'), 'a refused command, then a refused EXEC');
    }

    #[Test]
    public function throwsTheLastRefusalOfTheNodeWhenThePolicyGivesUp(): void
    {
        [$client, $servers] = self::client();
        $servers->refuse(self::FIRST, 'INCR', 'CLUSTERDOWN The cluster is down', times: 9);

        try {
            $client->transaction(static fn(): array => [Command::of('INCR', self::KEY)]);
            self::fail('CLUSTERDOWN was expected');
        } catch (ClusterDownException $refused) {
            self::assertSame([3, Execution::Rejected, 'INCR'], [$refused->diagnostics->attempt, $refused->diagnostics->execution, $refused->diagnostics->command]);
        }

        self::assertSame([], $servers->shardOf(self::KEY)->values);
    }

    /** A watched transaction never runs again by itself, but the client reads the map again for the next call. */
    #[Test]
    public function throwsTheRefusalOfTheNodeOfAWatchedTransactionAtOnce(): void
    {
        [$client, $servers] = self::client();

        try {
            $client->transaction(static function () use ($servers): array {
                $servers->refuse(self::FIRST, 'INCR', 'TRYAGAIN Multiple keys request during rehashing of slot');

                return [Command::of('INCR', self::KEY)];
            }, watch: [self::KEY]);
            self::fail('TRYAGAIN was expected');
        } catch (TryAgainException $refused) {
            self::assertSame(Execution::Rejected, $refused->diagnostics->execution);
        }

        self::assertSame(1, substr_count(implode("\n", $servers->sentTo(self::FIRST)), 'EXEC'));
    }

    /** A command the server refuses for itself discards the transaction, as on one node. */
    #[Test]
    public function namesTheQueuedCommandTheServerRefused(): void
    {
        [$client, $servers] = self::client();
        $servers->refuse(self::FIRST, 'INCR', "ERR wrong number of arguments for 'incr' command");

        try {
            $client->transaction(static fn(): array => [Command::of('SET', self::KEY, '1'), Command::of('INCR', self::KEY)]);
            self::fail('RD_4678 was expected');
        } catch (TransactionDiscardedException $discarded) {
            self::assertSame(['INCR', 1], [$discarded->diagnostics->command, $discarded->diagnostics->attempt]);
        }
    }

    /** A server that refuses `MULTI` ran the commands before the redirect, so nothing goes on to the node it names. */
    #[Group('fail-closed')]
    #[Test]
    public function followsNoRedirectOnceACommandRanOutsideTheTransaction(): void
    {
        [$client, $servers] = self::client();
        $client->set(self::KEY, '1');
        $servers->move(self::KEY, to: 2);
        $servers->refuse(self::FIRST, 'MULTI', "NOPERM User app has no permissions to run the 'multi' command");

        try {
            $client->transaction(static fn(): array => [Command::of('PUBLISH', 'news', 'x'), Command::of('INCR', self::KEY)]);
            self::fail('RD_4652 was expected');
        } catch (UnexpectedReplyException $ran) {
            self::assertSame(['PUBLISH', Execution::Executed], [$ran->diagnostics->command, $ran->diagnostics->execution]);
        }

        self::assertSame([], $servers->sentTo(self::SECOND));
    }

    /** The sixth redirect of one attempt ends it with RD_4700; nothing ran (SPEC-001 §7.3). */
    #[Test]
    public function failsWithRd4700AtTheSixthRedirect(): void
    {
        [$client, $servers] = self::client();
        $servers->refuse(self::FIRST, 'INCR', 'ASK 1420 10.0.0.1:7000', times: 9);

        try {
            $client->transaction(static fn(): array => [Command::of('INCR', self::KEY)]);
            self::fail('RD_4700 was expected');
        } catch (RedirectLimitExceededException $error) {
            self::assertSame([6, 'INCR', Execution::Rejected], [$error->diagnostics->redirects, $error->diagnostics->command, $error->diagnostics->execution]);
        }
    }

    /** Every key, watched and queued, shares one slot; checked before MULTI is sent (ADR-011). */
    #[Group('fail-closed')]
    #[Test]
    public function refusesKeysOfTwoSlotsBeforeItSendsThem(): void
    {
        [$client, $servers] = self::client();

        foreach ([[], [self::KEY]] as $watch) {
            try {
                $client->transaction(static fn(): array => [Command::of('INCR', self::KEY), Command::of('INCR', 'cart:2')], watch: $watch);
                self::fail('RD_4703 was expected');
            } catch (KeysSpanSlotsException $error) {
                self::assertSame('[RD_4703]', substr(string: $error->getMessage(), offset: 0, length: 9));
            }
        }

        self::assertSame(['WATCH ' . self::KEY, 'UNWATCH'], $servers->sentTo(self::FIRST));
    }

    /**
     * A client that retries without a delay, and the servers it talks to.
     *
     * @return array{Client, SimulatedServers}
     */
    private static function client(?SimulatedServers $servers = null): array
    {
        $servers ??= SimulatedServers::cluster();
        $config = new ClientConfig(endpoint: $servers->endpoint(), retry: new DefaultRetryPolicy(random: static fn(int $min, int $max): int => $min));

        return [new Client($config, $servers->transports()), $servers];
    }
}
