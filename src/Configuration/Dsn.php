<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Redis\Exception\MalformedDsnException;
use KaririCode\Redis\Exception\UnknownParameterException;
use KaririCode\Redis\Exception\UnsupportedSchemeException;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Endpoint;

/**
 * A connection string read strictly (ADR-016): `redis://` and `rediss://`
 * for a node, `unix://` for a socket, with percent-encoded credentials, the
 * database in the path (or the `db` parameter of a socket) and a closed list
 * of query parameters. Anything outside the grammar is an error, never a
 * silent default: a misspelled `read_timeout` must not leave 2 seconds in
 * place unnoticed.
 *
 * Preconditions: the scheme is lower case; userinfo and parameter values
 * are percent-encoded; a node DSN names one host (IPv6 in brackets, port
 * 6379 by default). This version reads the node and socket forms; the
 * Sentinel and cluster forms of SPEC-001 §10.2, and the parameters of their
 * milestones, are refused until those topologies exist.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none. The password never appears in messages or in a dump
 * of the object (`***`).
 *
 * Example: the secret comes from the secret store, percent-encoded, never
 * from the code (Spec §20.3):
 *     $dsn = Dsn::parse('rediss://app:' . rawurlencode($secret) . '@cache.internal:6380/2?read_timeout=500');
 *     $dsn->endpoint->label();           // 'cache.internal:6380'
 *     $dsn->credentials?->secret;        // $secret, decoded
 *     $dsn->parameters['read_timeout'];  // '500'
 *
 * References: ADR-016; SPEC-001 §10.2, §10.3, §10.4; RFC 3986.
 *
 * @api
 */
final readonly class Dsn
{
    private const array SCHEMES = ['redis', 'rediss', 'unix'];

    /** The parameters of SPEC-001 §10.3 this version reads. */
    private const array PARAMETERS = [
        'protocol', 'client_name', 'connect_timeout', 'read_timeout', 'operation_deadline', 'persistent', 'db',
        'tls_ca_file', 'tls_cert_file', 'tls_key_file', 'tls_min_version', 'tls_verify',
    ];

    /** The parameters of SPEC-001 §10.3 whose features arrive in later milestones. */
    private const array LATER = ['read_preference', 'zone', 'sentinel_username', 'sentinel_password', 'profile'];

    /** @param array<string, string> $parameters */
    private function __construct(
        public Endpoint $endpoint,
        public ?Credentials $credentials,
        public int $database,
        public bool $tls,
        public array $parameters,
    ) {}

    /**
     * @throws MalformedDsnException when the DSN does not follow the grammar
     * @throws UnsupportedSchemeException when the scheme is not redis, rediss or unix
     * @throws UnknownParameterException when a parameter is outside SPEC-001 §10.3
     */
    public static function parse(#[\SensitiveParameter] string $dsn): self
    {
        if (preg_match(pattern: '/\A([A-Za-z][A-Za-z0-9+.-]*):\/\/([^#]*)\z/', subject: $dsn, matches: $parts) !== 1) {
            throw MalformedDsnException::withoutScheme();
        }

        [, $scheme, $rest] = $parts;
        if (!in_array(needle: $scheme, haystack: self::SCHEMES, strict: true)) {
            throw UnsupportedSchemeException::notSupported();
        }

        [$location, $query] = self::split(text: $rest, separator: '?');
        $parameters = self::parameters($query);

        return $scheme === 'unix'
            ? self::socket($location, $parameters)
            : self::node(location: $location, parameters: $parameters, tls: $scheme === 'rediss');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'endpoint' => $this->endpoint->label(),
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
        $pattern = '/\A(\[[0-9A-Fa-f:.]+\]|[^\/:\[\]@,]+)(?::([0-9]{1,5}))?(?:\/([0-9]{0,9}))?\z/';
        if (preg_match(pattern: $pattern, subject: $address, matches: $match) !== 1) {
            throw MalformedDsnException::nodeAddress();
        }

        $host = trim($match[1], '[]');
        $port = ($match[2] ?? '') === '' ? 6379 : (int) $match[2];
        $database = ($match[3] ?? '') === '' ? 0 : (int) $match[3];

        return new self(
            endpoint: Endpoint::tcp(host: $host, port: $port),
            credentials: self::credentials($userinfo),
            database: $database,
            tls: $tls,
            parameters: $parameters,
        );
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
