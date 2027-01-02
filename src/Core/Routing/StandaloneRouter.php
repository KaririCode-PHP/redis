<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\ServerInfo;

/**
 * The router of one node (SPEC-001 §7.1): every attempt goes to the
 * configured endpoint, and no failure points elsewhere, so a `READONLY`
 * reply surfaces (ADR-010).
 *
 * Preconditions: none.
 *
 * Thread-safety: holds one connection; one per process and caller.
 *
 * Side effects: none of its own; the connection does the I/O.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\Attempt;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Routing\StandaloneRouter;
 * use KaririCode\Redis\ValueObject\Deadline;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $router = new StandaloneRouter(new ClientConfig(Endpoint::tcp('cache.internal')), static fn() => new RecordedTransport());
 *
 * assert($router->primary(Deadline::in(1_000), new Attempt())->node() === 'cache.internal:6379');
 * assert(!$router->canFindAnotherPrimary());
 * ```
 *
 * References: ADR-010; SPEC-001 §7.1, §7.4.
 *
 * @internal
 */
final readonly class StandaloneRouter implements Router
{
    private Connection $connection;

    /** @param Closure(): Transport $transports makes the transport of each socket */
    public function __construct(ClientConfig $config, Closure $transports)
    {
        $this->connection = new Connection($config, $transports);
    }

    #[\Override]
    public function primary(Deadline $operation, Attempt $attempt): Connection
    {
        return $this->connection;
    }

    /** The one node, which the configuration allows as the reader of `Primary` and of the preferences that fall back to it. */
    #[\Override]
    public function reader(Deadline $operation, Attempt $attempt): Connection
    {
        return $this->connection;
    }

    #[\Override]
    public function failed(ExchangeFailure $failure): void {}

    #[\Override]
    public function canFindAnotherPrimary(): bool
    {
        return false;
    }

    #[\Override]
    public function server(): ?ServerInfo
    {
        return $this->connection->server();
    }

    #[\Override]
    public function close(): void
    {
        $this->connection->close();
    }
}
