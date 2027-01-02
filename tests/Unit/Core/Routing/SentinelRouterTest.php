<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Routing\SentinelRouter;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\NotAuthenticatedException;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\RoleMismatchException;
use KaririCode\Redis\Exception\SentinelMasterUnknownException;
use KaririCode\Redis\Exception\SentinelUnreachableException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\Tests\Support\ScriptedNetwork;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Sentinel router of SPEC-001 §7.2 over a scripted network: the order
 * the Sentinels are asked in, the `ROLE` check of the node they name, the
 * pause while a failover ends, the three errors of §9.1 and the signals
 * of §7.4 that make it ask again.
 */
#[CoversClass(SentinelRouter::class)]
final class SentinelRouterTest extends TestCase
{
    private const string HELLO = "%2\r\n+server\r\n+redis\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    private const string MASTER = "*3\r\n$6\r\nmaster\r\n:0\r\n*0\r\n";

    private const string REPLICA = "*5\r\n$5\r\nslave\r\n$8\r\n10.0.0.6\r\n:6379\r\n$9\r\nconnected\r\n:0\r\n";

    private const string UNKNOWN = "_\r\n";

    /** @var list<int> the pauses the router asked for, in milliseconds */
    private array $pauses = [];

    #[Test]
    public function opensTheNodeTheSentinelsNameAfterItAnswersRoleAsAPrimary(): void
    {
        $sentinel = self::sentinel(self::named('10.0.0.5'));
        $node = self::node(self::MASTER);
        $network = new ScriptedNetwork(['10.0.0.1:26379' => [$sentinel], '10.0.0.5:6379' => [$node]]);
        $router = $this->router($network, credentials: new Credentials('watcher', 'sentinel-secret'));

        $primary = $router->primary(Deadline::in(1_000), new Attempt());
        $again = $router->primary(Deadline::in(1_000), new Attempt(number: 2));

        self::assertSame($primary, $again, 'an open connection is kept');
        self::assertSame('10.0.0.5:6379', $primary->node());
        self::assertSame(['10.0.0.1:26379', '10.0.0.5:6379'], $network->opened);
        self::assertStringContainsString("\$4\r\nAUTH\r\n\$7\r\nwatcher\r\n\$15\r\nsentinel-secret\r\n", $sentinel->written);
        self::assertStringEndsWith(self::bytes('SENTINEL', 'get-master-addr-by-name', 'cache'), $sentinel->written);
        self::assertStringNotContainsString('SELECT', $sentinel->written, 'a Sentinel has no databases');
        self::assertFalse($sentinel->isOpen(), 'the question has its own connection, closed after the answer');
        self::assertStringContainsString("\$4\r\nAUTH\r\n\$3\r\napp\r\n\$10\r\napp-secret\r\n", $node->written);
        self::assertStringEndsWith(self::bytes('SELECT', '2') . self::bytes('ROLE'), $node->written);
        self::assertSame('redis', $router->server()?->name);
        self::assertTrue($router->canFindAnotherPrimary());
        self::assertSame([], $this->pauses);
    }

