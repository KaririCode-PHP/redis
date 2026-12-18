<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;

/**
 * A recorded transport that also keeps the deadline of every read, for the
 * tests that check which budget a reply was given (ADR-009).
 */
final class WatchedTransport implements Transport
{
    /** @var list<Deadline> the deadline of each read, in order */
    public array $reads = [];

    public function __construct(
        public readonly RecordedTransport $recorded,
    ) {}

    #[\Override]
    public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure
    {
        return $this->recorded->open($endpoint, $tls, $deadline, $reuseKey);
    }

    #[\Override]
    public function send(string $bytes, Deadline $deadline): int|IoFailure
    {
        return $this->recorded->send($bytes, $deadline);
    }

    #[\Override]
    public function receive(Deadline $deadline): string|IoFailure
    {
        $this->reads[] = $deadline;

        return $this->recorded->receive($deadline);
    }

    #[\Override]
    public function close(): void
    {
        $this->recorded->close();
    }

    #[\Override]
    public function isClosedByPeer(): bool
    {
        return $this->recorded->isClosedByPeer();
    }
}
