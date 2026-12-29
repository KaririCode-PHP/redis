<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Execution;

use Closure;

/**
 * Whether a client is between the `WATCH` and the `EXEC` of a transaction
 * (SPEC-001 §8.3). A value read then from a replica may be older than the
 * watched one, and `EXEC` would still succeed, since the key did not
 * change after the `WATCH`; so the client reads from the primary until
 * the commands are built, whatever its read preference (ADR-013).
 *
 * Preconditions: none.
 *
 * Thread-safety: holds how many transactions are open; one per client,
 * shared by the views of it.
 *
 * Side effects: none of its own.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Execution\WatchScope;
 *
 * $watches = new WatchScope();
 * assert($watches->during(static fn(): bool => $watches->isOpen()));
 * assert(!$watches->isOpen());
 * ```
 *
 * References: ADR-013; SPEC-001 §8.3; redis.io "Transactions", optimistic
 * locking.
 *
 * @internal
 */
final class WatchScope
{
    /** The transactions open now: a build may run another one inside. */
    private int $open = 0;

    /** Whether a transaction that watches keys is being built. */
    public function isOpen(): bool
    {
        return $this->open > 0;
    }

    /**
     * Runs $build with the scope open, and closes it when $build ends or
     * throws.
     *
     * @template T
     *
     * @param Closure(): T $build
     *
     * @return T
     */
    public function during(Closure $build): mixed
    {
        ++$this->open;
        try {
            return $build();
        } finally {
            --$this->open;
        }
    }
}
