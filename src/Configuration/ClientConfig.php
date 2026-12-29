<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ReadPreference;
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
 * the time budgets, the retry policy, which nodes answer reads and in
 * which zone, TLS, whether sockets persist across requests, the key prefix
 * and the parser limits. Built in code or from a DSN; a DSN takes the
 * default retry policy (ADR-012).
 *
 * The endpoint is one node; a `SentinelService`, the Sentinels a client
 * asks for the primary of a service before it connects (SPEC-001 §7.2); or
 * `ClusterSeeds`, nodes of a cluster that give the slot map (§7.3). Every
 * other option applies to each node the client reaches; the Sentinels take
 * their own credentials, from the service.
 *
 * With a read preference (ADR-013), replicas may answer the commands that
 * only read. A preference by zone compares the client's `zone` with each
 * node's: the zone the cluster tells (Valkey 9.1 and later), or the one
 * `nodeZones` gives, which comes first and is the only one for Redis and
 * for a Sentinel service.
 *
 * Preconditions: the database is at least 0; a client name is 1 to 128
 * printable ASCII characters without spaces (what `CLIENT SETNAME`
 * accepts); a prefix is 1 to 256 bytes without whitespace or control
 * characters (RD_4606); a zone holds no control character, and a node of
 * `nodeZones` is a `host:port`; a preference by zone comes with the
 * client's zone, and one that never falls back to the primary with a
 * cluster or a Sentinel service (RD_4604); a Unix socket, a node's or a
 * Sentinel's, does not take TLS (RD_4604).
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
 * References: ADR-008; ADR-009; ADR-010; ADR-012; ADR-013; ADR-016;
 * SPEC-001 §7.2, §10.
 *
 * @api
 */
final readonly class ClientConfig
{
    private const array PROTOCOLS = ['2' => Protocol::Resp2, '3' => Protocol::Resp3, 'auto' => Protocol::Auto];

    private const array READ_PREFERENCES = [
        'primary' => ReadPreference::Primary,
        'prefer_replica' => ReadPreference::PreferReplica,
        'replica' => ReadPreference::Replica,
        'prefer_same_zone' => ReadPreference::PreferSameZone,
        'same_zone_only' => ReadPreference::SameZoneOnly,
    ];

    /** The preferences that compare zones, so they need the client's. */
    private const array BY_ZONE = [ReadPreference::PreferSameZone, ReadPreference::SameZoneOnly];

    /** The preferences that may end with RD_4705 instead of the primary, so they need a topology with replicas to find. */
    private const array WITHOUT_FALLBACK = [ReadPreference::Replica, ReadPreference::SameZoneOnly];

    private const array SWITCHES = ['0' => false, '1' => true];

    private const array VERIFY = ['full' => true];

    private const int MAXIMUM_PREFIX_BYTES = 256;

    /** The connect budget for a Sentinel: one that does not answer fast is skipped (SPEC-001 §7.2). */
    private const int SENTINEL_CONNECT_MS = 250;

    /** The longest wait for a Sentinel's reply, which it has in memory: one that hangs costs no more before the next is asked. */
    private const int SENTINEL_READ_MS = 500;

    /**
     * @param Endpoint|SentinelService|ClusterSeeds $endpoint the node, the service whose primary the Sentinels
     *                                                     name, or the cluster its seeds name
     * @param ReadPreference $readPreference which nodes answer the commands that only read
     * @param string $zone the availability zone this client runs in; empty when it does not matter
     * @param array<string, string> $nodeZones the zone of a node, by its `host:port` (`[ipv6]:port`) as the servers
     *                                         name it, for servers that do not tell the zone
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
        public ReadPreference $readPreference = ReadPreference::Primary,
        public string $zone = '',
        public array $nodeZones = [],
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

        self::checkZones($zone, $nodeZones);
        self::checkPreference(preference: $readPreference, zone: $zone, isOneNode: $endpoint instanceof Endpoint);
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
            'protocol' => 'auto', 'client_name' => '', 'persistent' => '0', 'read_preference' => 'primary', 'zone' => '',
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
            readPreference: self::choice(name: 'read_preference', value: $parameters['read_preference'], choices: self::READ_PREFERENCES),
            zone: $parameters['zone'],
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
     * This configuration with another read preference, checked as the
     * constructor checks it.
     *
     * @throws ConflictingOptionsException when the preference needs a zone, or replicas, that this configuration lacks
     */
    public function withReadPreference(ReadPreference $preference): self
    {
        return new self(
            endpoint: $this->endpoint,
            database: $this->database,
            credentials: $this->credentials,
            protocol: $this->protocol,
            clientName: $this->clientName,
            timeouts: $this->timeouts,
            retry: $this->retry,
            readPreference: $preference,
            zone: $this->zone,
            nodeZones: $this->nodeZones,
            tls: $this->tls,
            persistent: $this->persistent,
            prefix: $this->prefix,
            limits: $this->limits,
        );
    }

    /**
     * This configuration with $node as its endpoint, for a connection to
     * one node of a cluster or of a Sentinel service (SPEC-001 §7.2, §7.3).
     * The read preference and the zones stay out: they chose the node.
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
     * budget of at most 250 ms and a read budget of at most 500 ms, no
     * persistent socket and no key prefix; the protocol, the client name,
     * the operation budget, the retry policy, TLS and the parser limits of
     * this one.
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
                readMs: min(self::SENTINEL_READ_MS, $this->timeouts->readMs),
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
            'readPreference' => $this->readPreference->name,
            'zone' => $this->zone,
            'nodeZones' => $this->nodeZones,
            'tls' => $this->tls,
            'persistent' => $this->persistent,
            'prefix' => $this->prefix,
            'limits' => $this->limits,
        ];
    }

    /**
     * @param array<string, string> $nodeZones
     *
     * @throws InvalidOptionException
     */
    private static function checkZones(string $zone, array $nodeZones): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $zone) === 1) {
            throw InvalidOptionException::zoneInvalid();
        }

        foreach ($nodeZones as $node => $nodeZone) {
            if (!self::isNodeLabel($node) || preg_match('/\A[^\x00-\x1F\x7F]+\z/', $nodeZone) !== 1) {
                throw InvalidOptionException::nodeZoneInvalid();
            }
        }
    }

    /** Whether $text is a node as Endpoint::label() writes it, the way the client looks it up. */
    private static function isNodeLabel(string $text): bool
    {
        $colon = (int) strrpos($text, ':');
        $host = trim(substr(string: $text, offset: 0, length: $colon), '[]');
        $port = (int) substr($text, $colon + 1);

        return Endpoint::isTcpAddress($host, $port) && Endpoint::tcp($host, $port)->label() === $text;
    }

    /** @throws ConflictingOptionsException */
    private static function checkPreference(ReadPreference $preference, string $zone, bool $isOneNode): void
    {
        if ($isOneNode && in_array(needle: $preference, haystack: self::WITHOUT_FALLBACK, strict: true)) {
            throw ConflictingOptionsException::replicasOfOneNode();
        }

        if ($zone === '' && in_array(needle: $preference, haystack: self::BY_ZONE, strict: true)) {
            throw ConflictingOptionsException::preferenceWithoutZone();
        }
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
