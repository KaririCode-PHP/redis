<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

/**
 * When `HSETEX` writes its fields (ADR-026, Redis 8.0 and Valkey 9.0):
 * only when none of them exists (`FNX`), or only when all of them exist
 * (`FXX`); otherwise it writes none.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\FieldCondition;
 *
 * assert(FieldCondition::ifNoneExists()->words() === ['FNX']);
 * ```
 *
 * References: redis.io "HSETEX" (FNX, FXX); valkey.io "HSETEX"; ADR-026;
 * SPEC-001 §8.1.
 *
 * @api
 */
final readonly class FieldCondition
{
    private function __construct(
        private string $word,
    ) {}

    /** Only when none of the fields exists. */
    public static function ifNoneExists(): self
    {
        return new self('FNX');
    }

    /** Only when every field exists. */
    public static function ifAllExist(): self
    {
        return new self('FXX');
    }

    /**
     * The words the command takes for it.
     *
     * @return list<string>
     */
    public function words(): array
    {
        return [$this->word];
    }
}
