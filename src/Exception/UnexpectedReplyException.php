<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4652: a reply of another shape than its command documents. Where the
 * handshake checks the shape (`RESET` answers `RESET`, and `HELLO 3` its
 * map or an error), anything else means the connection was out of step
 * with its replies, a reused socket that still held bytes of an earlier
 * exchange, so every reply after would answer another command: the
 * connection is discarded unread, and the caller's command was not sent.
 * Under a key prefix, a key in a reply that lacks the prefix (ADR-015)
 * names a key the client never asked about; and a typed method reads one
 * documented shape (ADR-026). In both the command ran.
 *
 * A fault of the dependency or of what the socket carried: the Runtime
 * family (ADR-027); a retry runs on a new socket (ADR-012).
 *
 * Preconditions: built only through the named constructors, at the line
 * that read the reply, with the diagnostics of the exchange: the node and
 * the command's name, never an argument or the bytes read (errata E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\UnexpectedReplyException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * // A recorded failure; constructing its exception performs no network I/O.
 * $observed = new Diagnostics(node: 'cache.internal:6379', phase: Phase::Handshake, execution: Execution::Unknown, command: 'RESET', bytesRead: 5);
 * $error = UnexpectedReplyException::toReset($observed);
 * assert($error->errorCode === RedisCode::UnexpectedReply);
 * assert($error->diagnostics === $observed && $error->diagnostics->execution === Execution::Unknown);
 * assert($error->diagnostics->phase === Phase::Handshake);
 * ```
 *
 * References: ADR-004; ADR-008; ADR-012; ADR-015; ADR-026; ADR-027; SPEC-001 §4.5, §6.2, §8.1, §9.1, §9.3, §13.6.
 *
 * @api
 */
final class UnexpectedReplyException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::UnexpectedReply, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function toReset(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'A reused connection answered RESET with another reply: it still held bytes of an earlier exchange, so it is discarded unread.');
    }

    public static function toHello(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The server answered HELLO 3 with neither its map nor an error: the connection is out of step with its replies, so it is discarded unread.');
    }

    public static function keyOutsideThePrefix(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'A key in the reply lacks the key prefix: the reply names a key the client never asked about.');
    }

    public static function ofAnotherShape(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The reply has another shape than the command documents, which the typed method cannot read.');
    }
}
