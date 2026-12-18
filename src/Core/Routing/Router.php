<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\ServerInfo;

/**
 * Where a client's commands go (ADR-010): the primary of the topology the
 * configuration names, found again on the signals of SPEC-001 §7.4. The
 * client asks it for a connection before each attempt and tells it each
 * failure, and never branches on the topology.
 *
 * Preconditions: one router per client; the client passes every failure
 * of an attempt to failed() before the next attempt.
 *
 * Thread-safety: holds connections; one per process and caller, as its
 * client.
 *
 * Side effects: network I/O when primary() finds or opens the node.
 *
 * Example: see StandaloneRouter, SentinelRouter and ClusterRouter.
 *
 * References: ADR-010; SPEC-001 §3.1, §7.
 *
 * @internal
 */
interface Router
{
    /**
     * The connection to the primary for the next attempt, the primary of
     * hash slot $slot in a cluster (null: a command without keys); the node
     * is found again first when the last connection is gone.
     *
     * @throws RedisException when no primary can be found or reached before the deadline
     */
    public function primary(Deadline $operation, Attempt $attempt, ?int $slot = null): Connection;

    /** Whether primary() takes the hash slot of each command: in a cluster (SPEC-001 §8.4). */
    public function routesBySlot(): bool;

    /**
     * Where a command goes again after a node answered it with $error:
     * the connection, and whether `ASKING` goes first (SPEC-001 §7.3). Null
     * for an error that is no redirect, and for every error outside a
     * cluster.
     *
     * @return array{Connection, bool}|null
     *
     * @throws RedisException when the slot map read again fails
     */
    public function redirected(ErrorReply $error, Connection $from, Deadline $operation, Attempt $attempt): ?array;

    /** Takes an attempt's failure: a signal of SPEC-001 §7.4 makes the next primary() find the node again. */
    public function failed(ExchangeFailure $failure): void;

    /** Whether a `READONLY` reply sends the next attempt to another node: never for a single node (ADR-010). */
    public function canFindAnotherPrimary(): bool;

    /** What the primary said about itself in its handshake; null before the first. */
    public function server(): ?ServerInfo;

    /** Closes the connections the router holds; the next call opens new ones. */
    public function close(): void;
}
