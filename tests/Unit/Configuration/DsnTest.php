<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Configuration;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Configuration\Dsn;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\Tests\Support\TracingJit;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The DSN grammar of SPEC-001 §10.2 and the closed parameter list of §10.3,
 * read strictly: anything outside them is an error with its own code, and
 * no message repeats the DSN or its password (ADR-016).
 */
#[CoversClass(Dsn::class)]
#[CoversClass(ClientConfig::class)]
final class DsnTest extends TestCase
{
    /** A test secret: the DSNs are built from it, so no credential is written in a URL (secret scan, Spec §24.3). */
    private const string SECRET = 's3cr@t:1';

    #[Test]
    public function readsANodeWithCredentialsDatabaseAndParameters(): void
    {
        $dsn = Dsn::parse('redis://app:' . rawurlencode(self::SECRET) . '@cache.internal:6380/2?read_timeout=500&client_name=billing');

        self::assertSame('cache.internal:6380', $dsn->endpoint->label());
        self::assertSame('app', $dsn->credentials?->username);
        self::assertSame(self::SECRET, $dsn->credentials->secret);
        self::assertSame(2, $dsn->database);
        self::assertFalse($dsn->tls);
        self::assertSame(['read_timeout' => '500', 'client_name' => 'billing'], $dsn->parameters);
    }

    #[Test]
    public function appliesTheDefaultsOfTheGrammar(): void
    {
        $dsn = Dsn::parse('redis://localhost');

        self::assertSame('tcp://localhost:6379', self::nodeOf($dsn)->address());
        self::assertNull($dsn->credentials);
        self::assertSame(0, $dsn->database);
        self::assertSame([], $dsn->parameters);
        self::assertSame(0, Dsn::parse('redis://localhost/')->database);
    }

    #[Test]
    public function readsAPasswordOnlyUserinfoAsTheDefaultUser(): void
    {
        self::assertSame('default', Dsn::parse('redis://:secret@h')->credentials?->username);
        self::assertSame('secret', Dsn::parse('redis://:secret@h')->credentials->secret);
        self::assertSame(['user', ''], [Dsn::parse('redis://user@h')->credentials?->username, Dsn::parse('redis://user@h')->credentials?->secret]);
    }

    #[Test]
    public function readsBracketedIpv6AndTls(): void
    {
        $dsn = Dsn::parse('rediss://[::1]:6390');

        self::assertSame('::1', self::nodeOf($dsn)->host);
        self::assertSame('tcp://[::1]:6390', self::nodeOf($dsn)->address());
        self::assertTrue($dsn->tls);
    }

    #[Test]
    public function readsASocketWithItsDatabaseParameter(): void
    {
        $plain = Dsn::parse('unix:///run/redis.sock?db=3');
        $withUser = Dsn::parse('unix://u:p@/run/redis%20cache.sock');

        self::assertSame('unix:///run/redis.sock', self::nodeOf($plain)->address());
        self::assertSame(3, $plain->database);
        self::assertSame([], $plain->parameters);
        self::assertSame('/run/redis cache.sock', self::nodeOf($withUser)->path);
        self::assertSame(['u', 'p'], [$withUser->credentials?->username, $withUser->credentials?->secret]);
        self::assertFalse($withUser->tls);
        self::assertSame(0, $withUser->database);
    }

    #[Test]
    public function readsTheSentinelsAndTheServiceOfASentinelDsn(): void
    {
        $dsn = Dsn::parse('rediss+sentinel://app:' . rawurlencode(self::SECRET) . '@10.0.0.1,s2.internal:26380,[::1]/cache%20main/3?read_timeout=500');
        $service = self::serviceOf($dsn);

        self::assertSame('cache main', $service->name);
        self::assertSame(['10.0.0.1:26379', 's2.internal:26380', '[::1]:26379'], array_map(static fn(Endpoint $sentinel): string => $sentinel->label(), $service->sentinels));
        self::assertNull($service->credentials);
        self::assertSame(['app', self::SECRET], [$dsn->credentials?->username, $dsn->credentials?->secret], 'the userinfo is the primary\'s');
        self::assertSame(3, $dsn->database);
        self::assertTrue($dsn->tls);
        self::assertSame(['read_timeout' => '500'], $dsn->parameters);

        $plain = Dsn::parse('redis+sentinel://s1/cache');
        self::assertSame([0, false, null], [$plain->database, $plain->tls, $plain->credentials]);
        self::assertSame('s1:26379/cache', self::serviceOf($plain)->label());
    }

