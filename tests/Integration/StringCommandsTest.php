<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use DateTimeImmutable;
use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\SetCondition;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\StringMethods;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Command;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The string commands against the real servers, in RESP3 and RESP2
 * (ADR-026): every call reads the same PHP value in both.
 */
#[CoversClass(Client::class)]
#[CoversTrait(StringMethods::class)]
final class StringCommandsTest extends ServerTestCase
{
    private const array EXPECTED = [
        'SET' => true,
        'SET NX on a key that exists' => false,
        'SET at an instant' => true,
        'GET' => 'hello',
        'GET a missing key' => null,
        'SET ... GET' => 'hello',
        'GETEX PERSIST' => 'world',
        'GETRANGE' => 'orl',
        'SETRANGE' => 6,
        'APPEND' => 7,
        'STRLEN' => 7,
        'GETDEL' => 'world!?',
        'GETDEL again' => null,
        'INCR' => 1,
        'INCRBY' => 10,
        'DECR' => 9,
        'DECRBY' => 5,
        'INCRBYFLOAT' => 2.5,
        'INCRBYFLOAT down' => 2.25,
        'MSET' => null,
        'MSETNX with a key that exists' => false,
        'MGET' => ['1', '2', null],
        'DEL' => 5,
    ];

    /** Scenario S32: the same call on RESP2 and RESP3 reads the same PHP value. */
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function readsTheSameValuesInBothProtocols(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol));

            self::assertSame(self::EXPECTED, self::calls($client, 'kariricode:strings:' . bin2hex(random_bytes(4)) . ':'), $protocol->name);
            $client->close();
        }
    }

    /**
     * Runs a call that returns nothing, for a row of the table.
     *
     * @param \Closure(): void $call
     */
    private static function nothing(\Closure $call): null
    {
        $call();

        return null;
    }

    /** @return array<string, mixed> */
    private static function calls(Client $client, string $k): array
    {
        return [
            'SET' => $client->set($k . 's', 'hello'),
            'SET NX on a key that exists' => $client->set($k . 's', 'x', null, SetCondition::ifAbsent()),
            'SET at an instant' => $client->set($k . 't', 'v', Expiry::at(new DateTimeImmutable('+1 hour'))),
            'GET' => $client->get($k . 's'),
            'GET a missing key' => $client->get($k . 'missing'),
            'SET ... GET' => $client->swap($k . 's', 'world', Expiry::seconds(100)),
            'GETEX PERSIST' => $client->getEx($k . 's', Expiry::persist()),
            'GETRANGE' => $client->getRange($k . 's', 1, 3),
            'SETRANGE' => $client->setRange($k . 's', 5, '!'),
            'APPEND' => $client->append($k . 's', '?'),
            'STRLEN' => $client->strlen($k . 's'),
            'GETDEL' => $client->getDel($k . 's'),
            'GETDEL again' => $client->getDel($k . 's'),
            'INCR' => $client->incr($k . 'n'),
            'INCRBY' => $client->incrBy($k . 'n', 9),
            'DECR' => $client->decr($k . 'n'),
            'DECRBY' => $client->decrBy($k . 'n', 4),
            'INCRBYFLOAT' => $client->incrByFloat($k . 'f', 2.5),
            'INCRBYFLOAT down' => $client->incrByFloat($k . 'f', -0.25),
            'MSET' => self::nothing(static fn() => $client->mset([$k . 'a' => '1', $k . 'b' => '2'])),
            'MSETNX with a key that exists' => $client->msetNx([$k . 'b' => 'x', $k . 'c' => '3']),
            'MGET' => $client->mget($k . 'a', $k . 'b', $k . 'c'),
            'DEL' => $client->execute(Command::of('DEL', $k . 't', $k . 'n', $k . 'f', $k . 'a', $k . 'b')),
        ];
    }
}
