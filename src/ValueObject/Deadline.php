<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Exception\InvalidOptionException;

/**
 * An instant on the monotonic clock by which a step must end (SPEC-001
 * §6.3, ADR-009): the connect budget, each reply's read budget, the whole
 * operation. It is absolute, so every wait takes what is left of it, and
 * retries and redirects never extend it. `Deadline::none()` waits as long
 * as the server takes, which a blocking command with a block time of 0
 * requires explicitly.
 *
 * The queries take a reading of `hrtime(true)` instead of reading the clock
 * themselves, so they are pure and a test passes the instant it wants. What
 * is left comes in whole milliseconds, rounded up: PHP waits on a socket in
 * milliseconds and drops the rest, so a wait for what is left never ends
 * before the deadline, and only a deadline that has passed has nothing left.
 *
 * Preconditions: a budget is a whole number of milliseconds from 0 to
 * 10^12, about 31 years, so that the instant fits an integer; `$now` is a
 * reading of `hrtime(true)` in the process that made the deadline.
 *
 * Thread-safety: immutable.
 *
 * Side effects: `in()` and `none()` read the monotonic clock; nothing else
 * does.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Deadline;
 *
 * $read = Deadline::startingAt(start: 0, milliseconds: 2_000);
 * assert($read->remainingMilliseconds(1_500_000_000) === 500);
 * assert($read->remainingMilliseconds(1_999_999_999) === 1);
 * assert($read->hasPassed(2_000_000_000));
 * assert($read->elapsedMs(2_000_000_000) === 2_000);
 * assert(Deadline::none()->remainingMilliseconds(hrtime(true)) === null);
 * ```
 *
 * References: ADR-009; SPEC-001 §6.3; KaririCode Spec §4 (durations use
 * the monotonic clock); PHP manual, hrtime().
 *
 * @api
 */
final readonly class Deadline
{
    /** The longest budget, 10^12 ms (about 31 years), so that an instant on hrtime() fits an integer. */
    public const int LONGEST_MS = 1_000_000_000_000;

    private const int NANOSECONDS_PER_MILLISECOND = 1_000_000;

    /**
     * @param int $start the reading of hrtime(true), in nanoseconds, when the budget started
     * @param int|null $end the instant, on the same clock, when it ends; null when there is none
     * @param int|null $limitMs the budget in milliseconds; null when there is none
     */
    private function __construct(
        private int $start,
        private ?int $end,
        public ?int $limitMs,
    ) {}

    /**
     * A budget of $milliseconds that starts now.
     *
     * @throws InvalidOptionException when the budget is outside 0 to 10^12 ms
     */
    public static function in(int $milliseconds): self
    {
        return self::startingAt(start: hrtime(true), milliseconds: $milliseconds);
    }

    /**
     * A budget of $milliseconds that started at $start, a reading of
     * `hrtime(true)`.
     *
     * @throws InvalidOptionException when the budget is outside 0 to 10^12 ms
     */
    public static function startingAt(int $start, int $milliseconds): self
    {
        if ($milliseconds < 0 || $milliseconds > self::LONGEST_MS) {
            throw InvalidOptionException::deadlineOutOfRange();
        }

        return new self(start: $start, end: $start + $milliseconds * self::NANOSECONDS_PER_MILLISECOND, limitMs: $milliseconds);
    }

    /** No deadline: the step waits as long as the server takes. */
    public static function none(): self
    {
        return new self(start: hrtime(true), end: null, limitMs: null);
    }

    public function isNone(): bool
    {
        return $this->end === null;
    }

    public function hasPassed(int $now): bool
    {
        return $this->end !== null && $now >= $this->end;
    }

    /**
     * Whole milliseconds left at $now, rounded up, so that only a deadline
     * that has passed has 0 left; null when there is no deadline.
     */
    public function remainingMilliseconds(int $now): ?int
    {
        if ($this->end === null) {
            return null;
        }

        $left = $this->end - $now;
        if ($left <= 0) {
            return 0;
        }

        return intdiv($left - 1, self::NANOSECONDS_PER_MILLISECOND) + 1;
    }

    /** Whole milliseconds from the start of the budget to $now; 0 for a reading before it. */
    public function elapsedMs(int $now): int
    {
        return max(0, intdiv($now - $this->start, self::NANOSECONDS_PER_MILLISECOND));
    }

    /** The deadline that ends first: $this on a tie, and either one before none. */
    public function earliest(self $other): self
    {
        if ($other->end === null) {
            return $this;
        }

        if ($this->end === null) {
            return $other;
        }

        return $other->end < $this->end ? $other : $this;
    }
}
