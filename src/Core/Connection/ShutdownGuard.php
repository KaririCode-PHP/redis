<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

/**
 * Holds a connection with a persistent socket while an exchange is under
 * way, so a shutdown function can close the socket if the process ends in
 * the middle of it (ADR-008, SPEC-001 §6.2). PHP keeps a persistent socket
 * for the next request, which must not inherit a reply still due or half
 * a command. A fatal error skips destructors and frees the objects of the
 * functions it stops before the shutdown functions run, so only a strong
 * hold reaches the connection then; the guard holds it only between
 * `watch()` and `release()`, and an idle connection is never kept alive.
 *
 * Preconditions: the connection registers `closeAtShutdown()` with
 * `register_shutdown_function()` once, and calls `watch()` before an
 * exchange and `release()` after it.
 *
 * Thread-safety: one per connection.
 *
 * Side effects: none of its own; `closeAtShutdown()` closes the watched
 * connection's socket when it is not idle.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\Connection;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Connection\ShutdownGuard;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $connection = new Connection(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn() => new RecordedTransport());
 * $guard = new ShutdownGuard();
 * $guard->watch($connection);
 * $guard->release();
 * $guard->closeAtShutdown(); // nothing is watched: nothing to close
 * ```
 *
 * References: ADR-008; SPEC-001 §6.2; PHP manual, register_shutdown_function()
 * (it runs after a fatal error, which skips destructors).
 *
 * @internal
 */
final class ShutdownGuard
{
    private ?Connection $watched = null;

    /** Holds $connection until `release()`: an exchange is under way. */
    public function watch(Connection $connection): void
    {
        $this->watched = $connection;
    }

    /** Lets the connection go: the exchange ended. */
    public function release(): void
    {
        $this->watched = null;
    }

    /** Closes the watched connection's socket when it is not idle; the shutdown function. */
    public function closeAtShutdown(): void
    {
        $this->watched?->closeUnlessIdle();
    }
}
