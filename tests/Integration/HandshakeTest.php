<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\Handshake;
use KaririCode\Redis\Core\Connection\StreamTransport;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\CommandRejectedException;
use KaririCode\Redis\Exception\WrongCredentialsException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The handshake against the real servers (SPEC-001 §4.5, ADR-004): RESP3,
 * the library's name and version, the client name, the database, RESP2 when
 * pinned, and credentials an ACL user is checked with.
 */
#[CoversClass(Connection::class)]
#[CoversClass(Handshake::class)]
final class HandshakeTest extends ServerTestCase
{
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function speaksResp3AndLearnsWhoTheServerIs(ServerFamily $family): void
    {
        $connection = self::connection(new ClientConfig(endpoint: self::endpoint($family)));

        $info = self::clientInfo($connection);

        $server = $connection->server();
        self::assertNotNull($server);
        self::assertSame([$family, 3, 'standalone', 'master'], [$server->family(), $server->protocol, $server->mode, $server->role]);
        self::assertMatchesRegularExpression('/\A\d+\.\d+\.\d+\z/', $server->version);
        self::assertStringContainsString(' id=' . $server->clientId . ' ', ' ' . $info);
        self::assertStringContainsString(' resp=3 ', $info);
        self::assertStringContainsString(' lib-name=' . Handshake::LIBRARY_NAME . ' lib-ver=' . Handshake::LIBRARY_VERSION, $info);
        $connection->close();
    }

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function namesTheClientAndSelectsTheDatabase(ServerFamily $family): void
    {
        $connection = self::connection(new ClientConfig(endpoint: self::endpoint($family), database: 1, clientName: 'kariricode-test'));

        $info = self::clientInfo($connection);

        self::assertStringContainsString(' name=kariricode-test ', $info);
        self::assertStringContainsString(' db=1 ', $info);
        $connection->close();
    }

    #[Test]
    public function speaksResp2WhenPinned(): void
    {
        $connection = self::connection(new ClientConfig(endpoint: self::endpoint(ServerFamily::Redis), protocol: Protocol::Resp2, clientName: 'kariricode-resp2'));

        $info = self::clientInfo($connection);

        self::assertSame(2, $connection->server()?->protocol);
        self::assertStringContainsString(' resp=2 ', $info);
        self::assertStringContainsString(' name=kariricode-resp2 ', $info);
        $connection->close();
    }

    /** Scenario S05: a wrong password fails the handshake with RD_4664; the right one opens the connection, in RESP3 and RESP2. */
    #[Test]
    #[TestWith([ServerFamily::Redis, Protocol::Auto])]
    #[TestWith([ServerFamily::Valkey, Protocol::Auto])]
    #[TestWith([ServerFamily::Redis, Protocol::Resp2])]
    public function checksCredentialsAgainstAnAclUser(ServerFamily $family, Protocol $protocol): void
    {
        $endpoint = self::endpoint($family);
        $admin = self::connection(new ClientConfig(endpoint: $endpoint));
        $user = 'kariricode-test-' . bin2hex(random_bytes(4));
        $secret = bin2hex(random_bytes(12));
        self::call($admin, Command::of('ACL', 'SETUSER', $user, 'on', '>' . $secret, '~*', '&*', '+@all'));

        try {
            $wrong = self::connection(new ClientConfig(endpoint: $endpoint, credentials: new Credentials($user, 'not-' . $secret), protocol: $protocol));
            try {
                $wrong->open(Deadline::in(5_000));
                self::fail('the wrong password was accepted');
            } catch (WrongCredentialsException $e) {
                self::assertSame([Phase::Handshake, Execution::Rejected], [$e->diagnostics->phase, $e->diagnostics->execution]);
                self::assertStringNotContainsString($secret, $e->diagnostics->serverError);
            }

            $right = self::connection(new ClientConfig(endpoint: $endpoint, credentials: new Credentials($user, $secret), protocol: $protocol));
            self::assertSame($user, self::call($right, Command::of('ACL', 'WHOAMI')));
            $right->close();
        } finally {
            self::call($admin, Command::of('ACL', 'DELUSER', $user));
            $admin->close();
        }
    }

    #[Test]
    public function failsADatabaseTheServerDoesNotHave(): void
    {
        $connection = self::connection(new ClientConfig(endpoint: self::endpoint(ServerFamily::Redis), database: 9_999));

        try {
            $connection->open(Deadline::in(5_000));
            self::fail('the database was selected');
        } catch (CommandRejectedException $e) {
            self::assertSame([Phase::Handshake, 'SELECT', 'ERR DB index is out of range'], [$e->diagnostics->phase, $e->diagnostics->command, $e->diagnostics->serverError]);
        }
    }

    private static function connection(ClientConfig $config): Connection
    {
        return new Connection($config, static fn(): StreamTransport => new StreamTransport());
    }

    private static function call(Connection $connection, Command $command): mixed
    {
        return $connection->valueOf($command, $connection->exchange([$command], Deadline::in(5_000))[0]);
    }

    /** `CLIENT INFO`, a verbatim string in RESP3, with a space before and after so fields can be matched whole. */
    private static function clientInfo(Connection $connection): string
    {
        $info = self::call($connection, Command::of('CLIENT', 'INFO'));
        $text = $info instanceof VerbatimString ? $info->text : $info;
        self::assertIsString($text);

        return ' ' . trim($text) . ' ';
    }
}
