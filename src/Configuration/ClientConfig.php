<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Exception\ConflictingOptionsException;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\InvalidPrefixException;
use KaririCode\Redis\Exception\MalformedDsnException;
use KaririCode\Redis\Exception\UnknownParameterException;
use KaririCode\Redis\Exception\UnsupportedSchemeException;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Endpoint;

/**
 * Everything a client needs to reach a server and talk to it: the
 * endpoint, the database, the credentials, the protocol, the client name,
 * the time budgets, the retry policy, TLS, whether sockets persist across
 * requests, the key prefix and the parser limits. Built in code or from a
 * DSN; a DSN takes the default retry policy (ADR-012).
 *
 * The endpoint is one node; a `SentinelService`, the Sentinels a client
 * asks for the primary of a service before it connects (SPEC-001 §7.2); or
 * `ClusterSeeds`, nodes of a cluster that give the slot map (§7.3). Every
 * other option applies to each node the client reaches; the Sentinels take
 * their own credentials, from the service.
 *
 * Preconditions: the database is at least 0; a client name is 1 to 128
 * printable ASCII characters without spaces (what `CLIENT SETNAME`
 * accepts); a prefix is 1 to 256 bytes without whitespace or control
 * characters (RD_4606); a Unix socket, a node's or a Sentinel's, does not
 * take TLS (RD_4604).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none. The secret of the credentials prints as `***`.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Configuration\ClusterSeeds;
 * use KaririCode\Redis\Configuration\Timeouts;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $config = ClientConfig::fromDsn('redis://localhost:6379/1?client_name=billing');
 * assert($config->endpoint instanceof Endpoint && $config->database === 1);
 * assert($config->clientName === 'billing');
 * $custom = new ClientConfig(endpoint: Endpoint::tcp('localhost'), timeouts: new Timeouts(readMs: 500));
 * assert($custom->timeouts->readMs === 500 && $custom->database === 0);
 * $cluster = ClientConfig::fromDsn('redis+cluster://10.0.0.1:7000,10.0.0.2:7000');
 * assert($cluster->endpoint instanceof ClusterSeeds);
 * ```
 *
 * References: ADR-008; ADR-009; ADR-010; ADR-012; ADR-016; SPEC-001 §7.2,
 * §10.
 *
 * @api
 */
