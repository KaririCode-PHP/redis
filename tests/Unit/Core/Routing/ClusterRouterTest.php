<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Routing\ClusterRouter;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\ConnectionResetException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\NoPermissionException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\SlotUnassignedException;
use KaririCode\Redis\Exception\TopologyUnavailableException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\Tests\Support\ScriptedNetwork;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The router of a cluster (SPEC-001 §7.3, §7.4; ADR-011): the slot map read
 * from the seeds, `CLUSTER SLOTS` before 7.0, the primary of each slot,
 * `MOVED` and `ASK`, the slot no node serves, and the signals that read the
 * map again, at most once per 100 ms.
 */
#[CoversClass(ClusterRouter::class)]
final class ClusterRouterTest extends TestCase
{
    private const string HELLO = "%2\r\n+server\r\n+redis\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    /** 100 ms: the shortest time between two reads of the map. */
    private const int INTERVAL = 100_000_000;

    /** The router's monotonic clock, in nanoseconds; the tests move it. */
    private int $now = 0;

    #[Test]
    public function readsTheSlotMapFromASeedAndOpensThePrimaryOfEachSlot(): void
    {
        $seed = self::node(self::shards([0, 8191, '10.0.0.1'], [8192, 16383, '10.0.0.2']));
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [self::node()]]);
        $router = $this->router($network);

        $high = $router->primary(Deadline::in(1_000), new Attempt(), slot: 9000);
        $low = $router->primary(Deadline::in(1_000), new Attempt(), slot: 100);

        self::assertSame('10.0.0.2:7000', $high->node());
        self::assertSame('10.0.0.1:7000', $low->node(), 'the seed is the primary of the low slots');
        self::assertSame($low, $router->primary(Deadline::in(1_000), new Attempt(), slot: 8191), 'one connection per node');
        self::assertSame(['10.0.0.1:7000'], $network->opened, 'a node opens at its first exchange');
        self::assertStringEndsWith(self::bytes('CLUSTER', 'SHARDS'), $seed->written);
        self::assertSame(1, substr_count($seed->written, 'SHARDS'), 'the map is read once');
        self::assertSame('redis', $router->server()?->name);
        self::assertTrue($router->canFindAnotherPrimary());

        $router->close();
        self::assertFalse($seed->isOpen());
    }

    #[Test]
    public function sendsACommandWithoutKeysToAPrimaryAtRandom(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:7000' => [self::node(self::shards([0, 8191, '10.0.0.1'], [8192, 16383, '10.0.0.2']))],
            '10.0.0.2:7000' => [self::node()],
        ]);
        $router = $this->router($network, random: static fn(int $min, int $max): int => $max);

        self::assertSame('10.0.0.2:7000', $router->primary(Deadline::in(1_000), new Attempt())->node());
    }

    #[Test]
    public function readsClusterSlotsFromAServerThatDoesNotKnowClusterShards(): void
    {
        $slots = "*1\r\n*3\r\n:0\r\n:16383\r\n*3\r\n$8\r\n10.0.0.3\r\n:7000\r\n$2\r\nid\r\n";
        $seed = self::node("-ERR unknown subcommand 'SHARDS'. Try CLUSTER HELP.\r\n", $slots);
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.3:7000' => [self::node()]]);

        $primary = $this->router($network)->primary(Deadline::in(1_000), new Attempt(), slot: 42);

        self::assertSame('10.0.0.3:7000', $primary->node());
        self::assertStringEndsWith(self::bytes('CLUSTER', 'SHARDS') . self::bytes('CLUSTER', 'SLOTS'), $seed->written);
    }

    #[Test]
    public function asksTheSeedsInRandomOrderAndSkipsOneThatDoesNotAnswer(): void
    {
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [self::node(self::shards([0, 16383, '10.0.0.1']))]]);
        $router = $this->router($network, seeds: ['10.0.0.1', '10.0.0.9'], random: static fn(int $min, int $max): int => $min);

        $primary = $router->primary(Deadline::in(1_000), new Attempt(), slot: 0);

        self::assertSame('10.0.0.1:7000', $primary->node());
        self::assertSame(['10.0.0.9:7000', '10.0.0.1:7000'], $network->opened, 'the shuffle put the second seed first');
    }

    #[Test]
    public function failsWithRd4702WhenNoSeedAnswers(): void
    {
        $router = $this->router(new ScriptedNetwork([]), seeds: ['10.0.0.1', '10.0.0.9']);

        try {
            $router->primary(Deadline::in(1_000), new Attempt(number: 2), slot: 0);
            self::fail('RD_4702 was expected');
        } catch (TopologyUnavailableException $error) {
            self::assertSame('10.0.0.1:7000,10.0.0.9:7000', $error->diagnostics->node);
            self::assertSame(Execution::NotSent, $error->diagnostics->execution);
            self::assertSame(Phase::Connect, $error->diagnostics->phase);
            self::assertSame(2, $error->diagnostics->attempt);
            self::assertNotSame('', $error->diagnostics->systemError, 'how the last seed failed');
        }

        self::assertNull($router->server(), 'no node shook hands');
    }

    #[Test]
    public function aSeedThatRefusesTheQuestionFailsTheCall(): void
    {
        $seed = self::node("-NOPERM User app has no permissions to run the 'cluster|shards' command\r\n");
        $router = $this->router(new ScriptedNetwork(['10.0.0.1:7000' => [$seed]]), seeds: ['10.0.0.1', '10.0.0.9']);

        $this->expectException(NoPermissionException::class);

        $router->primary(Deadline::in(1_000), new Attempt(), slot: 0);
    }

    /** Scenario S16: a slot the map gives no node is looked up once more, then the call fails with nothing sent. */
    #[Test]
    public function readsTheMapAgainOnceForASlotNoNodeServesThenFailsWithRd4701(): void
    {
        $half = self::shards([0, 8191, '10.0.0.1']);
        $seed = self::node($half, $half);
        $router = $this->router(new ScriptedNetwork(['10.0.0.1:7000' => [$seed]]));
        $router->primary(Deadline::in(1_000), new Attempt(), slot: 1);
        $this->now += self::INTERVAL;

        try {
            $router->primary(Deadline::in(1_000), new Attempt(), slot: 9000);
            self::fail('RD_4701 was expected');
        } catch (SlotUnassignedException $error) {
            self::assertSame('10.0.0.1:7000', $error->diagnostics->node);
            self::assertSame(Execution::NotSent, $error->diagnostics->execution);
        }

        self::assertSame(2, substr_count($seed->written, 'SHARDS'));
    }

    #[Test]
    public function findsASlotTheMapReadAgainGivesANode(): void
    {
        $seed = self::node(self::shards([0, 8191, '10.0.0.1']), self::shards([0, 16383, '10.0.0.1']));
        $router = $this->router(new ScriptedNetwork(['10.0.0.1:7000' => [$seed]]));
        $router->primary(Deadline::in(1_000), new Attempt(), slot: 1);
        $this->now += self::INTERVAL;

        self::assertSame('10.0.0.1:7000', $router->primary(Deadline::in(1_000), new Attempt(), slot: 9000)->node());
    }

    #[Test]
    public function movedGivesTheSlotToTheNodeItNamesAndTheMapIsReadAgainAfter100Ms(): void
    {
        $seed = self::node(self::shards([0, 16383, '10.0.0.1']), self::shards([0, 16383, '10.0.0.1']));
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [self::node()]]);
        $router = $this->router($network);
        $from = $router->primary(Deadline::in(1_000), new Attempt(), slot: 3999);

        $detour = $router->redirected(ErrorReply::parse('MOVED 3999 10.0.0.2:7000'), $from, Deadline::in(1_000), new Attempt());

        self::assertSame(['10.0.0.2:7000', false], self::hop($detour), 'MOVED sends no ASKING');
        self::assertSame($detour[0] ?? null, $router->primary(Deadline::in(1_000), new Attempt(), slot: 3999), 'the slot moved at once');
        self::assertSame($from, $router->primary(Deadline::in(1_000), new Attempt(), slot: 4000), 'only that slot moved');
        self::assertSame(1, substr_count($seed->written, 'SHARDS'), 'not twice in 100 ms');

        $this->now += self::INTERVAL;

        self::assertSame($from, $router->primary(Deadline::in(1_000), new Attempt(), slot: 3999), 'the map read again');
        self::assertSame(2, substr_count($seed->written, 'SHARDS'));
    }

    #[Test]
    public function aMovedWithoutAHostNamesTheHostOfTheNodeThatAnswered(): void
    {
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [self::node(self::shards([0, 16383, '10.0.0.1']))], '10.0.0.1:7001' => [self::node()]]);
        $router = $this->router($network);
        $from = $router->primary(Deadline::in(1_000), new Attempt(), slot: 7);

        self::assertSame(['10.0.0.1:7001', false], self::hop($router->redirected(ErrorReply::parse('MOVED 7 :7001'), $from, Deadline::in(1_000), new Attempt())));
    }

    #[Test]
    public function askSendsTheCommandOnceToTheNodeItNamesAndChangesNothing(): void
    {
        $seed = self::node(self::shards([0, 16383, '10.0.0.1']));
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [self::node()]]);
        $router = $this->router($network);
        $from = $router->primary(Deadline::in(1_000), new Attempt(), slot: 3999);

        $detour = $router->redirected(ErrorReply::parse('ASK 3999 10.0.0.2:7000'), $from, Deadline::in(1_000), new Attempt());
        $this->now += self::INTERVAL;

        self::assertSame(['10.0.0.2:7000', true], self::hop($detour), 'ASKING goes first');
        self::assertSame($from, $router->primary(Deadline::in(1_000), new Attempt(), slot: 3999), 'the slot stays');
        self::assertSame(1, substr_count($seed->written, 'SHARDS'), 'ASK reads no map');
    }

    #[Test]
    public function theFourthMovedOfAnAttemptReadsTheMapBeforeTheNextHop(): void
    {
        $seed = self::node(self::shards([0, 16383, '10.0.0.1']), self::shards([0, 16383, '10.0.0.3']));
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [self::node()], '10.0.0.3:7000' => [self::node()]]);
        $router = $this->router($network);
        $from = $router->primary(Deadline::in(1_000), new Attempt(), slot: 5);
        $this->now += self::INTERVAL;

        for ($moved = 1; $moved <= 3; ++$moved) {
            self::assertSame(['10.0.0.2:7000', false], self::hop($router->redirected(ErrorReply::parse('MOVED 5 10.0.0.2:7000'), $from, Deadline::in(1_000), new Attempt())));
        }

        self::assertSame(1, substr_count($seed->written, 'SHARDS'), 'three MOVED read no map');
        $fourth = $router->redirected(ErrorReply::parse('MOVED 5 10.0.0.2:7000'), $from, Deadline::in(1_000), new Attempt());

        self::assertSame(2, substr_count($seed->written, 'SHARDS'));
        self::assertSame(['10.0.0.3:7000', false], self::hop($fourth), 'the owner by the map read again');
    }

    #[Test]
    public function aNewAttemptCountsItsMovedFromZero(): void
    {
        $seed = self::node(self::shards([0, 16383, '10.0.0.1']));
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [self::node()]]);
        $router = $this->router($network);

        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            $from = $router->primary(Deadline::in(1_000), new Attempt(number: $attempt), slot: 5);
            $this->now += self::INTERVAL;
            $router->redirected(ErrorReply::parse('MOVED 5 10.0.0.1:7000'), $from, Deadline::in(1_000), new Attempt(number: $attempt));
            $router->redirected(ErrorReply::parse('MOVED 5 10.0.0.1:7000'), $from, Deadline::in(1_000), new Attempt(number: $attempt));
            $this->now -= self::INTERVAL;
        }

        self::assertSame(1, substr_count($seed->written, 'SHARDS'), 'two MOVED per attempt read no map');
    }

    #[Test]
    public function anErrorThatIsNoRedirectOrFromANodeTheRouterDoesNotKnowGoesNowhere(): void
    {
        $network = new ScriptedNetwork([
            '10.0.0.1:7000' => [self::node(self::shards([0, 16383, '10.0.0.1']))],
            '10.0.0.9:7000' => [self::node(self::shards([0, 16383, '10.0.0.9']))],
        ]);
        $router = $this->router($network);
        $from = $router->primary(Deadline::in(1_000), new Attempt(), slot: 5);
        $stranger = $this->router($network, seeds: ['10.0.0.9'])->primary(Deadline::in(1_000), new Attempt(), slot: 5);

        self::assertNull($router->redirected(ErrorReply::parse('ERR wrong number of arguments'), $from, Deadline::in(1_000), new Attempt()));
        self::assertNull($router->redirected(ErrorReply::parse('MOVED 5 10.0.0.2:7000'), $stranger, Deadline::in(1_000), new Attempt()));
    }

    #[Test]
    public function keepsTheMapItHasWhenNoNodeAnswersAgain(): void
    {
        $seed = self::node(self::shards([0, 16383, '10.0.0.1']), new IoFailure(fault: IoFault::Reset, detail: 'Connection reset by peer'));
        $router = $this->router(new ScriptedNetwork(['10.0.0.1:7000' => [$seed]]));
        $first = $router->primary(Deadline::in(1_000), new Attempt(), slot: 5);
        $router->failed(ClusterDownException::byServer(new Diagnostics(node: '10.0.0.1:7000', phase: Phase::Read, execution: Execution::Rejected)));
        $this->now += self::INTERVAL;

        self::assertSame($first, $router->primary(Deadline::in(1_000), new Attempt(), slot: 5));
        self::assertSame(2, substr_count($seed->written, 'SHARDS'), 'it tried');
    }

    /**
     * A node that hangs costs a read budget each time it is asked, so one
     * that failed, or that gave no map, is asked for the map last for ten
     * seconds.
     */
    #[Test]
    public function asksTheNodesThatFailedForTheMapLast(): void
    {
        $shards = self::shards([0, 8191, '10.0.0.1'], [8192, 16383, '10.0.0.2']);
        $silence = new IoFailure(fault: IoFault::TimedOut);
        $first = self::node($shards, $silence, self::HELLO, $shards);
        $second = self::node($shards, $shards, $shards);
        $router = $this->router(new ScriptedNetwork(['10.0.0.1:7000' => [$first], '10.0.0.2:7000' => [$second]]));
        $questions = static fn(): array => [substr_count($first->written, 'SHARDS'), substr_count($second->written, 'SHARDS')];
        $refresh = function (ExchangeFailure $failure) use ($router): void {
            $router->failed($failure);
            $this->now += self::INTERVAL;
            $router->primary(Deadline::in(10_000), new Attempt(), slot: 9000);
        };
        $down = static fn(string $node): ExchangeFailure => ClusterDownException::byServer(new Diagnostics(node: $node, phase: Phase::Read, execution: Execution::Rejected));
        $router->primary(Deadline::in(1_000), new Attempt(), slot: 5);
        self::assertSame([1, 0], $questions());

        $refresh($down('10.0.0.1:7000'));
        self::assertSame([1, 1], $questions(), 'the second node, since the first one failed');

        $this->now += 100 * self::INTERVAL;
        $refresh($down('10.0.0.9:7000'));
        self::assertSame([2, 2], $questions(), 'the first one again after ten seconds, and the second when it gives no map');

        $refresh($down('10.0.0.9:7000'));
        self::assertSame([2, 3], $questions(), 'the first one gave no map a moment ago');
    }

    #[Test]
    public function aConfigurationWithoutSeedsHasNoCluster(): void
    {
        $this->expectException(InvalidOptionException::class);

        new ClusterRouter(new ClientConfig(endpoint: Endpoint::tcp('10.0.0.1', 7000)), new ScriptedNetwork([])->transports());
    }

    /** @return iterable<string, array{ExchangeFailure, bool}> */
    public static function failures(): iterable
    {
        $rejected = new Diagnostics(node: '10.0.0.1:7000', phase: Phase::Read, execution: Execution::Rejected);

        yield 'READONLY' => [ReadOnlyReplicaException::byServer($rejected), true];
        yield 'LOADING' => [ServerLoadingException::byServer($rejected), true];
        yield 'MASTERDOWN' => [MasterDownException::byServer($rejected), true];
        yield 'CLUSTERDOWN' => [ClusterDownException::byServer($rejected), true];
        yield 'a reset connection' => [ConnectionResetException::whileExchanging(new Diagnostics(node: '10.0.0.1:7000', phase: Phase::Read, execution: Execution::Unknown)), true];
        yield 'WRONGTYPE' => [WrongTypeException::byServer($rejected), false];
        yield 'an executed command' => [WrongTypeException::byServer(new Diagnostics(node: '10.0.0.1:7000', phase: Phase::Read, execution: Execution::Executed)), false];
    }

    #[Test]
    #[DataProvider('failures')]
    public function readsTheMapAgainAfterTheSignalsOfSection74Only(ExchangeFailure $failure, bool $reads): void
    {
        $map = self::shards([0, 16383, '10.0.0.1']);
        $seed = self::node($map, $map);
        $router = $this->router(new ScriptedNetwork(['10.0.0.1:7000' => [$seed]]));
        $router->primary(Deadline::in(1_000), new Attempt(), slot: 5);

        $router->failed($failure);
        $this->now += self::INTERVAL;
        $router->primary(Deadline::in(1_000), new Attempt(), slot: 5);

        self::assertSame($reads ? 2 : 1, substr_count($seed->written, 'SHARDS'));
    }

    /**
     * @param list<string> $seeds
     * @param (\Closure(int, int): int)|null $random
     */
    private function router(ScriptedNetwork $network, array $seeds = ['10.0.0.1'], ?\Closure $random = null): ClusterRouter
    {
        $cluster = new ClusterSeeds(array_map(static fn(string $host): Endpoint => Endpoint::tcp($host, 7000), $seeds));

        return new ClusterRouter(
            config: new ClientConfig(endpoint: $cluster),
            transports: $network->transports(),
            random: $random,
            clock: fn(): int => $this->now,
        );
    }

    /**
     * The node and the ASKING of a redirect, or null for none.
     *
     * @param array{Connection, bool}|null $detour
     *
     * @return array{string, bool}|null
     */
    private static function hop(?array $detour): ?array
    {
        return $detour === null ? null : [$detour[0]->node(), $detour[1]];
    }

    /** A node's socket: it shakes hands, then gives $replies. */
    private static function node(string|IoFailure ...$replies): RecordedTransport
    {
        return new RecordedTransport(incoming: [self::HELLO, ...array_values($replies)]);
    }

    /**
     * A `CLUSTER SHARDS` reply, a shard per [first slot, last slot, the
     * primary's host], each primary on port 7000.
     *
     * @param array{int, int, string} ...$shards
     */
    private static function shards(array ...$shards): string
    {
        $reply = '*' . count($shards) . "\r\n";
        foreach ($shards as [$start, $end, $host]) {
            $reply .= "%2\r\n+slots\r\n*2\r\n:{$start}\r\n:{$end}\r\n+nodes\r\n*1\r\n%3\r\n+endpoint\r\n+{$host}\r\n+port\r\n:7000\r\n+role\r\n+master\r\n";
        }

        return $reply;
    }

    /** @return non-empty-string */
    private static function bytes(string ...$words): string
    {
        return '*' . count($words) . "\r\n" . implode('', array_map(static fn(string $word): string => '$' . strlen($word) . "\r\n" . $word . "\r\n", $words));
    }
}
