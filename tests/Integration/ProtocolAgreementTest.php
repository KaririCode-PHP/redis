<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Core\Catalog\Generated\CommandTable;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Tests\Support\ServerConnection;
use KaririCode\Redis\Tests\Support\Shapes;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\BigNumber;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\Push;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The parser and the encoder against a real server: every type `DEBUG
 * PROTOCOL` emits in RESP2 and RESP3 (redis/redis `src/debug.c`), the
 * `HELLO` map, pushes between replies and binary-safe round trips.
 */
#[CoversClass(Parser::class)]
#[CoversClass(Encoder::class)]
final class ProtocolAgreementTest extends ServerTestCase
{
    private const string NUMBER = '1234567999999999999999999999999999999';

    /** @return iterable<string, array{ServerFamily, int, string, mixed}> */
    public static function debugReplies(): iterable
    {
        foreach ([ServerFamily::Redis, ServerFamily::Valkey] as $family) {
            $f = $family->value;
            yield "{$f} RESP3 string" => [$family, 3, 'string', 'Hello World'];
            yield "{$f} RESP3 integer" => [$family, 3, 'integer', 12345];
            yield "{$f} RESP3 double" => [$family, 3, 'double', 3.141];
            yield "{$f} RESP3 big number" => [$family, 3, 'bignum', new BigNumber(self::NUMBER)];
            yield "{$f} RESP3 null" => [$family, 3, 'null', null];
            yield "{$f} RESP3 array" => [$family, 3, 'array', [0, 1, 2]];
            yield "{$f} RESP3 set" => [$family, 3, 'set', [0, 1, 2]];
            yield "{$f} RESP3 map" => [$family, 3, 'map', Map::fromPairs([0, false, 1, true, 2, false])];
            yield "{$f} RESP3 true" => [$family, 3, 'true', true];
            yield "{$f} RESP3 false" => [$family, 3, 'false', false];
            yield "{$f} RESP3 verbatim" => [$family, 3, 'verbatim', new VerbatimString('txt', "This is a verbatim\nstring")];
            yield "{$f} RESP2 string" => [$family, 2, 'string', 'Hello World'];
            yield "{$f} RESP2 integer" => [$family, 2, 'integer', 12345];
            yield "{$f} RESP2 double" => [$family, 2, 'double', '3.141'];
            yield "{$f} RESP2 big number" => [$family, 2, 'bignum', self::NUMBER];
            yield "{$f} RESP2 null" => [$family, 2, 'null', null];
            yield "{$f} RESP2 array" => [$family, 2, 'array', [0, 1, 2]];
            yield "{$f} RESP2 set" => [$family, 2, 'set', [0, 1, 2]];
            yield "{$f} RESP2 map" => [$family, 2, 'map', [0, 0, 1, 1, 2, 0]];
            yield "{$f} RESP2 true" => [$family, 2, 'true', 1];
            yield "{$f} RESP2 false" => [$family, 2, 'false', 0];
            yield "{$f} RESP2 verbatim" => [$family, 2, 'verbatim', "This is a verbatim\nstring"];
            yield "{$f} RESP2 attribute" => [$family, 2, 'attrib', 'Some real reply following the attribute'];
        }
    }

    #[Test]
    #[DataProvider('debugReplies')]
    public function readsEveryTypeTheServerSends(ServerFamily $family, int $protocol, string $type, mixed $expected): void
    {
        $connection = $this->connect($family, $protocol);

        self::assertSame(Shapes::of($expected), Shapes::of(self::debugProtocol($connection, $type)->value));
    }

    #[Test]
    #[DataProvider('families')]
    public function setsTheAttributeAsideFromTheReply(ServerFamily $family): void
    {
        $frame = self::debugProtocol($this->connect($family), 'attrib');

        self::assertSame('Some real reply following the attribute', $frame->value);
        self::assertSame(Shapes::of([Map::fromPairs(['key-popularity', ['key:123', 90]])]), Shapes::of($frame->attributes));
    }

    /**
     * A push the running command makes for its own client: the pinned
     * versions postpone it after the command's reply (redis/redis 8.12.2
     * `src/networking.c`, `_addReplyToBufferOrList`; Valkey alike), and
     * servers before Redis 7.2 send it first. Either way the parser tells the
     * two frames apart.
     */
    #[Test]
    #[DataProvider('families')]
    public function readsThePushACommandMakesBesideItsReply(ServerFamily $family): void
    {
        $connection = $this->connect($family);
        $connection->send('DEBUG', 'PROTOCOL', 'push');
        $first = $connection->frame();
        if ($first->value instanceof ErrorReply) {
            self::markTestSkipped('DEBUG is disabled: start the server with --enable-debug-command local.');
        }
        $frames = [$first, $connection->frame()];
        $kinds = array_map(static fn(Frame $frame): FrameKind => $frame->kind, $frames);
        $push = $frames[array_search(needle: FrameKind::Push, haystack: $kinds, strict: true)];
        $reply = $frames[array_search(needle: FrameKind::Reply, haystack: $kinds, strict: true)];

        self::assertSame(Shapes::of(new Push('server-cpu-usage', [42])), Shapes::of($push->value));
        self::assertSame('Some real reply following the push reply', $reply->value);
        if (self::version($connection) === ($family === ServerFamily::Valkey ? CommandTable::VALKEY_TAG : CommandTable::REDIS_TAG)) {
            self::assertSame([FrameKind::Reply, FrameKind::Push], $kinds);
        }
    }