final readonly class ClientConfig
{
    private const array PROTOCOLS = ['2' => Protocol::Resp2, '3' => Protocol::Resp3, 'auto' => Protocol::Auto];

    private const array SWITCHES = ['0' => false, '1' => true];

    private const array VERIFY = ['full' => true];

    private const int MAXIMUM_PREFIX_BYTES = 256;

    /** The connect budget for a Sentinel: one that does not answer fast is skipped (SPEC-001 §7.2). */
    private const int SENTINEL_CONNECT_MS = 250;

    /**
     * @param Endpoint|SentinelService|ClusterSeeds $endpoint the node, the service whose primary the Sentinels
     *                                                     name, or the cluster its seeds name
     *
     * @throws InvalidOptionException when an option is out of range
     * @throws InvalidPrefixException when the key prefix is refused
     * @throws ConflictingOptionsException when two options conflict
     */
    public function __construct(
        public Endpoint|SentinelService|ClusterSeeds $endpoint,
        public int $database = 0,
        public ?Credentials $credentials = null,
        public Protocol $protocol = Protocol::Auto,
        public string $clientName = '',
        public Timeouts $timeouts = new Timeouts(),
        public RetryPolicy $retry = new DefaultRetryPolicy(),
        public TlsOptions $tls = new TlsOptions(),
        public bool $persistent = false,
        public string $prefix = '',
        public ParserLimits $limits = new ParserLimits(),
    ) {
        if ($database < 0) {
            throw InvalidOptionException::databaseBelowZero();
        }

        if ($clientName !== '' && preg_match('/\A[!-~]{1,128}\z/', $clientName) !== 1) {
            throw InvalidOptionException::clientNameNotPrintable();
        }

        if (strlen($prefix) > self::MAXIMUM_PREFIX_BYTES) {
            throw InvalidPrefixException::tooLong();
        }

        if ($prefix !== '' && preg_match('/\A[^\x00-\x20\x7F]+\z/', $prefix) !== 1) {
            throw InvalidPrefixException::notPrintable();
        }

        if ($tls->enabled && self::hasSocket($endpoint)) {
            throw ConflictingOptionsException::tlsOverUnixSocket();
        }
    }

    /**
     * @throws MalformedDsnException when the DSN does not follow the grammar
     * @throws UnsupportedSchemeException when the scheme is not one of SPEC-001 §10.2
     * @throws UnknownParameterException when a parameter is outside SPEC-001 §10.3
     * @throws InvalidOptionException when a parameter or an option is out of range
     * @throws InvalidPrefixException|ConflictingOptionsException as the constructor
     */
    public static function fromDsn(#[\SensitiveParameter] string $dsn): self
    {
        $parsed = Dsn::parse($dsn);
        $defaults = new Timeouts();
        $parameters = $parsed->parameters + [
            'protocol' => 'auto', 'client_name' => '', 'persistent' => '0',
            'connect_timeout' => (string) $defaults->connectMs,
            'read_timeout' => (string) $defaults->readMs,
            'operation_deadline' => (string) $defaults->operationMs,
            'tls_verify' => 'full', 'tls_ca_file' => '', 'tls_cert_file' => '', 'tls_key_file' => '', 'tls_min_version' => '1.2',
        ];

        return new self(
            endpoint: $parsed->endpoint,
            database: $parsed->database,
            credentials: $parsed->credentials,
            protocol: self::choice(name: 'protocol', value: $parameters['protocol'], choices: self::PROTOCOLS),
            clientName: $parameters['client_name'],
            timeouts: new Timeouts(
                connectMs: self::milliseconds(name: 'connect_timeout', value: $parameters['connect_timeout']),
                readMs: self::milliseconds(name: 'read_timeout', value: $parameters['read_timeout']),
                operationMs: self::milliseconds(name: 'operation_deadline', value: $parameters['operation_deadline']),
            ),
            tls: new TlsOptions(
                enabled: $parsed->tls,
                verify: self::choice(name: 'tls_verify', value: $parameters['tls_verify'], choices: self::VERIFY),
                caFile: $parameters['tls_ca_file'],
                certFile: $parameters['tls_cert_file'],
                keyFile: $parameters['tls_key_file'],
                minimumVersion: $parameters['tls_min_version'],
            ),
            persistent: self::choice(name: 'persistent', value: $parameters['persistent'], choices: self::SWITCHES),
        );
    }

    /**
     * This configuration with $node as its endpoint: the connection to the
     * primary a Sentinel named (SPEC-001 §7.2).
     *
     * @internal
     */
    public function atNode(Endpoint $node): self
    {
        return new self(
            endpoint: $node,
            database: $this->database,
            credentials: $this->credentials,
            protocol: $this->protocol,
            clientName: $this->clientName,
            timeouts: $this->timeouts,
            retry: $this->retry,
            tls: $this->tls,
            persistent: $this->persistent,
            prefix: $this->prefix,
            limits: $this->limits,
        );
    }

    /**
     * The configuration of a connection that asks $sentinel for the primary
     * (SPEC-001 §7.2): the Sentinel's credentials, database 0, a connect
     * budget of at most 250 ms, no persistent socket and no key prefix; the
     * protocol, the client name, the read and operation budgets, the retry
     * policy, TLS and the parser limits of this one.
     *
     * @internal
     */
    public function atSentinel(Endpoint $sentinel, ?Credentials $credentials): self
    {
        return new self(
            endpoint: $sentinel,
            credentials: $credentials,
            protocol: $this->protocol,
            clientName: $this->clientName,
            timeouts: new Timeouts(
                connectMs: min(self::SENTINEL_CONNECT_MS, $this->timeouts->connectMs),
                readMs: $this->timeouts->readMs,
                operationMs: $this->timeouts->operationMs,
            ),
            retry: $this->retry,
            tls: $this->tls,
            limits: $this->limits,
        );
    }

    /**
     * The key of this configuration's persistent socket (ADR-008, SPEC-001
     * §6.2): a SHA-256, in hex, of what decides the state a socket holds:
     * the node, the TLS settings, the user name, the database, the
     * protocol and the client name. The secret is never part of it, so a
     * key can be logged; sockets for different users or databases never
     * share one (phpredis #1920).
     */
    public function reuseKey(): string
    {
        $tls = $this->tls;

        // serialize() writes each value with its type and length, so no two lists of them read the same
        return hash('sha256', serialize([
            $this->endpoint->label(),
            $tls->enabled,
            $tls->verify,
            $tls->caFile,
            $tls->certFile,
            $tls->keyFile,
            $tls->minimumVersion,
            $tls->serverName,
            $this->credentials->username ?? '',
            $this->database,
            $this->protocol->name,
            $this->clientName,
        ]));
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'endpoint' => $this->endpoint instanceof Endpoint ? $this->endpoint->label() : $this->endpoint,
            'database' => $this->database,
            'credentials' => $this->credentials,
            'protocol' => $this->protocol->name,
            'clientName' => $this->clientName,
            'timeouts' => $this->timeouts,
            'retry' => $this->retry,
            'tls' => $this->tls,
            'persistent' => $this->persistent,
            'prefix' => $this->prefix,
            'limits' => $this->limits,
        ];
    }

    /** Whether the node, one of the service's Sentinels or one of the cluster's seeds is a Unix socket. */
    private static function hasSocket(Endpoint|SentinelService|ClusterSeeds $endpoint): bool
    {
        return match (true) {
            $endpoint instanceof Endpoint => $endpoint->isUnix(),
            $endpoint instanceof SentinelService => array_any($endpoint->sentinels, static fn(Endpoint $sentinel): bool => $sentinel->isUnix()),
            default => array_any($endpoint->seeds, static fn(Endpoint $seed): bool => $seed->isUnix()),
        };
    }

    /**
     * @template T
     * @param array<array-key, T> $choices
     * @return T
     */
    private static function choice(string $name, string $value, array $choices): mixed
    {
        if (!array_key_exists($value, $choices)) {
            throw InvalidOptionException::notAChoice($name);
        }

        return $choices[$value];
    }

    private static function milliseconds(string $name, string $value): int
    {
        if (preg_match('/\A[1-9][0-9]{0,7}\z/', $value) !== 1) {
            throw InvalidOptionException::notMilliseconds($name);
        }

        return (int) $value;
    }
}
