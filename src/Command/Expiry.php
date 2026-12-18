<?php

declare(strict_types=1);

namespace KaririCode\Redis\Command;

use DateTimeInterface;
use KaririCode\Redis\Exception\ArgumentRefusedException;

/**
 * When a key or hash field expires, as `SET`, `GETEX`, `HSETEX` and
 * `HGETEX` take it (ADR-026): after a number of seconds (`EX`) or
 * milliseconds (`PX`), at a Unix time in seconds (`EXAT`) or milliseconds
 * (`PXAT`), or at an instant, sent in milliseconds. Two forms belong to
 * some commands only: `keepTtl()`, the time to live already there, to
 * `SET` and `HSETEX`; `persist()`, none at all, to `GETEX` and `HGETEX`.
 *
 * Preconditions: durations and Unix times are positive, as the server
 * requires (RD_4760 otherwise); an instant is after 1970.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Command\Expiry;
 *
 * assert(Expiry::seconds(600)->words() === ['EX', '600']);
 * assert(Expiry::at(new DateTimeImmutable('@1767225600.250'))->words() === ['PXAT', '1767225600250']);
 * assert(Expiry::keepTtl()->words() === ['KEEPTTL']);
 * ```
 *
 * References: redis.io "SET" (EX, PX, EXAT, PXAT, KEEPTTL), "GETEX"
 * (PERSIST), "HSETEX", "HGETEX"; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class Expiry
{
    /** @param list<string> $words */
    private function __construct(
        private array $words,
    ) {}

    /** @throws ArgumentRefusedException when $seconds is not positive */
    public static function seconds(int $seconds): self
    {
        return new self(['EX', self::positive($seconds)]);
    }

    /** @throws ArgumentRefusedException when $milliseconds is not positive */
    public static function milliseconds(int $milliseconds): self
    {
        return new self(['PX', self::positive($milliseconds)]);
    }

    /** @throws ArgumentRefusedException when $seconds is not positive */
    public static function atUnixSeconds(int $seconds): self
    {
        return new self(['EXAT', self::positive($seconds)]);
    }

    /** @throws ArgumentRefusedException when $milliseconds is not positive */
    public static function atUnixMilliseconds(int $milliseconds): self
    {
        return new self(['PXAT', self::positive($milliseconds)]);
    }

    /**
     * At $instant, to the millisecond.
     *
     * @throws ArgumentRefusedException when $instant is not after 1970
     */
    public static function at(DateTimeInterface $instant): self
    {
        return self::atUnixMilliseconds((int) $instant->format('Uv'));
    }

    /** The time to live the key already has: `SET` only. */
    public static function keepTtl(): self
    {
        return new self(['KEEPTTL']);
    }

    /** No time to live: `GETEX` only. */
    public static function persist(): self
    {
        return new self(['PERSIST']);
    }

    /**
     * The words the command takes for it.
     *
     * @return list<string>
     */
    public function words(): array
    {
        return $this->words;
    }

    /** True for `keepTtl()`, which only `SET` takes. */
    public function keepsTtl(): bool
    {
        return $this->words === ['KEEPTTL'];
    }

    /** True for `persist()`, which only `GETEX` takes. */
    public function persists(): bool
    {
        return $this->words === ['PERSIST'];
    }

    /** @throws ArgumentRefusedException */
    private static function positive(int $amount): string
    {
        if ($amount < 1) {
            throw ArgumentRefusedException::expiryNotPositive();
        }

        return (string) $amount;
    }
}
