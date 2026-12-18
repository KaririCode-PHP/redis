<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Endpoint;

/**
 * An endpoint that is a service Redis Sentinel monitors (SPEC-001 §7.2):
 * the service's name, the Sentinels to ask for the address of its primary,
 * in the order to ask them, and the credentials the Sentinels take, which
 * are not the primary's. The client asks the Sentinels before it connects
 * and again whenever it reconnects, so it follows a failover.
 *
 * Preconditions: the name is not empty and holds no control character, as
 * `SENTINEL MONITOR` requires; at least one Sentinel. A Sentinel listens on
 * port 26379 unless configured otherwise, and an endpoint here names its
 * port, which a Sentinel DSN may leave out.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; nothing is connected here. The secret of the
 * credentials prints as `***`.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Configuration\SentinelService;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $service = new SentinelService(
 *     name: 'cache',
 *     sentinels: [Endpoint::tcp('10.0.0.1', 26379), Endpoint::tcp('10.0.0.2', 26379)],
 * );
 * $config = new ClientConfig(endpoint: $service);
 *
 * assert($service->label() === '10.0.0.1:26379,10.0.0.2:26379/cache');
 * assert(ClientConfig::fromDsn('redis+sentinel://10.0.0.1,10.0.0.2/cache')->endpoint == $service);
 * ```
 *
 * References: ADR-010; ADR-016; SPEC-001 §7.2, §10.1, §10.2; redis.io,
 * "Sentinel client spec"; Redis 8.12 `sentinel.c` (the name check of
 * `SENTINEL MONITOR`).
 *
 * @api
 */
final readonly class SentinelService
{
    /**
     * @param string $name the service, as `sentinel monitor <name>` declares it
     * @param list<Endpoint> $sentinels the Sentinels to ask, in order: at least one
     * @param Credentials|null $credentials what the Sentinels take, when they need credentials
     *
     * @throws InvalidOptionException when the name is empty or holds a control character, or no Sentinel is named
     */
    public function __construct(
        public string $name,
        public array $sentinels,
        public ?Credentials $credentials = null,
    ) {
        if (preg_match('/\A[^\x00-\x1F\x7F]+\z/', $name) !== 1) {
            throw InvalidOptionException::serviceNameInvalid();
        }

        if ($sentinels === []) {
            throw InvalidOptionException::noSentinel();
        }
    }

    /**
     * The service as diagnostics and reuse keys name it: its Sentinels,
     * then its name, as a Sentinel DSN writes them.
     */
    public function label(): string
    {
        return implode(',', array_map(static fn(Endpoint $sentinel): string => $sentinel->label(), $this->sentinels)) . '/' . $this->name;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'name' => $this->name,
            'sentinels' => array_map(static fn(Endpoint $sentinel): string => $sentinel->label(), $this->sentinels),
            'credentials' => $this->credentials,
        ];
    }
}
