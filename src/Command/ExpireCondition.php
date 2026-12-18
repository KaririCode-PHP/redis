<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

/**
 * When `EXPIRE` and its kin set a key's expiry (ADR-026, Redis 7.0 and
 * Valkey 7.2): only when the key has none (`NX`), only when it has one
 * (`XX`), only when the new one is later (`GT`) or sooner (`LT`) than the
 * current one, where a key without an expiry counts as never expiring.
 *
 * Preconditions: a server from Redis 7.0 or Valkey 7.2; Redis 6.2 refuses
 * the option (RD_4661).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\ExpireCondition;
 *
 * assert(ExpireCondition::ifLater()->words() === ['GT']);
 * ```
 *
 * References: redis.io "EXPIRE" (NX, XX, GT, LT); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class ExpireCondition
{
    private function __construct(
        private string $word,
    ) {}

    /** Only when the key has no expiry. */
    public static function ifNoExpiry(): self
    {
        return new self('NX');
    }

    /** Only when the key has an expiry. */
    public static function ifExpiring(): self
    {
        return new self('XX');
    }

    /** Only when the new expiry is later than the current one. */
    public static function ifLater(): self
    {
        return new self('GT');
    }

    /** Only when the new expiry is sooner than the current one. */
    public static function ifSooner(): self
    {
        return new self('LT');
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
