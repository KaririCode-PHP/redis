<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\Timeouts;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\Tests\Support\WatchedTransport;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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

        foreach (['MONITOR', 'SYNC', 'PSYNC'] as $name) {
            yield $name => [Command::of($name), 'it changes how many replies the server sends'];
        }

        yield 'CLIENT REPLY OFF' => [Command::of('CLIENT', 'REPLY', 'OFF'), 'it changes how many replies the server sends'];
        yield 'client reply skip' => [Command::of('client', 'reply', 'skip'), 'it changes how many replies the server sends'];
    }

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

    #[Test]
    public function readsItsConfigurationFromADsn(): void
    {
        $client = Client::fromDsn('redis://127.0.0.1:6379/2');

        self::assertNull($client->server(), 'nothing is opened before the first call');
    }

    /**
     * @param list<string> $incoming
     *
     * @return array{Client, WatchedTransport}
     */
    private static function client(array $incoming): array
    {
        $transport = new WatchedTransport(new RecordedTransport(incoming: $incoming));

        return [new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): WatchedTransport => $transport), $transport];
    }
}
