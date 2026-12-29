<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit;

use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Configuration\Timeouts;
use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Catalog\HashSlot;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Idempotent;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\ClosedByPeerException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\ConflictingOptionsException;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ConnectionResetException;
use KaririCode\Redis\Exception\KeysSpanSlotsException;
use KaririCode\Redis\Exception\KeysUnknownException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\RedirectLimitExceededException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\Tests\Support\RecordingRetryPolicy;
use KaririCode\Redis\Tests\Support\ScriptedNetwork;
use KaririCode\Redis\Tests\Support\WatchedTransport;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The client over recorded traffic (SPEC-001 §8.1, ADR-009): the value of a
 * reply, the commands execute() refuses before sending, and the budget each
 * reply is read within.
 */
#[CoversClass(Client::class)]
final class ClientTest extends TestCase
{
    /** The replies to a handshake, in one read: HELLO's map, then OK twice for CLIENT SETINFO. */
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    private const string LOADING = "-LOADING Redis is loading the dataset in memory\r\n";

    /** Scenario S31: a missing key reads as null, never false, in RESP3 and in RESP2. */
    #[Test]
    public function returnsTheValueOfTheReplyAndNullForAMissingKey(): void
    {
        [$client] = self::client([self::HANDSHAKE, "$5\r\nhello\r\n", "_\r\n", "$-1\r\n"]);

        self::assertSame('hello', $client->execute(Command::of('GET', 'greeting')));
        self::assertNull($client->execute(Command::of('GET', 'missing')), 'RESP3 null');
        self::assertNull($client->execute(Command::of('GET', 'missing')), 'RESP2 null');
    }

    #[Test]
    public function throwsTheExceptionOfAnErrorReply(): void
    {
        [$client] = self::client([self::HANDSHAKE, "-WRONGTYPE Operation against a key holding the wrong kind of value\r\n"]);

        $this->expectException(WrongTypeException::class);

        $client->execute(Command::of('GET', 'a-list'));
    }

    /** @return iterable<string, array{Command, string}> */
    public static function refusedCommands(): iterable
    {
        foreach (['SUBSCRIBE', 'PSUBSCRIBE', 'SSUBSCRIBE', 'UNSUBSCRIBE', 'PUNSUBSCRIBE', 'SUNSUBSCRIBE'] as $name) {
            yield $name => [Command::of($name, 'news'), 'Pub/Sub holds a connection of its own'];
        }

        foreach (['SELECT', 'AUTH', 'HELLO', 'RESET', 'QUIT'] as $name) {
            yield $name => [Command::of($name, '1'), 'it changes what the client keeps for its connection'];
        }

        foreach (['READONLY', 'READWRITE', 'ASKING'] as $name) {
            yield $name => [Command::of($name), 'it changes which commands a cluster node takes on the connection'];
        }

        foreach (['MONITOR', 'SYNC', 'PSYNC'] as $name) {
            yield $name => [Command::of($name), 'it changes how many replies the server sends'];
        }

        yield 'CLIENT REPLY OFF' => [Command::of('CLIENT', 'REPLY', 'OFF'), 'it changes how many replies the server sends'];
        yield 'client reply skip' => [Command::of('client', 'reply', 'skip'), 'it changes how many replies the server sends'];
    }