    #[Test]
    public function readsTheSeedsOfAClusterDsn(): void
    {
        $dsn = Dsn::parse('rediss+cluster://app:' . rawurlencode(self::SECRET) . '@10.0.0.1:7000,cache-2.internal,[::1]:7002?read_timeout=500');
        $seeds = $dsn->endpoint;

        self::assertInstanceOf(ClusterSeeds::class, $seeds);
        self::assertSame(['10.0.0.1:7000', 'cache-2.internal:6379', '[::1]:7002'], array_map(static fn(Endpoint $seed): string => $seed->label(), $seeds->seeds));
        self::assertSame(['app', self::SECRET], [$dsn->credentials?->username, $dsn->credentials?->secret]);
        self::assertSame([0, true, ['read_timeout' => '500']], [$dsn->database, $dsn->tls, $dsn->parameters]);
        self::assertFalse(Dsn::parse('redis+cluster://h')->tls);
    }

    /**
     * Before PHP 8.4.29 and 8.5.14 the JIT lost what `preg_match()` had found
     * once it had compiled the method (php-src GH-25359): a valid DSN was then
     * refused, for its scheme or for the host of a seed.
     */
    #[Test]
    #[TestWith(['redis://%s:6380/2'])]
    #[TestWith(['redis+cluster://%s:7000'])]
    public function readsEveryHostInAWorkerWithTheTracingJit(string $dsn): void
    {
        $script = strtr(<<<'PHP'
            for ($i = 0; $i < 300; ++$i) {
                $host = "cache{$i}.example";
                if (!str_contains(print_r(KaririCode\Redis\Configuration\Dsn::parse(sprintf('{dsn}', $host)), true), $host)) {
                    exit("the host of DSN {$i} is lost");
                }
            }
            echo 'every host is read';
            PHP, ['{dsn}' => $dsn]);

        self::assertSame('every host is read', TracingJit::output($script));
    }

    /** The Sentinels' credentials come from their own parameters, which the parameters then leave out. */
    #[Test]
    public function takesTheSentinelsCredentialsFromTheirParameters(): void
    {
        $both = Dsn::parse('redis+sentinel://s1/cache?sentinel_username=watcher&sentinel_password=' . rawurlencode(self::SECRET) . '&client_name=billing');
        $passwordOnly = Dsn::parse('redis+sentinel://s1/cache?sentinel_password=one');
        $userOnly = Dsn::parse('redis+sentinel://s1/cache?sentinel_username=watcher');

        self::assertSame(['watcher', self::SECRET], [self::serviceOf($both)->credentials?->username, self::serviceOf($both)->credentials?->secret]);
        self::assertSame(['client_name' => 'billing'], $both->parameters);
        self::assertSame(['default', 'one'], [self::serviceOf($passwordOnly)->credentials?->username, self::serviceOf($passwordOnly)->credentials?->secret]);
        self::assertSame(['watcher', ''], [self::serviceOf($userOnly)->credentials?->username, self::serviceOf($userOnly)->credentials?->secret]);
        self::assertStringNotContainsString(self::SECRET, print_r($both, true));
        self::assertStringNotContainsString(self::SECRET, print_r(ClientConfig::fromDsn('redis+sentinel://s1/cache?sentinel_password=' . rawurlencode(self::SECRET)), true));
    }

