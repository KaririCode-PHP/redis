<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4762: a command the context forbids, refused before it was sent. Through
 * `execute()`: Pub/Sub, which holds a connection of its own (ADR-018); the
 * commands that change what the client keeps for its connection (the
 * database, the user, the protocol), which the configuration sets and every
 * new connection's handshake restores; those that change which commands a
 * cluster node takes, which the client sends itself (ADR-011, ADR-013); and
 * those that change how many replies the server sends, since a connection
 * reads one reply per command (ADR-008). Under a key prefix: the commands
 * that reach every key of the database, beyond the prefix (ADR-015).
 *
 * A mistake of the calling code, which only a change of that code fixes:
 * the Configuration family (ADR-027).
 *
 * Preconditions: built only through the named constructors, at the line that
 * refused the command. The command name in the text is the canonical name
 * `Command` validated.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\CommandNotAllowedException;
 * use KaririCode\Redis\Exception\RedisCode;
 *
 * $error = CommandNotAllowedException::subscribesOutsideTheSubscriber('SUBSCRIBE');
 * assert($error->errorCode === RedisCode::CommandNotAllowed);
 * assert(str_contains($error->getMessage(), 'SUBSCRIBE'));
 * ```
 *
 * References: ADR-008; ADR-011; ADR-013; ADR-015; ADR-018; ADR-027;
 * SPEC-001 §8.1, §9.1, §13.6.
 *
 * @api
 */
final class CommandNotAllowedException extends ConfigurationFailure implements RedisException
{
    private function __construct(string $rule)
    {
        parent::__construct(errorCode: RedisCode::CommandNotAllowed, message: $rule);
    }

    public static function subscribesOutsideTheSubscriber(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: Pub/Sub holds a connection of its own, the subscriber\'s (ADR-018), and execute() shares one.');
    }

    public static function changesTheConnection(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it changes what the client keeps for its connection (the database, the user, the protocol); set that in ClientConfig.');
    }

    public static function choosesTheNode(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it changes which commands a cluster node takes on the connection, and the client sends it itself, to read from a replica or to follow a redirect.');
    }

    public static function changesTheReplies(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it changes how many replies the server sends, and the connection reads one reply per command.');
    }

    public static function blocksInABatch(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: a blocking command holds every reply after it in a pipeline or a transaction (ADR-009); blockingPipeline() takes one.');
    }

    public static function belongsToTheTransaction(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: transaction() sends WATCH, MULTI and EXEC itself, around the commands it queues.');
    }

    public static function talksToOneNode(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: in a cluster, it speaks to one node and the client has no rule for which; send it to a node with a standalone client.');
    }

    public static function reachesAReplica(string $command): self
    {
        return new self(self::quote($command) . ' was not sent to a replica: it is not one of the commands the catalog knows as reads, and a replica would refuse the write or lose it.');
    }

    public static function reachesBeyondThePrefix(string $command): self
    {
        return new self(self::quote($command) . ' was not sent: it reaches every key of the database, beyond the key prefix (ADR-015).');
    }
}
