<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4652: a reply of another shape than its command documents, read where
 * the handshake checks the shape: `RESET` answers `RESET`, and `HELLO 3`
 * answers its map or an error. Anything else means the connection was out
 * of step with its replies, a reused socket that still held bytes of an
 * earlier exchange, so every reply after would answer another command. The
 * connection is discarded unread, and the caller's command was not sent.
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
 *     try {
 *         $client->execute(Command::of('GET', 'session:42'));
 *     } catch (UnexpectedReplyException $e) {
 *         $e->diagnostics->command; // 'RESET'
 *     }
 *
 * References: ADR-004; ADR-008; ADR-012; ADR-027; SPEC-001 §4.5, §6.2, §9.1, §9.3.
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
}
