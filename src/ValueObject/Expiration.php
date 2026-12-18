<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * What `TTL`, `PTTL`, `EXPIRETIME` and `PEXPIRETIME` say of a key, without
 * their sentinels (ADR-014): it does not exist, it exists without an
 * expiry, or it expires, `$value` in the command's unit: the seconds or
 * milliseconds left, or the Unix time in seconds or milliseconds.
 *
 * Preconditions: built from the command's integer reply, where -2 means a
 * missing key and -1 no expiry.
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
 * assert($left->keyExists && $left->expires() && $left->value === 42);
 * assert(!Expiration::fromReply(-1)->expires() && !Expiration::fromReply(-2)->keyExists);
 * ```
 *
 * References: redis.io "TTL", "PTTL", "EXPIRETIME", "PEXPIRETIME"; ADR-014;
 * ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class Expiration
{
    private const int MISSING = -2;

    private const int PERSISTENT = -1;

    private function __construct(
        public bool $keyExists,
        public ?int $value,
    ) {}

    public static function fromReply(int $reply): self
    {
        return match ($reply) {
            self::MISSING => new self(keyExists: false, value: null),
            self::PERSISTENT => new self(keyExists: true, value: null),
            default => new self(keyExists: true, value: $reply),
        };
    }

    /** True when the key exists and has an expiry. */
    public function expires(): bool
    {
        return $this->value !== null;
    }
}
