<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use Closure;
use KaririCode\Redis\Client;
use KaririCode\Redis\Command\ExpireCondition;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\KeyMethods;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\Overwrite;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Expiration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The generic key commands as the client sends them and reads their replies (ADR-026). */
#[CoversClass(Client::class)]
#[CoversClass(Expiration::class)]
#[CoversClass(ExpireCondition::class)]
#[CoversTrait(KeyMethods::class)]
final class KeyMethodsTest extends TestCase
{
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    /** @return iterable<string, array{Closure(Client): mixed, non-empty-list<string>, string, mixed}> */
    public static function calls(): iterable
    {
        yield 'DEL' => [static fn(Client $c): mixed => $c->del('a', 'b'), ['DEL', 'a', 'b'], ":1\r\n", 1];
        yield 'UNLINK' => [static fn(Client $c): mixed => $c->unlink('a'), ['UNLINK', 'a'], ":0\r\n", 0];
        yield 'EXISTS' => [static fn(Client $c): mixed => $c->exists('a', 'a'), ['EXISTS', 'a', 'a'], ":2\r\n", 2];
        yield 'EXPIRE' => [static fn(Client $c): mixed => $c->expire('a', 60), ['EXPIRE', 'a', '60'], ":1\r\n", true];
        yield 'EXPIRE NX' => [static fn(Client $c): mixed => $c->expire('a', 60, ExpireCondition::ifNoExpiry()), ['EXPIRE', 'a', '60', 'NX'], ":0\r\n", false];
        yield 'PEXPIRE XX' => [static fn(Client $c): mixed => $c->pexpire('a', 1_500, ExpireCondition::ifExpiring()), ['PEXPIRE', 'a', '1500', 'XX'], ":1\r\n", true];
        yield 'EXPIREAT GT' => [static fn(Client $c): mixed => $c->expireAt('a', 1_767_225_600, ExpireCondition::ifLater()), ['EXPIREAT', 'a', '1767225600', 'GT'], ":1\r\n", true];
        yield 'PEXPIREAT LT' => [static fn(Client $c): mixed => $c->pexpireAt('a', 1_767_225_600_000, ExpireCondition::ifSooner()), ['PEXPIREAT', 'a', '1767225600000', 'LT'], ":0\r\n", false];
        yield 'PEXPIRE' => [static fn(Client $c): mixed => $c->pexpire('a', 1_500), ['PEXPIRE', 'a', '1500'], ":1\r\n", true];
        yield 'EXPIREAT' => [static fn(Client $c): mixed => $c->expireAt('a', 1_767_225_600), ['EXPIREAT', 'a', '1767225600'], ":1\r\n", true];
        yield 'PEXPIREAT' => [static fn(Client $c): mixed => $c->pexpireAt('a', 1_767_225_600_000), ['PEXPIREAT', 'a', '1767225600000'], ":1\r\n", true];
        yield 'TTL' => [static fn(Client $c): mixed => $c->ttl('a')->value, ['TTL', 'a'], ":42\r\n", 42];
        yield 'PTTL without an expiry' => [static fn(Client $c): mixed => [$c->pttl('a')->keyExists, $c->pttl('a')->expires()], ['PTTL', 'a'], ":-1\r\n", [true, false]];
        yield 'EXPIRETIME of a missing key' => [static fn(Client $c): mixed => $c->expireTime('a')->keyExists, ['EXPIRETIME', 'a'], ":-2\r\n", false];
        yield 'PEXPIRETIME' => [static fn(Client $c): mixed => $c->pexpireTime('a')->value, ['PEXPIRETIME', 'a'], ":1767225600000\r\n", 1_767_225_600_000];
        yield 'PERSIST' => [static fn(Client $c): mixed => $c->persist('a'), ['PERSIST', 'a'], ":1\r\n", true];
        yield 'TYPE' => [static fn(Client $c): mixed => $c->type('a'), ['TYPE', 'a'], "+zset\r\n", 'zset'];
        yield 'TYPE of a missing key' => [static fn(Client $c): mixed => $c->type('a'), ['TYPE', 'a'], "+none\r\n", null];
        yield 'RENAME' => [static function (Client $c): mixed {
            $c->rename('a', 'b');

            return null;
        }, ['RENAME', 'a', 'b'], "+OK\r\n", null];
        yield 'RENAMENX' => [static fn(Client $c): mixed => $c->renameNx('a', 'b'), ['RENAMENX', 'a', 'b'], ":0\r\n", false];
        yield 'COPY' => [static fn(Client $c): mixed => $c->copy('a', 'b'), ['COPY', 'a', 'b'], ":1\r\n", true];
        yield 'COPY to another database, replacing' => [static fn(Client $c): mixed => $c->copy('a', 'b', 2, Overwrite::Yes), ['COPY', 'a', 'b', 'DB', '2', 'REPLACE'], ":1\r\n", true];
        yield 'COPY to database 0' => [static fn(Client $c): mixed => $c->copy('a', 'b', 0), ['COPY', 'a', 'b', 'DB', '0'], ":0\r\n", false];
        yield 'TOUCH' => [static fn(Client $c): mixed => $c->touch('a', 'b'), ['TOUCH', 'a', 'b'], ":1\r\n", 1];
        yield 'KEYS' => [static fn(Client $c): mixed => $c->keys('user:*'), ['KEYS', 'user:*'], "*2\r\n$6\r\nuser:1\r\n$6\r\nuser:2\r\n", ['user:1', 'user:2']];
        yield 'RANDOMKEY of an empty database' => [static fn(Client $c): mixed => $c->randomKey(), ['RANDOMKEY'], "_\r\n", null];
    }

