<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Connection;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Connection\Handshake;
use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\Enum\NodeRole;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The plan of the first round trip (SPEC-001 §4.5, ADR-004): `HELLO 3`
 * with the credentials and the name, the library's identity, `SELECT`, and
 * the RESP2 plan for a server that cannot switch.
 */
#[CoversClass(Handshake::class)]
final class HandshakeTest extends TestCase
{
    #[Test]
    public function asksForResp3AndNamesTheLibrary(): void
    {
        $plan = new Handshake(self::config());

        self::assertTrue($plan->asksForResp3());
        self::assertSame([
            ['HELLO', '3'],
            ['CLIENT', 'SETINFO', 'LIB-NAME', 'kariricode-redis'],
            ['CLIENT', 'SETINFO', 'LIB-VER', Handshake::LIBRARY_VERSION],
        ], self::words($plan->commands()));
    }

    #[Test]
    public function authenticatesNamesAndSelectsInTheSameRoundTrip(): void
    {
        $plan = new Handshake(self::config(credentials: new Credentials('app', 's3cr3t'), clientName: 'worker-1', database: 2));

        self::assertSame([
            ['HELLO', '3', 'AUTH', 'app', 's3cr3t', 'SETNAME', 'worker-1'],
            ['CLIENT', 'SETINFO', 'LIB-NAME', 'kariricode-redis'],
            ['CLIENT', 'SETINFO', 'LIB-VER', Handshake::LIBRARY_VERSION],
            ['SELECT', '2'],
        ], self::words($plan->commands()));
    }

