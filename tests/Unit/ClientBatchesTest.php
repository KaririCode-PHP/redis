<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Core\Execution\Script;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\ClosedByPeerException;
use KaririCode\Redis\Exception\ClusterRedirectUnexpectedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\ServerErrorException;
use KaririCode\Redis\Exception\TransactionDiscardedException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\Tests\Support\RecordingRetryPolicy;
use KaririCode\Redis\Tests\Support\SimulatedServers;
use KaririCode\Redis\Tests\Support\WatchedTransport;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;
use KaririCode\Redis\ValueObject\PipelineResult;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\TransactionResult;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pipelines, transactions and scripts as the client sends them and reads
 * their replies (SPEC-001 §8.2, §8.3, §8.6).
 */
#[CoversClass(Client::class)]
#[CoversClass(Connection::class)]
#[CoversClass(PipelineResult::class)]
#[CoversClass(TransactionResult::class)]
#[CoversClass(Script::class)]
#[CoversClass(ReplyShape::class)]
final class ClientBatchesTest extends TestCase
{
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    private const string WRONG_TYPE = "-WRONGTYPE Operation against a key holding the wrong kind of value\r\n";

    #[Test]
    public function sendsAPipelineInOneWriteAndReadsEachReplyInOrder(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "+OK\r\n:2\r\n" . self::WRONG_TYPE . "_\r\n"]);

        $result = $client->pipeline(Command::of('SET', 'a', '1'), Command::of('INCR', 'a'), Command::of('LPOP', 'a'), Command::of('GET', 'b'));

        self::assertSentLast(self::frames(Command::of('SET', 'a', '1'), Command::of('INCR', 'a'), Command::of('LPOP', 'a'), Command::of('GET', 'b')), $transport->recorded->written);
        self::assertCount(4, $result);
        self::assertSame(['OK', 2], array_slice($result->values(), 0, 2));
        self::assertNull($result->values()[3]);
        self::assertSame([false, false, true, false, false], [$result->isError(0), $result->isError(1), $result->isError(2), $result->isError(3), $result->isError(9)]);
        self::assertSame([2], array_keys($result->errors()));
        self::assertInstanceOf(ErrorReply::class, $result->values()[2]);
        self::assertSame($result->values(), iterator_to_array($result));

        try {
            $result->throwFirstError();
            self::fail('the refusal was not thrown');
        } catch (WrongTypeException $e) {
            self::assertSame(['LPOP', Execution::Rejected], [$e->diagnostics->command, $e->diagnostics->execution]);
        }
    }

    #[Test]
    public function throwsNothingForABatchTheServerRanWhole(): void
    {
        [$client] = self::client([self::HANDSHAKE, "+PONG\r\n+PONG\r\n"]);

        $result = $client->pipeline(Command::of('PING'), Command::of('PING'));
        $result->throwFirstError();

        self::assertSame([[], ['PONG', 'PONG']], [$result->errors(), $result->values()]);
    }

    #[Test]
    public function sendsNothingForAnEmptyPipeline(): void
    {
        [$client, $transport] = self::client([]);

        $result = $client->pipeline();
        $result->throwFirstError();

        self::assertSame([0, [], ''], [count($result), $result->values(), $transport->recorded->written]);
    }

    /** @return iterable<string, array{Command, class-string}> */
    public static function refusedInABatch(): iterable
    {
        yield 'a blocking command' => [Command::of('BLPOP', 'jobs', 1), CommandNotAllowedException::class];
        yield 'MULTI' => [Command::of('MULTI'), CommandNotAllowedException::class];
        yield 'WATCH' => [Command::of('WATCH', 'a'), CommandNotAllowedException::class];
        yield 'SELECT' => [Command::of('SELECT', 1), CommandNotAllowedException::class];
        yield 'SUBSCRIBE' => [Command::of('SUBSCRIBE', 'news'), CommandNotAllowedException::class];
    }

    /** @param class-string<\Throwable> $exception */
    #[Group('fail-closed')]
    #[Test]
    #[DataProvider('refusedInABatch')]
    public function refusesBeforeSendingWhatABatchDoesNotTake(Command $command, string $exception): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE]);

        foreach ([static fn(): mixed => $client->pipeline(Command::of('PING'), $command), static fn(): mixed => $client->transaction(static fn(): array => [$command])] as $call) {
            try {
                $call();
                self::fail('sent');
            } catch (\Throwable $e) {
                self::assertInstanceOf($exception, $e);
            }
        }

        self::assertSame('', $transport->recorded->written);
    }

    #[Group('fail-closed')]
    #[Test]
    public function refusesTheTransactionCommandsThroughExecute(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE]);

        foreach (['MULTI', 'EXEC', 'DISCARD', 'WATCH', 'UNWATCH'] as $name) {
            try {
                $client->execute(Command::of($name));
                self::fail($name);
            } catch (CommandNotAllowedException $e) {
                self::assertSame('[RD_4762] "' . $name . '" was not sent: transaction() sends WATCH, MULTI and EXEC itself, around the commands it queues.', $e->getMessage());
            }
        }

        self::assertSame('', $transport->recorded->written);
    }

    #[Test]
    public function givesEachBlockingCommandOfABlockingPipelineItsBlockTime(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "+PONG\r\n", "*2\r\n$4\r\njobs\r\n$1\r\nx\r\n"]);

        $result = $client->blockingPipeline(null, Command::of('PING'), Command::of('BLPOP', 'jobs', 30));

        self::assertSame(['PONG', ['jobs', 'x']], $result->values());
        $reads = array_map(static fn(Deadline $deadline): ?int => $deadline->limitMs, $transport->reads);
        self::assertContains(32_000, $reads, 'the read budget of 2 s plus the block time of 30 s');

        try {
            $client->blockingPipeline(null, Command::of('PING'), Command::of('BLPOP', 'jobs', 0));
            self::fail('a block time of 0 went without Deadline::none()');
        } catch (ArgumentRefusedException $e) {
            self::assertStringContainsString('"BLPOP" was not sent: a block time of 0', $e->getMessage(), 'the command that waits without end');
        }

        [$two, $twoRead] = self::client([self::HANDSHAKE, "*2\r\n$1\r\na\r\n$1\r\nx\r\n", "*2\r\n$1\r\nb\r\n$1\r\ny\r\n"]);
        self::assertSame([['a', 'x'], ['b', 'y']], $two->blockingPipeline(null, Command::of('BLPOP', 'a', 30), Command::of('BLPOP', 'b', 10))->values());
        $budgets = array_map(static fn(Deadline $deadline): ?int => $deadline->limitMs, $twoRead->reads);
        self::assertContains(32_000, $budgets, 'the first block time');
        self::assertContains(12_000, $budgets, 'the second block time');
    }

    #[Test]
    public function readsCommandsPassedByName(): void
    {
        [$client] = self::client([self::HANDSHAKE, self::WRONG_TYPE, self::WRONG_TYPE]);

        foreach ([$client->pipeline(...['first' => Command::of('LPOP', 'a')]), $client->blockingPipeline(null, ...['first' => Command::of('LPOP', 'a')])] as $result) {
            try {
                $result->throwFirstError();
                self::fail('the refusal was not thrown');
            } catch (WrongTypeException $e) {
                self::assertSame('LPOP', $e->diagnostics->command);
            }
        }
    }

    #[Test]
    public function waitsWithoutEndInABlockingPipelineWithNoDeadline(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "*2\r\n$4\r\njobs\r\n$1\r\nx\r\n"]);

        self::assertSame([['jobs', 'x']], $client->blockingPipeline(Deadline::none(), Command::of('BLPOP', 'jobs', 0))->values());
        self::assertNull(end($transport->reads)->limitMs ?? null, 'no read budget for a block time of 0');
    }

    #[Test]
    public function runsAPipelineAgainWhenTheServerRanNoneOfIt(): void
    {
        $refused = new IoFailure(fault: IoFault::Refused, detail: 'Connection refused');
        [$client] = self::client([self::HANDSHAKE, "+OK\r\n+OK\r\n"], opens: [$refused, null]);

        self::assertSame(['OK', 'OK'], $client->pipeline(Command::of('SET', 'a', '1'), Command::of('SET', 'b', '2'))->values());

        $closed = new IoFailure(fault: IoFault::Closed);
        [$reads] = self::client([self::HANDSHAKE, $closed, self::HANDSHAKE, "$1\r\n1\r\n$1\r\n2\r\n"]);
        self::assertSame(['1', '2'], $reads->pipeline(Command::of('GET', 'a'), Command::of('GET', 'b'))->values(), 'reads only: run again');

        [$writes] = self::client([self::HANDSHAKE, $closed, self::HANDSHAKE, "+OK\r\n$1\r\n2\r\n"]);
        try {
            $writes->pipeline(Command::of('SET', 'a', '1'), Command::of('GET', 'b'));
            self::fail('a batch that may have written ran again');
        } catch (ClosedByPeerException $e) {
            self::assertSame(Execution::Unknown, $e->diagnostics->execution);
        }
    }

    #[Test]
    public function givesTheKeyPrefixToEveryCommandOfABatchAndTakesItOffTheReplies(): void
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: [self::HANDSHAKE, "+OK\r\n*2\r\n$8\r\napp:jobs\r\n$1\r\nx\r\n"]));
        $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), prefix: 'app:'), static fn(): WatchedTransport => $transport);

        $result = $client->blockingPipeline(null, Command::of('SET', 'a', '1'), Command::of('BLPOP', 'jobs', 1));

        self::assertSame(['OK', ['jobs', 'x']], $result->values());
        self::assertSentLast(self::frames(Command::of('SET', 'app:a', '1'), Command::of('BLPOP', 'app:jobs', '1')), $transport->recorded->written);
    }

    #[Test]
    public function commitsATransactionInOneRoundTrip(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "+OK\r\n+QUEUED\r\n+QUEUED\r\n*2\r\n+OK\r\n" . self::WRONG_TYPE]);

        $result = $client->transaction(static fn(): array => [Command::of('SET', 'a', '1'), Command::of('LPOP', 'a')]);

        self::assertTrue($result->isCommitted());
        self::assertFalse($result->isAborted());
        self::assertSentLast(self::frames(Command::of('MULTI'), Command::of('SET', 'a', '1'), Command::of('LPOP', 'a'), Command::of('EXEC')), $transport->recorded->written);
        self::assertSame('OK', $result->replies()->values()[0]);
        self::assertTrue($result->replies()->isError(1), 'the other command ran, as Redis defines');
        $this->expectException(WrongTypeException::class);
        $result->replies()->throwFirstError();
    }

    #[Test]
    public function readsANilExecAsAnAbortedTransaction(): void
    {
        foreach (["_\r\n", "*-1\r\n"] as $nil) {
            [$client] = self::client([self::HANDSHAKE, "+OK\r\n+QUEUED\r\n" . $nil]);

            $result = $client->transaction(static fn(): array => [Command::of('INCR', 'a')]);

            self::assertSame([true, false, []], [$result->isAborted(), $result->isCommitted(), $result->replies()->values()]);
        }
    }

    #[Test]
    public function throwsTheQueuedRefusalWhenTheServerDiscardsTheTransaction(): void
    {
        [$client] = self::client([self::HANDSHAKE, "+OK\r\n+QUEUED\r\n-ERR wrong number of arguments for 'set' command\r\n-EXECABORT Transaction discarded because of previous errors.\r\n"]);

        try {
            $client->transaction(static fn(): array => [Command::of('INCR', 'a'), Command::of('SET', 'a')]);
            self::fail('the discarded transaction was not thrown');
        } catch (TransactionDiscardedException $e) {
            self::assertSame(['SET', Execution::Rejected], [$e->diagnostics->command, $e->diagnostics->execution]);
            self::assertStringContainsString('wrong number of arguments', $e->diagnostics->serverError ?? '');
        }
    }

    /**
     * A user who may write but not send `MULTI`: the server refuses `MULTI`
     * and runs each command by itself. The call fails as one that ran, and
     * is never sent again.
     */
    #[Group('fail-closed')]
    #[Test]
    public function saysThatACommandRanWhenTheServerDidNotQueueIt(): void
    {
        $refused = "-NOPERM User app has no permissions to run the 'multi' command\r\n";
        $policy = new RecordingRetryPolicy();
        $transport = new WatchedTransport(new RecordedTransport(incoming: [self::HANDSHAKE, $refused . "+OK\r\n-ERR EXEC without MULTI\r\n", "+OK\r\n+QUEUED\r\n*1\r\n+OK\r\n"]));
        $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), retry: $policy), static fn(): WatchedTransport => $transport);

        try {
            $client->transaction(static fn(): array => [Command::of('SET', 'a', '1')]);
            self::fail('a command that ran outside a transaction was taken for one that did not');
        } catch (UnexpectedReplyException $e) {
            self::assertSame(['SET', Execution::Executed], [$e->diagnostics->command, $e->diagnostics->execution]);
        }

        self::assertSame([], $policy->attempts, 'the policy was not asked');
    }

    /** A refusal for the state of the node throws what execute() throws, and the call runs again as execute() would (§8.5). */
    #[Test]
    public function readsARefusalOfTheNodeInATransactionAsExecuteDoes(): void
    {
        $discarded = "-EXECABORT Transaction discarded because of previous errors.\r\n";
        [$client] = self::client([self::HANDSHAKE, "-LOADING Redis is loading the dataset in memory\r\n-LOADING Redis is loading the dataset in memory\r\n-ERR EXEC without MULTI\r\n", "+OK\r\n+QUEUED\r\n*1\r\n:1\r\n"]);
        self::assertSame([1], $client->transaction(static fn(): array => [Command::of('INCR', 'a')])->replies()->values());

        foreach (['-MOVED 15495 10.0.0.2:7000' => ClusterRedirectUnexpectedException::class, "-READONLY You can't write against a read only replica." => ReadOnlyReplicaException::class] as $refusal => $exception) {
            [$client] = self::client([self::HANDSHAKE, "+OK\r\n{$refusal}\r\n{$discarded}"]);

            try {
                $client->transaction(static fn(): array => [Command::of('INCR', 'a')]);
                self::fail($refusal);
            } catch (ExchangeFailure $e) {
                self::assertInstanceOf($exception, $e);
                self::assertSame(['INCR', Execution::Rejected], [$e->diagnostics->command, $e->diagnostics->execution]);
            }
        }
    }

    /** Under Sentinel, a transaction a demoted primary refuses runs on the primary the Sentinels name now (§7.4). */
    #[Test]
    public function runsATransactionOnTheNewPrimaryAfterTheSentinelsMovedIt(): void
    {
        $servers = SimulatedServers::group(replicas: 1);
        $client = new Client(new ClientConfig(endpoint: $servers->endpoint(), retry: new RecordingRetryPolicy()), $servers->transports());
        $client->set('a', '1');
        $servers->promote('10.0.1.1:7000');

        self::assertSame([2], $client->transaction(static fn(): array => [Command::of('INCR', 'a')])->replies()->values());
        self::assertSame(['MULTI', 'INCR a', 'EXEC'], $servers->sentTo('10.0.1.1:7000'));
    }

    #[Test]
    public function throwsAnErrorExecItselfRepliesWith(): void
    {
        [$client] = self::client([self::HANDSHAKE, "+OK\r\n+QUEUED\r\n-ERR EXEC without MULTI\r\n"]);

        $this->expectException(ServerErrorException::class);
        $client->transaction(static fn(): array => [Command::of('INCR', 'a')]);
    }

    #[Test]
    public function watchesTheKeysBeforeTheBuildAndQueuesWhatItReturns(): void
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: [self::HANDSHAKE, "+OK\r\n", "$1\r\n5\r\n", "+OK\r\n+QUEUED\r\n*1\r\n:4\r\n"]));
        $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), prefix: 'app:'), static fn(): WatchedTransport => $transport);

        $result = $client->transaction(static fn(): array => [Command::of('SET', 'balance', (int) $client->get('balance') - 1)], watch: ['balance']);

        self::assertSame([4], $result->replies()->values());
        self::assertSentLast(
            self::frames(Command::of('WATCH', 'app:balance')) . self::frames(Command::of('GET', 'app:balance')) . self::frames(Command::of('MULTI'), Command::of('SET', 'app:balance', '4'), Command::of('EXEC')),
            $transport->recorded->written,
        );
    }

    #[Test]
    public function unwatchesWhenTheBuildThrows(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "+OK\r\n", "+OK\r\n"]);

        try {
            $client->transaction(static fn(): array => throw new LogicException('no'), watch: ['a']);
            self::fail('the build\'s exception was lost');
        } catch (LogicException $e) {
            self::assertSame('no', $e->getMessage());
        }

        self::assertSentLast(self::frames(Command::of('WATCH', 'a')) . self::frames(Command::of('UNWATCH')), $transport->recorded->written);

        [$refusing, $refused] = self::client([self::HANDSHAKE, "+OK\r\n", "+OK\r\n"]);
        try {
            $refusing->transaction(static fn(): array => [Command::of('BLPOP', 'jobs', 1)], watch: ['a']);
            self::fail('a blocking command was queued');
        } catch (CommandNotAllowedException) {
            self::assertSentLast(self::frames(Command::of('UNWATCH')), $refused->recorded->written, 'a refused command unwatches too');
        }
    }

    #[Test]
    public function abortsWhenTheConnectionThatHeldTheWatchClosed(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "+OK\r\n"]);

        $result = $client->transaction(static function () use ($client): array {
            $client->close();

            return [Command::of('INCR', 'a')];
        }, watch: ['a']);

        self::assertTrue($result->isAborted());
        self::assertSentLast(self::frames(Command::of('WATCH', 'a')), $transport->recorded->written, 'nothing sent after WATCH');
    }

    #[Test]
    #[Group('fail-closed')]
    public function abortsWhenTheServerClosedTheIdleSocketThatHeldTheWatch(): void
    {
        $answers = [self::HANDSHAKE, "+OK\r\n", self::HANDSHAKE, "+OK\r\n+QUEUED\r\n*1\r\n:1\r\n"];
        [$client, $transport] = self::client($answers);

        $result = $client->transaction(static function () use ($transport): array {
            $transport->recorded->closeByPeer();

            return [Command::of('INCR', 'a')];
        }, watch: ['a']);

        self::assertTrue($result->isAborted(), 'a new socket holds no WATCH');
        self::assertSentLast(self::frames(Command::of('WATCH', 'a')), $transport->recorded->written, 'nothing sent after WATCH');
    }

    /** The persistent socket of a server before 6.2 closes after each exchange (ADR-008), and the `WATCH` goes with it. */
    #[Test]
    #[Group('fail-closed')]
    public function abortsWhenTheSocketClosedAfterTheReplyToWatch(): void
    {
        $noReset = "-ERR unknown command 'RESET', with args beginning with: \r\n";
        $answers = [$noReset . self::HANDSHAKE, "+OK\r\n", $noReset . self::HANDSHAKE, "+OK\r\n+QUEUED\r\n*1\r\n:1\r\n"];
        $transport = new WatchedTransport(new RecordedTransport(incoming: $answers));
        $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true), static fn(): WatchedTransport => $transport);

        $result = $client->transaction(static fn(): array => [Command::of('INCR', 'a')], watch: ['a']);

        self::assertTrue($result->isAborted());
        self::assertSentLast(self::frames(Command::of('WATCH', 'a')), $transport->recorded->written, 'nothing sent after WATCH');
    }

    #[Test]
    public function throwsAnErrorUnwatchRepliesWith(): void
    {
        [$client] = self::client([self::HANDSHAKE, "+OK\r\n", "-ERR not now\r\n"]);

        $this->expectException(ServerErrorException::class);
        $client->transaction(static fn(): array => throw new LogicException('no'), watch: ['a']);
    }

    #[Test]
    public function doesNotOpenASocketToUnwatchWhatTheClosedOneHeld(): void
    {
        [$client, $transport] = self::client([self::HANDSHAKE, "+OK\r\n"]);

        try {
            $client->transaction(static function () use ($transport): array {
                $transport->recorded->closeByPeer();

                throw new LogicException('no');
            }, watch: ['a']);
            self::fail('the exception of $build was not thrown');
        } catch (LogicException $e) {
            self::assertSame('no', $e->getMessage());
        }

        self::assertSentLast(self::frames(Command::of('WATCH', 'a')), $transport->recorded->written, 'nothing sent after WATCH');
    }

    #[Test]
    public function sendsAWatchAgainWhoseReplyWasLost(): void
    {
        $closed = new IoFailure(fault: IoFault::Closed);
        [$client, $transport] = self::client([self::HANDSHAKE, $closed, self::HANDSHAKE, "+OK\r\n", "+OK\r\n+QUEUED\r\n*1\r\n:1\r\n"]);

        self::assertSame([1], $client->transaction(static fn(): array => [Command::of('INCR', 'a')], watch: ['a'])->replies()->values());
        self::assertSame(2, substr_count($transport->recorded->written, self::frames(Command::of('WATCH', 'a'))), 'WATCH only marks keys: sent again');
    }

    #[Test]
    public function neverRunsAWatchedTransactionAgain(): void
    {
        $closed = new IoFailure(fault: IoFault::Closed);
        [$client] = self::client([self::HANDSHAKE, "+OK\r\n", $closed, self::HANDSHAKE, "+OK\r\n+QUEUED\r\n*1\r\n:1\r\n"]);

        $this->expectException(ClosedByPeerException::class);
        $client->transaction(static fn(): array => [Command::of('INCR', 'a')], watch: ['a']);
    }

    #[Test]
    public function runsAnUnwatchedTransactionAgainWhenItWasNotSent(): void
    {
        $refused = new IoFailure(fault: IoFault::Refused, detail: 'Connection refused');
        [$client] = self::client([self::HANDSHAKE, "+OK\r\n+QUEUED\r\n*1\r\n:1\r\n"], opens: [$refused, null]);

        self::assertSame([1], $client->transaction(static fn(): array => [Command::of('INCR', 'a')])->replies()->values());
    }

    #[Test]
    public function runsAScriptByItsDigestAndSendsItsSourceWhenTheServerLacksIt(): void
    {
        $script = Script::of('return KEYS[1]');
        [$client, $transport] = self::client([self::HANDSHAKE, "-NOSCRIPT No matching script. Please use EVAL.\r\n", "$1\r\nk\r\n", "$1\r\nk\r\n"]);

        self::assertSame('k', $client->runScript($script, keys: ['k'], arguments: ['v', 2]));
        self::assertSentLast(
            self::frames(Command::of('EVALSHA', $script->sha1, 1, 'k', 'v', 2)) . self::frames(Command::of('EVAL', 'return KEYS[1]', 1, 'k', 'v', 2)),
            $transport->recorded->written,
        );

        self::assertSame('k', $client->runScript($script, keys: ['k'], arguments: ['v', 2]));
        self::assertSentLast(self::frames(Command::of('EVALSHA', $script->sha1, 1, 'k', 'v', 2)), $transport->recorded->written, 'the server has it now');

        [$reader, $read] = self::client([self::HANDSHAKE, "-NOSCRIPT No matching script. Please use EVAL.\r\n", ":1\r\n"]);
        self::assertSame(1, $reader->runScript(Script::readsOnly('return 1')));
        self::assertSentLast(self::frames(Command::of('EVALSHA_RO', sha1('return 1'), 0)) . self::frames(Command::of('EVAL_RO', 'return 1', 0)), $read->recorded->written);
    }

    #[Test]
    public function givesAScriptsKeysTheKeyPrefix(): void
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: [self::HANDSHAKE, ":1\r\n"]));
        $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), prefix: 'app:'), static fn(): WatchedTransport => $transport);

        $client->runScript(Script::of('return 1'), keys: ['lock:7'], arguments: ['token']);

        self::assertSentLast(self::frames(Command::of('EVALSHA', sha1('return 1'), 1, 'app:lock:7', 'token')), $transport->recorded->written);
    }

    #[Test]
    public function describesAScript(): void
    {
        $script = Script::of('return 1');

        self::assertSame(['return 1', sha1('return 1'), false], [$script->source, $script->sha1, $script->readsOnly]);
        self::assertTrue(Script::readsOnly('return 1')->readsOnly);
        self::assertSame([true, false, []], [TransactionResult::aborted()->isAborted(), TransactionResult::aborted()->isCommitted(), TransactionResult::aborted()->replies()->values()]);
    }

    private static function assertSentLast(string $frames, string $written, string $message = 'the bytes sent last'): void
    {
        self::assertTrue(str_ends_with($written, $frames), $message);
    }

    private static function frames(Command ...$commands): string
    {
        $encoder = new Encoder();

        return implode('', array_map(static fn(Command $command): string => $encoder->encode($command), $commands));
    }

    /**
     * @param list<string|IoFailure> $incoming
     * @param list<IoFailure|null> $opens
     *
     * @return array{Client, WatchedTransport}
     */
    private static function client(array $incoming, array $opens = []): array
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: $incoming, opens: $opens));
        $config = new ClientConfig(
            endpoint: Endpoint::tcp('127.0.0.1'),
            retry: new DefaultRetryPolicy(random: static fn(int $min, int $max): int => $min),
        );

        return [new Client($config, static fn(): WatchedTransport => $transport), $transport];
    }
}
