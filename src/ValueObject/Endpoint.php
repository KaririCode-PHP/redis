<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Exception\InvalidOptionException;

/**
 * Where a server listens: a host and a TCP port, or the absolute path of a
 * Unix socket. IPv6 hosts are kept without brackets and bracketed only when
 * an address is written.
 *
 * Preconditions: a host is an IP address or a name of letters, digits,
 * dots, hyphens and underscores, at most 253 bytes; a port is between 1 and
 * 65535; a socket path is absolute and free of control characters.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; nothing is resolved or connected here.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * assert(Endpoint::tcp('::1', 6380)->address() === 'tcp://[::1]:6380');
 * $socket = Endpoint::unix('/run/redis.sock');
 * assert($socket->isUnix() && $socket->label() === '/run/redis.sock');
 * assert(!Endpoint::isTcpAddress('localhost', 0));
 * ```
 *
 * References: ADR-016; SPEC-001 §10.2.
 *
 * @api
 */
final readonly class Endpoint
{
    private const int DEFAULT_PORT = 6379;

    private const int MAXIMUM_PORT = 65_535;

    private function __construct(
        public string $host,
        public int $port,
        public string $path,
    ) {}

    /** @throws InvalidOptionException when the host or the port is not valid */
    public static function tcp(string $host, int $port = self::DEFAULT_PORT): self
    {
        if (!self::isHost($host)) {
            throw InvalidOptionException::hostInvalid();
        }

        if (!self::isPort($port)) {
            throw InvalidOptionException::portOutOfRange();
        }

        return new self(host: $host, port: $port, path: '');
    }

    /**
     * Whether `tcp()` takes $host and $port, for an address a server
     * announced, such as the primary a Sentinel names (SPEC-001 §7.2).
     */
    public static function isTcpAddress(string $host, int $port): bool
    {
        return self::isHost($host) && self::isPort($port);
    }

    /** @throws InvalidOptionException when the path is not absolute or holds control characters */
    public static function unix(string $path): self
    {
        if (preg_match('/\A\/[^\x00-\x1F\x7F]*\z/', $path) !== 1) {
            throw InvalidOptionException::socketPathInvalid();
        }

        return new self(host: '', port: 0, path: $path);
    }

    public function isUnix(): bool
    {
        return $this->path !== '';
    }

    /** The address `stream_socket_client()` takes. */
    public function address(): string
    {
        return $this->isUnix() ? 'unix://' . $this->path : 'tcp://' . $this->label();
    }

    /** The node as diagnostics and reuse keys name it: `host:port`, `[ipv6]:port` or the path. */
    public function label(): string
    {
        if ($this->isUnix()) {
            return $this->path;
        }

        return (str_contains($this->host, ':') ? "[{$this->host}]" : $this->host) . ':' . $this->port;
    }

    /** An IP address, or a name of letters, digits, dots, hyphens and underscores of at most 253 bytes. */
    private static function isHost(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false || preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9._-]{0,251}[A-Za-z0-9])?\z/', $host) === 1;
    }

    private static function isPort(int $port): bool
    {
        return $port >= 1 && $port <= self::MAXIMUM_PORT;
    }
}
