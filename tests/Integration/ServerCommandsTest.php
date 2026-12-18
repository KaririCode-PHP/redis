<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\ServerMethods;
use KaririCode\Redis\Enum\Flush;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The server commands against the real servers, in RESP3, where `INFO`
 * comes as a verbatim string and `CONFIG GET` as a map, and in RESP2
 * (ADR-026). The flushes run in database 9 alone; `FLUSHALL` never runs
 * here, since it would empty the other tests' databases.
 */
#[CoversClass(Client::class)]
#[CoversTrait(ServerMethods::class)]
final class ServerCommandsTest extends ServerTestCase
{
    private const array EXPECTED = [
        'PING and ECHO' => ['PONG', 'hi', 'é'],
        'TIME and LASTSAVE' => [true, true],
        'DBSIZE and FLUSHDB' => [2, 0, 0],
        'INFO' => [true, true, true],
        'CLIENT ID and GETNAME' => [true, 'kariricode-server-test'],
        'CONFIG GET and SET' => [['maxmemory-samples' => '7'], true],
        'MEMORY USAGE' => [true, null],
        'OBJECT ENCODING' => ['int', 'embstr', null],
    ];

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function readsTheSameValuesInBothProtocols(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), database: 9, protocol: $protocol, clientName: 'kariricode-server-test'));

            self::assertSame(self::EXPECTED, self::calls($client), $protocol->name);
            $client->close();
        }
    }

    /** @return array<string, mixed> */
    private static function calls(Client $client): array
    {
        $client->flushDb(Flush::Sync);
        $client->set('a', '12');
        $client->set('b', 'abc');
        $calls = [
            'PING and ECHO' => [$client->ping(), $client->ping('hi'), $client->echo('é')],
            'TIME and LASTSAVE' => [abs((float) $client->time()->format('U.u') - microtime(true)) < 5.0, $client->lastSave()->getTimestamp() <= time()],
            'OBJECT ENCODING' => [$client->objectEncoding('a'), $client->objectEncoding('b'), $client->objectEncoding('missing')],
            'MEMORY USAGE' => [($client->memoryUsage('b') ?? 0) > 0, $client->memoryUsage('missing')],
        ];
        $calls['DBSIZE and FLUSHDB'] = [$client->dbSize(), self::flushed($client, Flush::Async), self::flushed($client, null)];
        $info = $client->info('server', 'keyspace');
        $calls['INFO'] = [isset($info['server']['redis_version']), isset($info['server']['tcp_port']), array_key_exists('keyspace', $info)];
        $calls['CLIENT ID and GETNAME'] = [$client->clientId() > 0, $client->clientGetName()];
        // The setting goes back to what the server had, even when a read
        // fails between the two writes, so no run leaves the server changed.
        $samples = $client->configGet('maxmemory-samples');
        try {
            $client->configSet(['maxmemory-samples' => '7']);
            $changed = $client->configGet('maxmemory-samples');
        } finally {
            $client->configSet($samples);
        }
        $calls['CONFIG GET and SET'] = [$changed, $client->configGet('maxmemory-samples') === $samples];

        return [
            'PING and ECHO' => $calls['PING and ECHO'],
            'TIME and LASTSAVE' => $calls['TIME and LASTSAVE'],
            'DBSIZE and FLUSHDB' => $calls['DBSIZE and FLUSHDB'],
            'INFO' => $calls['INFO'],
            'CLIENT ID and GETNAME' => $calls['CLIENT ID and GETNAME'],
            'CONFIG GET and SET' => $calls['CONFIG GET and SET'],
            'MEMORY USAGE' => $calls['MEMORY USAGE'],
            'OBJECT ENCODING' => $calls['OBJECT ENCODING'],
        ];
    }

    private static function flushed(Client $client, ?Flush $flush): int
    {
        $client->flushDb($flush);

        return $client->dbSize();
    }
}