    #[Group('fail-closed')]
    #[Test]
    #[DataProvider('refusedCommands')]
    public function refusesBeforeSendingWhatExecuteDoesNotRun(Command $command, string $rule): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE]);

        try {
            $client->execute($command);
            self::fail($command->name . ' was sent');
        } catch (CommandNotAllowedException $e) {
            self::assertStringContainsString('"' . $command->name . '" was not sent: ' . $rule, $e->getMessage());
        }

        self::assertFalse($transport->recorded->isOpen(), 'not even a connection was opened');
        self::assertSame('', $transport->recorded->written);
    }

    #[Test]
    public function runsTheClientSubcommandsThatKeepOneReplyPerCommand(): void
    {
        [$client] = self::client([self::HANDSHAKE, "+OK\r\n", ":7\r\n"]);

        self::assertSame('OK', $client->execute(Command::of('CLIENT', 'SETNAME', 'worker')));
        self::assertSame(7, $client->execute(Command::of('CLIENT', 'ID')));
    }

    #[Test]
    public function readsAReplyWithinTheReadBudgetCappedByTheCallsDeadline(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "+OK\r\n", "+OK\r\n"]);

        $client->execute(Command::of('SET', 'a', 'b'));
        $client->execute(Command::of('SET', 'a', 'b'), Deadline::in(300));

        self::assertSame(2_000, $transport->reads[1]->limitMs, 'the read budget');
        self::assertSame(300, $transport->reads[2]->limitMs, 'the deadline the caller passed, which ends first');
    }

    #[Test]
    public function boundsACallByTheOperationBudgetWhenItEndsFirst(): void
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: [self::HANDSHAKE, "+OK\r\n", "_\r\n"]));
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), timeouts: new Timeouts(readMs: 9_000, operationMs: 5_000));
        $client = new Client($config, static fn(): WatchedTransport => $transport);

        $client->execute(Command::of('SET', 'a', 'b'));
        $client->execute(Command::of('BLPOP', 'jobs', 1));

        self::assertSame(5_000, $transport->reads[1]->limitMs, 'the operation budget, shorter than the read budget');
        self::assertSame(6_000, $transport->reads[2]->limitMs, 'and the block time added to it');
    }

    /** Scenario S35: a blocking command waits its block time plus the read budget, and no more. */
    #[Test]
    public function addsTheBlockTimeToTheReadBudgetAndToTheDefaultDeadline(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "_\r\n", "_\r\n", "_\r\n"]);

        self::assertNull($client->execute(Command::of('BLPOP', 'jobs', 30)));
        $client->execute(Command::of('XREAD', 'BLOCK', 500, 'STREAMS', 'events', '$'));
        $client->execute(Command::of('BLPOP', 'jobs', 30), Deadline::in(1_000));

        self::assertSame(32_000, $transport->reads[1]->limitMs, '30 s of block time and 2 s to read');
        self::assertSame(2_500, $transport->reads[2]->limitMs);
        self::assertSame(1_000, $transport->reads[3]->limitMs, 'a deadline the caller passes is kept');
    }

    #[Test]
    public function waitsWithoutEndOnlyWhenTheCallSaysSo(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, ":0\r\n"]);

        foreach ([null, Deadline::in(60_000)] as $deadline) {
            try {
                $client->execute(Command::of('BLPOP', 'jobs', 0), $deadline);
                self::fail('a block time of 0 was sent without Deadline::none()');
            } catch (ArgumentRefusedException $e) {
                self::assertStringContainsString('"BLPOP" was not sent: a block time of 0 waits without end', $e->getMessage());
            }
        }

        self::assertSame(0, $client->execute(Command::of('WAIT', 0, 0), Deadline::none()));
        self::assertTrue($transport->reads[1]->isNone(), 'the reply is read without a deadline');
    }

    #[Test]
    public function knowsTheServerAfterTheFirstCallAndClosesItsConnection(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "+PONG\r\n", self::HANDSHAKE, "+PONG\r\n"]);
        self::assertNull($client->server());

        $client->execute(Command::of('PING'));
        self::assertSame(3, $client->server()?->protocol);
        $client->close();

        self::assertFalse($transport->recorded->isOpen());
        self::assertSame('PONG', $client->execute(Command::of('PING')), 'the next call opens a new connection');
    }

    /** A preference the topology cannot serve is refused when the view is made, not at its first read. */
    #[Group('fail-closed')]
    #[Test]
    #[TestWith([ReadPreference::Replica])]
    #[TestWith([ReadPreference::PreferSameZone])]
    public function refusesAViewWithAPreferenceItsConfigurationCannotServe(ReadPreference $preference): void
    {
        $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => new RecordedTransport());

        $this->expectException(ConflictingOptionsException::class);

        $client->withReadPreference($preference);
    }

    #[Test]
    public function readsItsConfigurationFromADsn(): void
    {
        $client = Client::fromDsn('redis://127.0.0.1:6379/2');

        self::assertNull($client->server(), 'nothing is opened before the first call');
    }

    /** Scenario S03: a refused connect runs again; the failure that ends the call counts its attempts. */
    #[Test]
    public function retriesAConnectThatFailedAndCountsTheAttempts(): void
    {
        $refused = new IoFailure(fault: IoFault::Refused, detail: 'Connection refused');
        [$client] = self::client([self::HANDSHAKE, "+PONG\r\n"], opens: [$refused, $refused, null]);

        self::assertSame('PONG', $client->execute(Command::of('PING')), 'the third attempt connects');

        [$client] = self::client([], opens: [$refused, $refused, $refused]);

        try {
            $client->execute(Command::of('PING'));
            self::fail('three refused connects did not end the call');
        } catch (ConnectionRefusedException $e) {
            self::assertSame([3, Execution::NotSent], [$e->diagnostics->attempt, $e->diagnostics->execution], 'the last attempt');
        }
    }

    /**
     * Scenario S02: the connection ends after the command left. A read runs
     * again on a new connection; a write does not, since it may have run,
     * unless the call says it may run twice.
     */
    #[Test]
    public function repeatsALostReadButNotALostWriteUnlessTheCallMayRunTwice(): void
    {
        $closed = new IoFailure(fault: IoFault::Closed);
        [$client, $transport] = self::client([self::HANDSHAKE, $closed, self::HANDSHAKE, "$5\r\nhello\r\n"]);

        self::assertSame('hello', $client->execute(Command::of('GET', 'greeting')));
        self::assertSame(2, substr_count($transport->recorded->written, 'HELLO'), 'on a new connection');

        [$client] = self::client([self::HANDSHAKE, $closed, self::HANDSHAKE, ":1\r\n"]);

        try {
            $client->execute(Command::of('INCR', 'hits'));
            self::fail('a write whose reply was lost ran again');
        } catch (ClosedByPeerException $e) {
            self::assertSame([Execution::Unknown, false, 1], [$e->diagnostics->execution, $e->diagnostics->idempotent, $e->diagnostics->attempt]);
        }

        [$client] = self::client([self::HANDSHAKE, $closed, self::HANDSHAKE, "+OK\r\n"]);

        self::assertSame('OK', $client->execute(Command::of('SET', 'flag', 'on'), idempotent: Idempotent::Yes));
    }

    /** Scenario S17: a server still loading answers LOADING; the call backs off and runs again on the same connection. */
    #[Test]
    public function backsOffWhileTheServerLoads(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, self::LOADING, self::LOADING, "$5\r\nhello\r\n"]);

        self::assertSame('hello', $client->execute(Command::of('GET', 'greeting')));
        self::assertSame(1, substr_count($transport->recorded->written, 'HELLO'), 'one connection');
        self::assertSame(3, substr_count($transport->recorded->written, 'GET'), 'three attempts');

        [$client] = self::client([self::HANDSHAKE, self::LOADING, self::LOADING, self::LOADING]);

        try {
            $client->execute(Command::of('GET', 'greeting'));
            self::fail('a fourth attempt was made');
        } catch (ServerLoadingException $e) {
            self::assertSame([3, Execution::Rejected], [$e->diagnostics->attempt, $e->diagnostics->execution]);
        }
    }

    #[Test]
    public function asksThePolicyWithTheAttemptThatFailed(): void
    {
        $policy = new RecordingRetryPolicy();
        [$client] = self::client([self::HANDSHAKE, self::LOADING, self::LOADING, "+OK\r\n"], retry: $policy);

        self::assertSame('OK', $client->execute(Command::of('SET', 'a', 'b')));
        self::assertSame([1, 2], $policy->attempts);

        $policy = new RecordingRetryPolicy(retry: false);
        [$client] = self::client([self::HANDSHAKE, self::LOADING, "+OK\r\n"], retry: $policy);

        $this->expectException(ServerLoadingException::class);

        $client->execute(Command::of('SET', 'a', 'b'));
    }

    #[Test]
    public function waitsTheDelayThePolicyAsksFor(): void
    {
        $policy = new DefaultRetryPolicy(firstDelayMs: 40, longestDelayMs: 40, random: static fn(int $min, int $max): int => $max);
        [$client] = self::client([self::HANDSHAKE, self::LOADING, "+OK\r\n"], retry: $policy);
        $start = hrtime(true);

        self::assertSame('OK', $client->execute(Command::of('SET', 'a', 'b')));
        self::assertGreaterThanOrEqual(40, intdiv(hrtime(true) - $start, 1_000_000));
    }

    #[Test]
    public function endsTheCallWhenTheDelayWouldReachTheDeadline(): void
    {
        $policy = new DefaultRetryPolicy(firstDelayMs: 5_000, longestDelayMs: 5_000, random: static fn(int $min, int $max): int => $max);
        [$client] = self::client([self::HANDSHAKE, self::LOADING, "+OK\r\n"], retry: $policy);
        $start = hrtime(true);

        try {
            $client->execute(Command::of('SET', 'a', 'b'), Deadline::in(1_000));
            self::fail('the call waited past its deadline');
        } catch (ServerLoadingException $e) {
            self::assertSame(1, $e->diagnostics->attempt);
            self::assertLessThan(1_000, intdiv(hrtime(true) - $start, 1_000_000), 'without waiting');
        }

        [$client] = self::client([self::HANDSHAKE, self::LOADING, "+OK\r\n"]);

        self::assertSame('OK', $client->execute(Command::of('SET', 'a', 'b'), Deadline::none()), 'no deadline, no limit on the delay');
    }

    #[Test]
    public function readsWhatOnlyReadsFromTheCatalogOfTheServersFamily(): void
    {
        $valkey = "%2\r\n+server\r\n+valkey\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";
        $closed = new IoFailure(fault: IoFault::Closed);
        [$client] = self::client([$valkey, "+PONG\r\n", $closed, $valkey, "*0\r\n"]);
        $client->execute(Command::of('PING'));

        self::assertSame([], $client->execute(Command::of('PHGET', 'doc', 'a.b')), 'PHGET only reads, on Valkey 9.2');

        [$client] = self::client([self::HANDSHAKE, $closed, self::HANDSHAKE, "$2\r\n{}\r\n"]);

        try {
            $client->execute(Command::of('JSON.GET', 'doc'));
            self::fail('a command the catalog does not know ran again');
        } catch (ClosedByPeerException $e) {
            self::assertSame([Execution::Unknown, false], [$e->diagnostics->execution, $e->diagnostics->idempotent], 'it may write');
        }
    }

    #[Test]
    public function neverRetriesOnceTheDeadlineHasPassedEvenWithoutADelay(): void
    {
        $recorded = new RecordedTransport(incoming: [self::HANDSHAKE, self::LOADING, "+OK\r\n"]);
        $slow = new class ($recorded) implements Transport {
            public function __construct(private readonly RecordedTransport $recorded) {}

            #[\Override]
            public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure
            {
                return $this->recorded->open($endpoint, $tls, $deadline, $reuseKey);
            }

            #[\Override]
            public function send(string $bytes, Deadline $deadline): int|IoFailure
            {
                return $this->recorded->send($bytes, $deadline);
            }

            #[\Override]
            public function receive(Deadline $deadline): string|IoFailure
            {
                usleep(30_000);

                return $this->recorded->receive($deadline);
            }

            #[\Override]
            public function close(): void
            {
                $this->recorded->close();
            }

            #[\Override]
            public function isClosedByPeer(): bool
            {
                return $this->recorded->isClosedByPeer();
            }
        };
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), retry: new RecordingRetryPolicy());
        $client = new Client($config, static fn(): Transport => $slow);

        $this->expectException(ServerLoadingException::class);

        $client->execute(Command::of('SET', 'a', 'b'), Deadline::in(50));
    }

    /**
     * Scenario S06: a reused persistent socket that answers RESET with a
     * reply of an earlier request is discarded unread; the command, not
     * sent yet, runs on a new socket.
     */
    #[Test]
    public function runsTheCallOnANewSocketWhenAReusedOneHeldAnEarlierReply(): void
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: ["+PONG\r\n+RESET\r\n" . self::HANDSHAKE, "+RESET\r\n" . self::HANDSHAKE, ":1\r\n"]));
        $config = new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), retry: new DefaultRetryPolicy(random: static fn(int $min, int $max): int => $min), persistent: true);
        $client = new Client($config, static fn(): WatchedTransport => $transport);

        self::assertSame(1, $client->execute(Command::of('INCR', 'hits')), 'never PONG');
        self::assertSame(1, substr_count($transport->recorded->written, 'INCR'), 'sent once');
        self::assertCount(2, $transport->recorded->reuseKeys);
    }

    #[Test]
    public function neverRepeatsALostWriteOrAReadOnlyReplicaWhateverThePolicySays(): void
    {
        $policy = new RecordingRetryPolicy();
        [$client] = self::client([self::HANDSHAKE, new IoFailure(fault: IoFault::Reset), self::HANDSHAKE, ":1\r\n"], retry: $policy);

        try {
            $client->execute(Command::of('INCR', 'hits'));
            self::fail('a write whose reply was lost ran again');
        } catch (ConnectionResetException $e) {
            self::assertSame(Execution::Unknown, $e->diagnostics->execution);
        }

        [$client] = self::client([self::HANDSHAKE, "-READONLY You can't write against a read only replica.\r\n", "+OK\r\n"], retry: $policy);

        try {
            $client->execute(Command::of('SET', 'a', 'b'));
            self::fail('a standalone client has no primary to find');
        } catch (ReadOnlyReplicaException $e) {
            self::assertSame(1, $e->diagnostics->attempt);
        }

        self::assertSame([], $policy->attempts, 'the policy was not asked');
    }

    /**
     * Under Sentinel, `READONLY` from a primary the Sentinels demoted runs
     * the call again on the primary they name now (SPEC-001 §7.2, §7.4,
     * ADR-010), within its deadline and as the retry policy allows.
     */
    #[Test]
    public function writesToTheNewPrimaryAfterTheSentinelsMovedIt(): void
    {
        $role = "*3\r\n$6\r\nmaster\r\n:0\r\n*0\r\n";
        $old = new RecordedTransport(incoming: [self::HANDSHAKE . $role, "-READONLY You can't write against a read only replica.\r\n"]);
        $network = new ScriptedNetwork([
            '10.0.0.1:26379' => [
                new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$8\r\n10.0.0.5\r\n$4\r\n6379\r\n"]),
                new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$8\r\n10.0.0.6\r\n$4\r\n6379\r\n"]),
            ],
            '10.0.0.5:6379' => [$old],
            '10.0.0.6:6379' => [new RecordedTransport(incoming: [self::HANDSHAKE . $role, "+OK\r\n"])],
        ]);
        $config = new ClientConfig(
            endpoint: new SentinelService('cache', [Endpoint::tcp('10.0.0.1', 26379)]),
            retry: new DefaultRetryPolicy(random: static fn(int $min, int $max): int => $min),
        );
        $client = new Client($config, $network->transports());

        self::assertTrue($client->set('greeting', 'hello'));
        self::assertSame(['10.0.0.1:26379', '10.0.0.5:6379', '10.0.0.1:26379', '10.0.0.6:6379'], $network->opened);
        self::assertFalse($old->isOpen(), 'the demoted primary was let go');
        self::assertSame(3, $client->server()?->protocol);

        $client->close();
        self::assertSame(['10.0.0.1:26379', '10.0.0.5:6379', '10.0.0.1:26379', '10.0.0.6:6379'], $network->opened, 'closing opens nothing');
    }

    /** In a cluster, a command goes to the primary of its keys' slot and follows MOVED to the node it names (SPEC-001 §7.3). */
    #[Test]
    public function followsMovedToTheNodeThatServesTheSlotNow(): void
    {
        $slot = HashSlot::of('greeting');
        $seed = new RecordedTransport(incoming: [self::HANDSHAKE, self::oneShard('10.0.0.1'), "-MOVED {$slot} 10.0.0.2:7000\r\n"]);
        $owner = new RecordedTransport(incoming: [self::HANDSHAKE, "+OK\r\n"]);
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [$owner]]);
        $client = new Client(self::cluster(), $network->transports());

        self::assertTrue($client->set('greeting', 'hello'));
        self::assertSame(['10.0.0.1:7000', '10.0.0.2:7000'], $network->opened);
        self::assertStringEndsWith("*3\r\n$3\r\nSET\r\n$8\r\ngreeting\r\n$5\r\nhello\r\n", $owner->written);
    }

    /** ASK sends ASKING and the command to the node it names, in one write (SPEC-001 §7.3). */
    #[Test]
    public function followsAskWithAskingAndTheCommandInOneWrite(): void
    {
        $slot = HashSlot::of('greeting');
        $seed = new RecordedTransport(incoming: [self::HANDSHAKE, self::oneShard('10.0.0.1'), "-ASK {$slot} 10.0.0.2:7000\r\n"]);
        $importing = new RecordedTransport(incoming: [self::HANDSHAKE, "+OK\r\n\$5\r\nhello\r\n"]);
        $network = new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [$importing]]);
        $client = new Client(self::cluster(), $network->transports());

        self::assertSame('hello', $client->get('greeting'));
        self::assertStringEndsWith("*1\r\n$6\r\nASKING\r\n*2\r\n$3\r\nGET\r\n$8\r\ngreeting\r\n", $importing->written);
    }

    /** The sixth redirect of one call ends it with RD_4700, before anything more is sent (SPEC-001 §7.3). */
    #[Test]
    public function failsWithRd4700AtTheSixthRedirect(): void
    {
        $slot = HashSlot::of('greeting');
        $toOther = "-ASK {$slot} 10.0.0.2:7000\r\n";
        $toSeed = "-ASK {$slot} 10.0.0.1:7000\r\n";
        $seed = new RecordedTransport(incoming: [self::HANDSHAKE, self::oneShard('10.0.0.1'), $toOther, "+OK\r\n" . $toOther, "+OK\r\n" . $toOther]);
        $other = new RecordedTransport(incoming: [self::HANDSHAKE, "+OK\r\n" . $toSeed, "+OK\r\n" . $toSeed, "+OK\r\n" . $toSeed]);
        $client = new Client(self::cluster(), new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [$other]])->transports());

        try {
            $client->get('greeting');
            self::fail('RD_4700 was expected');
        } catch (RedirectLimitExceededException $error) {
            self::assertSame(6, $error->diagnostics->redirects);
            self::assertSame('10.0.0.2:7000', $error->diagnostics->node);
            self::assertSame('GET', $error->diagnostics->command);
        }

        self::assertSame(3, substr_count($other->written, 'ASKING'));
    }

    /** Keys in two slots, or a command whose keys the client cannot find, are refused before a byte is sent (ADR-011). */
    #[Test]
    public function refusesInAClusterACommandItCannotRouteToOneSlot(): void
    {
        $seed = new RecordedTransport(incoming: [self::HANDSHAKE, self::oneShard('10.0.0.1')]);
        $client = new Client(self::cluster(), new ScriptedNetwork(['10.0.0.1:7000' => [$seed]])->transports());

        try {
            $client->execute(Command::of('RENAME', 'cart:1', 'cart:2'));
            self::fail('RD_4703 was expected');
        } catch (KeysSpanSlotsException $error) {
            self::assertSame([HashSlot::of('cart:1'), HashSlot::of('cart:2')], $error->slots);
        }

        $this->expectException(KeysUnknownException::class);

        try {
            $client->execute(Command::of('MYMODULE.DO', 'thing'));
        } finally {
            self::assertSame('', $seed->written, 'nothing was sent');
        }
    }

    /** A command without keys goes to a primary; its slot does not matter (SPEC-001 §8.4). */
    #[Test]
    public function sendsACommandWithoutKeysToAPrimaryOfTheCluster(): void
    {
        $seed = new RecordedTransport(incoming: [self::HANDSHAKE, self::oneShard('10.0.0.1'), "+PONG\r\n"]);
        $client = new Client(self::cluster(), new ScriptedNetwork(['10.0.0.1:7000' => [$seed]])->transports());

        self::assertSame('PONG', $client->ping());
        self::assertStringEndsWith("*1\r\n$4\r\nPING\r\n", $seed->written);
    }

    /**
     * `SCAN` walks the primaries. A cursor is a place in the hash table of
     * the node that gave it, so after a failover the new primary starts
     * again: it repeats keys rather than miss any (SPEC-001 §8.4).
     */
    #[Test]
    public function scansAPrimaryAgainWhenItsCursorCameFromAnotherNode(): void
    {
        $old = new RecordedTransport(incoming: [self::HANDSHAKE, self::oneShard('10.0.0.1'), "*2\r\n$2\r\n17\r\n*1\r\n$1\r\na\r\n", "*2\r\n$2\r\n42\r\n*0\r\n"]);
        $seed = new RecordedTransport(incoming: [self::HANDSHAKE, self::oneShard('10.0.0.2')]);
        $promoted = new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$1\r\n0\r\n*2\r\n$1\r\nb\r\n$1\r\na\r\n"]);
        $before = new Client(self::cluster(), new ScriptedNetwork(['10.0.0.1:7000' => [$old]])->transports());

        $page = $before->execute(Command::of('SCAN', '0', 'COUNT', 1));
        self::assertIsArray($page);
        self::assertSame(['a'], $page[1]);
        self::assertIsString($page[0]);
        $before->execute(Command::of('SCAN', $page[0], 'COUNT', 1));
        self::assertStringEndsWith("*4\r\n$4\r\nSCAN\r\n$2\r\n17\r\n$5\r\nCOUNT\r\n$1\r\n1\r\n", $old->written, 'the same node goes on');

        $after = new Client(self::cluster(), new ScriptedNetwork(['10.0.0.1:7000' => [$seed], '10.0.0.2:7000' => [$promoted]])->transports());
        self::assertSame(['0', ['b', 'a']], $after->execute(Command::of('SCAN', $page[0], 'COUNT', 1)));
        self::assertStringEndsWith("*4\r\n$4\r\nSCAN\r\n$1\r\n0\r\n$5\r\nCOUNT\r\n$1\r\n1\r\n", $promoted->written, 'the new primary starts again');
    }

    /** A key prefix goes on every key the command names and comes off every key the reply names (ADR-015). */
    #[Test]
    public function putsTheKeyPrefixOnTheCommandAndTakesItOffTheReply(): void
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$8\r\napp:jobs\r\n$5\r\njob-7\r\n"]));
        $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), prefix: 'app:'), static fn(): WatchedTransport => $transport);

        self::assertSame(['jobs', 'job-7'], $client->execute(Command::of('BLPOP', 'jobs', 1)));
        self::assertStringEndsWith("*3\r\n$5\r\nBLPOP\r\n$8\r\napp:jobs\r\n$1\r\n1\r\n", $transport->recorded->written);

        $written = $transport->recorded->written;
        try {
            $client->execute(Command::of('FLUSHDB'));
            self::fail('FLUSHDB reached beyond the prefix');
        } catch (CommandNotAllowedException) {
            self::assertSame($written, $transport->recorded->written, 'refused before sending');
        }
    }

    /** A reply that names a key outside the prefix ends the call: the command ran, so it never runs again. */
    #[Group('fail-closed')]
    #[Test]
    public function neverRepeatsACallWhoseReplyNamedAKeyOutsideThePrefix(): void
    {
        $policy = new RecordingRetryPolicy();
        $transport = new WatchedTransport(new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$5\r\nother\r\n$1\r\nx\r\n", "*2\r\n$8\r\napp:jobs\r\n$1\r\nx\r\n"]));
        $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), retry: $policy, prefix: 'app:'), static fn(): WatchedTransport => $transport);

        try {
            $client->execute(Command::of('BLPOP', 'jobs', 1));
            self::fail('a key outside the prefix was accepted');
        } catch (UnexpectedReplyException $e) {
            self::assertSame([Execution::Executed, 'BLPOP'], [$e->diagnostics->execution, $e->diagnostics->command]);
        }

        self::assertSame([], $policy->attempts, 'the policy was not asked');
    }

    /**
     * @param list<string|IoFailure> $incoming
     * @param list<IoFailure|null> $opens
     *
     * @return array{Client, WatchedTransport}
     */
    private static function client(array $incoming, array $opens = [], ?RetryPolicy $retry = null): array
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: $incoming, opens: $opens));
        $config = new ClientConfig(
            endpoint: Endpoint::tcp('127.0.0.1'),
            retry: $retry ?? new DefaultRetryPolicy(random: static fn(int $min, int $max): int => $min),
        );

        return [new Client($config, static fn(): WatchedTransport => $transport), $transport];
    }

    /** A client of a cluster whose one seed is 10.0.0.1:7000. */
    private static function cluster(): ClientConfig
    {
        return new ClientConfig(endpoint: new ClusterSeeds([Endpoint::tcp('10.0.0.1', 7000)]));
    }

    /** A `CLUSTER SHARDS` reply: one shard, every slot on $host, port 7000. */
    private static function oneShard(string $host): string
    {
        return "*1\r\n%2\r\n+slots\r\n*2\r\n:0\r\n:16383\r\n+nodes\r\n*1\r\n%3\r\n+endpoint\r\n+{$host}\r\n+port\r\n:7000\r\n+role\r\n+master\r\n";
    }
}
