<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject\Reply;

/**
 * A RESP3 big number, kept as its decimal digits so that no precision is
 * lost on values beyond PHP's 64-bit integers.
 *
 * Preconditions: `digits` is an optional minus sign followed by decimal
 * digits, as the parser validated it.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Reply\BigNumber;
 * use KaririCode\Redis\Core\Protocol\Parser;
 *
 * $parser = new Parser();
 * $parser->feed("(3492890328409238509324850943850943825024385\r\n");
 * $number = $parser->next()?->value;
 * assert($number instanceof BigNumber && !$number->fitsInInt());
 * assert($number->digits === '3492890328409238509324850943850943825024385');
 * ```
 *
 * References: RESP3 specification ("Big number"); ADR-004.
 *
 * @api
 */
final readonly class BigNumber
{
    public function __construct(public string $digits) {}

    public function isNegative(): bool
    {
        return str_starts_with($this->digits, '-');
    }

    /** True when the value is inside PHP_INT_MIN to PHP_INT_MAX. */
    public function fitsInInt(): bool
    {
        return (string) (int) $this->digits === $this->digits;
    }
}
