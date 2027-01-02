<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\MalformedDsnException;
use KaririCode\Redis\Exception\UnknownParameterException;
use KaririCode\Redis\Exception\UnsupportedSchemeException;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Endpoint;

/**
 * A connection string read strictly (ADR-016): `redis://` and `rediss://`
 * for a node, `redis+sentinel://` and `rediss+sentinel://` for a service
 * Redis Sentinel monitors, `redis+cluster://` and `rediss+cluster://` for a
 * cluster named by its seeds, `unix://` for a socket, with percent-encoded
 * credentials, the database in the path (or the `db` parameter of a
 * socket) and a closed list of query parameters. Anything outside the
 * grammar is an error, never a silent default: a misspelled `read_timeout`
 * must not leave 2 seconds in place unnoticed.
 *
 * Preconditions: the scheme is lower case; userinfo, the service name and
 * parameter values are percent-encoded; a node DSN names one host (IPv6 in
 * brackets, port 6379 by default); a Sentinel DSN names its Sentinels,
 * separated by commas (port 26379 by default), then the service. The
 * userinfo is the primary's; `sentinel_username` and `sentinel_password`
 * are the Sentinels'. A cluster DSN names its seeds (port 6379 by default)
 * and no path. The parameter `profile`, of a later milestone, is refused
 * until profiles exist.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none. The password never appears in messages or in a dump
 * of the object (`***`).
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\Dsn;
 *
 * $sample = 'demo/' . bin2hex(random_bytes(4));
 * $dsn = Dsn::parse('rediss://app:' . rawurlencode($sample) . '@cache.internal:6380/2?read_timeout=500');
 * assert($dsn->endpoint->label() === 'cache.internal:6380');
 * assert($dsn->credentials?->secret === $sample && $dsn->parameters['read_timeout'] === '500');
 * ```
 *
 * References: ADR-016; SPEC-001 §10.2, §10.3, §10.4; RFC 3986.
 *
 * @api
 */
