<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ProtocolException;

/**
 * Raised when bytes from the server break the RESP specification, announce
 * more than the configured limits allow, or carry a reply of another shape
 * than the command documents. The connection that received them cannot be
 * trusted any more and is discarded (ADR-005, ADR-008).
 *
 * Preconditions: built only through the named constructors; messages name
 * the offset and the rule, never the bytes of a value.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $parser->next();
 *     } catch (ProtocolViolationException $e) {
 *         $e->errorCode === RedisCode::MalformedFrame;
 *     }
 *
 * References: ADR-005; ADR-007; SPEC-001 §4.2, §9.1.
 *
 * @api
 */
final class ProtocolViolationException extends ProtocolException implements RedisException
{
    public static function malformedFrame(int $offset, string $rule): self
    {
        return new self(
            errorCode: RedisCode::MalformedFrame,
            message: "The server sent a malformed RESP frame at byte {$offset}: {$rule}. "
                . 'The connection is discarded; report the server or proxy if it repeats.',
        );
    }

    public static function limitExceeded(string $limit, int $announced, int $maximum): self
    {
        return new self(
            errorCode: RedisCode::ReplyLimitExceeded,
            message: "A reply announced {$announced} for the {$limit} limit, above the maximum of {$maximum}. "
                . 'Raise the parser limit if the reply is expected, or reduce what the command returns.',
        );
    }

    public static function unexpectedReply(string $command, string $expected, string $received): self
    {
        return new self(
            errorCode: RedisCode::UnexpectedReply,
            message: "{$command} expected {$expected} and received {$received}.",
        );
    }

    public static function resp3Unavailable(string $reason): self
    {
        return new self(
            errorCode: RedisCode::Resp3Unavailable,
            message: "RESP3 is required and the server cannot switch to it: {$reason}. "
                . 'Allow RESP2 (protocol=auto) or upgrade the server to 6.0 or later.',
        );
    }
}
