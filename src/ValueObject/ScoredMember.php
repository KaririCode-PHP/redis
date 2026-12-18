<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * A member of a sorted set and its score, as the commands that take
 * `WITHSCORES` and the pops reply them (ADR-026): RESP3's pair of a string
 * and a double, RESP2's two strings, read alike. The member stays the
 * string the server sent, `"7"` included.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\ScoredMember;
 *
 * $leader = new ScoredMember(member: 'ana', score: 98.5);
 * assert($leader->member === 'ana' && $leader->score === 98.5);
 * ```
 *
 * References: redis.io "ZRANGE" (WITHSCORES), "ZPOPMIN"; ADR-004;
 * ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class ScoredMember
{
    public function __construct(
        public string $member,
        public float $score,
    ) {}
}
