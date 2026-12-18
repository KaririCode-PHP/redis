<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\HashMethods;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The hash commands against the real servers, in RESP3 and RESP2
 * (ADR-026): every call reads the same PHP value in both, and the field
 * "7" stays a string.
 */
#[CoversClass(Client::class)]
#[CoversTrait(HashMethods::class)]
final class HashCommandsTest extends ServerTestCase
{
    private const array EXPECTED = [
        'HSET' => 3,
        'HSET, overwriting' => 0,
        'HSETNX' => true,
        'HSETNX of a field that exists' => false,
        'HGET' => 'ana',
        'HGET of a missing field' => null,
        'HMGET' => ['seven', null, 'oh-seven'],
        'HGETALL' => [['name', '7', '07', 'new'], ['ana', 'seven', 'oh-seven', 'x']],
        'HGETALL of a missing key' => [[], []],
        'HEXISTS' => [true, false],
        'HLEN' => 4,
        'HKEYS' => ['name', '7', '07', 'new'],
        'HVALS' => ['ana', 'seven', 'oh-seven', 'x'],
        'HINCRBY' => [5, 2],
        'HINCRBYFLOAT' => [0.5, -0.25],
        'HSTRLEN' => [3, 0],
        'HSCAN' => [['07', '7', 'counter', 'new', 'ratio'], ['07', '7']],
        'HRANDFIELD' => [true, null],
        'HRANDFIELD, distinct' => [3, 3],
        'HRANDFIELD, repeating' => 9,
        'HDEL' => 2,
    ];

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function readsTheSameValuesInBothProtocols(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol));
            $key = 'kariricode:hash:' . bin2hex(random_bytes(4));

            self::assertSame(self::EXPECTED, self::calls($client, $key), $protocol->name);
            $client->del($key);
            $client->close();
        }
    }

    /** @return array<string, mixed> */
    private static function calls(Client $client, string $h): array
    {
        $calls = [
            'HSET' => $client->hset($h, ['name' => 'ana', 7 => 'seven', '07' => 'oh-seven']),
            'HSET, overwriting' => $client->hset($h, ['name' => 'ana']),
            'HSETNX' => $client->hsetNx($h, 'new', 'x'),
            'HSETNX of a field that exists' => $client->hsetNx($h, 'new', 'y'),
            'HGET' => $client->hget($h, 'name'),
            'HGET of a missing field' => $client->hget($h, 'missing'),
            'HMGET' => $client->hmget($h, '7', 'missing', '07'),
            'HGETALL' => [$client->hgetAll($h)->names(), $client->hgetAll($h)->values()],
            'HGETALL of a missing key' => [$client->hgetAll($h . ':missing')->names(), $client->hgetAll($h . ':missing')->values()],
            'HEXISTS' => [$client->hexists($h, '7'), $client->hexists($h, '007')],
            'HLEN' => $client->hlen($h),
            'HKEYS' => $client->hkeys($h),
            'HVALS' => $client->hvals($h),
            'HINCRBY' => [$client->hincrBy($h, 'counter', 5), $client->hincrBy($h, 'counter', -3)],
            'HINCRBYFLOAT' => [$client->hincrByFloat($h, 'ratio', 0.5), $client->hincrByFloat($h, 'ratio', -0.75)],
            'HSTRLEN' => [$client->hstrlen($h, 'name'), $client->hstrlen($h, 'missing')],
        ];
        $client->hdel($h, 'name');
        $scanned = [];
        foreach ($client->hscan($h, count: 2) as $field => $value) {
            $scanned[$field] = $value;
        }

        $names = array_map(static fn(int|string $name): string => (string) $name, array_keys($scanned));
        sort($names, SORT_STRING);
        $matched = array_keys(iterator_to_array($client->hscan($h, match: '*7')));
        $matched = array_map(static fn(int|string $name): string => (string) $name, $matched);
        sort($matched, SORT_STRING);
        $calls['HSCAN'] = [$names, $matched];
        $calls['HRANDFIELD'] = [in_array($client->hrandField($h), ['7', '07', 'new', 'counter', 'ratio'], true), $client->hrandField($h . ':missing')];
        $calls['HRANDFIELD, distinct'] = [count($client->hrandFields($h, 3)), count(array_unique($client->hrandFields($h, 3)))];
        $calls['HRANDFIELD, repeating'] = count($client->hrandFields($h, 9, Distinct::No));
        $calls['HDEL'] = $client->hdel($h, 'new', 'counter', 'missing');

        return $calls;
    }
}
