<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

/**
 * When `ZADD` writes a member's score (ADR-026): only for new members
 * (`NX`), only for members it has (`XX`), only when the new score is
 * greater (`GT`) or less (`LT`) than the current one, which still adds new
 * members, or for members it has when the score is greater or less
 * (`XX GT`, `XX LT`). The server refuses `NX` with `GT` or `LT`, so no form
 * here combines them.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\ScoreCondition;
 *
 * assert(ScoreCondition::ifPresentAndGreater()->words() === ['XX', 'GT']);
 * ```
 *
 * References: redis.io "ZADD" (NX, XX, GT, LT); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class ScoreCondition
{
    /** @param non-empty-list<string> $words */
    private function __construct(
        private array $words,
    ) {}

    /** Only new members. */
    public static function ifAbsent(): self
    {
        return new self(['NX']);
    }

    /** Only members the set has. */
    public static function ifPresent(): self
    {
        return new self(['XX']);
    }

    /** Only a greater score for a member it has; new members are added. */
    public static function ifGreater(): self
    {
        return new self(['GT']);
    }

    /** Only a lesser score for a member it has; new members are added. */
    public static function ifLess(): self
    {
        return new self(['LT']);
    }

    /** Only a greater score, and only for members the set has. */
    public static function ifPresentAndGreater(): self
    {
        return new self(['XX', 'GT']);
    }

    /** Only a lesser score, and only for members the set has. */
    public static function ifPresentAndLess(): self
    {
        return new self(['XX', 'LT']);
    }

    /**
     * The words the command takes for it.
     *
     * @return non-empty-list<string>
     */
    public function words(): array
    {
        return $this->words;
    }
}
