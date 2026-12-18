<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use Closure;
use KaririCode\Redis\Client;
use KaririCode\Redis\Command\ExpireCondition;
use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\FieldCondition;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\HashMethods;
use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Enum\ExpiryOutcome;
use KaririCode\Redis\Enum\PersistOutcome;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Expiration;
use KaririCode\Redis\ValueObject\HashFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The hash commands as the client sends them and reads their replies, in
 * the shapes RESP3 and RESP2 give (ADR-026, S32).
 */
#[CoversClass(Client::class)]
#[CoversClass(ReplyShape::class)]
#[CoversClass(HashFields::class)]
#[CoversClass(FieldCondition::class)]
#[CoversClass(Expiration::class)]
#[CoversTrait(HashMethods::class)]
final class HashMethodsTest extends TestCase
{
    private const string HANDSHAKE = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    /** @return iterable<string, array{Closure(Client): mixed, non-empty-list<string>, string, mixed}> */
    public static function calls(): iterable
    {
        $all = static fn(Client $c): mixed => [$c->hgetAll('h')->names(), $c->hgetAll('h')->values()];

        yield 'HGET' => [static fn(Client $c): mixed => $c->hget('h', 'f'), ['HGET', 'h', 'f'], "$1\r\nv\r\n", 'v'];
        yield 'HGET, missing in RESP3' => [static fn(Client $c): mixed => $c->hget('h', 'f'), ['HGET', 'h', 'f'], "_\r\n", null];
        yield 'HGET, missing in RESP2' => [static fn(Client $c): mixed => $c->hget('h', 'f'), ['HGET', 'h', 'f'], "$-1\r\n", null];
        yield 'HSET' => [static fn(Client $c): mixed => $c->hset('h', ['name' => 'ana', 7 => 'seven', '07' => 'oh-seven']), ['HSET', 'h', 'name', 'ana', '7', 'seven', '07', 'oh-seven'], ":3\r\n", 3];
        yield 'HSETNX' => [static fn(Client $c): mixed => $c->hsetNx('h', 'f', 'v'), ['HSETNX', 'h', 'f', 'v'], ":1\r\n", true];
        yield 'HSETNX of a field that exists' => [static fn(Client $c): mixed => $c->hsetNx('h', 'f', 'v'), ['HSETNX', 'h', 'f', 'v'], ":0\r\n", false];
        yield 'HMGET' => [static fn(Client $c): mixed => $c->hmget('h', 'a', 'b', 'c'), ['HMGET', 'h', 'a', 'b', 'c'], "*3\r\n$1\r\n1\r\n_\r\n$-1\r\n", ['1', null, null]];
        yield 'HGETALL in RESP3' => [$all, ['HGETALL', 'h'], "%2\r\n$1\r\n7\r\n$5\r\nseven\r\n$4\r\nname\r\n$3\r\nana\r\n", [['7', 'name'], ['seven', 'ana']]];
        yield 'HGETALL in RESP2' => [$all, ['HGETALL', 'h'], "*4\r\n$1\r\n7\r\n$5\r\nseven\r\n$4\r\nname\r\n$3\r\nana\r\n", [['7', 'name'], ['seven', 'ana']]];
        yield 'HGETALL of a missing key in RESP3' => [$all, ['HGETALL', 'h'], "%0\r\n", [[], []]];
        yield 'HGETALL of a missing key in RESP2' => [$all, ['HGETALL', 'h'], "*0\r\n", [[], []]];
        yield 'HDEL' => [static fn(Client $c): mixed => $c->hdel('h', 'a', 'b'), ['HDEL', 'h', 'a', 'b'], ":1\r\n", 1];
        yield 'HEXISTS' => [static fn(Client $c): mixed => $c->hexists('h', 'f'), ['HEXISTS', 'h', 'f'], ":0\r\n", false];
        yield 'HLEN' => [static fn(Client $c): mixed => $c->hlen('h'), ['HLEN', 'h'], ":2\r\n", 2];
        yield 'HKEYS' => [static fn(Client $c): mixed => $c->hkeys('h'), ['HKEYS', 'h'], "*2\r\n$1\r\n7\r\n$4\r\nname\r\n", ['7', 'name']];
        yield 'HVALS' => [static fn(Client $c): mixed => $c->hvals('h'), ['HVALS', 'h'], "*1\r\n$3\r\nana\r\n", ['ana']];
        yield 'HINCRBY' => [static fn(Client $c): mixed => $c->hincrBy('h', 'n', -3), ['HINCRBY', 'h', 'n', '-3'], ":7\r\n", 7];
        yield 'HINCRBYFLOAT' => [static fn(Client $c): mixed => $c->hincrByFloat('h', 'n', 0.5), ['HINCRBYFLOAT', 'h', 'n', '0.5'], "$3\r\n1.5\r\n", 1.5];
        yield 'HSTRLEN' => [static fn(Client $c): mixed => $c->hstrlen('h', 'f'), ['HSTRLEN', 'h', 'f'], ":3\r\n", 3];
        yield 'HRANDFIELD' => [static fn(Client $c): mixed => $c->hrandField('h'), ['HRANDFIELD', 'h'], "$1\r\nf\r\n", 'f'];
        yield 'HRANDFIELD of a missing key' => [static fn(Client $c): mixed => $c->hrandField('h'), ['HRANDFIELD', 'h'], "_\r\n", null];
        yield 'HRANDFIELD, distinct' => [static fn(Client $c): mixed => $c->hrandFields('h', 2), ['HRANDFIELD', 'h', '2'], "*2\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'b']];
        yield 'HRANDFIELD, one' => [static fn(Client $c): mixed => $c->hrandFields('h', 1), ['HRANDFIELD', 'h', '1'], "*1\r\n$1\r\na\r\n", ['a']];
        yield 'HEXPIRE' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['a', 'z', 'b', 'c']), ['HEXPIRE', 'h', '60', 'FIELDS', '4', 'a', 'z', 'b', 'c'], "*4\r\n:1\r\n:-2\r\n:0\r\n:2\r\n", [ExpiryOutcome::Set, ExpiryOutcome::Missing, ExpiryOutcome::ConditionNotMet, ExpiryOutcome::Deleted]];
        yield 'HEXPIRE NX' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['a'], ExpireCondition::ifNoExpiry()), ['HEXPIRE', 'h', '60', 'NX', 'FIELDS', '1', 'a'], "*1\r\n:1\r\n", [ExpiryOutcome::Set]];
        yield 'HEXPIRE reads the names, not the keys, of $fields' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['token' => 'a', 'csrf' => 'b']), ['HEXPIRE', 'h', '60', 'FIELDS', '2', 'a', 'b'], "*2\r\n:1\r\n:1\r\n", [ExpiryOutcome::Set, ExpiryOutcome::Set]];
        yield 'HEXPIRE of a missing key, as Redis\'s schema describes it' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['a', 'b']), ['HEXPIRE', 'h', '60', 'FIELDS', '2', 'a', 'b'], "*0\r\n", [ExpiryOutcome::Missing, ExpiryOutcome::Missing]];
        yield 'HPEXPIRE' => [static fn(Client $c): mixed => $c->hpexpire('h', 1_500, ['a']), ['HPEXPIRE', 'h', '1500', 'FIELDS', '1', 'a'], "*1\r\n:1\r\n", [ExpiryOutcome::Set]];
        yield 'HPEXPIRE XX' => [static fn(Client $c): mixed => $c->hpexpire('h', 1_500, ['a'], ExpireCondition::ifExpiring()), ['HPEXPIRE', 'h', '1500', 'XX', 'FIELDS', '1', 'a'], "*1\r\n:0\r\n", [ExpiryOutcome::ConditionNotMet]];
        yield 'HEXPIREAT' => [static fn(Client $c): mixed => $c->hexpireAt('h', 1_767_225_600, ['a']), ['HEXPIREAT', 'h', '1767225600', 'FIELDS', '1', 'a'], "*1\r\n:1\r\n", [ExpiryOutcome::Set]];
        yield 'HEXPIREAT GT' => [static fn(Client $c): mixed => $c->hexpireAt('h', 1_767_225_600, ['a'], ExpireCondition::ifLater()), ['HEXPIREAT', 'h', '1767225600', 'GT', 'FIELDS', '1', 'a'], "*1\r\n:1\r\n", [ExpiryOutcome::Set]];
        yield 'HPEXPIREAT' => [static fn(Client $c): mixed => $c->hpexpireAt('h', 1_767_225_600_000, ['a']), ['HPEXPIREAT', 'h', '1767225600000', 'FIELDS', '1', 'a'], "*1\r\n:1\r\n", [ExpiryOutcome::Set]];
        yield 'HPEXPIREAT LT' => [static fn(Client $c): mixed => $c->hpexpireAt('h', 1_767_225_600_000, ['a'], ExpireCondition::ifSooner()), ['HPEXPIREAT', 'h', '1767225600000', 'LT', 'FIELDS', '1', 'a'], "*1\r\n:1\r\n", [ExpiryOutcome::Set]];
        $times = static fn(Expiration ...$expirations): array => array_map(static fn(Expiration $e): array => [$e->exists, $e->value], $expirations);
        yield 'HTTL' => [static fn(Client $c): mixed => $times(...$c->httl('h', 'a', 'b', 'z')), ['HTTL', 'h', 'FIELDS', '3', 'a', 'b', 'z'], "*3\r\n:42\r\n:-1\r\n:-2\r\n", [[true, 42], [true, null], [false, null]]];
        yield 'HPTTL' => [static fn(Client $c): mixed => $times(...$c->hpttl('h', 'a', 'b', 'c')), ['HPTTL', 'h', 'FIELDS', '3', 'a', 'b', 'c'], "*3\r\n:4999\r\n:-1\r\n:1\r\n", [[true, 4_999], [true, null], [true, 1]]];
        yield 'HEXPIRETIME' => [static fn(Client $c): mixed => $times(...$c->hexpireTime('h', 'a', 'b', 'c')), ['HEXPIRETIME', 'h', 'FIELDS', '3', 'a', 'b', 'c'], "*3\r\n:1767225600\r\n:-2\r\n:-1\r\n", [[true, 1_767_225_600], [false, null], [true, null]]];
        yield 'HPEXPIRETIME of a missing key' => [static fn(Client $c): mixed => $times(...$c->hpexpireTime('h', 'a', 'b', 'c')), ['HPEXPIRETIME', 'h', 'FIELDS', '3', 'a', 'b', 'c'], "*0\r\n", [[false, null], [false, null], [false, null]]];
        yield 'HPERSIST' => [static fn(Client $c): mixed => $c->hpersist('h', 'a', 'b', 'z'), ['HPERSIST', 'h', 'FIELDS', '3', 'a', 'b', 'z'], "*3\r\n:1\r\n:-1\r\n:-2\r\n", [PersistOutcome::Removed, PersistOutcome::NoExpiry, PersistOutcome::Missing]];
        yield 'HGETDEL' => [static fn(Client $c): mixed => $c->hgetDel('h', 'a', 'z', 'b'), ['HGETDEL', 'h', 'FIELDS', '3', 'a', 'z', 'b'], "*3\r\n$1\r\n1\r\n_\r\n$1\r\n2\r\n", ['1', null, '2']];
        yield 'HGETEX' => [static fn(Client $c): mixed => $c->hgetEx('h', Expiry::seconds(30), 'a'), ['HGETEX', 'h', 'EX', '30', 'FIELDS', '1', 'a'], "*1\r\n$1\r\n1\r\n", ['1']];
        yield 'HGETEX PERSIST' => [static fn(Client $c): mixed => $c->hgetEx('h', Expiry::persist(), 'a', 'z'), ['HGETEX', 'h', 'PERSIST', 'FIELDS', '2', 'a', 'z'], "*2\r\n$1\r\n1\r\n$-1\r\n", ['1', null]];
        yield 'HSETEX' => [static fn(Client $c): mixed => $c->hsetEx('h', ['a' => '1', 7 => 'seven']), ['HSETEX', 'h', 'FIELDS', '2', 'a', '1', '7', 'seven'], ":1\r\n", true];
        yield 'HSETEX FNX EX' => [static fn(Client $c): mixed => $c->hsetEx('h', ['a' => '1'], Expiry::seconds(50), FieldCondition::ifNoneExists()), ['HSETEX', 'h', 'FNX', 'EX', '50', 'FIELDS', '1', 'a', '1'], ":0\r\n", false];
        yield 'HSETEX FXX KEEPTTL' => [static fn(Client $c): mixed => $c->hsetEx('h', ['a' => '1'], Expiry::keepTtl(), FieldCondition::ifAllExist()), ['HSETEX', 'h', 'FXX', 'KEEPTTL', 'FIELDS', '1', 'a', '1'], ":1\r\n", true];
        yield 'HRANDFIELD, repeating' => [static fn(Client $c): mixed => $c->hrandFields('h', 3, Distinct::No), ['HRANDFIELD', 'h', '-3'], "*3\r\n$1\r\na\r\n$1\r\na\r\n$1\r\nb\r\n", ['a', 'a', 'b']];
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
    public function scansAHashPageByPageWithItsFieldNamesAsStrings(): void
    {
        $transport = new RecordedTransport(incoming: [
            self::HANDSHAKE,
            "*2\r\n$2\r\n12\r\n*4\r\n$1\r\n7\r\n$5\r\nseven\r\n$4\r\nname\r\n$3\r\nana\r\n",
            "*2\r\n$1\r\n0\r\n*2\r\n$2\r\n07\r\n$8\r\noh-seven\r\n",
        ]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $pairs = [];
        foreach ($client->hscan('h', match: '*', count: 10) as $field => $value) {
            $pairs[] = [$field, $value];
        }

        self::assertSame([['7', 'seven'], ['name', 'ana'], ['07', 'oh-seven']], $pairs, 'the field "7" stays a string');
        $encoder = new Encoder();
        self::assertStringContainsString($encoder->encode(Command::of('HSCAN', 'h', '0', 'MATCH', '*', 'COUNT', '10')), $transport->written);
        self::assertTrue(str_ends_with($transport->written, $encoder->encode(Command::of('HSCAN', 'h', '12', 'MATCH', '*', 'COUNT', '10'))), 'the second page asked from the cursor');

        $plain = new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$1\r\n0\r\n*0\r\n", "*2\r\n$1\r\n0\r\n*0\r\n"]);
        $scanner = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $plain);
        self::assertSame([], iterator_to_array($scanner->hscan('h')));
        self::assertTrue(str_ends_with($plain->written, $encoder->encode(Command::of('HSCAN', 'h', '0'))), 'no options, no words');
        self::assertSame([], iterator_to_array($scanner->hscan('h', count: 1)));
        self::assertTrue(str_ends_with($plain->written, $encoder->encode(Command::of('HSCAN', 'h', '0', 'COUNT', '1'))), 'a count of 1 is a count');
    }

    #[Test]
    public function refusesBeforeSendingWhatTheServerWouldRefuse(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        foreach ([
            '"HSET" was not sent: it takes at least one field and value.' => static fn(): mixed => $client->hset('h', []),
            '"HSCAN" was not sent: a count is 1 or more.' => static fn(): mixed => $client->hscan('h', count: 0),
            '"HRANDFIELD" was not sent: a count is 1 or more.' => static fn(): mixed => $client->hrandFields('h', 0),
            '"HINCRBYFLOAT" was not sent: a number is infinite, which the server refuses there.' => static fn(): mixed => $client->hincrByFloat('h', 'n', -INF),
            '"HEXPIRE" was not sent: it takes at least one field.' => static fn(): mixed => $client->hexpire('h', 60, []),
            '"HPEXPIRE" was not sent: it takes at least one field.' => static fn(): mixed => $client->hpexpire('h', 60, []),
            '"HEXPIREAT" was not sent: it takes at least one field.' => static fn(): mixed => $client->hexpireAt('h', 60, []),
            '"HPEXPIREAT" was not sent: it takes at least one field.' => static fn(): mixed => $client->hpexpireAt('h', 60, []),
            '"HSETEX" was not sent: it takes at least one field and value.' => static fn(): mixed => $client->hsetEx('h', []),
            '"HSETEX" was not sent: the expiry belongs to other commands: KEEPTTL to SET and HSETEX, PERSIST to GETEX and HGETEX.' => static fn(): mixed => $client->hsetEx('h', ['a' => '1'], Expiry::persist()),
            '"HGETEX" was not sent: the expiry belongs to other commands: KEEPTTL to SET and HSETEX, PERSIST to GETEX and HGETEX.' => static fn(): mixed => $client->hgetEx('h', Expiry::keepTtl(), 'a'),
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

    /** @return iterable<string, array{string}> */
    public static function unpaired(): iterable
    {
        yield 'a name without its value' => ["*3\r\n$1\r\na\r\n$1\r\n1\r\n$1\r\nb\r\n"];
        yield 'a number among the names' => ["*2\r\n:1\r\n$1\r\n1\r\n"];
        yield 'a map with a number for a value' => ["%1\r\n$1\r\na\r\n:1\r\n"];
        yield 'a string' => ["$1\r\na\r\n"];
    }

    #[Test]
    #[DataProvider('unpaired')]
    public function refusesFieldsThatDoNotPair(string $reply): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, $reply]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $this->expectException(UnexpectedReplyException::class);
        $client->hgetAll('h');
    }

    /** @return iterable<string, array{Closure(Client): mixed, string}> */
    public static function perFieldOfAnotherShape(): iterable
    {
        yield 'HEXPIRE: one result for two fields' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['a', 'b']), "*1\r\n:1\r\n"];
        yield 'HEXPIRE: a code no server sends' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['a']), "*1\r\n:3\r\n"];
        yield 'HEXPIRE: -1, which only HTTL sends' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['a']), "*1\r\n:-1\r\n"];
        yield 'HEXPIRE: a string for a code' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['a']), "*1\r\n$1\r\n1\r\n"];
        yield 'HEXPIRE: an integer for the list' => [static fn(Client $c): mixed => $c->hexpire('h', 60, ['a']), ":1\r\n"];
        yield 'HPERSIST: 0, which only HEXPIRE sends' => [static fn(Client $c): mixed => $c->hpersist('h', 'a'), "*1\r\n:0\r\n"];
        yield 'HPERSIST: 2' => [static fn(Client $c): mixed => $c->hpersist('h', 'a'), "*1\r\n:2\r\n"];
        yield 'HPERSIST: three results for two fields' => [static fn(Client $c): mixed => $c->hpersist('h', 'a', 'b'), "*3\r\n:1\r\n:1\r\n:1\r\n"];
        yield 'HTTL: one result for two fields' => [static fn(Client $c): mixed => $c->httl('h', 'a', 'b'), "*1\r\n:5\r\n"];
        yield 'HTTL: null for a time' => [static fn(Client $c): mixed => $c->httl('h', 'a'), "*1\r\n_\r\n"];
    }

    /** @param Closure(Client): mixed $call */
    #[Test]
    #[DataProvider('perFieldOfAnotherShape')]
    public function refusesPerFieldRepliesOfAnotherShape(Closure $call, string $reply): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, $reply]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $this->expectException(UnexpectedReplyException::class);
        $call($client);
    }

    #[Test]
    public function namesEachFieldCondition(): void
    {
        self::assertSame([['FNX'], ['FXX']], [FieldCondition::ifNoneExists()->words(), FieldCondition::ifAllExist()->words()]);
    }

    #[Test]
    public function refusesAScanPageThatDoesNotPair(): void
    {
        $transport = new RecordedTransport(incoming: [self::HANDSHAKE, "*2\r\n$1\r\n0\r\n*1\r\n$1\r\na\r\n"]);
        $client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

        $this->expectException(UnexpectedReplyException::class);
        iterator_to_array($client->hscan('h'));
    }
}
