<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\PartialClusterExchangeException;
use KaririCode\Redis\Exception\TryAgainException;
use KaririCode\Redis\Tests\Support\ScriptedNetwork;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Client::class)]
#[Group('fail-closed')]
final class ClusterPartialPipelineRetryTest extends TestCase
{
    private const string HELLO = "%2\r\n+server\r\n+redis\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    #[Test]
    public function aNodeThatNeverOpenedDoesNotProveAnEarlierNodeRanNothing(): void
    {
        $first = new RecordedTransport(incoming: [self::HELLO, self::shards(), ":1\r\n"]);
        $retryFirst = new RecordedTransport(incoming: [self::HELLO, ":2\r\n"]);
        $refused = new RecordedTransport(opens: [new IoFailure(fault: IoFault::Refused)]);
        $retrySecond = new RecordedTransport(incoming: [self::HELLO, ":1\r\n"]);
        $client = self::client([
            '10.0.0.1:7000' => [$first, $retryFirst],
            '10.0.0.2:7000' => [$refused, $retrySecond],
        ]);
        $failure = null;
        try {
            $client->pipeline(Command::of('INCR', 'alpha'), Command::of('INCR', 'beta'));
        } catch (ExchangeFailure $error) {
            $failure = $error;
            self::assertFalse($first->isOpen());
        } finally {
            $client->close();
        }

        self::assertSame(1, substr_count($first->written . $retryFirst->written, "\r\nINCR\r\n"));
        self::assertSame(0, substr_count($retrySecond->written, "\r\nINCR\r\n"));
        self::assertInstanceOf(PartialClusterExchangeException::class, $failure);
        self::assertSame(Execution::Unknown, $failure->diagnostics->execution);
        self::assertInstanceOf(ExchangeFailure::class, $failure->getPrevious());
        self::assertSame(Execution::NotSent, $failure->getPrevious()->diagnostics->execution);
    }

    #[Test]
    public function aSuccessfulShardAndRejectedSiblingCannotBeRetriedAsARejectedCall(): void
    {
        $first = new RecordedTransport(incoming: [self::HELLO, self::shards(), ":1\r\n", ":0\r\n"]);
        $second = new RecordedTransport(incoming: [self::HELLO, "-TRYAGAIN temporary condition\r\n", ":1\r\n"]);
        $client = self::client(['10.0.0.1:7000' => [$first], '10.0.0.2:7000' => [$second]]);
        $failure = null;
        try {
            $client->execute(Command::of('DEL', 'alpha', 'beta'));
        } catch (ExchangeFailure $error) {
            $failure = $error;
        } finally {
            $client->close();
        }

        self::assertSame(1, substr_count($first->written, "\r\nDEL\r\n"));
        self::assertSame(1, substr_count($second->written, "\r\nDEL\r\n"));
        self::assertInstanceOf(PartialClusterExchangeException::class, $failure);
        self::assertSame(Execution::Unknown, $failure->diagnostics->execution);
        self::assertInstanceOf(TryAgainException::class, $failure->getPrevious());
    }

    #[Test]
    public function anIndependentlyReadOnlyAggregateCanBeRetriedAfterPartialRejection(): void
    {
        $first = new RecordedTransport(incoming: [self::HELLO, self::shards(), "*1\r\n+first\r\n", "*1\r\n+first\r\n"]);
        $second = new RecordedTransport(incoming: [self::HELLO, "-TRYAGAIN temporary condition\r\n", "*1\r\n+second\r\n"]);
        $client = self::client(['10.0.0.1:7000' => [$first], '10.0.0.2:7000' => [$second]]);
        try {
            self::assertSame(['first', 'second'], $client->execute(Command::of('MGET', 'alpha', 'beta')));
            self::assertSame(2, substr_count($first->written, "\r\nMGET\r\n"));
            self::assertSame(2, substr_count($second->written, "\r\nMGET\r\n"));
        } finally {
            $client->close();
        }
    }

    /** @param array<string, list<RecordedTransport>> $network */
    private static function client(array $network): Client
    {
        return new Client(
            new ClientConfig(
                endpoint: new ClusterSeeds([Endpoint::tcp('10.0.0.1', 7000)]),
                retry: new DefaultRetryPolicy(attempts: 2, firstDelayMs: 0, longestDelayMs: 0),
            ),
            (new ScriptedNetwork($network))->transports(),
        );
    }

    private static function shards(): string
    {
        $reply = "*2\r\n";
        foreach ([[0, 8191, '10.0.0.1'], [8192, 16383, '10.0.0.2']] as [$start, $end, $host]) {
            $reply .= "%2\r\n+slots\r\n*2\r\n:{$start}\r\n:{$end}\r\n+nodes\r\n*1\r\n%3\r\n+endpoint\r\n+{$host}\r\n+port\r\n:7000\r\n+role\r\n+master\r\n";
        }

        return $reply;
    }
}
