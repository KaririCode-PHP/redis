<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;

/**
 * The transport of one connection in a ScriptedNetwork: each open() takes
 * the next socket the address it names accepts, and is refused when there
 * is none; everything else goes to that socket.
 */
final class NetworkSocket implements Transport
{
    private ?RecordedTransport $socket = null;

    public function __construct(
        private readonly ScriptedNetwork $network,
    ) {}

    #[\Override]
    public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure
    {
        $this->socket = $this->network->accept($endpoint);
        if ($this->socket === null) {
            return new IoFailure(fault: IoFault::Refused, detail: 'Connection refused');
        }

        return $this->socket->open($endpoint, $tls, $deadline, $reuseKey);
    }

    #[\Override]
    public function send(string $bytes, Deadline $deadline): int|IoFailure
    {
        return $this->socket?->send($bytes, $deadline) ?? new IoFailure(fault: IoFault::Closed);
    }

    #[\Override]
    public function receive(Deadline $deadline): string|IoFailure
    {
        return $this->socket?->receive($deadline) ?? new IoFailure(fault: IoFault::Closed);
    }

    #[\Override]
    public function close(): void
    {
        $this->socket?->close();
    }

    #[\Override]
    public function isClosedByPeer(): bool
    {
        return $this->socket?->isClosedByPeer() ?? false;
    }
}
