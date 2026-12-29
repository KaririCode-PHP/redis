<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

use Closure;
use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;

/**
 * The blocking transport over PHP streams (ADR-003): TCP with Nagle's
 * algorithm off, Unix sockets, and TLS negotiated on the TCP socket. Each
 * call waits only for what is left of its deadline: the connect through
 * the timeout of `stream_socket_client()`, the TLS handshake non-blocking
 * under `stream_select()`, so it cannot start a second connect budget, and
 * each write and read through the socket's timeout, set first. PHP's
 * warnings for a failed step are caught while the step runs, never left to
 * the application's handler, and their words become the failure's detail.
 *
 * PHP's stream layer reports a reset seen while reading as an end of file,
 * so a read reports `Closed` for both; a write reports `Reset` for a reset
 * or a broken pipe. A connect that fails after the deadline is `TimedOut`,
 * one PHP could not resolve is `Unresolved`, and any other is `Refused`,
 * with the system's words ("Connection refused", "No route to host").
 *
 * With a reuse key the socket is PHP's persistent socket of that key (SPEC-001
 * §6.2). PHP keys one by its address, so the key extends a TCP address as a
 * path, which the connect ignores, and becomes the port of a Unix socket's,
 * which a socket path ignores when it is not positive (`pfsockopen()`). A
 * persistent socket that comes back already secured skips the TLS
 * handshake; PHP checks that it is alive before giving it back, and it
 * stays open when the transport goes away, until `close()`. A socket that
 * another holder of its key closed reads and writes as `Closed`.
 *
 * Preconditions: as `Transport` states; the openssl extension for TLS,
 * which `TlsOptions` checks.
 *
 * Thread-safety: one per connection. A process created by `fork()` must not
 * use one it inherited (ADR-008): dropping a TLS connection sends the TLS
 * close alert on the socket the parent shares.
 *
 * Side effects: network I/O; it reads the monotonic clock.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Connection\StreamTransport;
 * use KaririCode\Redis\Configuration\TlsOptions;
 * use KaririCode\Redis\ValueObject\Deadline;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $listener = stream_socket_server('tcp://127.0.0.1:0');
 * assert(is_resource($listener));
 * $address = stream_socket_get_name($listener, false);
 * assert(is_string($address));
 * $port = (int) substr(strrchr($address, ':'), 1);
 * $transport = new StreamTransport();
 * try {
 *     $deadline = Deadline::in(1000);
 *     assert($transport->open(Endpoint::tcp('127.0.0.1', $port), new TlsOptions(), $deadline) === null);
 *     $peer = stream_socket_accept($listener, 1);
 *     assert(is_resource($peer));
 *     try {
 *         assert($transport->send("PING\r\n", $deadline) === 6);
 *         assert(fgets($peer) === "PING\r\n");
 *         fwrite($peer, "+PONG\r\n");
 *         assert($transport->receive($deadline) === "+PONG\r\n");
 *     } finally {
 *         fclose($peer);
 *     }
 * } finally {
 *     $transport->close();
 *     fclose($listener);
 * }
 * ```
 *
 * References: ADR-003; ADR-008; ADR-009; ADR-016; SPEC-001 §6.2, §6.3; PHP
 * manual, stream_socket_client() (STREAM_CLIENT_PERSISTENT), pfsockopen(),
 * stream_socket_enable_crypto(), stream_select(), stream_set_timeout() and
 * default_socket_timeout (a negative timeout waits without end); php-src
 * main/streams/transports.c and ext/standard/fsock.c (the persistent keys).
 *
 * @api
 */
final class StreamTransport implements Transport
{
    /** Bytes asked of the socket per read; a longer reply arrives over several reads. */
    private const int CHUNK_BYTES = 65_536;

    private const int MILLISECONDS_PER_SECOND = 1_000;

    private const int MICROSECONDS_PER_MILLISECOND = 1_000;

    /** A connect timeout that waits without end: PHP reads any negative one so. */
    private const float CONNECT_WITHOUT_END = -1.0;

    /** A socket timeout that waits without end, as default_socket_timeout documents a negative one. */
    private const int WAIT_WITHOUT_END = -1;