    /**
     * Scenario S11: the first Sentinel is down; the next one answers and
     * moves to the front, so the next search asks it first.
     */
    #[Test]
    public function asksTheNextSentinelWhenOneIsDownAndTheOneThatAnsweredFirstNextTime(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.2:26379' => [self::sentinel(self::named('10.0.0.5')), self::sentinel(self::named('10.0.0.5'))],
            '10.0.0.5:6379' => [self::node(self::MASTER), self::node(self::MASTER)],
        ]);
        $router = $this->router($network, sentinels: ['10.0.0.1', '10.0.0.2', '10.0.0.3']);

        $router->primary(Deadline::in(1_000), new Attempt());
        $router->close();
        $router->primary(Deadline::in(1_000), new Attempt());

        self::assertSame(['10.0.0.1:26379', '10.0.0.2:26379', '10.0.0.5:6379', '10.0.0.2:26379', '10.0.0.5:6379'], $network->opened);
    }

    /** The Sentinels' order changes only when a Sentinel other than the first names the primary. */
    #[Test]
    public function keepsTheOrderOfTheOthersWhenOneMovesToTheFront(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.2:26379' => [self::sentinel(self::UNKNOWN)],
            '10.0.0.3:26379' => [self::sentinel(self::named('10.0.0.5'))],
            '10.0.0.5:6379' => [self::node(self::MASTER), self::node(self::MASTER)],
        ]);
        $router = $this->router($network, sentinels: ['10.0.0.1', '10.0.0.2', '10.0.0.3']);

        $router->primary(Deadline::in(1_000), new Attempt());
        $router->close();
        try {
            $router->primary(Deadline::in(1_000), new Attempt());
            self::fail('the third Sentinel answers once');
        } catch (SentinelUnreachableException) {
            self::assertSame(['10.0.0.3:26379', '10.0.0.1:26379', '10.0.0.2:26379'], array_slice($network->opened, 4), 'the answering one first, then the others in their order');
        }
    }

    /**
     * Scenario S12: a Sentinel returns a stale address; the node answers
     * `ROLE` as a replica, the router waits 250 ms and asks again, and the
     * Sentinels name the new primary.
     */
    #[Test]
    public function waitsAndAsksAgainWhenTheNodeTheyNameIsNotThePrimary(): void
    {
        $stale = self::node(self::REPLICA);
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel(self::named('10.0.0.5')), self::sentinel(self::named('10.0.0.6'))],
            '10.0.0.5:6379' => [$stale],
            '10.0.0.6:6379' => [self::node(self::MASTER)],
        ]);
        $router = $this->router($network);

        $primary = $router->primary(Deadline::in(5_000), new Attempt());

        self::assertSame('10.0.0.6:6379', $primary->node());
        self::assertSame([250], $this->pauses);
        self::assertFalse($stale->isOpen(), 'the replica was let go');
        self::assertSame(['10.0.0.1:26379', '10.0.0.5:6379', '10.0.0.1:26379', '10.0.0.6:6379'], $network->opened);
    }

    /** The pause is a quarter of a second of the process's own time, unless a test counts it. */
    #[Test]
    public function pausesAQuarterOfASecondByDefault(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel(self::named('10.0.0.5')), self::sentinel(self::named('10.0.0.6'))],
            '10.0.0.5:6379' => [self::node(self::REPLICA)],
            '10.0.0.6:6379' => [self::node(self::MASTER)],
        ]);
        $service = new SentinelService(name: 'cache', sentinels: [Endpoint::tcp('10.0.0.1', 26379)]);
        $router = new SentinelRouter(new ClientConfig(endpoint: $service, database: 2), $network->transports());

        $start = hrtime(true);
        $router->primary(Deadline::in(5_000), new Attempt());
        $elapsedMs = intdiv(hrtime(true) - $start, 1_000_000);

        self::assertGreaterThanOrEqual(250, $elapsedMs);
        self::assertLessThan(1_000, $elapsedMs);
    }

    #[Test]
    #[Group('fail-closed')]
    public function failsWithTheRoleMismatchWhenTheDeadlineComesBeforeThePause(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel(self::named('10.0.0.5'))],
            '10.0.0.5:6379' => [self::node(self::REPLICA)],
        ]);

        try {
            $this->router($network)->primary(Deadline::in(200), new Attempt(number: 3));
            self::fail('a replica is not a primary');
        } catch (RoleMismatchException $mismatch) {
            self::assertSame('10.0.0.5:6379', $mismatch->diagnostics->node);
            self::assertSame('slave connected', $mismatch->diagnostics->serverError);
            self::assertSame(3, $mismatch->diagnostics->attempt);
            self::assertSame([], $this->pauses);
        }
    }

    #[Test]
    public function waitsWithoutEndForAPrimaryWhenTheCallHasNoDeadline(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel(self::named('10.0.0.5')), self::sentinel(self::named('10.0.0.5')), self::sentinel(self::named('10.0.0.5'))],
            '10.0.0.5:6379' => [self::node(self::REPLICA), self::node(self::REPLICA), self::node(self::MASTER)],
        ]);
        $router = $this->router($network);

        self::assertSame(ConnectionState::Ready, $router->primary(Deadline::none(), new Attempt())->state());
        self::assertSame([250, 250], $this->pauses);
        self::assertSame(3, $network->opensTo('10.0.0.5:6379'), 'the same node, asked about again');
    }

    /** @return iterable<string, array{array<string, list<RecordedTransport>>}> */
    public static function servicesNoSentinelKnows(): iterable
    {
        yield 'then the last one down' => [['10.0.0.1:26379' => [self::sentinel(self::UNKNOWN)]]];
        yield 'the last one, in RESP2' => [['10.0.0.3:26379' => [self::sentinel("*-1\r\n")]]];
        yield 'every one' => [['10.0.0.1:26379' => [self::sentinel(self::UNKNOWN)], '10.0.0.2:26379' => [self::sentinel(self::UNKNOWN)], '10.0.0.3:26379' => [self::sentinel(self::UNKNOWN)]]];
    }

    /**
     * A Sentinel that said `null` makes the end RD_4731, even when the
     * others were down: the service is what the configuration must fix.
     *
     * @param array<string, list<RecordedTransport>> $sockets
     */
    #[Test]
    #[DataProvider('servicesNoSentinelKnows')]
    #[Group('fail-closed')]
    public function failsWhenEverySentinelThatAnsweredKnowsNoSuchService(array $sockets): void
    {
        $this->expectException(SentinelMasterUnknownException::class);

        $this->router(new ScriptedNetwork($sockets), sentinels: ['10.0.0.1', '10.0.0.2', '10.0.0.3'])->primary(Deadline::in(1_000), new Attempt());
    }

    #[Test]
    public function failsWhenNoSentinelAnswersWithHowTheLastFailed(): void
    {
        $silent = new RecordedTransport(incoming: [self::HELLO, new IoFailure(fault: IoFault::Reset, detail: 'Connection reset by peer')]);
        $network = new ScriptedNetwork(['10.0.0.2:26379' => [$silent]]);

        try {
            $this->router($network, sentinels: ['10.0.0.1', '10.0.0.2'])->primary(Deadline::in(1_000), new Attempt(number: 2, idempotent: true));
            self::fail('no Sentinel answered');
        } catch (SentinelUnreachableException $unreachable) {
            $diagnostics = $unreachable->diagnostics;
            self::assertSame('10.0.0.1:26379,10.0.0.2:26379/cache', $diagnostics->node);
            self::assertSame(Phase::Read, $diagnostics->phase);
            self::assertSame(Execution::NotSent, $diagnostics->execution, 'the caller\'s command went nowhere');
            self::assertSame('SENTINEL GET-MASTER-ADDR-BY-NAME', $diagnostics->command);
            self::assertSame('Connection reset by peer', $diagnostics->systemError);
            self::assertSame([2, true], [$diagnostics->attempt, $diagnostics->idempotent]);
        }
    }

    #[Test]
    public function reportsTheConnectBudgetOfTheLastSentinelThatRefused(): void
    {
        $network = new ScriptedNetwork(['10.0.0.1:26379' => [new RecordedTransport(opens: [new IoFailure(fault: IoFault::TimedOut, detail: 'timed out')])]]);

        try {
            $this->router($network)->primary(Deadline::in(1_000), new Attempt());
            self::fail('the Sentinel did not answer');
        } catch (SentinelUnreachableException $unreachable) {
            self::assertSame(Phase::Connect, $unreachable->diagnostics->phase);
            self::assertSame(250, $unreachable->diagnostics->limitMs, 'a Sentinel gets 250 ms to connect');
            self::assertSame('timed out', $unreachable->diagnostics->systemError);
        }
    }

    /** An error reply means the configuration must change: the other Sentinels are not asked. */
    #[Test]
    public function endsTheSearchWithTheErrorASentinelAnswers(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel("-NOAUTH Authentication required.\r\n")],
            '10.0.0.2:26379' => [self::sentinel(self::named('10.0.0.5'))],
        ]);

        try {
            $this->router($network, sentinels: ['10.0.0.1', '10.0.0.2'])->primary(Deadline::in(1_000), new Attempt());
            self::fail('the Sentinel refused the question');
        } catch (NotAuthenticatedException $refused) {
            self::assertSame('10.0.0.1:26379', $refused->diagnostics->node);
            self::assertSame(['10.0.0.1:26379'], $network->opened);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function endsTheSearchWhenASentinelAnswersAnotherShape(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel("*1\r\n$8\r\n10.0.0.5\r\n")],
            '10.0.0.2:26379' => [self::sentinel(self::named('10.0.0.5'))],
        ]);

        try {
            $this->router($network, sentinels: ['10.0.0.1', '10.0.0.2'])->primary(Deadline::in(1_000), new Attempt());
            self::fail('an address is a host and a port');
        } catch (UnexpectedReplyException $unexpected) {
            self::assertSame('10.0.0.1:26379', $unexpected->diagnostics->node);
            self::assertSame(['10.0.0.1:26379'], $network->opened);
        }
    }

    /** A Sentinel that hangs costs 500 ms, not the read budget of the client's commands, and the next one is asked. */
    #[Test]
    public function givesASentinelHalfASecondForItsReply(): void
    {
        $hung = static fn(): RecordedTransport => new RecordedTransport(incoming: [self::HELLO, new IoFailure(fault: IoFault::TimedOut)]);
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [$hung(), $hung()],
            '10.0.0.2:26379' => [self::sentinel(self::named('10.0.0.5'))],
            '10.0.0.5:6379' => [self::node(self::MASTER)],
        ]);

        self::assertSame('10.0.0.5:6379', $this->router($network, sentinels: ['10.0.0.1', '10.0.0.2'])->primary(Deadline::in(1_000), new Attempt())->node());
        try {
            $this->router($network)->primary(Deadline::in(1_000), new Attempt());
            self::fail('the only Sentinel hung');
        } catch (SentinelUnreachableException $unreachable) {
            self::assertSame([Phase::Read, 500], [$unreachable->diagnostics->phase, $unreachable->diagnostics->limitMs]);
        }
    }

    #[Test]
    public function endsTheSearchWhenTheOperationsDeadlinePasses(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [new RecordedTransport(incoming: [self::HELLO, new IoFailure(fault: IoFault::TimedOut)])],
            '10.0.0.2:26379' => [self::sentinel(self::named('10.0.0.5'))],
        ]);

        try {
            $this->router($network, sentinels: ['10.0.0.1', '10.0.0.2'])->primary(Deadline::in(400), new Attempt());
            self::fail('the operation ran out of time');
        } catch (OperationDeadlineExceededException) {
            self::assertSame(['10.0.0.1:26379'], $network->opened);
        }
    }

    /** @return iterable<string, array{ExchangeFailure}> */
    public static function demotions(): iterable
    {
        $diagnostics = new Diagnostics(node: '10.0.0.5:6379', phase: Phase::Read, execution: Execution::Rejected);

        yield 'READONLY' => [ReadOnlyReplicaException::byServer($diagnostics)];
        yield 'LOADING' => [ServerLoadingException::byServer($diagnostics)];
        yield 'MASTERDOWN' => [MasterDownException::byServer($diagnostics)];
    }

    /** SPEC-001 §7.4: these replies from the primary make the next attempt ask the Sentinels again. */
    #[Test]
    #[DataProvider('demotions')]
    public function asksTheSentinelsAgainAfterTheNodeSaysItIsNotThePrimary(ExchangeFailure $failure): void
    {
        $old = self::node(self::MASTER);
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel(self::named('10.0.0.5')), self::sentinel(self::named('10.0.0.6'))],
            '10.0.0.5:6379' => [$old],
            '10.0.0.6:6379' => [self::node(self::MASTER)],
        ]);
        $router = $this->router($network);
        $first = $router->primary(Deadline::in(1_000), new Attempt());

        $router->failed($failure);
        $second = $router->primary(Deadline::in(1_000), new Attempt(number: 2));

        self::assertFalse($old->isOpen());
        self::assertNotSame($first, $second);
        self::assertSame('10.0.0.6:6379', $second->node());
    }

    #[Test]
    public function keepsItsConnectionAfterAnyOtherFailure(): void
    {
        $node = self::node(self::MASTER);
        $network = new ScriptedNetwork(['10.0.0.1:26379' => [self::sentinel(self::named('10.0.0.5'))], '10.0.0.5:6379' => [$node]]);
        $router = $this->router($network);
        $primary = $router->primary(Deadline::in(1_000), new Attempt());

        $router->failed(WrongTypeException::byServer(new Diagnostics(node: '10.0.0.5:6379', phase: Phase::Read, execution: Execution::Rejected)));

        self::assertTrue($node->isOpen());
        self::assertSame($primary, $router->primary(Deadline::in(1_000), new Attempt()));
        self::assertSame(['10.0.0.1:26379', '10.0.0.5:6379'], $network->opened);
    }

    /** A Sentinel closes the clients of the primary it demotes (`CLIENT KILL`): the next attempt asks again. */
    #[Test]
    public function asksAgainWhenTheServerClosedTheIdleConnection(): void
    {
        $old = self::node(self::MASTER);
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel(self::named('10.0.0.5')), self::sentinel(self::named('10.0.0.6'))],
            '10.0.0.5:6379' => [$old],
            '10.0.0.6:6379' => [self::node(self::MASTER)],
        ]);
        $router = $this->router($network);
        $router->primary(Deadline::in(1_000), new Attempt());

        $old->closeByPeer();

        self::assertSame('10.0.0.6:6379', $router->primary(Deadline::in(1_000), new Attempt())->node());
    }

    #[Test]
    public function opensTheSameConnectionAgainWhenTheSentinelsNameTheSameNode(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [self::sentinel(self::named('10.0.0.5')), self::sentinel(self::named('10.0.0.5'))],
            '10.0.0.5:6379' => [self::node(self::MASTER), self::node(self::MASTER)],
        ]);
        $router = $this->router($network);
        $first = $router->primary(Deadline::in(1_000), new Attempt());

        $router->close();
        self::assertSame(ConnectionState::Closed, $first->state());
        $second = $router->primary(Deadline::in(1_000), new Attempt());

        self::assertSame($first, $second);
        self::assertSame(ConnectionState::Ready, $second->state());
        self::assertSame(2, $network->opensTo('10.0.0.5:6379'));
    }

    #[Test]
    public function knowsNoServerBeforeItsFirstPrimary(): void
    {
        $router = $this->router(new ScriptedNetwork([]));

        self::assertNull($router->server());
        $router->close();
        $router->failed(ReadOnlyReplicaException::byServer(new Diagnostics(node: 'n', phase: Phase::Read, execution: Execution::Rejected)));
        self::assertNull($router->server());
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesAConfigurationThatNamesNoSentinel(): void
    {
        $this->expectException(InvalidOptionException::class);

        new SentinelRouter(new ClientConfig(endpoint: Endpoint::tcp('10.0.0.1')), new ScriptedNetwork([])->transports());
    }

    /**
     * @param list<string> $sentinels the Sentinels' hosts, each on port 26379
     */
    private function router(ScriptedNetwork $network, array $sentinels = ['10.0.0.1'], ?Credentials $credentials = null): SentinelRouter
    {
        $service = new SentinelService(name: 'cache', sentinels: array_map(static fn(string $host): Endpoint => Endpoint::tcp($host, 26379), $sentinels), credentials: $credentials);

        return new SentinelRouter(
            config: new ClientConfig(endpoint: $service, database: 2, credentials: new Credentials('app', 'app-secret')),
            transports: $network->transports(),
            pause: function (int $milliseconds): void {
                $this->pauses[] = $milliseconds;
            },
        );
    }

    /** A Sentinel's socket: it shakes hands, then answers the question with $answer. */
    private static function sentinel(string $answer): RecordedTransport
    {
        return new RecordedTransport(incoming: [self::HELLO, $answer]);
    }

    /** A node's socket: it shakes hands, `SELECT 2` included, answers `ROLE` with $role, then $replies. */
    private static function node(string $role, string ...$replies): RecordedTransport
    {
        return new RecordedTransport(incoming: [self::HELLO . "+OK\r\n" . $role, ...array_values($replies)]);
    }

    /** A Sentinel's answer naming $host on port 6379. */
    private static function named(string $host): string
    {
        return "*2\r\n$" . strlen($host) . "\r\n" . $host . "\r\n$4\r\n6379\r\n";
    }

    /** @return non-empty-string */
    private static function bytes(string ...$words): string
    {
        return '*' . count($words) . "\r\n" . implode('', array_map(static fn(string $word): string => '$' . strlen($word) . "\r\n" . $word . "\r\n", $words));
    }
}
