<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Command\ExpireCondition;
use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\FieldCondition;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\HashMethods;
use KaririCode\Redis\Enum\ExpiryOutcome;
use KaririCode\Redis\Enum\PersistOutcome;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Expiration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Each hash field's own expiry against the real servers (Redis 8.12.2,
 * Valkey 9.2.2), in RESP3 and RESP2: one result per field, in the order
 * asked, the same in both protocols (ADR-014, ADR-026).
 */
#[CoversClass(Client::class)]
#[CoversTrait(HashMethods::class)]
final class HashFieldExpiryTest extends ServerTestCase
{
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function readsOneResultPerFieldInBothProtocols(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol));
            $h = 'kariricode:fields:' . bin2hex(random_bytes(4));

            self::assertSame(self::expected(), self::calls($client, $h), $protocol->name);
            $client->del($h);
            $client->close();
        }
    }

    /** @return array<string, mixed> */
    private static function expected(): array
    {
        return [
            'HEXPIRE of a missing key' => [ExpiryOutcome::Missing, ExpiryOutcome::Missing],
            'HTTL of a missing key' => [false],
            'HPERSIST of a missing key' => [PersistOutcome::Missing],
            'HEXPIRE NX' => [ExpiryOutcome::Set, ExpiryOutcome::Missing],
            'HEXPIRE NX again' => [ExpiryOutcome::ConditionNotMet],
            'HEXPIRE GT on a field without expiry' => [ExpiryOutcome::ConditionNotMet],
            'HEXPIRE 0' => [ExpiryOutcome::Deleted],
            'HTTL' => [[true, true], [true, null], [false, null]],
            'HPEXPIRE LT' => [ExpiryOutcome::Set],
            'HPTTL' => true,
            'HEXPIREAT and HPEXPIREAT' => [[ExpiryOutcome::Set], [ExpiryOutcome::Set]],
            'HEXPIRETIME and HPEXPIRETIME' => [true, true],
            'HPERSIST' => [PersistOutcome::Removed, PersistOutcome::NoExpiry, PersistOutcome::Missing],
            'HSETEX FNX over an existing field' => false,
            'HSETEX FNX EX' => true,
            'HSETEX FXX KEEPTTL' => true,
            'HSETEX kept the expiry' => true,
            'HGETEX PERSIST' => [['4', '5', null], [false, false]],
            'HGETDEL' => [['4', null], ['5']],
        ];
    }

    /** @return array<string, mixed> */
    private static function calls(Client $client, string $h): array
    {
        $times = static fn(Expiration ...$expirations): array => array_map(static fn(Expiration $e): array => [$e->exists, $e->value === null ? null : $e->value > 0], $expirations);
        $calls = [
            'HEXPIRE of a missing key' => $client->hexpire($h, 100, ['a', 'b']),
            'HTTL of a missing key' => array_map(static fn(Expiration $e): bool => $e->exists, $client->httl($h, 'a')),
            'HPERSIST of a missing key' => $client->hpersist($h, 'a'),
        ];
        $client->hset($h, ['a' => '1', 'b' => '2', 'c' => '3']);
        $calls['HEXPIRE NX'] = $client->hexpire($h, 100, ['a', 'z'], ExpireCondition::ifNoExpiry());
        $calls['HEXPIRE NX again'] = $client->hexpire($h, 100, ['a'], ExpireCondition::ifNoExpiry());
        $calls['HEXPIRE GT on a field without expiry'] = $client->hexpire($h, 100, ['b'], ExpireCondition::ifLater());
        $calls['HEXPIRE 0'] = $client->hexpire($h, 0, ['c']);
        $calls['HTTL'] = $times(...$client->httl($h, 'a', 'b', 'c'));
        $calls['HPEXPIRE LT'] = $client->hpexpire($h, 50_000, ['a'], ExpireCondition::ifSooner());
        $calls['HPTTL'] = ($client->hpttl($h, 'a')[0]->value ?? 0) > 40_000;
        $calls['HEXPIREAT and HPEXPIREAT'] = [$client->hexpireAt($h, time() + 200, ['a']), $client->hpexpireAt($h, (time() + 300) * 1_000, ['a'])];
        $calls['HEXPIRETIME and HPEXPIRETIME'] = [
            ($client->hexpireTime($h, 'a')[0]->value ?? 0) > time() + 250,
            ($client->hpexpireTime($h, 'a')[0]->value ?? 0) > (time() + 250) * 1_000,
        ];
        $calls['HPERSIST'] = $client->hpersist($h, 'a', 'b', 'z');
        $calls['HSETEX FNX over an existing field'] = $client->hsetEx($h, ['a' => '9', 'd' => '4'], Expiry::seconds(50), FieldCondition::ifNoneExists());
        $calls['HSETEX FNX EX'] = $client->hsetEx($h, ['d' => '4', 'e' => '5'], Expiry::seconds(50), FieldCondition::ifNoneExists());
        $calls['HSETEX FXX KEEPTTL'] = $client->hsetEx($h, ['d' => '4'], Expiry::keepTtl(), FieldCondition::ifAllExist());
        $calls['HSETEX kept the expiry'] = $client->httl($h, 'd')[0]->expires();
        $calls['HGETEX PERSIST'] = [$client->hgetEx($h, Expiry::persist(), 'd', 'e', 'z'), array_map(static fn(Expiration $e): bool => $e->expires(), $client->httl($h, 'd', 'e'))];
        $calls['HGETDEL'] = [$client->hgetDel($h, 'd', 'z'), $client->hmget($h, 'e')];

        return $calls;
    }
}