    /** How PHP's message for a name it could not resolve starts (main/network.c). */
    private const string LOOKUP_FAILED = 'php_network_getaddresses';

    /** @var resource|closed-resource|null */
    private mixed $socket = null;

    #[\Override]
    public function open(Endpoint $endpoint, TlsOptions $tls, Deadline $deadline, ?string $reuseKey = null): ?IoFailure
    {
        $this->close();
        $left = $deadline->remainingMilliseconds(hrtime(true));
        if ($left === 0) {
            return new IoFailure(fault: IoFault::TimedOut);
        }

        $timeout = $left === null ? self::CONNECT_WITHOUT_END : $left / self::MILLISECONDS_PER_SECOND;
        [$socket, $warnings] = self::quietly(static fn(): mixed => self::connect(endpoint: $endpoint, tls: $tls, timeout: $timeout, reuseKey: $reuseKey));

        if (!is_resource($socket)) {
            $detail = self::words($warnings);

            return new IoFailure(fault: match (true) {
                $deadline->hasPassed(hrtime(true)) => IoFault::TimedOut,
                str_contains($detail, self::LOOKUP_FAILED) => IoFault::Unresolved,
                default => IoFault::Refused,
            }, detail: $detail);
        }

        $failure = $tls->enabled && !isset(stream_get_meta_data($socket)['crypto']) ? self::negotiate($socket, $deadline) : null;
        if ($failure !== null) {
            self::quietly(static fn(): bool => fclose($socket));

            return $failure;
        }

        $this->socket = $socket;

        return null;
    }

    #[\Override]
    public function send(string $bytes, Deadline $deadline): int|IoFailure
    {
        $socket = $this->socket;
        if (!is_resource($socket)) {
            return new IoFailure(fault: IoFault::Closed);
        }

        $left = $deadline->remainingMilliseconds(hrtime(true));
        if ($left === 0) {
            return new IoFailure(fault: IoFault::TimedOut);
        }

        self::limit($socket, $left);
        // A blocking write that took nothing returns false, never 0, on a timeout as on an error
        [$written, $warnings] = self::quietly(static fn(): int|false => fwrite($socket, $bytes));
        if ($written !== false) {
            return $written;
        }

        return self::timedOut($socket) ? new IoFailure(fault: IoFault::TimedOut) : new IoFailure(fault: IoFault::Reset, detail: self::words($warnings));
    }

    #[\Override]
    public function receive(Deadline $deadline): string|IoFailure
    {
        $socket = $this->socket;
        if (!is_resource($socket)) {
            return new IoFailure(fault: IoFault::Closed);
        }

        $left = $deadline->remainingMilliseconds(hrtime(true));
        if ($left === 0) {
            return new IoFailure(fault: IoFault::TimedOut);
        }

        self::limit($socket, $left);
        [$bytes, $warnings] = self::quietly(static fn(): string|false => fread($socket, self::CHUNK_BYTES));
        if (is_string($bytes) && $bytes !== '') {
            return $bytes;
        }

        return self::timedOut($socket) ? new IoFailure(fault: IoFault::TimedOut) : new IoFailure(fault: IoFault::Closed, detail: self::words($warnings));
    }

    /**
     * A look that does not wait: a socket that reads as ready, while
     * nothing is due, either holds bytes, which stay unread, or has ended.
     * `feof()` tells them apart without taking a byte: it peeks below PHP's
     * buffer, and on TLS it peeks at the next record, so a peer's closing
     * alert reads as the end too. The socket does not block meanwhile, so a
     * record that has not all arrived reads as bytes.
     */
    #[\Override]
    public function isClosedByPeer(): bool
    {
        $socket = $this->socket;
        if (!is_resource($socket)) {
            return false;
        }

        [$ended] = self::quietly(static function () use ($socket): bool {
            $read = [$socket];
            $write = null;
            $except = null;
            if (stream_select(read: $read, write: $write, except: $except, seconds: 0, microseconds: 0) !== 1) {
                return false;
            }

            stream_set_blocking($socket, false);
            try {
                return feof($socket);
            } finally {
                stream_set_blocking($socket, true);
            }
        });

        return $ended;
    }

