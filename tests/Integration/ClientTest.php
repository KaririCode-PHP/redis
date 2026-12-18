<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\Timeouts;
use KaririCode\Redis\Core\Connection\StreamTransport;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Idempotent;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ClosedByPeerException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ConnectionResetException;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Tests\Support\LocalServer;
use KaririCode\Redis\Tests\Support\RecordingRetryPolicy;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The client against the real servers (SPEC-001 §8.1, §8.5): commands and
 * their values, a missing key as null in both protocols, blocking commands
 * timed by their block time, the configuration a DSN gives, and the
 * retries: a refused connect, a connection the server dropped, a server
 * still loading its dataset.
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

    /** Scenario S03: a refused connect runs again with back-off, and the failure that ends the call counts the attempts. */
    #[Test]
    public function retriesARefusedConnectAndCountsTheAttempts(): void
    {
        $client = new Client(new ClientConfig(endpoint: LocalServer::closedPort()));

        try {
            $client->execute(Command::of('PING'));
            self::fail('the connect was not refused');
        } catch (ConnectionRefusedException $e) {
            self::assertSame([3, Phase::Connect, Execution::NotSent], [$e->diagnostics->attempt, $e->diagnostics->phase, $e->diagnostics->execution]);
        }
    }

    /**
     * Scenario S02: the server drops the connection (`CLIENT KILL`) and the
     * next command finds it closed after it left. A read runs again on a
     * new connection; a write does not, since it may have run, unless the
     * call says it may run twice.
     */
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function repeatsAReadOnANewConnectionButNotAWriteWhoseReplyWasLost(ServerFamily $family): void
    {
        $admin = $this->connect($family);
        $client = new Client(new ClientConfig(endpoint: self::endpoint($family)));
        $key = self::key();
        $client->execute(Command::of('SET', $key, 'kept'));

        $admin->call('CLIENT', 'KILL', 'ID', self::id($client));
        self::assertSame('kept', $client->execute(Command::of('GET', $key)), 'read again on a new connection');

        $admin->call('CLIENT', 'KILL', 'ID', self::id($client));
        try {
            $client->execute(Command::of('INCR', $key . ':hits'));
            self::fail('the connection was not dropped');
        } catch (ClosedByPeerException|ConnectionResetException $e) {
            self::assertSame([Execution::Unknown, false, 1], [$e->diagnostics->execution, $e->diagnostics->idempotent, $e->diagnostics->attempt]);
        }

        $admin->call('CLIENT', 'KILL', 'ID', self::id($client));
        self::assertSame('OK', $client->execute(Command::of('SET', $key, 'again'), idempotent: Idempotent::Yes));
        self::assertSame('again', $client->execute(Command::of('GET', $key)));
        self::assertNull($client->execute(Command::of('GET', $key . ':hits')), 'the server dropped the increment unread');
        $client->execute(Command::of('DEL', $key));
        $client->close();
    }

    /**
     * Scenario S17: a server loading its dataset (here `DEBUG RELOAD`,
     * slowed to about 400 ms) answers LOADING; the call backs off and runs
     * again until the server answers, within its deadline.
     */
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function backsOffWhileTheServerLoadsItsDataset(ServerFamily $family): void
    {
        $admin = $this->connect($family);
        $admin->call('SELECT', 9);
        $key = self::key();
        $admin->call('SET', $key, 'ready');
        $populated = $admin->call('DEBUG', 'POPULATE', 400, 'kariricode:loading', 1_024);
        if ($populated instanceof ErrorReply) {
            self::markTestSkipped('DEBUG is disabled: start the server with --enable-debug-command local.');
        }

        $admin->call('CONFIG', 'SET', 'key-load-delay', 1_000);
        $admin->call('CONFIG', 'SET', 'loading-process-events-interval-bytes', 1_024);
        $admin->send('DEBUG', 'RELOAD');
        usleep(50_000);

        try {
            $once = new Client(new ClientConfig(endpoint: self::endpoint($family), database: 9, retry: new DefaultRetryPolicy(attempts: 1)));
            try {
                $once->execute(Command::of('GET', $key));
                self::fail('the server was not loading');
            } catch (ServerLoadingException $e) {
                self::assertSame([Execution::Rejected, 1], [$e->diagnostics->execution, $e->diagnostics->attempt]);
            }

            $policy = new RecordingRetryPolicy(delayMs: 25);
            $patient = new Client(new ClientConfig(endpoint: self::endpoint($family), database: 9, retry: $policy));

            self::assertSame('ready', $patient->execute(Command::of('GET', $key)));
            self::assertGreaterThanOrEqual(2, count($policy->attempts), 'LOADING more than once, each time retried');
            self::assertSame('OK', $admin->reply()->value, 'the reload ended');
        } finally {
            $cleanup = $this->connect($family);
            $cleanup->call('CONFIG', 'SET', 'key-load-delay', 0);
            $cleanup->call('CONFIG', 'SET', 'loading-process-events-interval-bytes', 2_097_152);
            $cleanup->call('SELECT', 9);
            $cleanup->call('FLUSHDB');
        }
    }

    /**
     * Scenario S06: a persistent socket outlives its client, and the next
     * client of the same configuration takes it back with RESET and the
     * handshake, so nothing the earlier one left on (here the tracking of
     * client-side caching) reaches it; a MULTI, which RESET discards too, no
     * call can leave open, since execute() refuses it. A call that fails
     * discards the socket, and its late reply is never read.
     */
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function takesAPersistentSocketBackWithResetAndTheHandshake(ServerFamily $family): void
    {
        $config = new ClientConfig(endpoint: self::endpoint($family), clientName: 'kariricode-s06-' . bin2hex(random_bytes(4)), persistent: true);
        $key = self::key();
        $first = new Client($config);
        $first->execute(Command::of('SET', $key, 'kept'));
        $id = self::id($first);
        self::assertSame('OK', $first->execute(Command::of('CLIENT', 'TRACKING', 'ON')), 'tracking left on');
        unset($first);

        $second = new Client($config);
        $tracking = $second->execute(Command::of('CLIENT', 'TRACKINGINFO'));
        self::assertInstanceOf(Map::class, $tracking);
        self::assertSame(['off'], $tracking->get('flags'), 'RESET turned the tracking off');
        self::assertSame('kept', $second->execute(Command::of('GET', $key)));
        self::assertSame($id, self::id($second), 'the same socket');

        try {
            $second->execute(Command::of('BLPOP', $key . ':jobs', 1), Deadline::in(100));
            self::fail('the call outlived its deadline');
        } catch (OperationDeadlineExceededException) {
        }

        $third = new Client($config);
        self::assertSame('PONG', $third->execute(Command::of('PING')), 'never the late reply of BLPOP');
        self::assertNotSame($id, self::id($third), 'the failed call discarded the socket');
        $third->execute(Command::of('DEL', $key));
        $third->close();
        $second->close();
    }

    /**
     * Scenario S06: a persistent socket that still holds a reply (here a
     * PING whose reply nobody read) answers RESET with it; the client
     * discards the socket unread and runs the call on a new one.
     */
    #[Test]
    public function neverReadsAReplyAReusedSocketStillHeld(): void
    {
        $config = new ClientConfig(endpoint: self::endpoint(ServerFamily::Redis), clientName: 'kariricode-s06-' . bin2hex(random_bytes(4)), persistent: true);
        $stale = new StreamTransport();
        self::assertNull($stale->open($config->endpoint, $config->tls, Deadline::in(1_000), 'kariricode-redis-' . $config->reuseKey() . '-' . getmypid()));
        self::assertSame(14, $stale->send("*1\r\n$4\r\nPING\r\n", Deadline::in(1_000)));
        usleep(50_000);
        unset($stale);

        $client = new Client($config);

        self::assertNull($client->execute(Command::of('GET', self::key())), 'not PONG');
        $client->close();
    }

    /** Scenario S09: persistent connections to databases 0 and 1 each keep a socket of their own, and never swap them. */
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function keepsAPersistentSocketPerDatabase(ServerFamily $family): void
    {
        $name = 'kariricode-s09-' . bin2hex(random_bytes(4));
        $zero = new ClientConfig(endpoint: self::endpoint($family), clientName: $name, persistent: true);
        $one = new ClientConfig(endpoint: self::endpoint($family), database: 1, clientName: $name, persistent: true);
        $key = self::key();
        $first = new Client($zero);
        $second = new Client($one);
        $first->execute(Command::of('SET', $key, 'zero'));
        $second->execute(Command::of('SET', $key, 'one'));
        $ids = [self::id($first), self::id($second)];
        self::assertNotSame($ids[0], $ids[1], 'a socket per database');
        unset($first, $second);

        $second = new Client($one);
        $first = new Client($zero);

        self::assertSame('one', $second->execute(Command::of('GET', $key)));
        self::assertSame('zero', $first->execute(Command::of('GET', $key)));
        self::assertSame($ids, [self::id($first), self::id($second)], 'each took its own socket back');
        $first->execute(Command::of('DEL', $key));
        $second->execute(Command::of('DEL', $key));
        $first->close();
        $second->close();
    }

    /**
     * A key prefix on both servers and protocols (ADR-015): keys stored under
     * it, `SCAN` within it even when the prefix holds glob characters, keys
     * in replies without it, script `KEYS` under it, and the commands that
     * reach beyond it refused.
     */
    #[Test]
    #[TestWith([ServerFamily::Redis, Protocol::Auto])]
    #[TestWith([ServerFamily::Valkey, Protocol::Auto])]
    #[TestWith([ServerFamily::Redis, Protocol::Resp2])]
    #[TestWith([ServerFamily::Valkey, Protocol::Resp2])]
    public function keepsEveryKeyUnderItsPrefix(ServerFamily $family, Protocol $protocol): void
    {
        $prefix = 'kariricode:prefix:' . bin2hex(random_bytes(4)) . ':[x]*?:';
        $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol, prefix: $prefix));
        $raw = $this->connect($family);
        $outside = 'kariricode:prefix:' . bin2hex(random_bytes(4)) . ':outside';
        $raw->call('SET', $outside, 'x');

        $client->execute(Command::of('SET', 'a', '1'));
        $client->execute(Command::of('RPUSH', 'jobs', 'job-7'));
        $client->execute(Command::of('XADD', 'events', '1-0', 'f', 'v'));
        self::assertSame('1', $raw->call('GET', $prefix . 'a'), 'stored under the prefix');

        self::assertSame(['a', 'events', 'jobs'], self::scanned($client), 'only the prefix\'s keys, without it');
        self::assertSame(['jobs', 'job-7'], $client->execute(Command::of('BLPOP', 'jobs', 1)));
        self::assertSame('1', $client->execute(Command::of('EVAL', "return redis.call('GET', KEYS[1])", 1, 'a')), 'script KEYS');

        $read = $client->execute(Command::of('XREAD', 'STREAMS', 'events', '0'));
        $streams = $read instanceof Map ? $read->keys() : array_map(static fn(mixed $stream): mixed => is_array($stream) ? $stream[0] : null, (array) $read);
        self::assertSame(['events'], $streams, 'stream names without the prefix');

        try {
            $client->execute(Command::of('FLUSHDB'));
            self::fail('FLUSHDB reached beyond the prefix');
        } catch (CommandNotAllowedException) {
        }

        self::assertSame('x', $raw->call('GET', $outside), 'untouched');
        self::assertSame(2, $client->execute(Command::of('DEL', 'a', 'events')));
        $raw->call('DEL', $outside);
        $client->close();
    }

    /**
     * Every key `SCAN` finds, sorted.
     *
     * @return list<string>
     */
    private static function scanned(Client $client): array
    {
        $keys = [];
        $cursor = '0';
        do {
            $page = $client->execute(Command::of('SCAN', $cursor, 'COUNT', 1_000));
            self::assertIsArray($page);
            [$cursor, $found] = $page;
            self::assertIsString($cursor);
            self::assertIsArray($found);
            foreach ($found as $key) {
                self::assertIsString($key);
                $keys[] = $key;
            }
        } while ($cursor !== '0');
        sort($keys);

        return $keys;
    }

    private static function id(Client $client): int
    {
        $id = $client->execute(Command::of('CLIENT', 'ID'));
        self::assertIsInt($id);

        return $id;
    }

    private static function key(): string
    {
        return 'kariricode:client:' . bin2hex(random_bytes(6));
    }
}
