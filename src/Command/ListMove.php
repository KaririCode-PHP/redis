<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

use KaririCode\Redis\Enum\ListEnd;

/**
 * Which end `LMOVE` and `BLMOVE` take an element from and which end they
 * put it at (ADR-026): `of(ListEnd::Right, ListEnd::Left)` moves the tail
 * of the source to the head of the destination, as `RPOPLPUSH` did.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\ListMove;
 * use KaririCode\Redis\Enum\ListEnd;
 *
 * assert(ListMove::of(ListEnd::Right, ListEnd::Left)->words() === ['RIGHT', 'LEFT']);
 * ```
 *
 * References: redis.io "LMOVE", "BLMOVE"; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class ListMove
{
    private function __construct(
        private ListEnd $from,
        private ListEnd $to,
    ) {}

    public static function of(ListEnd $from, ListEnd $to): self
    {
        return new self($from, $to);
    }

    /**
     * The words the command takes for it: the end to take from, then the
     * end to put at.
     *
     * @return array{string, string}
     */
    public function words(): array
    {
        return [self::word($this->from), self::word($this->to)];
    }

    private static function word(ListEnd $end): string
    {
        return $end === ListEnd::Left ? 'LEFT' : 'RIGHT';
    }
}
