<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Configuration;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\Dsn;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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

        self::assertSame('tcp://localhost:6379', $dsn->endpoint->address());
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

        self::assertSame('::1', $dsn->endpoint->host);
        self::assertSame('tcp://[::1]:6390', $dsn->endpoint->address());
        self::assertTrue($dsn->tls);
    }

    #[Test]
    public function readsASocketWithItsDatabaseParameter(): void
    {
        $plain = Dsn::parse('unix:///run/redis.sock?db=3');
        $withUser = Dsn::parse('unix://u:p@/run/redis%20cache.sock');

        self::assertSame('unix:///run/redis.sock', $plain->endpoint->address());
        self::assertSame(3, $plain->database);
        self::assertSame([], $plain->parameters);
        self::assertSame('/run/redis cache.sock', $withUser->endpoint->path);
        self::assertSame(['u', 'p'], [$withUser->credentials?->username, $withUser->credentials?->secret]);
        self::assertFalse($withUser->tls);
        self::assertSame(0, $withUser->database);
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
        yield 'sentinel, later' => ['redis+sentinel://a,b/mymaster', RedisCode::DsnSchemeUnsupported];
        yield 'two hosts' => ['redis://a,b', RedisCode::DsnMalformed];
        yield 'a path that is not a number' => ['redis://h/abc', RedisCode::DsnMalformed];
        yield 'a port that is not a number' => ['redis://h:port', RedisCode::DsnMalformed];
        yield 'a port out of range' => ['redis://h:99999', RedisCode::OptionInvalid];
        yield 'a host with a space' => ['redis://bad host', RedisCode::OptionInvalid];
        yield 'db on a node' => ['redis://h?db=1', RedisCode::DsnMalformed];
        yield 'db that is not a number' => ['unix:///s?db=x', RedisCode::DsnMalformed];
        yield 'a relative socket' => ['unix://redis.sock', RedisCode::OptionInvalid];
        yield 'an unknown parameter' => ['redis://h?timeout=1', RedisCode::DsnParameterUnknown];
        yield 'a parameter of a later milestone' => ['redis://h?zone=a', RedisCode::DsnParameterUnknown];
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
            self::refusal('redis://h?zone=1'),
        );
        self::assertSame(
            '[RD_4601] A DSN scheme is "redis", "rediss" or "unix"; the Sentinel and cluster forms arrive with their milestones (SPEC-001 §18).',
            self::refusal('mongodb://h'),
        );

        foreach (['redis://h?Bad=1' => 'Bad', 'redis://h?zone=1' => 'zone', 'mongodb://h' => 'mongodb', 'Bad://h' => 'Bad'] as $dsn => $part) {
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
            . '&persistent=1&tls_verify=none&tls_min_version=1.3&tls_ca_file=%2Fca.pem&tls_cert_file=%2Fc.pem&tls_key_file=%2Fk.pem',
        );

        self::assertSame(Protocol::Resp3, $config->protocol);
        self::assertSame('billing', $config->clientName);
        self::assertSame([100, 200, 900], [$config->timeouts->connectMs, $config->timeouts->readMs, $config->timeouts->operationMs]);
        self::assertTrue($config->persistent);
        self::assertSame(4, $config->database);
        self::assertTrue($config->tls->enabled);
        self::assertFalse($config->tls->verify);
        self::assertSame(['1.3', '/ca.pem', '/c.pem', '/k.pem'], [$config->tls->minimumVersion, $config->tls->caFile, $config->tls->certFile, $config->tls->keyFile]);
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
        yield 'tls_verify' => ['rediss://h?tls_verify=partial'];
        yield 'a zero timeout' => ['redis://h?read_timeout=0'];
        yield 'a negative timeout' => ['redis://h?connect_timeout=-1'];
        yield 'a fractional timeout' => ['redis://h?operation_deadline=1.5'];
        yield 'a timeout beyond a day' => ['redis://h?read_timeout=99999999'];
    }

    #[Test]
    #[DataProvider('refusedValues')]
    public function refusesAParameterValueOutOfRange(string $dsn): void
    {
        try {
            ClientConfig::fromDsn($dsn);
            self::fail('accepted ' . $dsn);
        } catch (RedisException $error) {
            self::assertSame(RedisCode::OptionInvalid, $error->errorCode);
        }
    }
}