    /**
     * @param Closure(Client): mixed $call
     * @param non-empty-list<string> $words
     */
    #[Test]
    #[DataProvider('calls')]
    public function sendsTheCommandAndReadsItsShape(Closure $call, array $words, string $reply, mixed $value): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, $reply, $reply]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
        $sent = new Encoder()->encode(Command::of($words[0], ...array_slice($words, 1)));

        self::assertSame($value, $call($client));
        self::assertTrue(str_ends_with($transport->written, $sent), 'the command\'s bytes, last');
    }

    #[Test]
    public function scansPageByPageWithOneKeyEach(): void
    {
        $transport = new RecordedTransport(incoming: [
            self::HANDSHAKE,
            "*2\r\n$2\r\n17\r\n*2\r\n$1\r\na\r\n$1\r\nb\r\n",
            "*2\r\n$1\r\n0\r\n*1\r\n$1\r\nc\r\n",
        ]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        self::assertSame(['a', 'b', 'c'], iterator_to_array($client->scan(match: 'k*', count: 10, type: 'string')), 'keys numbered across pages');
        $encoder = new Encoder();
        self::assertStringContainsString($encoder->encode(Command::of('SCAN', '0', 'MATCH', 'k*', 'COUNT', '10', 'TYPE', 'string')), $transport->written);
        self::assertTrue(str_ends_with($transport->written, $encoder->encode(Command::of('SCAN', '17', 'MATCH', 'k*', 'COUNT', '10', 'TYPE', 'string'))), 'the second page asked from the cursor');

        $plain = new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$1\r\n0\r\n*0\r\n", "*2\r\n$1\r\n0\r\n*0\r\n"]);
        $scanner = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $plain);
        self::assertSame([], iterator_to_array($scanner->scan()));
        self::assertTrue(str_ends_with($plain->written, $encoder->encode(Command::of('SCAN', '0'))), 'no options, no words');
        self::assertSame([], iterator_to_array($scanner->scan(count: 1)));
        self::assertTrue(str_ends_with($plain->written, $encoder->encode(Command::of('SCAN', '0', 'COUNT', '1'))), 'a count of 1 is a count');
    }

    #[Test]
    public function refusesBeforeSendingWhatTheServerWouldRefuse(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        foreach ([
            '"SCAN" was not sent: a count is 1 or more.' => static fn(): mixed => $client->scan(count: 0),
            '"COPY" was not sent: a database number is 0 or more.' => static fn(): mixed => $client->copy('a', 'b', -1),
        ] as $rule => $call) {
            try {
                $call();
                self::fail('sent');
            } catch (ArgumentRefusedException $e) {
                self::assertSame('[RD_4760] ' . $rule, $e->getMessage());
            }
        }

        self::assertSame('', $transport->written);
    }

    #[Test]
    public function readsATypeOnlyAsText(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "_\r\n"]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $this->expectException(UnexpectedReplyException::class);
        $client->type('a');
    }

    #[Test]
    public function readsAnExpirationFromItsSentinels(): void
    {
        $missing = Expiration::fromReply(-2);
        $persistent = Expiration::fromReply(-1);
        $left = Expiration::fromReply(0);

        self::assertSame([false, null, false], [$missing->keyExists, $missing->value, $missing->expires()]);
        self::assertSame([true, null, false], [$persistent->keyExists, $persistent->value, $persistent->expires()]);
        self::assertSame([true, 0, true], [$left->keyExists, $left->value, $left->expires()], 'the last second still expires');
    }

    #[Test]
    public function namesEachExpireCondition(): void
    {
        self::assertSame(
            [['NX'], ['XX'], ['GT'], ['LT']],
            [ExpireCondition::ifNoExpiry()->words(), ExpireCondition::ifExpiring()->words(), ExpireCondition::ifLater()->words(), ExpireCondition::ifSooner()->words()],
        );
    }
}
