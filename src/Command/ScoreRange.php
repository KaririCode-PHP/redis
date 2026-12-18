<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

use KaririCode\Redis\Enum\Order;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;

/**
 * A range of scores, as `ZRANGE ... BYSCORE`, `ZCOUNT` and
 * `ZREMRANGEBYSCORE` take it (ADR-026): from a lowest to a highest score,
 * each included unless excluded, the infinities for no bound.
 *
 * Preconditions: no bound is NaN (RD_4760 otherwise); a lowest bound above
 * the highest is an empty range, as the server reads it.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\ScoreRange;
 *
 * assert(ScoreRange::between(1.5, 10)->excludingMin()->words() === ['(1.5', '10']);
 * assert(ScoreRange::atLeast(100)->words() === ['100', '+inf']);
 * ```
 *
 * References: redis.io "ZRANGE" (BYSCORE, exclusive intervals and
 * infinity); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class ScoreRange
{
    private function __construct(
        private float $min,
        private float $max,
        private bool $minExcluded = false,
        private bool $maxExcluded = false,
    ) {}

    /** @throws ArgumentRefusedException when a bound is NaN */
    public static function between(float $min, float $max): self
    {
        if (is_nan($min) || is_nan($max)) {
            throw ArgumentRefusedException::scoreIsNaN();
        }

        return new self($min, $max);
    }

    /** Every score. */
    public static function all(): self
    {
        return new self(-INF, INF);
    }

    /** @throws ArgumentRefusedException when $min is NaN */
    public static function atLeast(float $min): self
    {
        return self::between($min, INF);
    }

    /** @throws ArgumentRefusedException when $max is NaN */
    public static function atMost(float $max): self
    {
        return self::between(-INF, $max);
    }

    /** The same range without its lowest score. */
    public function excludingMin(): self
    {
        return new self(min: $this->min, max: $this->max, minExcluded: true, maxExcluded: $this->maxExcluded);
    }

    /** The same range without its highest score. */
    public function excludingMax(): self
    {
        return new self(min: $this->min, max: $this->max, minExcluded: $this->minExcluded, maxExcluded: true);
    }

    /**
     * The two bounds as the command takes them: lowest then highest, or
     * highest then lowest for `REV`.
     *
     * @return array{string, string}
     */
    public function words(Order $order = Order::Ascending): array
    {
        $min = self::bound(score: $this->min, excluded: $this->minExcluded);
        $max = self::bound(score: $this->max, excluded: $this->maxExcluded);

        return $order === Order::Ascending ? [$min, $max] : [$max, $min];
    }

    private static function bound(float $score, bool $excluded): string
    {
        $word = $score === INF ? '+inf' : Command::word($score);

        return $excluded ? '(' . $word : $word;
    }
}
