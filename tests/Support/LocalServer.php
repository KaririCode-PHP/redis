<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\ValueObject\Endpoint;
use RuntimeException;

/**
 * A TCP listener on 127.0.0.1 inside the test's own process, for what a
 * real server will not do on demand: stay silent, cut a reply short, reset
 * a connection, or leave its accept queue full. The kernel completes a
 * client's handshake before `accept()`, so a blocking client and this
 * listener can share one process.
 */
final class LocalServer
{
    /** @param resource $listener */
    private function __construct(
        private $listener,
        public readonly Endpoint $endpoint,
    ) {}

    /** Listens on a free port; a backlog of 0 queues one connection and drops the next ones' handshakes (Linux). */
    public static function listen(int $backlog = 16): self
    {
        $listener = stream_socket_server(
            address: 'tcp://127.0.0.1:0',
            flags: STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            context: stream_context_create(options: ['socket' => ['backlog' => $backlog]]),
        );
        if ($listener === false) {
            throw new RuntimeException('Cannot listen on 127.0.0.1.');
        }

        $name = stream_socket_get_name($listener, false);
        if ($name === false || preg_match('/\A127\.0\.0\.1:(\d+)\z/', $name, $port) !== 1) {
            throw new RuntimeException('Cannot read the port the listener took.');
        }

        return new self($listener, Endpoint::tcp('127.0.0.1', (int) $port[1]));
    }

    /** A port on 127.0.0.1 that nothing listens on: one is taken, read and released. */
    public static function closedPort(): Endpoint
    {
        $server = self::listen();
        $server->close();

        return $server->endpoint;
    }

    /**
     * The server's end of the next connection.
     *
     * @return resource
     */
    public function accept()
    {
        $peer = stream_socket_accept($this->listener, 1.0);
        if ($peer === false) {
            throw new RuntimeException('No connection arrived.');
        }

        return $peer;
    }

    /**
     * A client connection that occupies the accept queue, never accepted.
     *
     * @return resource
     */
    public function queue()
    {
        $client = stream_socket_client(address: 'tcp://' . $this->endpoint->label(), timeout: 1.0);
        if ($client === false) {
            throw new RuntimeException('Cannot queue a connection.');
        }

        return $client;
    }

    /**
     * Ends $peer with a reset (SO_LINGER 0) instead of an orderly close.
     *
     * @param resource $peer
     */
    public static function reset($peer): void
    {
        $socket = socket_import_stream($peer);
        if ($socket === false) {
            throw new RuntimeException('Cannot reach the socket of the stream.');
        }

        socket_set_option($socket, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        fclose($peer);
        unset($socket);
    }

    public function close(): void
    {
        fclose($this->listener);
    }
}
