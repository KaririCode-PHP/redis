<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use Closure;
use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\SetCondition;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\StringMethods;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The string commands as the client sends them and reads their replies,
 * in the shapes RESP3 and RESP2 give (ADR-026, S32).
 */
#[CoversClass(Client::class)]
#[CoversTrait(StringMethods::class)]
final class StringMethodsTest extends TestCase
{
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    /** @return iterable<string, array{Closure(Client): mixed, non-empty-list<string>, string, mixed}> */
    public static function calls(): iterable
    {
        yield 'GET' => [static fn(Client $c): mixed => $c->get('k'), ['GET', 'k'], "$1\r\nv\r\n", 'v'];
        yield 'GET, missing in RESP3' => [static fn(Client $c): mixed => $c->get('k'), ['GET', 'k'], "_\r\n", null];
        yield 'GET, missing in RESP2' => [static fn(Client $c): mixed => $c->get('k'), ['GET', 'k'], "$-1\r\n", null];
        yield 'SET' => [static fn(Client $c): mixed => $c->set('k', 'v'), ['SET', 'k', 'v'], "+OK\r\n", true];
        yield 'SET with an expiry and a condition' => [static fn(Client $c): mixed => $c->set('k', 'v', Expiry::milliseconds(1_500), SetCondition::ifAbsent()), ['SET', 'k', 'v', 'NX', 'PX', '1500'], "_\r\n", false];
        yield 'SET keeping the time to live' => [static fn(Client $c): mixed => $c->set('k', 'v', Expiry::keepTtl(), SetCondition::ifPresent()), ['SET', 'k', 'v', 'XX', 'KEEPTTL'], "$-1\r\n", false];
        yield 'SET ... GET' => [static fn(Client $c): mixed => $c->swap('k', 'new', Expiry::seconds(5)), ['SET', 'k', 'new', 'EX', '5', 'GET'], "$3\r\nold\r\n", 'old'];
        yield 'SET ... GET of a new key' => [static fn(Client $c): mixed => $c->swap('k', 'new', null, SetCondition::ifAbsent()), ['SET', 'k', 'new', 'NX', 'GET'], "_\r\n", null];
        yield 'GETDEL' => [static fn(Client $c): mixed => $c->getDel('k'), ['GETDEL', 'k'], "$1\r\nv\r\n", 'v'];
        yield 'GETEX' => [static fn(Client $c): mixed => $c->getEx('k', Expiry::persist()), ['GETEX', 'k', 'PERSIST'], "_\r\n", null];
        yield 'GETRANGE' => [static fn(Client $c): mixed => $c->getRange('k', 0, -1), ['GETRANGE', 'k', '0', '-1'], "$0\r\n\r\n", ''];
        yield 'SETRANGE' => [static fn(Client $c): mixed => $c->setRange('k', 6, 'Redis'), ['SETRANGE', 'k', '6', 'Redis'], ":11\r\n", 11];
        yield 'SETRANGE from the start' => [static fn(Client $c): mixed => $c->setRange('k', 0, 'R'), ['SETRANGE', 'k', '0', 'R'], ":1\r\n", 1];
        yield 'APPEND' => [static fn(Client $c): mixed => $c->append('k', 'abc'), ['APPEND', 'k', 'abc'], ":3\r\n", 3];
        yield 'STRLEN' => [static fn(Client $c): mixed => $c->strlen('k'), ['STRLEN', 'k'], ":0\r\n", 0];
        yield 'INCR' => [static fn(Client $c): mixed => $c->incr('k'), ['INCR', 'k'], ":1\r\n", 1];
        yield 'INCRBY' => [static fn(Client $c): mixed => $c->incrBy('k', -5), ['INCRBY', 'k', '-5'], ":-4\r\n", -4];
        yield 'DECR' => [static fn(Client $c): mixed => $c->decr('k'), ['DECR', 'k'], ":-1\r\n", -1];
        yield 'DECRBY' => [static fn(Client $c): mixed => $c->decrBy('k', 10), ['DECRBY', 'k', '10'], ":-10\r\n", -10];
        yield 'INCRBYFLOAT' => [static fn(Client $c): mixed => $c->incrByFloat('k', 0.1), ['INCRBYFLOAT', 'k', '0.1'], "$4\r\n10.6\r\n", 10.6];
        yield 'MGET' => [static fn(Client $c): mixed => $c->mget('a', 'b', 'c'), ['MGET', 'a', 'b', 'c'], "*3\r\n$1\r\n1\r\n_\r\n$-1\r\n", ['1', null, null]];
        yield 'MSET' => [static function (Client $c): mixed {
            $c->mset(['a' => '1', 7 => 'seven']);

            return null;
        }, ['MSET', 'a', '1', '7', 'seven'], "+OK\r\n", null];
        yield 'MSETNX' => [static fn(Client $c): mixed => $c->msetNx(['a' => '1']), ['MSETNX', 'a', '1'], ":0\r\n", false];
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

    /** @return iterable<string, array{Closure(Client): mixed, string}> */
    public static function refusals(): iterable
    {
        yield 'SET with PERSIST' => [static fn(Client $c): mixed => $c->set('k', 'v', Expiry::persist()), '"SET" was not sent: the expiry belongs to other commands: KEEPTTL to SET and HSETEX, PERSIST to GETEX and HGETEX.'];
        yield 'SET ... GET with PERSIST' => [static fn(Client $c): mixed => $c->swap('k', 'v', Expiry::persist()), '"SET" was not sent'];
        yield 'GETEX with KEEPTTL' => [static fn(Client $c): mixed => $c->getEx('k', Expiry::keepTtl()), '"GETEX" was not sent: the expiry belongs to other commands'];
        yield 'SETRANGE before the start' => [static fn(Client $c): mixed => $c->setRange('k', -1, 'x'), '"SETRANGE" was not sent: an offset into a string is 0 or more.'];
        yield 'INCRBYFLOAT by infinity' => [static fn(Client $c): mixed => $c->incrByFloat('k', -INF), '"INCRBYFLOAT" was not sent: a number is infinite, which the server refuses there.'];
        yield 'INCRBYFLOAT by NaN' => [static fn(Client $c): mixed => $c->incrByFloat('k', NAN), '"INCRBYFLOAT" was not sent: one of its arguments is NaN'];
        yield 'MSET of nothing' => [static function (Client $c): mixed {
            $c->mset([]);

            return null;
        }, '"MSET" was not sent: it takes at least one key and value.'];
        yield 'MSETNX of nothing' => [static fn(Client $c): mixed => $c->msetNx([]), '"MSETNX" was not sent: it takes at least one key and value.'];
    }

    /** @param Closure(Client): mixed $call */
    #[Test]
    #[DataProvider('refusals')]
    public function refusesBeforeSendingWhatTheServerWouldRefuse(Closure $call, string $rule): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        try {
            $call($client);
            self::fail('sent');
        } catch (ArgumentRefusedException $e) {
            self::assertStringContainsString($rule, $e->getMessage());
        }

        self::assertSame('', $transport->written, 'not even a connection was opened');
    }
}