    #[Test]
    #[DataProvider('families')]
    public function readsTheHelloMap(ServerFamily $family): void
    {
        $hello = $this->connect($family)->call('HELLO', 3);

        self::assertInstanceOf(Map::class, $hello);
        self::assertSame(3, $hello->get('proto'));
        $server = $hello->get('server');
        self::assertIsString($server);
        self::assertSame($family, ServerFamily::fromHello($server));
        self::assertIsInt($hello->get('id'));
        self::assertSame('master', $hello->get('role'));
        self::assertIsArray($hello->get('modules'));
    }

    #[Test]
    #[DataProvider('families')]
    public function deliversSubscriptionMessagesAsPushes(ServerFamily $family): void
    {
        $subscriber = $this->connect($family);
        $publisher = $this->connect($family);
        $channel = 'kariricode:' . bin2hex(random_bytes(4));

        $subscriber->send('SUBSCRIBE', $channel);
        $confirmation = $subscriber->frame();
        self::assertSame(FrameKind::Push, $confirmation->kind);
        self::assertSame(Shapes::of(new Push('subscribe', [$channel, 1])), Shapes::of($confirmation->value));

        self::assertSame(1, $publisher->call('PUBLISH', $channel, "binary\r\n\0payload"));
        $message = $subscriber->frame();
        self::assertSame(Shapes::of(new Push('message', [$channel, "binary\r\n\0payload"])), Shapes::of($message->value));
    }

    #[Test]
    #[DataProvider('families')]
    public function roundTripsBinaryValuesAndNumbers(ServerFamily $family): void
    {
        $connection = $this->connect($family);
        $key = 'kariricode:' . bin2hex(random_bytes(4));
        $value = "a\r\n*1\r\n\$4\r\nQUIT\r\n\0" . random_bytes(32);

        try {
            self::assertSame('OK', $connection->call('SET', $key, $value));
            self::assertSame($value, $connection->call('GET', $key));
            self::assertSame(1, $connection->call('ZADD', $key . ':z', 0.1 + 0.2, 'm'));
            self::assertSame(0.1 + 0.2, $connection->call('ZSCORE', $key . ':z', 'm'));
            self::assertSame(1, $connection->call('ZADD', $key . ':z', '-inf', 'n'));
            self::assertSame(-INF, $connection->call('ZSCORE', $key . ':z', 'n'));
            self::assertSame(PHP_INT_MAX, $connection->call('INCRBY', $key . ':i', PHP_INT_MAX));
            self::assertInstanceOf(ErrorReply::class, $connection->call('INCR', $key . ':i'));
        } finally {
            $connection->call('DEL', $key, $key . ':z', $key . ':i');
        }
    }

    #[Test]
    #[DataProvider('families')]
    public function readsAPipelineOfReplies(ServerFamily $family): void
    {
        $connection = $this->connect($family);
        $key = 'kariricode:' . bin2hex(random_bytes(4));

        foreach (range(1, 500) as $number) {
            $connection->send('RPUSH', $key, str_repeat('x', $number));
        }

        try {
            foreach (range(1, 500) as $number) {
                self::assertSame($number, $connection->reply()->value);
            }
            $range = $connection->call('LRANGE', $key, 0, -1);
            self::assertIsArray($range);
            self::assertSame(str_repeat('x', 500), $range[499]);
        } finally {
            $connection->call('DEL', $key);
        }
    }

    /** @return iterable<string, array{ServerFamily}> */
    public static function families(): iterable
    {
        yield 'Redis' => [ServerFamily::Redis];
        yield 'Valkey' => [ServerFamily::Valkey];
    }

    private static function debugProtocol(ServerConnection $connection, string $type): Frame
    {
        $connection->send('DEBUG', 'PROTOCOL', $type);
        $frame = $connection->reply();
        if ($frame->value instanceof ErrorReply && str_contains($frame->value->message, 'DEBUG command not allowed')) {
            self::markTestSkipped('DEBUG is disabled: start the server with --enable-debug-command local.');
        }

        return $frame;
    }
}
