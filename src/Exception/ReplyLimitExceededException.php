<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;

/**
 * RD_4651: a reply announced more than a limit of `ParserLimits` allows.
 * The parser refuses it before it buffers the payload, so a misbehaving or
 * hostile server cannot exhaust the process's memory (ADR-005). Each named
 * constructor is one limit; the announced size is never repeated (E-047).
 *
 * A reply the client cannot take is the server's fault as seen by the
 * application's caller: the Runtime family (ADR-027). An edge answers it
 * with its generic text, so the limit and the class it names stay in the
 * logs.
 *
 * Preconditions: built only through the named constructors, at the line that
 * found the excess. `$maximum` is the limit that applied.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\ReplyLimitExceededException;
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\Configuration\ParserLimits;
 * use KaririCode\Redis\Core\Protocol\Parser;
 *
 * try {
 *     $parser = new Parser(new ParserLimits(lineBytes: 4));
 *     $parser->feed("+hello\r\n");
 *     $parser->next();
 *     assert(false);
 * } catch (ReplyLimitExceededException $error) {
 *     assert($error->errorCode === RedisCode::ReplyLimitExceeded && $error->maximum === 4);
 * }
 * ```
 *
 * References: ADR-005; ADR-007; ADR-027; SPEC-001 §4.3, §9.1.
 *
 * @api
 */
final class ReplyLimitExceededException extends RuntimeFailure implements RedisException
{
    /** The limit the reply went past. */
    public readonly int $maximum;

    private function __construct(int $maximum, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ReplyLimitExceeded, message: $rule);
        $this->maximum = $maximum;
    }

    public static function lineTooLong(int $maximum): self
    {
        return new self($maximum, 'A reply line is longer than the ' . $maximum . ' bytes of ParserLimits::$lineBytes. Raise the limit if the reply is expected.');
    }

    public static function aggregateTooLarge(int $maximum): self
    {
        return new self($maximum, 'An aggregate announced more than the ' . $maximum . ' elements of ParserLimits::$aggregateElements. Raise the limit if the reply is expected.');
    }

    public static function nestedTooDeep(int $maximum): self
    {
        return new self($maximum, 'Aggregates are nested deeper than the ' . $maximum . ' levels of ParserLimits::$depth. Raise the limit if the reply is expected.');
    }

    public static function bulkTooLarge(int $maximum): self
    {
        return new self($maximum, 'A string announced more than the ' . $maximum . ' bytes of ParserLimits::$bulkBytes. Raise the limit if the reply is expected.');
    }
}
