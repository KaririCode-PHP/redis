<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Endpoints as the transport and the diagnostics write them, and the
 * credentials that never print their secret (ADR-016).
 */
#[CoversClass(Endpoint::class)]
#[CoversClass(Credentials::class)]
final class EndpointTest extends TestCase
{
    #[Test]
    public function writesTcpAndSocketAddresses(): void
    {
        $name = Endpoint::tcp('cache.internal');
        $v4 = Endpoint::tcp('10.0.0.5', 6380);
        $v6 = Endpoint::tcp('fe80::1', 7000);
        $socket = Endpoint::unix('/run/redis.sock');

        self::assertSame(['tcp://cache.internal:6379', 'cache.internal:6379'], [$name->address(), $name->label()]);
        self::assertSame(['tcp://10.0.0.5:6380', '10.0.0.5:6380'], [$v4->address(), $v4->label()]);
        self::assertSame(['tcp://[fe80::1]:7000', '[fe80::1]:7000'], [$v6->address(), $v6->label()]);
        self::assertSame(['unix:///run/redis.sock', '/run/redis.sock'], [$socket->address(), $socket->label()]);
        self::assertFalse($name->isUnix());
        self::assertTrue($socket->isUnix());
        self::assertSame(['', 0], [$socket->host, $socket->port]);
        self::assertSame('', $name->path);
    }

    #[Test]
    public function acceptsTheBoundsOfAHostAndAPort(): void
    {
        $longest = str_repeat('a', 253);

        self::assertSame(1, Endpoint::tcp('h', 1)->port);
        self::assertSame(65_535, Endpoint::tcp('h', 65_535)->port);
        self::assertSame($longest, Endpoint::tcp($longest)->host);
        self::assertSame('redis_1', Endpoint::tcp('redis_1')->host);
        self::assertSame('a', Endpoint::tcp('a')->host);
    }

    /** The check a server's announced address goes through is the one tcp() applies. */
    #[Test]
    public function tellsWhetherTcpTakesAHostAndAPort(): void
    {
        self::assertTrue(Endpoint::isTcpAddress('10.0.0.5', 6379));
        self::assertTrue(Endpoint::isTcpAddress('::1', 1));
        self::assertTrue(Endpoint::isTcpAddress(str_repeat('a', 253), 65_535));
        self::assertFalse(Endpoint::isTcpAddress('10.0.0.5', 0));
        self::assertFalse(Endpoint::isTcpAddress('10.0.0.5', 65_536));
        self::assertFalse(Endpoint::isTcpAddress('', 6379));
        self::assertFalse(Endpoint::isTcpAddress('cache.', 6379));
        self::assertFalse(Endpoint::isTcpAddress('[::1]', 6379));
    }

    /** @return iterable<string, array{\Closure(): Endpoint}> */
    public static function refusedEndpoints(): iterable
    {
        yield 'an empty host' => [static fn(): Endpoint => Endpoint::tcp('')];
        yield 'a host too long' => [static fn(): Endpoint => Endpoint::tcp(str_repeat('a', 254))];
        yield 'a host with a space' => [static fn(): Endpoint => Endpoint::tcp('a b')];
        yield 'a host ending in a dot' => [static fn(): Endpoint => Endpoint::tcp('cache.')];
        yield 'a host starting with a hyphen' => [static fn(): Endpoint => Endpoint::tcp('-cache')];
        yield 'a bracketed host' => [static fn(): Endpoint => Endpoint::tcp('[::1]')];
        yield 'port 0' => [static fn(): Endpoint => Endpoint::tcp('h', 0)];
        yield 'port 65536' => [static fn(): Endpoint => Endpoint::tcp('h', 65_536)];
        yield 'a relative socket' => [static fn(): Endpoint => Endpoint::unix('run/redis.sock')];
        yield 'an empty socket' => [static fn(): Endpoint => Endpoint::unix('')];
        yield 'a socket with a NUL byte' => [static fn(): Endpoint => Endpoint::unix("/run/redis\0.sock")];
        yield 'a socket with a line feed' => [static fn(): Endpoint => Endpoint::unix("/run/redis.sock\n")];
    }

    /** @param \Closure(): Endpoint $build */
    #[Test]
    #[DataProvider('refusedEndpoints')]
    public function refusesAnEndpointOutOfRange(\Closure $build): void
    {
        try {
            $build();
            self::fail('accepted');
        } catch (InvalidOptionException $error) {
            self::assertSame(RedisCode::OptionInvalid, $error->errorCode);
        }
    }

    #[Test]
    public function keepsTheSecretOutOfDumps(): void
    {
        $credentials = new Credentials(username: 'app', secret: 'hunter2');

        self::assertSame(['username' => 'app', 'secret' => '***'], $credentials->__debugInfo());
        self::assertStringNotContainsString('hunter2', print_r($credentials, true));
        self::assertSame('hunter2', $credentials->secret);
        self::assertSame(['default', ''], [(new Credentials())->username, (new Credentials())->secret]);
    }

    #[Test]
    public function refusesAnEmptyUserName(): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('[RD_4603]');

        new Credentials(username: '', secret: 'x');
    }
}
