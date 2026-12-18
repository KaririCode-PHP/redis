<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use Closure;
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Core\Command\SetMethods;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The set commands as the client sends them and reads their replies, in
 * the shapes RESP3 and RESP2 give (ADR-026, S32): a RESP3 set and a RESP2
 * array read alike.
 */
#[CoversClass(Client::class)]
#[CoversClass(ReplyShape::class)]
#[CoversTrait(SetMethods::class)]
final class SetMethodsTest extends TestCase
{
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    /** @return iterable<string, array{Closure(Client): mixed, non-empty-list<string>, string, mixed}> */
    public static function calls(): iterable
    {
        yield 'SADD' => [static fn(Client $c): mixed => $c->sadd('s', 'a', 'b'), ['SADD', 's', 'a', 'b'], ":2\r\n", 2];
        yield 'SREM' => [static fn(Client $c): mixed => $c->srem('s', 'a', 'b', 'c'), ['SREM', 's', 'a', 'b', 'c'], ":1\r\n", 1];
        yield 'SMEMBERS in RESP3' => [static fn(Client $c): mixed => $c->smembers('s'), ['SMEMBERS', 's'], "~2\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'b']];
        yield 'SMEMBERS in RESP2' => [static fn(Client $c): mixed => $c->smembers('s'), ['SMEMBERS', 's'], "*2\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'b']];
        yield 'SMEMBERS of a missing set' => [static fn(Client $c): mixed => $c->smembers('s'), ['SMEMBERS', 's'], "~0\r\n", []];
        yield 'SISMEMBER' => [static fn(Client $c): mixed => $c->sismember('s', 'a'), ['SISMEMBER', 's', 'a'], ":1\r\n", true];
        yield 'SMISMEMBER' => [static fn(Client $c): mixed => $c->smismember('s', 'a', 'b', 'c'), ['SMISMEMBER', 's', 'a', 'b', 'c'], "*3\r\n:1\r\n:0\r\n:1\r\n", [true, false, true]];
        yield 'SCARD' => [static fn(Client $c): mixed => $c->scard('s'), ['SCARD', 's'], ":0\r\n", 0];
        yield 'SPOP' => [static fn(Client $c): mixed => $c->spop('s'), ['SPOP', 's'], "$1\r\na\r\n", 'a'];
        yield 'SPOP of a missing set' => [static fn(Client $c): mixed => $c->spop('s'), ['SPOP', 's'], "_\r\n", null];
        yield 'SPOP with a count' => [static fn(Client $c): mixed => $c->spopCount('s', 2), ['SPOP', 's', '2'], "~2\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'b']];
        yield 'SPOP with a count of 1' => [static fn(Client $c): mixed => $c->spopCount('s', 1), ['SPOP', 's', '1'], "~1\r\n$1\r\na\r\n", ['a']];
        yield 'SRANDMEMBER' => [static fn(Client $c): mixed => $c->srandMember('s'), ['SRANDMEMBER', 's'], "$-1\r\n", null];
        yield 'SRANDMEMBER, distinct' => [static fn(Client $c): mixed => $c->srandMembers('s', 2), ['SRANDMEMBER', 's', '2'], "*1\r\n$1\r\na\r\n", ['a']];
        yield 'SRANDMEMBER, one' => [static fn(Client $c): mixed => $c->srandMembers('s', 1), ['SRANDMEMBER', 's', '1'], "*1\r\n$1\r\na\r\n", ['a']];
        yield 'SRANDMEMBER, repeating' => [static fn(Client $c): mixed => $c->srandMembers('s', 3, Distinct::No), ['SRANDMEMBER', 's', '-3'], "*3\r\n$1\r\na\r\n$1\r\na\r\n$1\r\na\r\n", ['a', 'a', 'a']];
        yield 'SMOVE' => [static fn(Client $c): mixed => $c->smove('s', 't', 'a'), ['SMOVE', 's', 't', 'a'], ":0\r\n", false];
        yield 'SDIFF' => [static fn(Client $c): mixed => $c->sdiff('s', 't', 'u'), ['SDIFF', 's', 't', 'u'], "~1\r\n$1\r\na\r\n", ['a']];
        yield 'SDIFFSTORE' => [static fn(Client $c): mixed => $c->sdiffStore('d', 's', 't', 'u'), ['SDIFFSTORE', 'd', 's', 't', 'u'], ":1\r\n", 1];
        yield 'SINTER' => [static fn(Client $c): mixed => $c->sinter('s', 't', 'u'), ['SINTER', 's', 't', 'u'], "~0\r\n", []];
        yield 'SINTERCARD' => [static fn(Client $c): mixed => $c->sinterCard(['s', 't']), ['SINTERCARD', '2', 's', 't', 'LIMIT', '0'], ":3\r\n", 3];
        yield 'SINTERCARD with a limit, reading the names of $keys' => [static fn(Client $c): mixed => $c->sinterCard(['first' => 's'], 1), ['SINTERCARD', '1', 's', 'LIMIT', '1'], ":1\r\n", 1];
        yield 'SINTERSTORE' => [static fn(Client $c): mixed => $c->sinterStore('d', 's', 't', 'u'), ['SINTERSTORE', 'd', 's', 't', 'u'], ":0\r\n", 0];
        yield 'SUNION' => [static fn(Client $c): mixed => $c->sunion('s', 't', 'u'), ['SUNION', 's', 't', 'u'], "~2\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'b']];
        yield 'SUNIONSTORE' => [static fn(Client $c): mixed => $c->sunionStore('d', 's', 't', 'u'), ['SUNIONSTORE', 'd', 's', 't', 'u'], ":2\r\n", 2];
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
    public function scansASetPageByPage(): void
    {
        $transport = new RecordedTransport(incoming: [
            self::HANDSHAKE,
            "*2\r\n$1\r\n9\r\n*2\r\n$1\r\na\r\n$1\r\nb\r\n",
            "*2\r\n$1\r\n0\r\n*1\r\n$1\r\nc\r\n",
        ]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        self::assertSame(['a', 'b', 'c'], iterator_to_array($client->sscan('s', match: '*', count: 5)), 'members numbered across pages');
        $encoder = new Encoder();
        self::assertStringContainsString($encoder->encode(Command::of('SSCAN', 's', '0', 'MATCH', '*', 'COUNT', '5')), $transport->written);
        self::assertTrue(str_ends_with($transport->written, $encoder->encode(Command::of('SSCAN', 's', '9', 'MATCH', '*', 'COUNT', '5'))), 'the second page asked from the cursor');

        $plain = new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$1\r\n0\r\n*0\r\n", "*2\r\n$1\r\n0\r\n*0\r\n"]);
        $scanner = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $plain);
        self::assertSame([], iterator_to_array($scanner->sscan('s')));
        self::assertTrue(str_ends_with($plain->written, $encoder->encode(Command::of('SSCAN', 's', '0'))), 'no options, no words');
        self::assertSame([], iterator_to_array($scanner->sscan('s', count: 1)));
        self::assertTrue(str_ends_with($plain->written, $encoder->encode(Command::of('SSCAN', 's', '0', 'COUNT', '1'))), 'a count of 1 is a count');
    }

    #[Test]
    public function refusesBeforeSendingWhatTheServerWouldRefuse(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        foreach ([
            '"SPOP" was not sent: a count is 1 or more.' => static fn(): mixed => $client->spopCount('s', 0),
            '"SRANDMEMBER" was not sent: a count is 1 or more.' => static fn(): mixed => $client->srandMembers('s', 0),
            '"SINTERCARD" was not sent: it takes at least one key.' => static fn(): mixed => $client->sinterCard([]),
            '"SSCAN" was not sent: a count is 1 or more.' => static fn(): mixed => $client->sscan('s', count: 0),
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
}
