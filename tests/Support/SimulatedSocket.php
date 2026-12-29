<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;

/**
 * A client's connection to one of the simulated servers, with what a
 * server keeps for a connection: `READONLY`, `ASKING`, the commands queued
 * since `MULTI` and the keys watched. It closes when its node ends, or
 * closes its clients.
 */
final class SimulatedSocket implements Transport
{
    /** The node the connection reached last. */
    public private(set) string $node = '';

    /** Whether it reads from a replica: it sent `READONLY`, or `ROLE` answered `slave`. */
    public bool $isReadOnly = false;

    public bool $isAsking = false;

    /** Whether a queued command was refused, so `EXEC` discards the rest. */
    public bool $isRefused = false;

    /** @var list<non-empty-list<string>>|null the commands queued since MULTI; null outside a transaction */
    public ?array $queue = null;

    /** @var array<array-key, int> how many times each watched key had been written at its WATCH */
    public array $watched = [];

    private bool $isOpen = false;

    /** How many times the node had closed its connections when this one opened. */
    private int $closings = 0;

    private string $replies = '';

    private Parser $commands;

    public function __construct(
        private readonly SimulatedServers $servers,
    ) {
        $this->commands = new Parser();
    }

    #[\Override]
    public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure
    {
        $this->node = $endpoint->label();
        $this->isReadOnly = $this->isAsking = $this->isRefused = false;
        $this->queue = null;
        $this->watched = [];
        $this->replies = '';
        $this->commands = new Parser();
        $this->closings = $this->servers->closingsOf($this->node);
        $this->isOpen = $this->servers->accepts($this->node);

        return $this->isOpen ? null : new IoFailure(fault: IoFault::Refused, detail: 'Connection refused');
    }

    #[\Override]
    public function send(string $bytes, Deadline $deadline): int
    {
        $this->commands->feed($bytes);
        while ($this->isOpen && ($frame = $this->commands->next()) !== null) {
            $words = is_array($frame->value) ? array_values(array_filter($frame->value, is_string(...))) : [];
            $reply = $words === [] ? null : $this->servers->answer($this, $words);
            $this->isOpen = $reply !== null;
            $this->replies .= $reply ?? '';
        }

        return strlen($bytes);
    }

    #[\Override]
    public function receive(Deadline $deadline): string|IoFailure
    {
        if ($this->replies === '') {
            return new IoFailure(fault: $this->isClosedByPeer() || !$this->isOpen ? IoFault::Closed : IoFault::TimedOut);
        }

        $replies = $this->replies;
        $this->replies = '';

        return $replies;
    }

    #[\Override]
    public function close(): void
    {
        $this->isOpen = false;
    }

    #[\Override]
    public function isClosedByPeer(): bool
    {
        return $this->isOpen && $this->closings !== $this->servers->closingsOf($this->node);
    }
}
