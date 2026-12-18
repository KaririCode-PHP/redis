<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\Timeouts;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The client against the real servers (SPEC-001 §8.1): commands and their
 * values, a missing key as null in both protocols, blocking commands timed
 * by their block time, and the configuration a DSN gives.
 */
#[CoversClass(Client::class)]
final class ClientTest extends ServerTestCase
{
    /** Scenario S31: a missing key is null, never false. */
    #[Test]
    #[TestWith([ServerFamily::Redis, Protocol::Auto])]
    #[TestWith([ServerFamily::Valkey, Protocol::Auto])]
    #[TestWith([ServerFamily::Redis, Protocol::Resp2])]
    #[TestWith([ServerFamily::Valkey, Protocol::Resp2])]
    public function runsCommandsAndReadsAMissingKeyAsNull(ServerFamily $family, Protocol $protocol): void
    {
        $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol));
        $key = self::key();

        self::assertSame('OK', $client->execute(Command::of('SET', $key, "a\r\nb")));
        self::assertSame("a\r\nb", $client->execute(Command::of('GET', $key)));
        self::assertSame(1, $client->execute(Command::of('DEL', $key)));
        self::assertNull($client->execute(Command::of('GET', $key)));
        $client->close();
    }

    /** Scenario S35: a blocking command waits its block time past the read budget, and returns when it ends. */
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function waitsABlockTimeLongerThanTheReadBudget(ServerFamily $family): void
    {
        $client = new Client(new ClientConfig(endpoint: self::endpoint($family), timeouts: new Timeouts(readMs: 200)));
        $client->execute(Command::of('PING'));
        $start = hrtime(true);

        self::assertNull($client->execute(Command::of('BLPOP', self::key(), 1)));

        $elapsed = intdiv(hrtime(true) - $start, 1_000_000);
        self::assertGreaterThanOrEqual(1_000, $elapsed);
        self::assertLessThan(2_500, $elapsed);
        self::assertNull($client->execute(Command::of('XREAD', 'BLOCK', 400, 'STREAMS', self::key(), '$')), 'BLOCK in milliseconds, past the 200 ms read budget');
        $client->close();
    }

    #[Test]
    public function keepsTheDeadlineTheCallerPasses(): void
    {
        $client = new Client(new ClientConfig(endpoint: self::endpoint(ServerFamily::Redis)));
        $client->execute(Command::of('PING'));
        $start = hrtime(true);

        try {
            $client->execute(Command::of('BLPOP', self::key(), 2), Deadline::in(300));
            self::fail('the call outlived its deadline');
        } catch (OperationDeadlineExceededException $e) {
            self::assertSame([Phase::Read, Execution::Unknown, 300], [$e->diagnostics->phase, $e->diagnostics->execution, $e->diagnostics->limitMs]);
            self::assertLessThan(1_500, intdiv(hrtime(true) - $start, 1_000_000));
        }

        self::assertSame('PONG', $client->execute(Command::of('PING')), 'a new connection; the late reply is never read');
        $client->close();
    }

    #[Test]
    public function waitsWithoutEndWhenTheCallAllowsIt(): void
    {
        $client = new Client(new ClientConfig(endpoint: self::endpoint(ServerFamily::Redis)));

        self::assertSame(0, $client->execute(Command::of('WAIT', 0, 0), Deadline::none()));
        $client->close();
    }

    #[Test]
    public function readsItsConfigurationFromADsn(): void
    {
        $client = Client::fromDsn('redis://' . self::endpoint(ServerFamily::Redis)->label() . '/1?client_name=kariricode-dsn');

        $info = $client->execute(Command::of('CLIENT', 'INFO'));
        $text = $info instanceof VerbatimString ? $info->text : $info;

        self::assertIsString($text);
        self::assertStringContainsString(' db=1 ', $text);
        self::assertStringContainsString(' name=kariricode-dsn ', $text);
        $client->close();
    }

    private static function key(): string
    {
        return 'kariricode:client:' . bin2hex(random_bytes(6));
    }
}
