<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Configuration;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Configuration\ParserLimits;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Configuration\Timeouts;
use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The options of SPEC-001 §10.1 built in code: their defaults, the range of
 * each, the combinations refused (RD_4604), the prefix rule (RD_4606), a
 * Sentinel service as the endpoint (§7.2), and the read preference with the
 * zones it reads (ADR-013).
 */
#[CoversClass(ClientConfig::class)]
#[CoversClass(SentinelService::class)]
#[CoversClass(ClusterSeeds::class)]
#[CoversClass(Timeouts::class)]
#[CoversClass(TlsOptions::class)]
#[CoversClass(ReadPreference::class)]
final class ClientConfigTest extends TestCase
{
    #[Test]
    public function startsFromTheDefaultsOfTheSpecification(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('localhost'));

        self::assertSame(0, $config->database);
        self::assertNull($config->credentials);
        self::assertSame(Protocol::Auto, $config->protocol);
        self::assertSame('', $config->clientName);
        self::assertSame([1_000, 2_000, 5_000], [$config->timeouts->connectMs, $config->timeouts->readMs, $config->timeouts->operationMs]);
        self::assertInstanceOf(DefaultRetryPolicy::class, $config->retry);
        self::assertSame([3, 50, 1_000], [$config->retry->attempts, $config->retry->firstDelayMs, $config->retry->longestDelayMs]);
        self::assertSame([ReadPreference::Primary, '', []], [$config->readPreference, $config->zone, $config->nodeZones]);
        self::assertFalse($config->tls->enabled);
        self::assertFalse($config->persistent);
        self::assertSame('', $config->prefix);
        self::assertEquals(new ParserLimits(), $config->limits);
    }

    #[Test]
    public function acceptsTheBoundsOfEachOption(): void
    {
        $config = new ClientConfig(
            endpoint: Endpoint::tcp('localhost'),
            database: 0,
            clientName: str_repeat('a', 128),
            prefix: str_repeat('p', 256),
        );

        self::assertSame(128, strlen($config->clientName));
        self::assertSame(256, strlen($config->prefix));
        self::assertSame('app:{tenant}:', (new ClientConfig(endpoint: Endpoint::tcp('h'), prefix: 'app:{tenant}:'))->prefix);
        self::assertSame(1, (new Timeouts(connectMs: 1, readMs: 1, operationMs: 1))->readMs);
        self::assertSame(86_400_000, (new Timeouts(connectMs: 86_400_000, readMs: 86_400_000, operationMs: 86_400_000))->operationMs);
    }

    /** @return iterable<string, array{\Closure(): mixed, RedisCode}> */
    public static function refusedOptions(): iterable
    {
        $endpoint = Endpoint::tcp('localhost');

        yield 'a negative database' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, database: -1), RedisCode::OptionInvalid];
        yield 'a client name with a space' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, clientName: 'my app'), RedisCode::OptionInvalid];
        yield 'a client name too long' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, clientName: str_repeat('a', 129)), RedisCode::OptionInvalid];
        yield 'a prefix too long' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, prefix: str_repeat('p', 257)), RedisCode::PrefixInvalid];
        yield 'a prefix with a space' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, prefix: 'a b'), RedisCode::PrefixInvalid];
        yield 'a prefix with a line feed' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, prefix: "a\n"), RedisCode::PrefixInvalid];
        yield 'TLS on a socket' => [static fn(): ClientConfig => new ClientConfig(endpoint: Endpoint::unix('/run/redis.sock'), tls: new TlsOptions(enabled: true)), RedisCode::OptionsConflict];
        yield 'TLS on a Sentinel\'s socket' => [
            static fn(): ClientConfig => new ClientConfig(endpoint: new SentinelService('cache', [Endpoint::tcp('s1', 26379), Endpoint::unix('/run/sentinel.sock')]), tls: new TlsOptions(enabled: true)),
            RedisCode::OptionsConflict,
        ];
        yield 'TLS on a seed\'s socket' => [
            static fn(): ClientConfig => new ClientConfig(endpoint: new ClusterSeeds([Endpoint::tcp('h', 7000), Endpoint::unix('/run/redis.sock')]), tls: new TlsOptions(enabled: true)),
            RedisCode::OptionsConflict,
        ];
        yield 'a zone with a line feed' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, zone: "zone-a\n"), RedisCode::OptionInvalid];
        yield 'a node of a zone without a port' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, nodeZones: ['10.0.0.1' => 'zone-a']), RedisCode::OptionInvalid];
        yield 'a node of a zone with a port out of range' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, nodeZones: ['10.0.0.1:70000' => 'zone-a']), RedisCode::OptionInvalid];
        yield 'a node of a zone in brackets it does not take' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, nodeZones: ['[10.0.0.1]:7000' => 'zone-a']), RedisCode::OptionInvalid];
        yield 'a node of a zone with a line feed' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, nodeZones: ["10.0.0.1:7000\n" => 'zone-a']), RedisCode::OptionInvalid];
        yield 'a node without a zone' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, nodeZones: ['10.0.0.1:7000' => 'zone-a', '10.0.0.2:7000' => '']), RedisCode::OptionInvalid];
        yield 'a node\'s zone with a delete' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, nodeZones: ['10.0.0.1:7000' => "zone-a\x7F"]), RedisCode::OptionInvalid];
        yield 'the same zone, without the client\'s' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, readPreference: ReadPreference::PreferSameZone), RedisCode::OptionsConflict];
        yield 'only the same zone, without the client\'s' => [
            static fn(): ClientConfig => new ClientConfig(endpoint: new ClusterSeeds([Endpoint::tcp('h', 7000)]), readPreference: ReadPreference::SameZoneOnly),
            RedisCode::OptionsConflict,
        ];
        yield 'replicas of one node' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, readPreference: ReadPreference::Replica), RedisCode::OptionsConflict];
        yield 'replicas of a socket' => [static fn(): ClientConfig => new ClientConfig(endpoint: Endpoint::unix('/run/redis.sock'), readPreference: ReadPreference::Replica), RedisCode::OptionsConflict];
        yield 'only one zone of one node' => [static fn(): ClientConfig => new ClientConfig(endpoint: $endpoint, readPreference: ReadPreference::SameZoneOnly, zone: 'zone-a'), RedisCode::OptionsConflict];
        yield 'a cluster without seeds' => [static fn(): ClusterSeeds => new ClusterSeeds([]), RedisCode::OptionInvalid];
        yield 'an empty service name' => [static fn(): SentinelService => new SentinelService('', [Endpoint::tcp('s1', 26379)]), RedisCode::OptionInvalid];
        yield 'a service name with a line feed' => [static fn(): SentinelService => new SentinelService("cache\n", [Endpoint::tcp('s1', 26379)]), RedisCode::OptionInvalid];
        yield 'a service name with a delete' => [static fn(): SentinelService => new SentinelService("cache\x7F", [Endpoint::tcp('s1', 26379)]), RedisCode::OptionInvalid];
        yield 'a service without Sentinels' => [static fn(): SentinelService => new SentinelService('cache', []), RedisCode::OptionInvalid];
        yield 'a zero connect budget' => [static fn(): Timeouts => new Timeouts(connectMs: 0), RedisCode::OptionInvalid];
        yield 'a read budget beyond a day' => [static fn(): Timeouts => new Timeouts(readMs: 86_400_001), RedisCode::OptionInvalid];
        yield 'a zero operation budget' => [static fn(): Timeouts => new Timeouts(operationMs: 0), RedisCode::OptionInvalid];
        yield 'TLS 1.1' => [static fn(): TlsOptions => new TlsOptions(enabled: true, minimumVersion: '1.1'), RedisCode::OptionInvalid];
        yield 'a key without its certificate' => [static fn(): TlsOptions => new TlsOptions(enabled: true, keyFile: '/k.pem'), RedisCode::OptionsConflict];
        yield 'files while TLS is off' => [static fn(): TlsOptions => new TlsOptions(caFile: '/ca.pem'), RedisCode::OptionsConflict];
        yield 'a server name while TLS is off' => [static fn(): TlsOptions => new TlsOptions(serverName: 'cache'), RedisCode::OptionsConflict];
        yield 'a certificate while TLS is off' => [static fn(): TlsOptions => new TlsOptions(certFile: '/c.pem'), RedisCode::OptionsConflict];
        yield 'a key and its certificate while TLS is off' => [static fn(): TlsOptions => new TlsOptions(certFile: '/c.pem', keyFile: '/k.pem'), RedisCode::OptionsConflict];
    }

    /** @param \Closure(): mixed $build */
    #[Test]
    #[DataProvider('refusedOptions')]
    public function refusesAnOptionOutOfRange(\Closure $build, RedisCode $code): void
    {
        try {
            $build();
            self::fail('accepted');
        } catch (RedisException $error) {
            self::assertSame($code, $error->errorCode);
        }
    }

    /** Each budget is checked at its own line, and the message names the one that failed. */
    #[Test]
    #[TestWith(['connectMs', 0])]
    #[TestWith(['connectMs', 86_400_001])]
    #[TestWith(['readMs', 0])]
    #[TestWith(['readMs', 86_400_001])]
    #[TestWith(['operationMs', 0])]
    #[TestWith(['operationMs', 86_400_001])]
    public function namesTheBudgetOutsideItsRange(string $budget, int $milliseconds): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('[RD_4603] The time budget "' . $budget . '" is a whole number of milliseconds from 1 to 86400000.');

        new Timeouts(...[$budget => $milliseconds]);
    }

    #[Test]
    public function saysWhyAPrefixIsRefusedWithoutPrintingIt(): void
    {
        self::assertSame('[RD_4606] A key prefix has at most 256 bytes.', self::refusal(str_repeat('p', 257)));
        self::assertSame('[RD_4606] A key prefix holds no whitespace and no control character.', self::refusal("tenant\x01"));
        self::assertSame('[RD_4606] A key prefix holds no whitespace and no control character.', self::refusal('ten ant'));
        self::assertStringNotContainsString('tenant', self::refusal("tenant\x01"));
    }

    /** A preference that falls back to the primary is right for any topology; one that never does needs replicas to find. */
    #[Test]
    public function takesAReadPreferenceTheEndpointCanServe(): void
    {
        $node = Endpoint::tcp('localhost');
        $cluster = new ClusterSeeds([Endpoint::tcp('10.0.0.1', 7000)]);
        $service = new SentinelService('cache', [Endpoint::tcp('s1', 26379)]);

        self::assertSame(ReadPreference::PreferReplica, new ClientConfig(endpoint: $node, readPreference: ReadPreference::PreferReplica)->readPreference);
        self::assertSame(ReadPreference::PreferSameZone, new ClientConfig(endpoint: $node, readPreference: ReadPreference::PreferSameZone, zone: 'zone-a')->readPreference);
        self::assertSame('zone-a', new ClientConfig(endpoint: $node, zone: 'zone-a')->zone, 'a zone alone changes nothing');

        foreach ([$cluster, $service] as $endpoint) {
            foreach (ReadPreference::cases() as $preference) {
                self::assertSame($preference, new ClientConfig(endpoint: $endpoint, readPreference: $preference, zone: 'zona única 1')->readPreference);
            }
        }

        $zones = ['10.0.0.1:7000' => 'zone-a', '[::1]:7001' => 'zone-b', 'cache-3.internal:7002' => '3'];
        self::assertSame($zones, new ClientConfig(endpoint: $cluster, nodeZones: $zones)->nodeZones);
    }

    /** The preference of some calls, on a copy that keeps every other option and passes the same checks. */
    #[Test]
    public function takesAnotherReadPreference(): void
    {
        $config = self::sentinelConfig();
        $reading = $config->withReadPreference(ReadPreference::SameZoneOnly);

        self::assertSame(ReadPreference::SameZoneOnly, $reading->readPreference);
        self::assertSame(ReadPreference::PreferReplica, $config->readPreference);
        self::assertSame(['readPreference' => 'SameZoneOnly'] + $config->__debugInfo(), ['readPreference' => 'SameZoneOnly'] + $reading->__debugInfo());

        $this->expectExceptionMessage('[RD_4604] A client of one node has no replicas to find: name a Sentinel service or a cluster, or prefer replicas instead of requiring them.');
        new ClientConfig(endpoint: Endpoint::tcp('h'))->withReadPreference(ReadPreference::Replica);
    }

    #[Test]
    public function saysThatAPreferenceByZoneNeedsTheClientsZone(): void
    {
        $this->expectExceptionMessage('[RD_4604] A read preference by zone compares each node\'s zone with the client\'s: set the option zone too.');

        self::sentinelConfig(zone: '')->withReadPreference(ReadPreference::PreferSameZone);
    }

    private static function sentinelConfig(string $zone = 'zone-a'): ClientConfig
    {
        return new ClientConfig(
            endpoint: new SentinelService('cache', [Endpoint::tcp('s1', 26379)]),
            database: 4,
            credentials: new Credentials('app', 'hunter2'),
            protocol: Protocol::Resp3,
            clientName: 'worker',
            timeouts: new Timeouts(connectMs: 800, readMs: 700, operationMs: 9_000),
            retry: new DefaultRetryPolicy(attempts: 5),
            readPreference: ReadPreference::PreferReplica,
            zone: $zone,
            nodeZones: ['10.0.0.5:6380' => 'zone-a'],
            tls: new TlsOptions(enabled: true),
            persistent: true,
            prefix: 'app:',
            limits: new ParserLimits(depth: 9),
        );
    }

    private static function refusal(string $prefix): string
    {
        try {
            new ClientConfig(endpoint: Endpoint::tcp('h'), prefix: $prefix);
        } catch (RedisException $error) {
            return $error->getMessage();
        }

        self::fail('accepted');
    }

    #[Test]
    public function buildsTheTlsContextOfAConnection(): void
    {
        $verified = (new TlsOptions(enabled: true, caFile: '/ca.pem'))->contextOptions('cache.internal');
        $mutual = (new TlsOptions(enabled: true, certFile: '/c.pem', keyFile: '/k.pem', minimumVersion: '1.3', serverName: 'sni.internal'))
            ->contextOptions('10.0.0.5');

        self::assertTrue($verified['verify_peer']);
        self::assertTrue($verified['verify_peer_name']);
        self::assertFalse($verified['allow_self_signed']);
        self::assertTrue($verified['SNI_enabled']);
        self::assertSame('cache.internal', $verified['peer_name']);
        self::assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $verified['crypto_method']);
        self::assertSame('/ca.pem', $verified['cafile']);
        self::assertArrayNotHasKey('local_cert', $verified);

        self::assertTrue($mutual['verify_peer']);
        self::assertTrue($mutual['verify_peer_name']);
        self::assertSame('sni.internal', $mutual['peer_name']);
        self::assertSame(STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $mutual['crypto_method']);
        self::assertSame(['/c.pem', '/k.pem'], [$mutual['local_cert'], $mutual['local_pk']]);
        self::assertArrayNotHasKey('cafile', $mutual);
    }

    #[Test]
    #[Group('fail-closed')]
    #[TestWith([true])]
    #[TestWith([false])]
    public function refusesToDisableTlsVerification(bool $enabled): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('[RD_4603] TLS peer and host name verification cannot be disabled.');

        new TlsOptions(enabled: $enabled, verify: false);
    }

    #[Test]
    public function takesASentinelServiceAsItsEndpoint(): void
    {
        $service = new SentinelService(
            name: 'cache main',
            sentinels: [Endpoint::tcp('s1', 26379), Endpoint::tcp('::1', 26380), Endpoint::unix('/run/sentinel.sock')],
            credentials: new Credentials('watcher', 'sentinel-secret'),
        );
        $config = new ClientConfig(endpoint: $service, database: 3, credentials: new Credentials('app', 'hunter2'));
        $printed = print_r($config, true);

        self::assertSame($service, $config->endpoint);
        self::assertSame('s1:26379,[::1]:26380,/run/sentinel.sock/cache main', $service->label());
        self::assertStringContainsString('cache main', $printed);
        self::assertStringContainsString('[::1]:26380', $printed);
        self::assertStringContainsString('watcher', $printed);
        self::assertStringNotContainsString('sentinel-secret', $printed);
        self::assertStringNotContainsString('hunter2', $printed);
        self::assertSame('ä-cache', new SentinelService('ä-cache', [Endpoint::tcp('s1', 26379)])->name, 'any byte but a control character');
        self::assertNotSame($config->reuseKey(), new ClientConfig(endpoint: Endpoint::tcp('s1', 26379), database: 3)->reuseKey());
    }

    /** The connection to the node the Sentinels named keeps every option of the client's configuration. */
    #[Test]
    public function aimsTheSameOptionsAtTheNodeASentinelNamed(): void
    {
        $config = self::sentinelConfig();
        $node = $config->atNode(Endpoint::tcp('10.0.0.5', 6380));

        self::assertSame('10.0.0.5:6380', $node->endpoint instanceof Endpoint ? $node->endpoint->label() : 'a service');
        self::assertSame(
            [$config->database, $config->credentials, $config->protocol, $config->clientName, $config->timeouts, $config->retry, $config->tls, $config->persistent, $config->prefix, $config->limits],
            [$node->database, $node->credentials, $node->protocol, $node->clientName, $node->timeouts, $node->retry, $node->tls, $node->persistent, $node->prefix, $node->limits],
        );
        self::assertSame([ReadPreference::Primary, '', []], [$node->readPreference, $node->zone, $node->nodeZones], 'the router chose the node already');
    }

    /** SPEC-001 §7.2: a Sentinel gets 250 ms to connect, its own credentials, database 0, and nothing that is the primary's. */
    #[Test]
    public function asksASentinelWithItsOwnCredentialsAndAShortConnectBudget(): void
    {
        $config = self::sentinelConfig();
        $sentinel = $config->atSentinel(Endpoint::tcp('s2', 26379), new Credentials('watcher', 'sentinel-secret'));

        self::assertSame('s2:26379', $sentinel->endpoint instanceof Endpoint ? $sentinel->endpoint->label() : 'a service');
        self::assertSame('watcher', $sentinel->credentials?->username);
        self::assertSame(0, $sentinel->database);
        self::assertSame([250, 500, 9_000], [$sentinel->timeouts->connectMs, $sentinel->timeouts->readMs, $sentinel->timeouts->operationMs]);
        self::assertFalse($sentinel->persistent);
        self::assertSame('', $sentinel->prefix);
        self::assertSame([ReadPreference::Primary, '', []], [$sentinel->readPreference, $sentinel->zone, $sentinel->nodeZones]);
        self::assertSame([$config->protocol, $config->clientName, $config->retry, $config->tls, $config->limits], [$sentinel->protocol, $sentinel->clientName, $sentinel->retry, $sentinel->tls, $sentinel->limits]);
        self::assertNull($config->atSentinel(Endpoint::tcp('s2', 26379), null)->credentials);
        $short = new ClientConfig(endpoint: Endpoint::tcp('h'), timeouts: new Timeouts(connectMs: 100, readMs: 200))->atSentinel(Endpoint::tcp('s2', 26379), null)->timeouts;
        self::assertSame([100, 200], [$short->connectMs, $short->readMs], 'a shorter budget stays');
    }

    #[Test]
    public function printsTheConfigurationWithoutTheSecret(): void
    {
        $config = new ClientConfig(endpoint: Endpoint::tcp('h', 6380), credentials: new Credentials(username: 'app', secret: 'hunter2'));
        $printed = print_r($config, true);

        self::assertStringContainsString('h:6380', $printed);
        self::assertStringContainsString('app', $printed);
        self::assertStringContainsString('Auto', $printed);
        self::assertStringNotContainsString('hunter2', $printed);
    }

    /**
     * Scenario S09: configurations for other users, databases or names never
     * share a persistent socket; the secret is never part of the key.
     */
    #[Test]
    public function keysAPersistentSocketByWhatDecidesItsStateNeverByTheSecret(): void
    {
        $node = Endpoint::tcp('h', 6380);
        $user = new Credentials('app', 'one');
        $key = new ClientConfig(endpoint: $node, credentials: $user)->reuseKey();

        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $key);
        self::assertSame($key, new ClientConfig(endpoint: $node, credentials: new Credentials('app', 'two'))->reuseKey(), 'not the secret');
        self::assertSame($key, new ClientConfig(endpoint: $node, credentials: $user, timeouts: new Timeouts(readMs: 9), prefix: 'p:')->reuseKey(), 'not what the client keeps to itself');

        $others = [
            'node' => new ClientConfig(endpoint: Endpoint::tcp('h', 6381), credentials: $user),
            'user' => new ClientConfig(endpoint: $node, credentials: new Credentials('ops', 'one')),
            'no user' => new ClientConfig(endpoint: $node),
            'database' => new ClientConfig(endpoint: $node, database: 1, credentials: $user),
            'protocol' => new ClientConfig(endpoint: $node, credentials: $user, protocol: Protocol::Resp2),
            'client name' => new ClientConfig(endpoint: $node, credentials: $user, clientName: 'worker'),
            'TLS' => new ClientConfig(endpoint: $node, credentials: $user, tls: new TlsOptions(enabled: true)),
        ];
        foreach ($others as $name => $config) {
            self::assertNotSame($key, $config->reuseKey(), $name);
        }

        $tls = new ClientConfig(endpoint: $node, tls: new TlsOptions(enabled: true))->reuseKey();
        $settings = [
            'authority' => new TlsOptions(enabled: true, caFile: '/ca.pem'),
            'certificate' => new TlsOptions(enabled: true, certFile: '/client.pem'),
            'key' => new TlsOptions(enabled: true, certFile: '/client.pem', keyFile: '/client.key'),
            'version' => new TlsOptions(enabled: true, minimumVersion: '1.3'),
            'server name' => new TlsOptions(enabled: true, serverName: 'cache.internal'),
        ];
        foreach ($settings as $name => $options) {
            self::assertNotSame($tls, new ClientConfig(endpoint: $node, tls: $options)->reuseKey(), $name);
        }

        self::assertNotSame(
            new ClientConfig(endpoint: $node, tls: new TlsOptions(enabled: true, caFile: '/a/b'))->reuseKey(),
            new ClientConfig(endpoint: $node, tls: new TlsOptions(enabled: true, caFile: '/a', certFile: '/b'))->reuseKey(),
            'fields never run into each other',
        );
    }

    #[Test]
    public function dumpsEveryOptionByName(): void
    {
        $timeouts = new Timeouts();
        $tls = new TlsOptions();
        $limits = new ParserLimits();
        $retry = new DefaultRetryPolicy(attempts: 5);
        $credentials = new Credentials(username: 'app', secret: 'hunter2');
        $config = new ClientConfig(
            endpoint: Endpoint::tcp('h', 6380),
            database: 3,
            credentials: $credentials,
            protocol: Protocol::Resp3,
            clientName: 'billing',
            timeouts: $timeouts,
            retry: $retry,
            readPreference: ReadPreference::PreferSameZone,
            zone: 'zone-a',
            nodeZones: ['h:6380' => 'zone-b'],
            tls: $tls,
            persistent: true,
            prefix: 'app:',
            limits: $limits,
        );

        self::assertSame(
            [
                'endpoint' => 'h:6380', 'database' => 3, 'credentials' => $credentials, 'protocol' => 'Resp3', 'clientName' => 'billing',
                'timeouts' => $timeouts, 'retry' => $retry, 'readPreference' => 'PreferSameZone', 'zone' => 'zone-a', 'nodeZones' => ['h:6380' => 'zone-b'],
                'tls' => $tls, 'persistent' => true, 'prefix' => 'app:', 'limits' => $limits,
            ],
            $config->__debugInfo(),
        );
    }
}