    #[Test]
    public function decodesParameterNamesAndValues(): void
    {
        self::assertSame(['client_name' => 'a b'], Dsn::parse('redis://h?client%5Fname=a%20b')->parameters);
    }

    /** @return iterable<string, array{string, RedisCode}> */
    public static function refusedStrings(): iterable
    {
        yield 'no scheme' => ['localhost:6379', RedisCode::DsnMalformed];
        yield 'a fragment' => ['redis://h#x', RedisCode::DsnMalformed];
        yield 'upper-case scheme' => ['REDIS://h', RedisCode::DsnSchemeUnsupported];
        yield 'another scheme' => ['http://h', RedisCode::DsnSchemeUnsupported];
        yield 'a cluster DSN with a path' => ['redis+cluster://a,b/0', RedisCode::DsnMalformed];
        yield 'a cluster DSN with an empty seed' => ['redis+cluster://a,,b', RedisCode::DsnMalformed];
        yield 'db on a cluster DSN' => ['redis+cluster://a?db=1', RedisCode::DsnMalformed];
        yield 'a seed port out of range' => ['redis+cluster://a:70000', RedisCode::OptionInvalid];
        yield 'Sentinel credentials on a cluster' => ['redis+cluster://a?sentinel_username=w', RedisCode::DsnMalformed];
        yield 'a Sentinel DSN without a service' => ['redis+sentinel://s1,s2', RedisCode::DsnMalformed];
        yield 'a Sentinel DSN with an empty service' => ['redis+sentinel://s1//1', RedisCode::DsnMalformed];
        yield 'a Sentinel DSN with an empty Sentinel' => ['redis+sentinel://s1,,s2/cache', RedisCode::DsnMalformed];
        yield 'a Sentinel DSN with a path that is not a number' => ['redis+sentinel://s1/cache/x', RedisCode::DsnMalformed];
        yield 'a Sentinel DSN with a trailing slash' => ['redis+sentinel://s1/cache/', RedisCode::DsnMalformed];
        yield 'a Sentinel port out of range' => ['redis+sentinel://s1:70000/cache', RedisCode::OptionInvalid];
        yield 'a service name with a line feed' => ['redis+sentinel://s1/cache%0A', RedisCode::OptionInvalid];
        yield 'db on a Sentinel DSN' => ['redis+sentinel://s1/cache?db=1', RedisCode::DsnMalformed];
        yield 'Sentinel credentials on a node' => ['redis://h?sentinel_username=watcher', RedisCode::DsnMalformed];
        yield 'a Sentinel password on a socket' => ['unix:///run/redis.sock?sentinel_password=x', RedisCode::DsnMalformed];
        yield 'two hosts' => ['redis://a,b', RedisCode::DsnMalformed];
        yield 'a path that is not a number' => ['redis://h/abc', RedisCode::DsnMalformed];
        yield 'a port that is not a number' => ['redis://h:port', RedisCode::DsnMalformed];
        yield 'a port out of range' => ['redis://h:99999', RedisCode::OptionInvalid];
        yield 'a host with a space' => ['redis://bad host', RedisCode::OptionInvalid];
        yield 'db on a node' => ['redis://h?db=1', RedisCode::DsnMalformed];
        yield 'db that is not a number' => ['unix:///s?db=x', RedisCode::DsnMalformed];
        yield 'a relative socket' => ['unix://redis.sock', RedisCode::OptionInvalid];
        yield 'an unknown parameter' => ['redis://h?timeout=1', RedisCode::DsnParameterUnknown];
        yield 'a parameter of a later milestone' => ['redis://h?profile=elasticache', RedisCode::DsnParameterUnknown];
        yield 'a repeated parameter' => ['redis://h?read_timeout=1&read_timeout=2', RedisCode::DsnMalformed];
        yield 'a parameter without a value' => ['redis://h?persistent', RedisCode::DsnMalformed];
    }

