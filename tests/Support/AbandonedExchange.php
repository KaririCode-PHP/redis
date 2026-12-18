<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\IoFailure;

/**
 * A process that dies of a fatal error with a persistent connection, run
 * by a test in a PHP of its own: in the middle of an exchange (a push
 * listener exhausts the memory while a reply is due) or between two. Its
 * transport writes "closed" to a marker file when the connection closes
 * it, which a fatal error leaves to the shutdown function alone, since PHP
 * skips destructors after one.
 */
final class AbandonedExchange
{
    private const string HANDSHAKE = "+RESET\r\n%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";

    private const string PUSH_THEN_REPLY = ">2\r\n+message\r\n+news\r\n+PONG\r\n";

    /** Runs the exchange, then exhausts the memory; $busy exhausts it while the reply is due. */
    public static function run(string $marker, bool $busy): void
    {
        $recorded = new RecordedTransport(incoming: [self::HANDSHAKE, self::PUSH_THEN_REPLY]);
        $transport = new class ($recorded, $marker) implements Transport {
            public function __construct(
                private readonly RecordedTransport $recorded,
                private readonly string $marker,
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
                return $this->recorded->receive($deadline);
            }

            #[\Override]
            public function close(): void
            {
                file_put_contents($this->marker, 'closed', FILE_APPEND);
                $this->recorded->close();
            }

            #[\Override]
            public function isClosedByPeer(): bool
            {
                return $this->recorded->isClosedByPeer();
            }
        };
        $connection = new Connection(
            new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), persistent: true),
            static fn(): Transport => $transport,
            pushes: static function (Frame $push) use ($busy): void {
                if ($busy) {
                    self::exhaustMemory();
                }
            },
        );

        $connection->exchange([Command::of('PING')], Deadline::in(5_000));
        self::exhaustMemory();
    }

    /** A fatal error: more memory than the memory_limit the test sets. */
    private static function exhaustMemory(): void
    {
        $bytes = str_repeat('x', 256 * 1024 * 1024);
        echo strlen($bytes);
    }
}