    #[\Override]
    public function close(): void
    {
        $socket = $this->socket;
        $this->socket = null;
        if (is_resource($socket)) {
            self::quietly(static fn(): bool => fclose($socket));
        }
    }

    /**
     * The connected socket, a persistent one of the key when one is given,
     * or false.
     *
     * @return resource|false
     */
    private static function connect(Endpoint $endpoint, TlsOptions $tls, float $timeout, ?string $reuseKey): mixed
    {
        if ($reuseKey !== null && $endpoint->isUnix()) {
            // The complement of a checksum is a negative port: part of PHP's key, never of the path
            return pfsockopen(hostname: $endpoint->address(), port: ~crc32($reuseKey), timeout: $timeout);
        }

        $context = stream_context_create(options: [
            'socket' => ['tcp_nodelay' => true],
            'ssl' => $tls->enabled ? $tls->contextOptions($endpoint->host) : [],
        ]);

        return stream_socket_client(
            address: $reuseKey === null ? $endpoint->address() : $endpoint->address() . '/' . $reuseKey,
            timeout: $timeout,
            flags: $reuseKey === null ? STREAM_CLIENT_CONNECT : STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT,
            context: $context,
        );
    }

    /**
     * The TLS handshake, non-blocking, so that what is left of the connect
     * budget bounds it: each wait for the server's next message ends at the
     * deadline, and a wait that ends with nothing to read is a timeout.
     *
     * @param resource $socket
     */
    private static function negotiate(mixed $socket, Deadline $deadline): ?IoFailure
    {
        [$secured, $warnings] = self::quietly(static function () use ($socket, $deadline): ?bool {
            stream_set_blocking($socket, false);
            $secured = stream_socket_enable_crypto($socket, true);
            while ($secured === 0) {
                $left = $deadline->remainingMilliseconds(hrtime(true));
                $read = [$socket];
                $write = null;
                $except = null;
                $ready = stream_select(
                    read: $read,
                    write: $write,
                    except: $except,
                    seconds: $left === null ? null : intdiv($left, self::MILLISECONDS_PER_SECOND),
                    microseconds: $left === null ? null : $left % self::MILLISECONDS_PER_SECOND * self::MICROSECONDS_PER_MILLISECOND,
                );
                if ($ready === 0) {
                    return null;
                }

                $secured = stream_socket_enable_crypto($socket, true);
            }

            stream_set_blocking($socket, true);

            return $secured === true;
        });

        return match ($secured) {
            true => null,
            null => new IoFailure(fault: IoFault::TimedOut),
            false => new IoFailure(fault: IoFault::TlsFailed, detail: self::words($warnings)),
        };
    }

    /**
     * Bounds the next write or read by what is left, in the whole
     * milliseconds PHP waits in.
     *
     * @param resource $socket
     */
    private static function limit(mixed $socket, ?int $milliseconds): void
    {
        if ($milliseconds === null) {
            stream_set_timeout($socket, self::WAIT_WITHOUT_END);

            return;
        }

        stream_set_timeout(
            stream: $socket,
            seconds: intdiv($milliseconds, self::MILLISECONDS_PER_SECOND),
            microseconds: $milliseconds % self::MILLISECONDS_PER_SECOND * self::MICROSECONDS_PER_MILLISECOND,
        );
    }

    /** @param resource $socket */
    private static function timedOut(mixed $socket): bool
    {
        return stream_get_meta_data($socket)['timed_out'];
    }

    /**
     * Runs one step with PHP's warnings caught, so none reaches the
     * application's handler, and returns what the step returned with them.
     *
     * @template T
     *
     * @param Closure(): T $step
     *
     * @return array{T, list<string>}
     */
    private static function quietly(Closure $step): array
    {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            return [$step(), $warnings];
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The system's words for a failed step: PHP's warnings without the
     * function's name, on one line.
     *
     * @param list<string> $warnings
     */
    private static function words(array $warnings): string
    {
        $words = array_map(
            static fn(string $warning): string => str_replace(
                search: "\n",
                replace: ' ',
                subject: preg_replace(pattern: '/\A[a-z_]+\(\): /', replacement: '', subject: $warning) ?? $warning,
            ),
            $warnings,
        );

        return implode('; ', $words);
    }
}
