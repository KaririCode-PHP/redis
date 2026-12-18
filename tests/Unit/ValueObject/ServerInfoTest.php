<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\ServerInfo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a server says about itself in its `HELLO` reply: each field the
 * handshake reads, and an empty default for a field the server leaves out
 * or sends with another type (SPEC-001 §5.2).
 */
#[CoversClass(ServerInfo::class)]
final class ServerInfoTest extends TestCase
{
    #[Test]
    public function readsEveryFieldOfTheHelloReply(): void
    {
        $server = ServerInfo::fromHello(Map::fromPairs([
            'server', 'valkey',
            'version', '9.2.2',
            'proto', 3,
            'id', 42,
            'mode', 'standalone',
            'role', 'master',
            'modules', [],
            'availability_zone', 'zone-a',
        ]));

        self::assertEquals(new ServerInfo(protocol: 3, name: 'valkey', version: '9.2.2', mode: 'standalone', role: 'master', clientId: 42, availabilityZone: 'zone-a'), $server);
        self::assertSame(ServerFamily::Valkey, $server->family());
    }

    #[Test]
    public function leavesAFieldEmptyWhenTheServerOmitsItOrSendsAnotherType(): void
    {
        $server = ServerInfo::fromHello(Map::fromPairs(['server', 'redis', 'proto', '3', 'id', '42', 'version', 8]));

        self::assertEquals(new ServerInfo(protocol: 0, name: 'redis'), $server);
        self::assertSame(ServerFamily::Redis, $server->family());
    }

    #[Test]
    public function readsAnyOtherServerNameAsRedis(): void
    {
        self::assertSame(ServerFamily::Redis, ServerInfo::fromHello(Map::fromPairs(['server', 'KeyDB']))->family());
        self::assertSame(ServerFamily::Valkey, ServerInfo::fromHello(Map::fromPairs(['server', 'Valkey']))->family());
        self::assertSame(ServerFamily::Redis, new ServerInfo(protocol: 2)->family(), 'RESP2 has no HELLO: the reference command set');
    }
}
