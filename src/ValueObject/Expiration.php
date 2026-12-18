<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * What `TTL`, `PTTL`, `EXPIRETIME` and `PEXPIRETIME` say of a key, and
 * `HTTL`, `HPTTL`, `HEXPIRETIME` and `HPEXPIRETIME` of a hash field,
 * without their sentinels (ADR-014): it does not exist, it exists without
 * an expiry, or it expires, `$value` in the command's unit: the seconds or
 * milliseconds left, or the Unix time in seconds or milliseconds.
 *
 * Preconditions: built from the command's integer reply, where -2 means a
 * missing key or field and -1 no expiry.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Expiration;
 *
 * $left = Expiration::fromReply(42);
 * assert($left->exists && $left->expires() && $left->value === 42);
 * assert(!Expiration::fromReply(-1)->expires() && !Expiration::fromReply(-2)->exists);
 * ```
 *
 * References: redis.io "TTL", "PTTL", "EXPIRETIME", "PEXPIRETIME", "HTTL",
 * "HPTTL", "HEXPIRETIME", "HPEXPIRETIME"; ADR-014; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class Expiration
{
    private const int MISSING = -2;

    private const int PERSISTENT = -1;

    private function __construct(
        public bool $exists,
        public ?int $value,
    ) {}

    public static function fromReply(int $reply): self
    {
        return match ($reply) {
            self::MISSING => new self(exists: false, value: null),
            self::PERSISTENT => new self(exists: true, value: null),
            default => new self(exists: true, value: $reply),
        };
    }

    /** True when the key or field exists and has an expiry. */
    public function expires(): bool
    {
        return $this->value !== null;
    }
}
