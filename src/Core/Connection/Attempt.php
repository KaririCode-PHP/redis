<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

use KaririCode\Redis\Enum\ReadPreference;

/**
 * One attempt at a call. A connection records two facts of it in the
 * diagnostics of a failure: its number within the operation, and whether
 * the call may run twice (ADR-012). A retry policy reads both from the
 * exception, so the connection must know them when it throws. The router
 * reads the third, which nodes may answer (ADR-013).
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
 * use KaririCode\Redis\Enum\ReadPreference;
 *
 * $second = new Attempt(idempotent: true, preference: ReadPreference::PreferReplica)->next();
 * assert($second->number === 2 && $second->idempotent && $second->preference === ReadPreference::PreferReplica);
 * ```
 *
 * References: ADR-012; ADR-013; SPEC-001 §7.2, §7.3, §8.5, §9.3.
 *
 * @internal
 */
final readonly class Attempt
{
    /**
     * @param int $number the attempt within the operation, from 1
     * @param bool $idempotent whether the call may run twice: its command only reads, or the caller said so
     * @param ReadPreference $preference the nodes that may answer; another than the primary only for commands that a
     *                                   replica may answer (ReplicaReads)
     */
    public function __construct(
        public int $number = 1,
        public bool $idempotent = false,
        public ReadPreference $preference = ReadPreference::Primary,
    ) {}

    /** The attempt after this one, at the same call. */
    public function next(): self
    {
        return new self(number: $this->number + 1, idempotent: $this->idempotent, preference: $this->preference);
    }
}