final readonly class Dsn
{
    private const array SCHEMES = ['redis', 'rediss', 'redis+sentinel', 'rediss+sentinel', 'redis+cluster', 'rediss+cluster', 'unix'];

    /** The parameters of SPEC-001 §10.3 this version reads. */
    private const array PARAMETERS = [
        'protocol', 'client_name', 'connect_timeout', 'read_timeout', 'operation_deadline', 'read_preference', 'zone', 'persistent', 'db',
        'tls_ca_file', 'tls_cert_file', 'tls_key_file', 'tls_min_version', 'tls_verify',
        'sentinel_username', 'sentinel_password',
    ];

    /** The parameters of SPEC-001 §10.3 whose features arrive in later milestones. */
    private const array LATER = ['profile'];

    /** The parameters that only a Sentinel DSN takes, which become the service's credentials. */
    private const array SENTINEL_PARAMETERS = ['sentinel_username', 'sentinel_password'];

    /** A host, IPv6 in brackets, and an optional port. */
    private const string HOST_AND_PORT = '(\[[0-9A-Fa-f:.]+\]|[^\/:\[\]@,]+)(?::([0-9]{1,5}))?';

    private const int NODE_PORT = 6379;

    private const int SENTINEL_PORT = 26379;

    /** @param array<string, string> $parameters */
    private function __construct(
        public Endpoint|SentinelService|ClusterSeeds $endpoint,
        public ?Credentials $credentials,
        public int $database,
        public bool $tls,
        public array $parameters,
    ) {}

    /**
     * @throws MalformedDsnException when the DSN does not follow the grammar
     * @throws UnsupportedSchemeException when the scheme is not one of SPEC-001 §10.2
     * @throws UnknownParameterException when a parameter is outside SPEC-001 §10.3
     */
    public static function parse(#[\SensitiveParameter] string $dsn): self
    {
        // The backslash is needed: without it, the tracing JIT of PHP before 8.4.29 and 8.5.14 loses $parts (php-src GH-25359).
        if (\preg_match(pattern: '/\A([A-Za-z][A-Za-z0-9+.-]*):\/\/([^#]*)\z/', subject: $dsn, matches: $parts) !== 1) {
            throw MalformedDsnException::withoutScheme();
        }

        [, $scheme, $rest] = $parts;
        if (!in_array(needle: $scheme, haystack: self::SCHEMES, strict: true)) {
            throw UnsupportedSchemeException::notSupported();
        }

        [$location, $query] = self::split(text: $rest, separator: '?');
        $parameters = self::parameters($query);
        $sentinel = str_ends_with($scheme, '+sentinel');
        if (!$sentinel && array_intersect_key($parameters, array_flip(self::SENTINEL_PARAMETERS)) !== []) {
            throw MalformedDsnException::sentinelCredentialsOutsideSentinel();
        }

        return match (true) {
            $scheme === 'unix' => self::socket($location, $parameters),
            $sentinel => self::service(location: $location, parameters: $parameters, tls: $scheme === 'rediss+sentinel'),
            str_ends_with($scheme, '+cluster') => self::cluster(location: $location, parameters: $parameters, tls: $scheme === 'rediss+cluster'),
            default => self::node(location: $location, parameters: $parameters, tls: $scheme === 'rediss'),
        };
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'endpoint' => $this->endpoint instanceof Endpoint ? $this->endpoint->label() : $this->endpoint,
            'credentials' => $this->credentials,
            'database' => $this->database,
            'tls' => $this->tls,
            'parameters' => $this->parameters,
        ];
    }

    /** @param array<string, string> $parameters */
    private static function node(string $location, array $parameters, bool $tls): self
    {
        if (array_key_exists('db', $parameters)) {
            throw MalformedDsnException::databaseParameterOnNode();
        }

        [$userinfo, $address] = self::userinfo($location);
        if (preg_match(pattern: '/\A' . self::HOST_AND_PORT . '(?:\/([0-9]{0,9}))?\z/', subject: $address, matches: $match) !== 1) {
            throw MalformedDsnException::nodeAddress();
        }

        return new self(
            endpoint: self::endpoint(host: $match[1], port: $match[2] ?? '', defaultPort: self::NODE_PORT),
            credentials: self::credentials($userinfo),
            database: ($match[3] ?? '') === '' ? 0 : (int) $match[3],
            tls: $tls,
            parameters: $parameters,
        );
    }

    /**
     * A Sentinel DSN: `[userinfo@]sentinel[,sentinel...]/service[/db]`,
     * whose parameters `sentinel_username` and `sentinel_password` become
     * the service's credentials.
     *
     * @param array<string, string> $parameters
     */
    private static function service(string $location, array $parameters, bool $tls): self
    {
        if (array_key_exists('db', $parameters)) {
            throw MalformedDsnException::databaseParameterOnNode();
        }

        [$userinfo, $address] = self::userinfo($location);
        $list = self::HOST_AND_PORT . '(?:,' . self::HOST_AND_PORT . ')*';
        if (preg_match(pattern: '/\A(?<sentinels>' . $list . ')\/(?<service>[^\/]+)(?:\/(?<database>[0-9]{1,9}))?\z/', subject: $address, matches: $match) !== 1) {
            throw MalformedDsnException::sentinelAddress();
        }

        return new self(
            endpoint: new SentinelService(
                name: rawurldecode($match['service']),
                sentinels: array_map(static fn(string $sentinel): Endpoint => self::listed(text: $sentinel, defaultPort: self::SENTINEL_PORT), explode(',', $match['sentinels'])),
                credentials: self::sentinelCredentials($parameters),
            ),
            credentials: self::credentials($userinfo),
            database: (int) ($match['database'] ?? 0),
            tls: $tls,
            parameters: array_diff_key($parameters, array_flip(self::SENTINEL_PARAMETERS)),
        );
    }

    /**
     * A cluster DSN: `[userinfo@]seed[,seed...]`, with no path, since a
     * cluster serves database 0.
     *
     * @param array<string, string> $parameters
     */
    private static function cluster(string $location, array $parameters, bool $tls): self
    {
        [$userinfo, $address] = self::userinfo($location);
        if (array_key_exists('db', $parameters) || preg_match(pattern: '/\A' . self::HOST_AND_PORT . '(?:,' . self::HOST_AND_PORT . ')*\z/', subject: $address) !== 1) {
            throw MalformedDsnException::clusterAddress();
        }

        return new self(
            endpoint: new ClusterSeeds(array_map(static fn(string $seed): Endpoint => self::listed(text: $seed, defaultPort: self::NODE_PORT), explode(',', $address))),
            credentials: self::credentials($userinfo),
            database: 0,
            tls: $tls,
            parameters: $parameters,
        );
    }

    /**
     * One endpoint of a DSN's list of Sentinels or seeds, which matched
     * HOST_AND_PORT.
     *
     * @throws InvalidOptionException when the host or the port is not valid
     */
    private static function listed(string $text, int $defaultPort): Endpoint
    {
        // The backslash is needed: without it, the tracing JIT of PHP before 8.4.29 and 8.5.14 loses $part (php-src GH-25359).
        \preg_match(pattern: '/\A' . self::HOST_AND_PORT . '\z/', subject: $text, matches: $part);

        return self::endpoint(host: $part[1] ?? '', port: $part[2] ?? '', defaultPort: $defaultPort);
    }

    /**
     * The Sentinels' credentials from `sentinel_username` and
     * `sentinel_password`: none without either, the user `default` without
     * a name, and an empty secret without a password.
     *
     * @param array<string, string> $parameters
     */
    private static function sentinelCredentials(#[\SensitiveParameter] array $parameters): ?Credentials
    {
        $username = $parameters['sentinel_username'] ?? null;
        $secret = $parameters['sentinel_password'] ?? null;
        if ($username === null && $secret === null) {
            return null;
        }

        return new Credentials(username: $username ?? 'default', secret: $secret ?? '');
    }

    /**
     * The endpoint of a host and a port as a DSN writes them: brackets
     * around an IPv6 address, and no port for the default one.
     *
     * @throws InvalidOptionException when the host or the port is not valid
     */
    private static function endpoint(string $host, string $port, int $defaultPort): Endpoint
    {
        return Endpoint::tcp(host: trim($host, '[]'), port: $port === '' ? $defaultPort : (int) $port);
    }

    /** @param array<string, string> $parameters */
    private static function socket(string $location, array $parameters): self
    {
        [$userinfo, $path] = str_starts_with($location, '/') ? [null, $location] : self::userinfo($location);
        $database = $parameters['db'] ?? '0';
        if (preg_match('/\A[0-9]{1,9}\z/', $database) !== 1) {
            throw MalformedDsnException::databaseNotANumber();
        }

        unset($parameters['db']);

        return new self(
            endpoint: Endpoint::unix(rawurldecode($path)),
            credentials: self::credentials($userinfo),
            database: (int) $database,
            tls: false,
            parameters: $parameters,
        );
    }

    /**
     * Splits `userinfo@rest` at the last `@`, the one that ends the userinfo.
     *
     * @return array{?string, string}
     */
    private static function userinfo(string $location): array
    {
        $at = strrpos($location, '@');

        return $at === false ? [null, $location] : [substr(string: $location, offset: 0, length: $at), substr($location, $at + 1)];
    }

    private static function credentials(#[\SensitiveParameter] ?string $userinfo): ?Credentials
    {
        if ($userinfo === null) {
            return null;
        }

        [$username, $secret] = self::split(text: $userinfo, separator: ':');
        $username = rawurldecode($username);

        return new Credentials(username: $username === '' ? 'default' : $username, secret: rawurldecode($secret));
    }

    /**
     * The text before the first separator and the text after it; the whole
     * text and an empty string when the separator is absent.
     *
     * @return array{string, string}
     */
    private static function split(#[\SensitiveParameter] string $text, string $separator): array
    {
        $at = strpos($text, $separator);

        return $at === false ? [$text, ''] : [substr(string: $text, offset: 0, length: $at), substr($text, $at + 1)];
    }

    /** @return array<string, string> */
    private static function parameters(string $query): array
    {
        $parameters = [];

        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$name, $value] = self::split(text: $pair, separator: '=');
            $name = rawurldecode($name);

            if (in_array(needle: $name, haystack: self::LATER, strict: true)) {
                throw UnknownParameterException::notYetSupported();
            }

            if (!in_array(needle: $name, haystack: self::PARAMETERS, strict: true)) {
                throw UnknownParameterException::notInGrammar();
            }

            if (array_key_exists($name, $parameters) || $value === '') {
                throw MalformedDsnException::parameterRepeatedOrEmpty();
            }

            $parameters[$name] = rawurldecode($value);
        }

        return $parameters;
    }
}
