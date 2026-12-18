<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Deadline;

/**
 * How long a blocking command waits for an element (ADR-009, ADR-026): a
 * number of seconds, or without end. Waiting without end is the server's
 * block time 0; the call then runs without a deadline of its own
 * (`Deadline::none()`), since any deadline would cut the wait short. A
 * finite wait adds its time to the call's default deadline (SPEC-001
 * §6.3).
 *
 * Preconditions: a number of seconds above 0 and finite (RD_4760
 * otherwise); the server keeps a millisecond's precision.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\Block;
 *
 * assert(Block::seconds(2.5)->word() === 2.5 && Block::seconds(2.5)->deadline() === null);
 * assert(Block::forever()->word() === 0 && Block::forever()->deadline()?->isNone() === true);
 * ```
 *
 * References: redis.io "BLPOP" (timeout), "BLMOVE", "BLMPOP"; ADR-009;
 * ADR-026; SPEC-001 §6.3, §8.1.
 *
 * @api
 */
final readonly class Block
{
    private function __construct(
        private float $seconds,
    ) {}

    /** @throws ArgumentRefusedException when $seconds is not above 0 or not finite */
    public static function seconds(float $seconds): self
    {
        if (!($seconds > 0.0) || is_infinite($seconds)) {
            throw ArgumentRefusedException::blockNotPositive();
        }

        return new self($seconds);
    }

    /** Waits until an element arrives. */
    public static function forever(): self
    {
        return new self(0.0);
    }

    /** The block time as the command takes it: seconds, 0 for no end. */
    public function word(): float|int
    {
        return $this->seconds === 0.0 ? 0 : $this->seconds;
    }

    /** The deadline the call runs with: none when it waits without end, the default otherwise. */
    public function deadline(): ?Deadline
    {
        return $this->seconds === 0.0 ? Deadline::none() : null;
    }
}
