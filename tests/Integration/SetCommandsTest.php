<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\SetMethods;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The set commands against the real servers, in RESP3, where sets come as
 * the set type, and in RESP2 (ADR-026): every call reads the same PHP
 * value in both. Members are sorted before comparing, since a set keeps
 * no order.
 */
#[CoversClass(Client::class)]
#[CoversTrait(SetMethods::class)]
final class SetCommandsTest extends ServerTestCase
{
    private const array EXPECTED = [
        'SADD' => [3, 0],
        'SMEMBERS' => ['7', 'a', 'b'],
        'SISMEMBER and SMISMEMBER' => [true, [true, false, true]],
        'SCARD' => [3, 0],
        'SDIFF, SINTER and SUNION' => [['7'], ['a', 'b'], ['7', 'a', 'b', 'c']],
        'SINTERCARD' => [2, 1],
        'the STORE forms' => [1, 2, 4],
        'SMOVE' => [true, false],
        'SRANDMEMBER' => [true, 2, 6, null],
        'SPOP' => [true, 1, null, []],
        'SSCAN' => ['a', 'b'],
        'SREM' => 1,
    ];

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function readsTheSameValuesInBothProtocols(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $prefix = 'kariricode:sets:' . bin2hex(random_bytes(4)) . ':';
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol, prefix: $prefix));

            self::assertSame(self::EXPECTED, self::calls($client), $protocol->name);
            $client->del('s', 't', 'd', 'u', 'p');
            $client->close();
        }
    }

    /** @return array<string, mixed> */
    private static function calls(Client $client): array
    {
        $sorted = static function (string ...$members): array {
            sort($members, SORT_STRING);

            return $members;
        };
        $calls = ['SADD' => [$client->sadd('s', 'a', 'b', '7'), $client->sadd('s', 'a')]];
        $client->sadd('t', 'a', 'b', 'c');
        $calls['SMEMBERS'] = $sorted(...$client->smembers('s'));
        $calls['SISMEMBER and SMISMEMBER'] = [$client->sismember('s', '7'), $client->smismember('s', 'a', 'z', 'b')];
        $calls['SCARD'] = [$client->scard('s'), $client->scard('missing')];
        $calls['SDIFF, SINTER and SUNION'] = [$sorted(...$client->sdiff('s', 't')), $sorted(...$client->sinter('s', 't')), $sorted(...$client->sunion('s', 't'))];
        $calls['SINTERCARD'] = [$client->sinterCard(['s', 't']), $client->sinterCard(['s', 't'], 1)];
        $calls['the STORE forms'] = [$client->sdiffStore('d', 's', 't'), $client->sinterStore('d', 's', 't'), $client->sunionStore('d', 's', 't')];
        $calls['SMOVE'] = [$client->smove('s', 'u', '7'), $client->smove('s', 'u', '7')];
        $calls['SRANDMEMBER'] = [
            in_array($client->srandMember('s'), ['a', 'b'], true),
            count(array_unique($client->srandMembers('s', 5))),
            count($client->srandMembers('s', 6, Distinct::No)),
            $client->srandMember('missing'),
        ];
        $client->sadd('p', 'x');
        $calls['SPOP'] = [$client->spop('p') === 'x', count($client->spopCount('d', 1)), $client->spop('missing'), $client->spopCount('missing', 3)];
        $calls['SSCAN'] = $sorted(...iterator_to_array($client->sscan('s', count: 1), false));
        $calls['SREM'] = $client->srem('s', 'a', 'z');

        return $calls;
    }
}
