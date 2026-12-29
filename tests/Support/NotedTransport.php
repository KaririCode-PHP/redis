<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\StreamTransport;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;

/**
 * A stream transport that keeps the commands of each connection it opened
 * to a real server: every command whose last byte the socket took.
 */
final class NotedTransport implements Transport
{
    /** @var list<array{node: string, commands: list<non-empty-list<string>>}> each connection's node and commands, in order */
    public private(set) array $connections = [];

    private Parser $written;

    public function __construct(
        private readonly StreamTransport $stream = new StreamTransport(),
    ) {
        $this->written = new Parser();
    }

    #[\Override]
    public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure
    {
        $this->connections[] = ['node' => $endpoint->label(), 'commands' => []];
        $this->written = new Parser();

        return $this->stream->open($endpoint, $tls, $deadline, $reuseKey);
    }

    #[\Override]
    public function send(string $bytes, Deadline $deadline): int|IoFailure
    {
        $taken = $this->stream->send($bytes, $deadline);
        $this->written->feed(is_int($taken) ? substr($bytes, 0, $taken) : '');
        while (($frame = $this->written->next()) !== null) {
            $words = is_array($frame->value) ? array_values(array_filter($frame->value, is_string(...))) : [];
            if ($words !== [] && $this->connections !== []) {
                $this->connections[array_key_last($this->connections)]['commands'][] = $words;
            }
        }

        return $taken;
    }

    #[\Override]
    public function receive(Deadline $deadline): string|IoFailure
    {
        return $this->stream->receive($deadline);
    }

    #[\Override]
    public function close(): void
    {
        $this->stream->close();
    }

    #[\Override]
    public function isClosedByPeer(): bool
    {
        return $this->stream->isClosedByPeer();
    }
}
