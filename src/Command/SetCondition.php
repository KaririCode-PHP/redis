<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

/**
 * When `SET` writes (ADR-026): only when the key does not exist (`NX`), or
 * only when it does (`XX`). The conditions on the current value (`IFEQ`,
 * `IFNE` and their digests, Redis 8.4) belong to the conditional writes of
 * ADR-019.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\SetCondition;
 *
 * assert(SetCondition::ifAbsent()->words() === ['NX']);
 * assert(SetCondition::ifPresent()->words() === ['XX']);
 * ```
 *
 * References: redis.io "SET" (NX, XX); ADR-019; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class SetCondition
{
    private function __construct(
        private string $word,
    ) {}

    /** Write only when the key does not exist. */
    public static function ifAbsent(): self
    {
        return new self('NX');
    }

    /** Write only when the key exists. */
    public static function ifPresent(): self
    {
        return new self('XX');
    }

    /**
     * The words `SET` takes for it.
     *
     * @return list<string>
     */
    public function words(): array
    {
        return [$this->word];
    }
}