    #[Test]
    #[DataProvider('refusedStrings')]
    public function refusesWhatTheGrammarDoesNotAllow(string $dsn, RedisCode $code): void
    {
        try {
            Dsn::parse($dsn);
            self::fail('accepted ' . $dsn);
        } catch (RedisException $error) {
            self::assertSame($code, $error->errorCode);
        }
    }

    /** The text states the rule; a parameter or a scheme of the DSN is never repeated (errata E-047). */
    #[Test]
    public function statesTheRuleWithoutRepeatingTheDsn(): void
    {
        self::assertSame('[RD_4602] A DSN parameter is not in the closed list of SPEC-001 §10.3.', self::refusal('redis://h?Bad=1'));
        self::assertSame(
            '[RD_4602] A DSN parameter belongs to a feature of a later milestone (SPEC-001 §18), which this version does not have yet.',
            self::refusal('redis://h?profile=elasticache'),
        );
        self::assertSame(
            '[RD_4601] A DSN scheme is "redis", "rediss", "redis+sentinel", "rediss+sentinel", "redis+cluster", "rediss+cluster" or "unix".',
            self::refusal('mongodb://h'),
        );

        foreach (['redis://h?Bad=1' => 'Bad', 'redis://h?profile=elasticache' => 'elasticache', 'mongodb://h' => 'mongodb', 'Bad://h' => 'Bad'] as $dsn => $part) {
            self::assertStringNotContainsString($part, self::refusal($dsn));
        }
    }

    private static function refusal(string $dsn): string
    {
        try {
            Dsn::parse($dsn);
        } catch (RedisException $error) {
            return $error->getMessage();
        }

        self::fail('accepted ' . $dsn);
    }

    #[Test]
    public function dumpsWhatItReadByName(): void
    {
        $dsn = Dsn::parse('rediss://app:' . self::SECRET . '@h:6380/2?read_timeout=500');

        self::assertSame(
            ['endpoint' => 'h:6380', 'credentials' => $dsn->credentials, 'database' => 2, 'tls' => true, 'parameters' => ['read_timeout' => '500']],
            $dsn->__debugInfo(),
        );
    }

    #[Test]
    #[Group('fail-closed')]
    public function neverRepeatsTheSecret(): void
    {
        $secret = rawurlencode(self::SECRET);
        $dsn = Dsn::parse('redis://app:' . $secret . '@h');
        $config = ClientConfig::fromDsn('redis://app:' . $secret . '@h');

        self::assertStringNotContainsString(self::SECRET, print_r($dsn, true));
        self::assertStringNotContainsString(self::SECRET, print_r($config, true));
        self::assertStringContainsString('***', print_r($dsn, true));

        try {
            ClientConfig::fromDsn('redis://app:' . $secret . '@h:0');
            self::fail('accepted port 0');
        } catch (RedisException $error) {
            self::assertStringNotContainsString(self::SECRET, $error->getMessage());
            self::assertStringNotContainsString($secret, $error->getMessage());
        }
    }

    #[Test]
    public function buildsAConfigurationFromTheParameters(): void
    {
        $config = ClientConfig::fromDsn(
            'rediss://h:6380/4?protocol=3&client_name=billing&connect_timeout=100&read_timeout=200&operation_deadline=900'
            . '&persistent=1&tls_verify=full&tls_min_version=1.3&tls_ca_file=%2Fca.pem&tls_cert_file=%2Fc.pem&tls_key_file=%2Fk.pem',
        );

        self::assertSame(Protocol::Resp3, $config->protocol);
        self::assertSame('billing', $config->clientName);
        self::assertSame([100, 200, 900], [$config->timeouts->connectMs, $config->timeouts->readMs, $config->timeouts->operationMs]);
        self::assertTrue($config->persistent);
        self::assertSame(4, $config->database);
        self::assertTrue($config->tls->enabled);
        self::assertTrue($config->tls->verify);
        self::assertSame(['1.3', '/ca.pem', '/c.pem', '/k.pem'], [$config->tls->minimumVersion, $config->tls->caFile, $config->tls->certFile, $config->tls->keyFile]);
    }

