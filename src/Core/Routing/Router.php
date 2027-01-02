<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\ServerInfo;

/**
 * Where a client's commands go (ADR-010): the primary of the topology the
 * configuration names, found again on the signals of SPEC-001 §7.4, or,
 * for a read, a node the attempt's read preference allows (ADR-013). The
 * client asks it for a connection before each attempt and tells it each
 * failure, and never branches on the topology.
 *
 * Preconditions: one router per client; the client passes every failure
 * of an attempt to failed() before the next attempt.
 *
 * Thread-safety: holds connections; one per process and caller, as its
 * client.
 *
 * Side effects: network I/O when primary() or reader() finds or opens the
 * node.
 *
 * Example: see StandaloneRouter and SentinelRouter.
 *
 * References: ADR-010; ADR-013; SPEC-001 §3.1, §7.
 *
 * @internal
 */
interface Router
{
    /**
     * The connection to the primary for the next attempt; the node is
     * found again first when the last connection is gone.
     *
     * @throws RedisException when no primary can be found or reached before the deadline
     */
    public function primary(Deadline $operation, Attempt $attempt): Connection;

    /**
     * The connection to a node that may answer the attempt's reads, by its
     * preference: the primary for `Primary`, and for a topology of one node.
     *
     * @throws RedisException when no node that may answer can be found or reached before the deadline
     */
    public function reader(Deadline $operation, Attempt $attempt): Connection;

    /** Takes an attempt's failure: a signal of SPEC-001 §7.4 makes the next primary() find the node again. */
    public function failed(ExchangeFailure $failure): void;

    /** Whether a `READONLY` reply sends the next attempt to another node: never for a single node (ADR-010). */
    public function canFindAnotherPrimary(): bool;

    /** What a node said about itself in its handshake, the primary's first; null before any did. */
    public function server(): ?ServerInfo;

    /** Closes the connections the router holds; the next call opens new ones. */
    public function close(): void;
}
