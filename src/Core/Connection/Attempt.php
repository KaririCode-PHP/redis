<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

/**
 * One attempt at a call, as a connection records it in the diagnostics of
 * a failure: its number within the operation, and whether the call may run
 * twice (ADR-012). A retry policy reads both from the exception, so the
 * connection must know them when it throws.
 *
 * Preconditions: the first attempt is 1, and each retry is `next()`.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Connection\Attempt;
 *
 * $second = new Attempt(idempotent: true)->next();
 * assert($second->number === 2 && $second->idempotent);
 * ```
 *
 * References: ADR-012; SPEC-001 §8.5, §9.3.
 *
 * @internal
 */
final readonly class Attempt
{
    /**
     * @param int $number the attempt within the operation, from 1
     * @param bool $idempotent whether the call may run twice: its command only reads, or the caller said so
     */
    public function __construct(
        public int $number = 1,
        public bool $idempotent = false,
    ) {}

    /** The attempt after this one, at the same call. */
    public function next(): self
    {
        return new self(number: $this->number + 1, idempotent: $this->idempotent);
    }
}