    /** Every read preference has one name in a DSN, and a DSN without one reads from the primary (ADR-013). */
    #[Test]
    public function readsTheReadPreferenceAndTheClientsZone(): void
    {
        $names = [
            'primary' => ReadPreference::Primary, 'prefer_replica' => ReadPreference::PreferReplica, 'replica' => ReadPreference::Replica,
            'prefer_same_zone' => ReadPreference::PreferSameZone, 'same_zone_only' => ReadPreference::SameZoneOnly,
        ];
        self::assertSame(ReadPreference::cases(), array_values($names));

        foreach ($names as $name => $preference) {
            $config = ClientConfig::fromDsn('redis+cluster://h:7000?read_preference=' . $name . '&zone=sa-east-1a');
            self::assertSame([$preference, 'sa-east-1a'], [$config->readPreference, $config->zone]);
        }

        self::assertSame('zona única', ClientConfig::fromDsn('redis+sentinel://s1/cache?zone=' . rawurlencode('zona única'))->zone);
        self::assertSame([ReadPreference::Primary, ''], [ClientConfig::fromDsn('redis+cluster://h')->readPreference, ClientConfig::fromDsn('redis+cluster://h')->zone]);
    }

    #[Test]
    public function keepsTheDefaultsTheDsnLeavesOut(): void
    {
        $config = ClientConfig::fromDsn('redis://h');

        self::assertSame(Protocol::Auto, $config->protocol);
        self::assertSame([1_000, 2_000, 5_000], [$config->timeouts->connectMs, $config->timeouts->readMs, $config->timeouts->operationMs]);
        self::assertFalse($config->persistent);
        self::assertFalse($config->tls->enabled);
        self::assertTrue($config->tls->verify);
        self::assertSame('1.2', $config->tls->minimumVersion);
        self::assertSame(Protocol::Resp2, ClientConfig::fromDsn('redis://h?protocol=2')->protocol);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedValues(): iterable
    {
        yield 'protocol' => ['redis://h?protocol=4'];
        yield 'persistent' => ['redis://h?persistent=yes'];
        yield 'a read preference by its PHP name' => ['redis+cluster://h?read_preference=PreferReplica'];
        yield 'a zone with a line feed' => ['redis+cluster://h?zone=a%0A'];
        yield 'tls_verify' => ['rediss://h?tls_verify=partial'];
        yield 'disabled TLS verification' => ['rediss://h?tls_verify=none'];
        yield 'disabled verification on a non-TLS DSN' => ['redis://h?tls_verify=none'];
        yield 'a zero timeout' => ['redis://h?read_timeout=0'];
        yield 'a negative timeout' => ['redis://h?connect_timeout=-1'];
        yield 'a fractional timeout' => ['redis://h?operation_deadline=1.5'];
        yield 'a timeout beyond a day' => ['redis://h?read_timeout=99999999'];
    }

    #[Test]
    #[DataProvider('refusedValues')]
    #[Group('fail-closed')]
    public function refusesAParameterValueOutOfRange(string $dsn): void
    {
        try {
            ClientConfig::fromDsn($dsn);
            self::fail('accepted ' . $dsn);
        } catch (RedisException $error) {
            self::assertSame(RedisCode::OptionInvalid, $error->errorCode);
        }
    }

    /** The service a Sentinel DSN names. */
    private static function serviceOf(Dsn $dsn): SentinelService
    {
        $endpoint = $dsn->endpoint;
        self::assertInstanceOf(SentinelService::class, $endpoint);

        return $endpoint;
    }

    /** The node a DSN names, which a node or socket DSN always does. */
    private static function nodeOf(Dsn $dsn): Endpoint
    {
        $endpoint = $dsn->endpoint;
        self::assertInstanceOf(Endpoint::class, $endpoint);

        return $endpoint;
    }
}
