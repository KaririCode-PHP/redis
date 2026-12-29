<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;

/**
 * RD_4650: the server sent bytes that break the RESP grammar. Each named
 * constructor is one rule of the grammar and states it; the bytes that broke
 * it are never repeated (errata E-047). The connection that read them cannot
 * be trusted any more and is discarded (ADR-005, ADR-008).
 *
 * A fault of the server, or of what stands between it and the client, never
 * of the application's caller: the Runtime family (ADR-027). An edge answers
 * it with its generic text and a correlation ID, the message stays in the
 * logs, and a circuit breaker counts it.
 *
 * Preconditions: built only through the named constructors, at the line
 * that found the fault: kariricode/exception then reports that line
 * (its SPEC-001 §2.1). `$offset` is where the frame starts in the stream,
 * counted from the connection's first byte.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\MalformedFrameException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Core\Protocol\Parser;
 *
 * try {
 *     $parser = new Parser();
 *     $parser->feed("?invalid\r\n");
 *     $parser->next();
 *     assert(false);
 * } catch (MalformedFrameException $error) {
 *     assert($error->errorCode === RedisCode::MalformedFrame && $error->offset === 0);
 * }
 * ```
 *
 * References: ADR-005; ADR-007; ADR-027; SPEC-001 §4.2, §9.1; RESP3 specification.
 *
 * @api
 */
final class MalformedFrameException extends RuntimeFailure implements RedisException
{
    private const string DISCARDED = ' The connection is discarded; report the server or proxy if it repeats.';

    /** Where the broken frame starts, in bytes from the connection's first byte. */
    public readonly int $offset;

    private function __construct(int $offset, string $rule)
    {
        parent::__construct(errorCode: RedisCode::MalformedFrame, message: $rule . self::DISCARDED);
        $this->offset = $offset;
    }

    public static function unknownType(int $offset): self
    {
        return new self($offset, 'The server sent a frame whose first byte is not a RESP type.');
    }

    public static function payloadWithoutCrlf(int $offset): self
    {
        return new self($offset, 'The server sent a payload that CRLF does not end.');
    }

    public static function pushInsideAggregate(int $offset): self
    {
        return new self($offset, 'The server sent a push inside an aggregate; pushes come only at the top level.');
    }

    public static function streamedTypeNotAllowed(int $offset): self
    {
        return new self($offset, 'The server streamed a type that RESP3 does not stream; only arrays, sets and maps are streamed.');
    }

    public static function chunkWithoutSemicolon(int $offset): self
    {
        return new self($offset, 'The server sent a streamed string chunk that does not start with ";".');
    }

    public static function endOutsideStream(int $offset): self
    {
        return new self($offset, 'The server sent the "." end marker outside a streamed aggregate.');
    }

    public static function oddMap(int $offset): self
    {
        return new self($offset, 'The server sent a map with an odd number of elements.');
    }

    public static function pushWithoutKind(int $offset): self
    {
        return new self($offset, 'The server sent a push whose first element is not its kind as a string.');
    }

    public static function negativeLength(int $offset): self
    {
        return new self($offset, 'The server announced a negative length other than the RESP2 null.');
    }

    public static function integerOutsideGrammar(int $offset): self
    {
        return new self($offset, 'The server sent an integer that is not a canonical decimal of at most 64 bits.');
    }

    public static function doubleOutsideGrammar(int $offset): self
    {
        return new self($offset, 'The server sent a double outside the RESP3 grammar.');
    }

    public static function booleanOutsideGrammar(int $offset): self
    {
        return new self($offset, 'The server sent a boolean other than "t" or "f".');
    }

    public static function bigNumberOutsideGrammar(int $offset): self
    {
        return new self($offset, 'The server sent a big number with characters other than a sign and decimal digits.');
    }

    public static function nullWithContent(int $offset): self
    {
        return new self($offset, 'The server sent a null that carries content.');
    }

    public static function verbatimWithoutFormat(int $offset): self
    {
        return new self($offset, 'The server sent a verbatim string without its three-byte format and ":".');
    }

}