    /** SPEC-001 §4.5: what a node's role adds comes last, in the same round trip, in either plan. */
    #[Test]
    #[TestWith([NodeRole::Primary, 'ROLE'])]
    #[TestWith([NodeRole::Replica, 'ROLE'])]
    #[TestWith([NodeRole::ClusterReplica, 'READONLY'])]
    public function endsWithWhatTheNodesRoleNeeds(NodeRole $role, string $last): void
    {
        $plan = new Handshake(self::config(database: 2), $role);

        self::assertSame([['SELECT', '2'], [$last]], array_slice(self::words($plan->commands()), 3));
        self::assertSame([['SELECT', '2'], [$last]], array_slice(self::words($plan->fallback()), 2));

        $persistent = new Handshake(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true), $role);
        self::assertSame([['RESET'], [$last]], [self::words($persistent->commands())[0], self::words($persistent->commands())[4]], 'RESET ends READONLY too, so each handshake sends it again');
    }

    #[Test]
    public function asksNothingOfANodeOfAnyRole(): void
    {
        $sent = array_merge(...self::words((new Handshake(self::config()))->commands()));

        self::assertNotContains('ROLE', $sent);
        self::assertNotContains('READONLY', $sent);
    }

    /**
     * The words of `ROLE` a node of each role answers. A replica still
     * making its copy (`handshake`, `sync`) answers reads from an empty or
     * an old data set, so it is no replica to read from; one whose primary
     * went away (`connect`) keeps the copy it has.
     *
     * @return iterable<string, array{NodeRole, string, string, bool}>
     */
    public static function answersToRole(): iterable
    {
        yield 'a primary as a primary' => [NodeRole::Primary, 'master', '', true];
        yield 'a replica as a primary' => [NodeRole::Primary, 'slave', 'connected', false];
        yield 'a Sentinel as a primary' => [NodeRole::Primary, 'sentinel', '', false];
        yield 'nothing as a primary' => [NodeRole::Primary, '', '', false];
        yield 'a replica' => [NodeRole::Replica, 'slave', 'connected', true];
        yield 'a replica whose primary went away' => [NodeRole::Replica, 'slave', 'connect', true];
        yield 'a replica reaching for its primary' => [NodeRole::Replica, 'slave', 'connecting', true];
        yield 'a replica before its copy' => [NodeRole::Replica, 'slave', 'handshake', false];
        yield 'a replica during its copy' => [NodeRole::Replica, 'slave', 'sync', false];
        yield 'a replica in a state no server names' => [NodeRole::Replica, 'slave', 'unknown', false];
        yield 'a replica that names no state' => [NodeRole::Replica, 'slave', '', false];
        yield 'a primary as a replica' => [NodeRole::Replica, 'master', '', false];
        yield 'a primary with a replica\'s state' => [NodeRole::Replica, 'master', 'connected', false];
    }

    #[Test]
    #[DataProvider('answersToRole')]
    public function readsWhetherTheNodeHasTheRole(NodeRole $role, string $name, string $link, bool $has): void
    {
        self::assertSame($has, (new Handshake(self::config(), $role))->isAnsweredBy(role: $name, link: $link));
    }

    /** Scenario S06: a persistent socket may be one an earlier request used, so RESET goes first, in the same round trip. */
    #[Test]
    public function resetsAPersistentSocketFirstInTheSameRoundTrip(): void
    {
        $persistent = new Handshake(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true, protocol: Protocol::Resp2));

        self::assertTrue($persistent->resets());
        self::assertSame([['RESET'], ['CLIENT', 'SETINFO', 'LIB-NAME', 'kariricode-redis'], ['CLIENT', 'SETINFO', 'LIB-VER', Handshake::LIBRARY_VERSION]], self::words($persistent->commands()));
        self::assertSame(['RESET', 'HELLO'], array_map(static fn(Command $command): string => $command->name, array_slice((new Handshake(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true)))->commands(), 0, 2)));
        self::assertFalse((new Handshake(self::config()))->resets());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function repliesToReset(): iterable
    {
        yield 'Redis 7.0 and later' => ["ERR unknown command 'RESET', with args beginning with: ", true];
        yield 'before, in backticks' => ['ERR unknown command `RESET`, with args beginning with: ', true];
        yield 'in lower case' => ["ERR unknown command 'reset', with args beginning with: ", true];
        yield 'another unknown command' => ["ERR unknown command 'RESETALL', with args beginning with: ", false];
        yield 'a quoted RESET later in another error' => ["ERR syntax error near unknown command 'RESET'", false];
        yield 'another prefix' => ["NOPERM unknown command 'RESET'", false];
    }

    #[Test]
    #[DataProvider('repliesToReset')]
    public function readsWhetherTheServerCannotReset(string $error, bool $cannot): void
    {
        $plan = new Handshake(self::config());

        self::assertSame($cannot, $plan->cannotReset(new Frame(ErrorReply::parse($error), FrameKind::Reply)));
        self::assertFalse($plan->cannotReset(new Frame('RESET', FrameKind::Reply)));
    }

    #[Test]
    public function speaksResp2WhenPinnedWithTheFormOldServersAccept(): void
    {
        $plan = new Handshake(self::config(credentials: new Credentials(secret: 's3cr3t'), clientName: 'worker-1', database: 3, protocol: Protocol::Resp2));

        self::assertFalse($plan->asksForResp3());
        self::assertSame([
            ['AUTH', 's3cr3t'],
            ['CLIENT', 'SETNAME', 'worker-1'],
            ['CLIENT', 'SETINFO', 'LIB-NAME', 'kariricode-redis'],
            ['CLIENT', 'SETINFO', 'LIB-VER', Handshake::LIBRARY_VERSION],
            ['SELECT', '3'],
        ], self::words($plan->commands()));
    }

    #[Test]
    public function fallsBackToResp2WithTheUserWhenItIsNotTheDefault(): void
    {
        $named = new Handshake(self::config(credentials: new Credentials('app', 's3cr3t')));
        $bare = new Handshake(self::config());

        self::assertSame(['AUTH', 'app', 's3cr3t'], self::words($named->fallback())[0]);
        self::assertSame([
            ['CLIENT', 'SETINFO', 'LIB-NAME', 'kariricode-redis'],
            ['CLIENT', 'SETINFO', 'LIB-VER', Handshake::LIBRARY_VERSION],
        ], self::words($bare->fallback()));
    }

    #[Test]
    #[TestWith(['NOPROTO unsupported protocol version', true])]
    #[TestWith(["ERR unknown command 'HELLO', with args beginning with: '3' ", true])]
    #[TestWith(["ERR Unknown command 'hello'", true])]
    #[TestWith(['WRONGPASS invalid username-password pair or user is disabled.', false])]
    #[TestWith(['NOAUTH HELLO must be called with the client already authenticated', false])]
    #[TestWith(['ERR something else', false])]
    public function readsWhetherTheServerCannotSwitch(string $error, bool $cannot): void
    {
        $plan = new Handshake(self::config());

        self::assertSame($cannot, $plan->cannotSwitch(new Frame(ErrorReply::parse($error), FrameKind::Reply)));
        self::assertFalse($plan->cannotSwitch(new Frame(Map::fromPairs(['proto', 3]), FrameKind::Reply)));
    }

    #[Test]
    public function ignoresOnlyTheErrorsOfClientSetinfo(): void
    {
        $plan = new Handshake(self::config());

        self::assertTrue($plan->isOptional(Command::of('CLIENT', 'SETINFO', 'LIB-NAME', 'kariricode-redis')));
        self::assertFalse($plan->isOptional(Command::of('CLIENT', 'SETNAME', 'worker-1')));
        self::assertFalse($plan->isOptional(Command::of('CLIENT')));
        self::assertFalse($plan->isOptional(Command::of('SETINFO')));
        self::assertFalse($plan->isOptional(Command::of('HELLO', 3)));
    }

    #[Test]
    public function namesTheNextReleaseWhileItIsUnreleased(): void
    {
        $changelog = (string) file_get_contents(__DIR__ . '/../../../../CHANGELOG.md');
        preg_match('/^## \[([^\]]+)\]/m', $changelog, $latest);

        self::assertMatchesRegularExpression('/\A\d+\.\d+\.\d+(?:-dev)?\z/', Handshake::LIBRARY_VERSION);
        self::assertSame(($latest[1] ?? '') === 'Unreleased', str_ends_with(Handshake::LIBRARY_VERSION, '-dev'), 'LIB-VER is the released version, or the next one with -dev');
    }

    private static function config(?Credentials $credentials = null, string $clientName = '', int $database = 0, Protocol $protocol = Protocol::Auto): ClientConfig
    {
        return new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), database: $database, credentials: $credentials, protocol: $protocol, clientName: $clientName);
    }

    /**
     * @param list<Command> $commands
     *
     * @return list<list<string>>
     */
    private static function words(array $commands): array
    {
        return array_map(static fn(Command $command): array => $command->words(), $commands);
    }
}
