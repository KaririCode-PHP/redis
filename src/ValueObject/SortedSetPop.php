<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * What a pop from one of several sorted sets took (ADR-014): the key it
 * came from and the members with their scores, in the order popped;
 * `BZPOPMIN` and `BZPOPMAX` take one, `ZMPOP` and `BZMPOP` up to their
 * count.
 *
 * Preconditions: at least one member, as the server pops none only when it
 * replies null.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\ScoredMember;
 * use KaririCode\Redis\ValueObject\SortedSetPop;
 *
 * $pop = new SortedSetPop(key: 'tasks', members: [new ScoredMember('t7', 1.0)]);
 * assert($pop->members[0]->member === 't7');
 * ```
 *
 * References: redis.io "BZPOPMIN", "BZPOPMAX", "ZMPOP", "BZMPOP"; ADR-014;
 * ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class SortedSetPop
{
    /** @param non-empty-list<ScoredMember> $members */
    public function __construct(
        public string $key,
        public array $members,
    ) {}
}
