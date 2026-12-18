<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Command\ExpireCondition;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\KeyMethods;
use KaririCode\Redis\Enum\Overwrite;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The generic key commands against the real servers, in RESP3 and RESP2
 * (ADR-026): every call reads the same PHP value in both.
 */
#[CoversClass(Client::class)]
#[CoversTrait(KeyMethods::class)]
final class KeyCommandsTest extends ServerTestCase
{
    private const array EXPECTED = [
        'EXISTS, a key named twice' => 2,
        'EXPIRE NX' => true,
        'EXPIRE NX again' => false,
        'TTL' => [true, true],
        'PEXPIRE GT, sooner' => false,
        'EXPIREAT LT, sooner' => true,
        'EXPIRETIME' => true,
        'PEXPIRETIME' => true,
        'PERSIST' => true,
        'PTTL without an expiry' => [true, false],
        'TTL of a missing key' => false,
        'TYPE' => 'string',
        'TYPE of a missing key' => null,
        'RENAME, then RENAMENX onto an existing key' => false,
        'COPY' => true,
        'COPY onto an existing key' => false,
        'COPY, replacing' => true,
        'TOUCH' => 2,
        'SCAN' => ['a', 'b', 'c'],
        'UNLINK' => 1,
        'DEL' => 2,
    ];

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function readsTheSameValuesInBothProtocols(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol));

            self::assertSame(self::EXPECTED, self::calls($client, 'kariricode:keys:' . bin2hex(random_bytes(4)) . ':'), $protocol->name);
            $client->close();
        }
    }

    /** @return array<string, mixed> */
    private static function calls(Client $client, string $k): array
    {
        $client->set($k . 'a', '1');
        $client->set($k . 'b', '2');
        $calls = [
            'EXISTS, a key named twice' => $client->exists($k . 'a', $k . 'a', $k . 'missing'),
            'EXPIRE NX' => $client->expire($k . 'a', 100, ExpireCondition::ifNoExpiry()),
            'EXPIRE NX again' => $client->expire($k . 'a', 200, ExpireCondition::ifNoExpiry()),
            'TTL' => [$client->ttl($k . 'a')->expires(), ($client->ttl($k . 'a')->value ?? 0) > 90],
            'PEXPIRE GT, sooner' => $client->pexpire($k . 'a', 1_000, ExpireCondition::ifLater()),
            'EXPIREAT LT, sooner' => $client->expireAt($k . 'a', time() + 50, ExpireCondition::ifSooner()),
            'EXPIRETIME' => ($client->expireTime($k . 'a')->value ?? 0) > time(),
            'PEXPIRETIME' => ($client->pexpireTime($k . 'a')->value ?? 0) > time() * 1_000,
            'PERSIST' => $client->persist($k . 'a'),
            'PTTL without an expiry' => [$client->pttl($k . 'a')->keyExists, $client->pttl($k . 'a')->expires()],
            'TTL of a missing key' => $client->ttl($k . 'missing')->keyExists,
            'TYPE' => $client->type($k . 'a'),
            'TYPE of a missing key' => $client->type($k . 'missing'),
        ];
        $client->rename($k . 'b', $k . 'c');
        $calls['RENAME, then RENAMENX onto an existing key'] = $client->renameNx($k . 'c', $k . 'a');
        $calls['COPY'] = $client->copy($k . 'a', $k . 'b');
        $calls['COPY onto an existing key'] = $client->copy($k . 'c', $k . 'b');
        $calls['COPY, replacing'] = $client->copy($k . 'c', $k . 'b', overwrite: Overwrite::Yes);
        $calls['TOUCH'] = $client->touch($k . 'a', $k . 'b', $k . 'missing');
        $found = array_map(static fn(string $key): string => substr($key, strlen($k)), iterator_to_array($client->scan(match: $k . '*', count: 2)));
        sort($found);
        $calls['SCAN'] = array_values(array_unique($found));
        $calls['UNLINK'] = $client->unlink($k . 'c');
        $calls['DEL'] = $client->del($k . 'a', $k . 'b', $k . 'missing');

        return $calls;
    }
}
