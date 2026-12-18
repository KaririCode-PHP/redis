<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use Closure;
use DateTimeImmutable;
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Core\Command\ServerMethods;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\Flush;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The server commands as the client sends them and reads their replies,
 * in the shapes RESP3 and RESP2 give (ADR-026, S32).
 */
#[CoversClass(Client::class)]
#[CoversClass(ReplyShape::class)]
#[CoversTrait(ServerMethods::class)]
final class ServerMethodsTest extends TestCase
{
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    private const string REPORT = "# Server\r\nredis_version:8.12.2\r\nrun_id:a:b\r\n\r\n# Keyspace\r\ndb0:keys=1,expires=0\r\n";

    /** @return iterable<string, array{Closure(Client): mixed, non-empty-list<string>, string, mixed}> */
    public static function calls(): iterable
    {
        $instant = static fn(DateTimeImmutable $time): string => $time->format('U.u e');
        $void = static fn(Closure $call): Closure => static function (Client $c) use ($call): mixed {
            $call($c);

            return null;
        };

        yield 'PING' => [static fn(Client $c): mixed => $c->ping(), ['PING'], "+PONG\r\n", 'PONG'];
        yield 'PING with a message' => [static fn(Client $c): mixed => $c->ping('hi'), ['PING', 'hi'], "$2\r\nhi\r\n", 'hi'];
        yield 'ECHO' => [static fn(Client $c): mixed => $c->echo(''), ['ECHO', ''], "$0\r\n\r\n", ''];
        yield 'TIME' => [static fn(Client $c): mixed => $instant($c->time()), ['TIME'], "*2\r\n$10\r\n1797598304\r\n$6\r\n502139\r\n", '1797598304.502139 +00:00'];
        yield 'TIME with few microseconds' => [static fn(Client $c): mixed => $instant($c->time()), ['TIME'], "*2\r\n$10\r\n1797598304\r\n$2\r\n42\r\n", '1797598304.000042 +00:00'];
        yield 'LASTSAVE' => [static fn(Client $c): mixed => $instant($c->lastSave()), ['LASTSAVE'], ":1797598218\r\n", '1797598218.000000 +00:00'];
        yield 'DBSIZE' => [static fn(Client $c): mixed => $c->dbSize(), ['DBSIZE'], ":42\r\n", 42];
        yield 'INFO in RESP3' => [static fn(Client $c): mixed => $c->info('server', 'keyspace'), ['INFO', 'server', 'keyspace'], '=' . (strlen(self::REPORT) + 4) . "\r\ntxt:" . self::REPORT . "\r\n", ['server' => ['redis_version' => '8.12.2', 'run_id' => 'a:b'], 'keyspace' => ['db0' => 'keys=1,expires=0']]];
        yield 'INFO in RESP2' => [static fn(Client $c): mixed => $c->info(), ['INFO'], '$' . strlen(self::REPORT) . "\r\n" . self::REPORT . "\r\n", ['server' => ['redis_version' => '8.12.2', 'run_id' => 'a:b'], 'keyspace' => ['db0' => 'keys=1,expires=0']]];
        yield 'INFO, a field before any section' => [static fn(Client $c): mixed => $c->info(), ['INFO'], "$11\r\nloading:0\n#\r\n", ['' => ['loading' => '0']]];
        yield 'INFO, a section named twice' => [static fn(Client $c): mixed => $c->info(), ['INFO'], "$30\r\n# Server\r\na:1\r\n# Server\r\nb:2\r\n\r\n", ['server' => ['a' => '1', 'b' => '2']]];
        yield 'INFO, an empty section' => [static fn(Client $c): mixed => $c->info('cluster'), ['INFO', 'cluster'], "$9\r\n# Cluster\r\n", ['cluster' => []]];
        yield 'FLUSHDB' => [$void(static fn(Client $c) => $c->flushDb()), ['FLUSHDB'], "+OK\r\n", null];
        yield 'FLUSHDB SYNC' => [$void(static fn(Client $c) => $c->flushDb(Flush::Sync)), ['FLUSHDB', 'SYNC'], "+OK\r\n", null];
        yield 'FLUSHALL ASYNC' => [$void(static fn(Client $c) => $c->flushAll(Flush::Async)), ['FLUSHALL', 'ASYNC'], "+OK\r\n", null];
        yield 'FLUSHALL' => [$void(static fn(Client $c) => $c->flushAll()), ['FLUSHALL'], "+OK\r\n", null];
        yield 'CLIENT ID' => [static fn(Client $c): mixed => $c->clientId(), ['CLIENT', 'ID'], ":9401\r\n", 9_401];
        yield 'CLIENT GETNAME' => [static fn(Client $c): mixed => $c->clientGetName(), ['CLIENT', 'GETNAME'], "_\r\n", null];
        yield 'CONFIG GET in RESP3' => [static fn(Client $c): mixed => $c->configGet('maxmemory*', 'save'), ['CONFIG', 'GET', 'maxmemory*', 'save'], "%2\r\n$9\r\nmaxmemory\r\n$1\r\n0\r\n$4\r\nsave\r\n$0\r\n\r\n", ['maxmemory' => '0', 'save' => '']];
        yield 'CONFIG GET in RESP2' => [static fn(Client $c): mixed => $c->configGet('maxmemory'), ['CONFIG', 'GET', 'maxmemory'], "*2\r\n$9\r\nmaxmemory\r\n$1\r\n0\r\n", ['maxmemory' => '0']];
        yield 'CONFIG SET' => [$void(static fn(Client $c) => $c->configSet(['maxmemory-samples' => '6', 'timeout' => '0'])), ['CONFIG', 'SET', 'maxmemory-samples', '6', 'timeout', '0'], "+OK\r\n", null];
        yield 'MEMORY USAGE' => [static fn(Client $c): mixed => $c->memoryUsage('k'), ['MEMORY', 'USAGE', 'k'], ":56\r\n", 56];
        yield 'MEMORY USAGE of a missing key' => [static fn(Client $c): mixed => $c->memoryUsage('k'), ['MEMORY', 'USAGE', 'k'], "_\r\n", null];
        yield 'OBJECT ENCODING' => [static fn(Client $c): mixed => $c->objectEncoding('k'), ['OBJECT', 'ENCODING', 'k'], "$6\r\nembstr\r\n", 'embstr'];
        yield 'OBJECT ENCODING of a missing key' => [static fn(Client $c): mixed => $c->objectEncoding('k'), ['OBJECT', 'ENCODING', 'k'], "$-1\r\n", null];
    }

    /**
     * @param Closure(Client): mixed $call
     * @param non-empty-list<string> $words
     */
    #[Test]
    #[DataProvider('calls')]
    public function sendsTheCommandAndReadsItsShape(Closure $call, array $words, string $reply, mixed $value): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, $reply]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
        $sent = new Encoder()->encode(Command::of($words[0], ...array_slice($words, 1)));

        self::assertSame($value, $call($client));
        self::assertTrue(str_ends_with($transport->written, $sent), 'the command\'s bytes, last');
    }

    #[Test]
    public function refusesBeforeSendingWhatTheServerOrThePrefixWouldRefuse(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        try {
            $client->configSet([]);
            self::fail('sent');
        } catch (ArgumentRefusedException $e) {
            self::assertSame('[RD_4760] "CONFIG SET" was not sent: it takes at least one parameter and value.', $e->getMessage());
        }

        $prefixed = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1'), prefix: 'app:'), static fn(): RecordedTransport => $transport);
        foreach ([static fn() => $prefixed->dbSize(), static fn() => $prefixed->flushDb(), static fn() => $prefixed->flushAll(Flush::Sync)] as $call) {
            try {
                $call();
                self::fail('sent');
            } catch (CommandNotAllowedException) {
            }
        }

        self::assertSame('', $transport->written);
    }

    /** @return iterable<string, array{string}> */
    public static function otherClocks(): iterable
    {
        yield 'one part' => ["*1\r\n$10\r\n1797598304\r\n"];
        yield 'three parts' => ["*3\r\n$1\r\n1\r\n$1\r\n2\r\n$1\r\n3\r\n"];
        yield 'a word' => ["*2\r\n$3\r\none\r\n$1\r\n2\r\n"];
        yield 'a negative number' => ["*2\r\n$2\r\n-1\r\n$1\r\n2\r\n"];
        yield 'an integer for the list' => [":1\r\n"];
    }

    #[Test]
    #[DataProvider('otherClocks')]
    public function refusesAClockOfAnotherShape(string $reply): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, $reply]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $this->expectException(UnexpectedReplyException::class);
        $client->time();
    }
}
